<?php
// Development settings -- comment out the next three lines in production
header('Access-Control-Allow-Origin: *'); // CORS All-Access
error_reporting(E_ALL);
ini_set('display_errors', 'on');

@setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', '');

/////////////////////////////////////////////////////////////////////////////////
// Entry point for getting JSON
// action=folders
// action=books[&folder=Subfolder]
// action=toc&comic=Subfolder/file.cbz
// action=image&comic=Subfolder/file.cbz&page=image.jpg[&convert_webp=png|jpg&quality=60&recompress_all=1]
// action=download&comic=Subfolder/file.cbz

$action = isset($_GET["action"]) ? $_GET["action"] : "";

if ($action == "folders")
{
    header('Content-type: application/json');
    print json_encode(getFolderList(dirname(__FILE__)));
}

if ($action == "books")
{
    header('Content-type: application/json');
    $baseDir = dirname(__FILE__);
    $folderParam = isset($_GET["folder"]) ? $_GET["folder"] : "";

    if ($folderParam === "__ALL__" || $folderParam === "")
    {
        print json_encode(getFileList($baseDir, true));
    }
    else if ($folderParam === ".")
    {
        print json_encode(getFileList($baseDir, false));
    }
    else
    {
        $targetDir = resolveFolderPath($folderParam);
        if ($targetDir !== false)
        {
            $files = getFileList($targetDir, true);
            $prefix = trim(str_replace('\\', '/', $folderParam), '/');
            $prefixed = array();
            foreach ($files as $f)
            {
                $prefixed[] = $prefix . '/' . $f;
            }
            print json_encode($prefixed);
        }
        else
        {
            print json_encode(array());
        }
    }
}

if ($action == "toc")
{
    header('Content-type: application/json');
    $archive = resolveArchivePath(isset($_GET["comic"]) ? $_GET["comic"] : "");
    $debugMode = (isset($_GET["debug"]) && $_GET["debug"] == "1");
    $debug = null;
    $entries = ($archive !== false) ? getToC($archive, $debug) : array();

    if ($debugMode)
    {
        print json_encode(array(
            'entries' => $entries,
            'debug' => $debug
        ));
    }
    else
    {
        print json_encode($entries);
    }
}

if ($action == "download")
{
    $archive = resolveArchivePath(isset($_GET["comic"]) ? $_GET["comic"] : "");
    if ($archive !== false && is_file($archive))
    {
        $downloadName = basename($archive);
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName) . '"');
        header('Content-Length: ' . filesize($archive));
        readfile($archive);
        exit;
    }
    header("HTTP/1.1 404 Not Found");
    exit;
}

if ($action == "image")
{
    $archive = resolveArchivePath(isset($_GET["comic"]) ? $_GET["comic"] : "");
    $page = isset($_GET["page"]) ? $_GET["page"] : "";

    // Backward-compatible: convert_webp=1 maps to 'png'; also supports 'png' or 'jpg'
    $convertMode = isset($_GET["convert_webp"]) ? strtolower(trim($_GET["convert_webp"])) : "";
    if ($convertMode === "1")
    {
        $convertMode = "png";
    }
    else if ($convertMode !== "png" && $convertMode !== "jpg")
    {
        $convertMode = "";
    }

    $quality = isset($_GET["quality"]) ? intval($_GET["quality"]) : 60;
    if ($quality < 10)
    {
        $quality = 10;
    }
    else if ($quality > 95)
    {
        $quality = 95;
    }

    $recompressAll = (isset($_GET["recompress_all"]) && $_GET["recompress_all"] == "1");

    if ($archive !== false && $page !== "")
    {
        passImage($archive, $page, $convertMode, $quality, $recompressAll);
    }
}

/////////////////////////////////////////////////////////////////////////////////
function normalizeRelativePath($path)
{
    if (!is_string($path) || $path === "")
    {
        return false;
    }
    $path = str_replace(array('\\', "\0"), array('/', ''), $path);
    $path = ltrim($path, '/');

    $parts = explode('/', $path);
    $clean = array();
    foreach ($parts as $part)
    {
        if ($part === '' || $part === '.')
        {
            continue;
        }
        if ($part === '..')
        {
            return false; // block path traversal
        }
        $clean[] = $part;
    }
    return count($clean) > 0 ? implode('/', $clean) : false;
}

function resolveFolderPath($folderParam)
{
    $rel = normalizeRelativePath($folderParam);
    $baseDir = realpath(dirname(__FILE__));
    if ($rel === false || $baseDir === false)
    {
        return false;
    }

    $candidate = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    $real = realpath($candidate);
    if ($real === false || !is_dir($real))
    {
        return false;
    }

    // Ensure resolved directory stays inside baseDir
    $basePrefix = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strpos($real . DIRECTORY_SEPARATOR, $basePrefix) !== 0)
    {
        return false;
    }
    return $real;
}

function resolveArchivePath($comicParam)
{
    $rel = normalizeRelativePath($comicParam);
    $baseDir = realpath(dirname(__FILE__));
    if ($rel === false || $baseDir === false)
    {
        return false;
    }

    $candidate = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    $real = realpath($candidate);
    if ($real === false || !is_file($real))
    {
        return false;
    }

    $basePrefix = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (strpos($real, $basePrefix) !== 0)
    {
        return false;
    }
    return $real;
}

function getFolderList($basePath)
{
    $folders = array();
    $baseReal = realpath($basePath);
    if ($baseReal === false)
    {
        return $folders;
    }

    $rootBooks = getFileList($baseReal, false);
    if (count($rootBooks) > 0)
    {
        $folders[] = array(
            'path' => '.',
            'name' => 'Root Folder',
            'count' => count($rootBooks)
        );
    }

    $entries = @scandir($baseReal);
    if ($entries === false)
    {
        return $folders;
    }

    natcasesort($entries);
    foreach ($entries as $entry)
    {
        if ($entry === '.' || $entry === '..' || strpos($entry, '.') === 0)
        {
            continue;
        }
        $full = $baseReal . DIRECTORY_SEPARATOR . $entry;
        if (is_dir($full))
        {
            $files = getFileList($full, true);
            if (count($files) > 0)
            {
                $folders[] = array(
                    'path' => $entry,
                    'name' => $entry,
                    'count' => count($files)
                );
            }
        }
    }

    return $folders;
}

function detectArchiveFormat($filepath)
{
    $fh = @fopen($filepath, 'rb');
    if ($fh === false)
    {
        return 'unknown';
    }
    $header = fread($fh, 8);
    fclose($fh);

    if ($header === false || strlen($header) < 4)
    {
        return 'unknown';
    }

    $hex = strtolower(bin2hex($header));

    if (strpos($hex, '504b0304') === 0 || strpos($hex, '504b0506') === 0)
    {
        return 'zip';
    }
    if (strpos($hex, '377abcaf271c') === 0)
    {
        return '7z';
    }
    if (strpos($hex, '526172211a07') === 0)
    {
        return 'rar';
    }

    return 'unknown';
}

function findBinary($names)
{
    $searchDirs = array('/usr/local/bin', '/usr/bin', '/bin');
    foreach ($names as $name)
    {
        foreach ($searchDirs as $dir)
        {
            $candidate = $dir . '/' . $name;
            if (@is_executable($candidate))
            {
                return $candidate;
            }
        }
        if (function_exists('exec'))
        {
            $out = array();
            $rc = 1;
            @exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $out, $rc);
            if ($rc === 0 && !empty($out[0]) && @is_executable($out[0]))
            {
                return $out[0];
            }
        }
    }
    return null;
}

function getUnrarBinary()
{
    return findBinary(array('unrar'));
}

function getSevenZrBinary()
{
    return findBinary(array('7zr', '7za', '7z'));
}

function getUnzipBinary()
{
    return findBinary(array('unzip'));
}

function runDwebpPipe($stream, $asPpm)
{
    $dwebp = findBinary(array('dwebp'));
    if ($dwebp === null || !function_exists('proc_open'))
    {
        return false;
    }

    $flag = $asPpm ? '-ppm ' : '';
    $cmd = escapeshellarg($dwebp) . ' ' . $flag . '-o - -- - 2>/dev/null';

    $descriptors = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('file', '/dev/null', 'w')
    );

    $pipes = array();
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc))
    {
        return false;
    }

    stream_copy_to_stream($stream, $pipes[0]);
    fclose($pipes[0]);

    $outBytes = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $status = proc_close($proc);
    if ($status === 0 && is_string($outBytes) && strlen($outBytes) > 0)
    {
        return $outBytes;
    }

    return false;
}

function encodeGdToJpegBytes($img, $quality)
{
    if ($img === false || !function_exists('imagejpeg'))
    {
        return false;
    }

    $w = imagesx($img);
    $h = imagesy($img);
    if ($w <= 0 || $h <= 0)
    {
        imagedestroy($img);
        return false;
    }

    $canvas = @imagecreatetruecolor($w, $h);
    if ($canvas === false)
    {
        imagedestroy($img);
        return false;
    }

    $bg = imagecolorallocate($canvas, 255, 255, 255);
    imagefilledrectangle($canvas, 0, 0, $w, $h, $bg);

    imagealphablending($img, true);
    imagesavealpha($img, true);
    imagealphablending($canvas, true);

    imagecopy($canvas, $img, 0, 0, 0, 0, $w, $h);
    imagedestroy($img);

    ob_start();
    $ok = @imagejpeg($canvas, null, $quality);
    $jpegData = ob_get_clean();
    imagedestroy($canvas);

    if ($ok && is_string($jpegData) && strlen($jpegData) > 0)
    {
        return $jpegData;
    }
    return false;
}

function encodeWebpBytesToJpeg($rawWebp, $quality, &$statusNote = '')
{
    if (!is_string($rawWebp) || $rawWebp === '')
    {
        $statusNote = 'empty-webp';
        return false;
    }

    $q = intval($quality);
    if ($q < 1) { $q = 1; }
    else if ($q > 100) { $q = 100; }

    $dwebp = findBinary(array('dwebp'));
    $cjpeg = findBinary(array('cjpeg', 'pnmtojpeg'));

    if ($dwebp !== null && $cjpeg !== null && function_exists('proc_open'))
    {
        $cmd = escapeshellarg($dwebp) . ' -ppm -o - -- - 2>/dev/null | '
             . escapeshellarg($cjpeg) . ' -quality ' . $q . ' 2>/dev/null';

        $descriptors = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('file', '/dev/null', 'w')
        );

        $pipes = array();
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (is_resource($proc))
        {
            fwrite($pipes[0], $rawWebp);
            fclose($pipes[0]);

            $jpgBytes = stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            $rc = proc_close($proc);
            if ($rc === 0 && is_string($jpgBytes) && strlen($jpgBytes) > 0)
            {
                $statusNote = 'dwebp-ppm-cjpeg-q' . $q;
                return $jpgBytes;
            }
        }
    }

    if (function_exists('imagejpeg') && function_exists('imagecreatefromstring') && function_exists('proc_open') && $dwebp !== null)
    {
        $cmd = escapeshellarg($dwebp) . ' -o - -- - 2>/dev/null';
        $descriptors = array(
            0 => array('pipe', 'r'),
            1 => array('pipe', 'w'),
            2 => array('file', '/dev/null', 'w')
        );
        $pipes = array();
        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (is_resource($proc))
        {
            fwrite($pipes[0], $rawWebp);
            fclose($pipes[0]);
            $pngBytes = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $rc = proc_close($proc);
            if ($rc === 0 && is_string($pngBytes) && strlen($pngBytes) > 0)
            {
                $img = @imagecreatefromstring($pngBytes);
                unset($pngBytes);
                if ($img !== false)
                {
                    $jpg = encodeGdToJpegBytes($img, $q);
                    if ($jpg !== false)
                    {
                        $statusNote = 'dwebp-png-gd-q' . $q;
                        return $jpg;
                    }
                }
            }
        }
    }

    $statusNote = 'cjpeg-gd-failed';
    return false;
}

function acquireTranscodeLock()
{
    $lockFile = sys_get_temp_dir() . '/comic_transcode.lock';
    $fp = @fopen($lockFile, 'c');
    if ($fp === false)
    {
        return false;
    }
    if (@flock($fp, LOCK_EX))
    {
        return $fp;
    }
    @fclose($fp);
    return false;
}

function releaseTranscodeLock($fp)
{
    if (is_resource($fp))
    {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}

function transcodeStream($stream, $isWebp, $convertMode, $quality, $recompressAll, &$outMime, &$statusNote = '')
{
    if ($isWebp && $convertMode === 'png')
    {
        $png = runDwebpPipe($stream, false);
        if ($png !== false)
        {
            $outMime = 'image/png';
            $statusNote = 'dwebp-png';
            return $png;
        }
        $statusNote = 'dwebp-png-failed';
        return false;
    }

    if ($isWebp && $convertMode === 'jpg')
    {
        $raw = stream_get_contents($stream);
        if ($raw === false || strlen($raw) === 0)
        {
            $statusNote = 'empty-webp-stream';
            return false;
        }
        $jpg = encodeWebpBytesToJpeg($raw, $quality, $statusNote);
        unset($raw);
        if ($jpg !== false)
        {
            $outMime = 'image/jpeg';
            return $jpg;
        }
        return false;
    }

    if (!$isWebp && $recompressAll && $convertMode === 'jpg' && function_exists('imagecreatefromstring') && function_exists('imagejpeg'))
    {
        $raw = stream_get_contents($stream);
        if ($raw !== false && strlen($raw) > 0)
        {
            $img = @imagecreatefromstring($raw);
            unset($raw);
            if ($img !== false)
            {
                $jpg = encodeGdToJpegBytes($img, $quality);
                if ($jpg !== false)
                {
                    $outMime = 'image/jpeg';
                    $statusNote = 'recompress-jpg-q' . intval($quality);
                    return $jpg;
                }
            }
        }
        $statusNote = 'recompress-failed';
    }

    return false;
}

function getUnrarEntries($archive, &$debugInfo = null)
{
    $bin = getUnrarBinary();
    $debugInfo = array(
        'bin' => $bin,
        'archive' => $archive,
        'exec_exists' => function_exists('exec'),
        'exit_code' => null,
        'raw_line_count' => 0,
        'sample_lines' => array(),
        'rejected_lines' => array()
    );

    if ($bin === null || !function_exists('exec'))
    {
        return array();
    }

    $cmd = escapeshellarg($bin) . ' lb ' . escapeshellarg($archive) . ' 2>&1';
    $debugInfo['cmd'] = $cmd;

    $output = array();
    $code = 1;
    exec($cmd, $output, $code);

    $debugInfo['exit_code'] = $code;
    $debugInfo['raw_line_count'] = count($output);
    $debugInfo['sample_lines'] = array_slice($output, 0, 10);

    $entries = array();
    foreach ($output as $line)
    {
        $entry = trim($line, "\r\n");
        if ($entry === '') continue;
        $lastChar = substr($entry, -1);
        if ($lastChar === '/' || $lastChar === '\\') continue;
        if (isImageEntry($entry))
        {
            $entries[] = $entry;
        }
        else if (count($debugInfo['rejected_lines']) < 10)
        {
            $debugInfo['rejected_lines'][] = $entry;
        }
    }

    natcasesort($entries);
    return array_values($entries);
}

function getSevenZrEntries($archive)
{
    $bin = getSevenZrBinary();
    if ($bin === null || !function_exists('exec'))
    {
        return array();
    }

    $cmd = escapeshellarg($bin) . ' l -slt ' . escapeshellarg($archive);
    $output = array();
    $code = 1;
    @exec($cmd, $output, $code);

    $entries = array();
    $currentPath = '';
    $isFolder = false;

    foreach ($output as $line)
    {
        if (strpos($line, 'Path = ') === 0)
        {
            $currentPath = substr($line, 7);
            $isFolder = false;
        }
        else if (strpos($line, 'Folder = +') === 0)
        {
            $isFolder = true;
        }
        else if (strpos($line, 'Attributes = ') === 0)
        {
            $attrs = substr($line, 13);
            if (strlen($attrs) > 0 && $attrs[0] === 'D')
            {
                $isFolder = true;
            }
        }
        else if (trim($line) === '')
        {
            if ($currentPath !== '' && !$isFolder && $currentPath !== $archive && isImageEntry($currentPath))
            {
                $entries[] = $currentPath;
            }
            $currentPath = '';
            $isFolder = false;
        }
    }

    natcasesort($entries);
    return array_values($entries);
}

function getFileList($path, $recursive = true)
{
    $jsonfiles = array();
    $baseReal = realpath($path);
    if ($baseReal === false || !is_dir($baseReal))
    {
        return $jsonfiles;
    }

    if (!$recursive)
    {
        $files = @scandir($baseReal);
        if ($files === false) return $jsonfiles;
        foreach ($files as $f)
        {
            if (is_file($baseReal . DIRECTORY_SEPARATOR . $f) && (endsWith($f, ".cbz") || endsWith($f, ".cbr")))
            {
                $jsonfiles[] = $f;
            }
        }
    }
    else
    {
        $baseLen = strlen(rtrim($baseReal, DIRECTORY_SEPARATOR)) + 1;
        $dirIt = new RecursiveDirectoryIterator($baseReal, FilesystemIterator::SKIP_DOTS);
        $it = new RecursiveIteratorIterator($dirIt, RecursiveIteratorIterator::LEAVES_ONLY);
        foreach ($it as $fileInfo)
        {
            if ($fileInfo->isFile())
            {
                $name = $fileInfo->getFilename();
                if (endsWith($name, ".cbz") || endsWith($name, ".cbr"))
                {
                    $fullPath = $fileInfo->getPathname();
                    $relPath = substr($fullPath, $baseLen);
                    $jsonfiles[] = str_replace('\\', '/', $relPath);
                }
            }
        }
    }

    natcasesort($jsonfiles);
    return array_values($jsonfiles);
}

function isImageEntry($name)
{
    if (!is_string($name) || $name === "" || substr($name, -1) === "/")
    {
        return false;
    }
    if (strpos($name, "__MACOSX/") === 0 || preg_match('#(^|/)\.DS_Store$#', $name))
    {
        return false;
    }

    return endsWith($name, '.jpg')
        || endsWith($name, '.jpeg')
        || endsWith($name, '.gif')
        || endsWith($name, '.png')
        || endsWith($name, '.webp');
}

function sendImageContentType($page, $overrideMime = null)
{
    if ($overrideMime !== null && $overrideMime !== '')
    {
        header('Content-type: ' . $overrideMime);
        return true;
    }
    if (endsWith($page, ".jpg") || endsWith($page, ".jpeg"))
    {
        header('Content-type: image/jpeg');
        return true;
    }
    if (endsWith($page, ".png"))
    {
        header('Content-type: image/png');
        return true;
    }
    if (endsWith($page, ".gif"))
    {
        header('Content-type: image/gif');
        return true;
    }
    if (endsWith($page, ".webp"))
    {
        header('Content-type: image/webp');
        return true;
    }
    return false;
}

function getToC($archive, &$debugInfo = null)
{
    $toc = array();
    $fmt = detectArchiveFormat($archive);

    $fh = @fopen($archive, 'rb');
    $rawHeader = ($fh !== false) ? fread($fh, 16) : '';
    if ($fh !== false) fclose($fh);

    $debugInfo = array(
        'archive' => $archive,
        'file_exists' => file_exists($archive),
        'is_readable' => is_readable($archive),
        'filesize' => @filesize($archive),
        'detected_format' => $fmt,
        'header_hex' => bin2hex($rawHeader)
    );

    if ($fmt === 'zip')
    {
        $zip = new ZipArchive();
        if ($zip->open($archive) === true)
        {
            for ($i = 0; $i < $zip->numFiles; $i++)
            {
                $entryName = $zip->getNameIndex($i);
                if (isImageEntry($entryName))
                {
                    $toc[] = $entryName;
                }
            }
            natcasesort($toc);
            $toc = array_values($toc);
            $zip->close();
        }
        else if (function_exists('getSevenZrEntries'))
        {
            $toc = getSevenZrEntries($archive, $debugInfo);
        }
    }
    else if ($fmt === '7z')
    {
        $toc = getSevenZrEntries($archive, $debugInfo);
    }
    else if ($fmt === 'rar')
    {
        $toc = getUnrarEntries($archive, $debugInfo);
    }

    return $toc;
}

function findZipEntryIndex($zip, $page)
{
    $idx = $zip->locateName($page, ZipArchive::FL_NOCASE);
    if ($idx !== false) return $idx;

    $normalizedTarget = str_replace("\\", "/", $page);
    for ($i = 0; $i < $zip->numFiles; $i++)
    {
        $name = $zip->getNameIndex($i);
        if ($name === $page || str_replace("\\", "/", $name) === $normalizedTarget)
        {
            return $i;
        }
    }

    return false;
}

function passImage($archive, $page, $convertMode = "", $quality = 60, $recompressAll = false)
{
    if (!isImageEntry($page)) return;

    $isWebp = endsWith($page, ".webp");
    $needsTranscode = ($isWebp && $convertMode !== "") || (!$isWebp && $recompressAll && $convertMode === "jpg");

    $lastModified = filemtime($archive);
    $etagSuffix = $needsTranscode ? ('-' . $convertMode . '-q' . $quality) : '';
    $etagFile = md5_file(__FILE__) . $etagSuffix;
    $ifModifiedSince = (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? $_SERVER['HTTP_IF_MODIFIED_SINCE'] : false);
    $etagHeader = (isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : false);
    header("Last-Modified: " . gmdate("D, d M Y H:i:s", $lastModified) . " GMT");
    header("Etag: $etagFile");
    header('Cache-Control: public');
    header("Expires: " . gmdate('D, d M Y H:i:s', strtotime("+1 year")) . " GMT");

    if (($ifModifiedSince !== false && @strtotime($ifModifiedSince) == $lastModified) || ($etagHeader !== false && $etagHeader == $etagFile))
    {
        header("HTTP/1.1 304 Not Modified");
        exit;
    }

    $fmt = detectArchiveFormat($archive);

    if ($fmt === 'zip')
    {
        $zip = new ZipArchive();
        if ($zip->open($archive) === true)
        {
            $stream = $zip->getStream($page);
            if ($stream === false)
            {
                $idx = findZipEntryIndex($zip, $page);
                if ($idx !== false) $stream = $zip->getStreamIndex($idx);
            }

            if ($stream !== false)
            {
                if ($needsTranscode)
                {
                    $lock = acquireTranscodeLock();
                    $outMime = null;
                    $converted = transcodeStream($stream, $isWebp, $convertMode, $quality, $recompressAll, $outMime);
                    fclose($stream);
                    releaseTranscodeLock($lock);
                    $zip->close();
                    if ($converted !== false && sendImageContentType($page, $outMime))
                    {
                        echo $converted;
                        return;
                    }
                    if ($zip->open($archive) === true)
                    {
                        $s2 = $zip->getStream($page);
                        if ($s2 !== false && sendImageContentType($page))
                        {
                            fpassthru($s2);
                            fclose($s2);
                        }
                        $zip->close();
                    }
                    return;
                }
                if (sendImageContentType($page))
                {
                    fpassthru($stream);
                }
                fclose($stream);
                $zip->close();
                return;
            }
            $zip->close();
        }

        $unzipBin = getUnzipBinary();
        if ($unzipBin !== null)
        {
            $cmd = escapeshellarg($unzipBin) . ' -p ' . escapeshellarg($archive) . ' ' . escapeshellarg($page) . ' 2>/dev/null';
            if ($needsTranscode && function_exists('popen'))
            {
                $pipe = @popen($cmd, 'rb');
                if (is_resource($pipe))
                {
                    $outMime = null;
                    $converted = transcodeStream($pipe, $isWebp, $convertMode, $quality, $recompressAll, $outMime);
                    pclose($pipe);
                    if ($converted !== false && sendImageContentType($page, $outMime))
                    {
                        echo $converted;
                        return;
                    }
                }
            }
            if (sendImageContentType($page) && function_exists('passthru'))
            {
                @passthru($cmd);
            }
        }
    }
    else if ($fmt === '7z')
    {
        $bin = getSevenZrBinary();
        if ($bin !== null)
        {
            $cmd = escapeshellarg($bin) . ' e -so ' . escapeshellarg($archive) . ' ' . escapeshellarg($page) . ' 2>/dev/null';
            if ($needsTranscode && function_exists('popen'))
            {
                $pipe = @popen($cmd, 'rb');
                if (is_resource($pipe))
                {
                    $outMime = null;
                    $converted = transcodeStream($pipe, $isWebp, $convertMode, $quality, $recompressAll, $outMime);
                    pclose($pipe);
                    if ($converted !== false && sendImageContentType($page, $outMime))
                    {
                        echo $converted;
                        return;
                    }
                }
            }
            if (sendImageContentType($page) && function_exists('passthru'))
            {
                @passthru($cmd);
            }
        }
    }
    else if ($fmt === 'rar')
    {
        $bin = getUnrarBinary();
        if ($bin !== null)
        {
            $cmd = escapeshellarg($bin) . ' p -inul -- ' . escapeshellarg($archive) . ' ' . escapeshellarg($page) . ' 2>/dev/null';
            if ($needsTranscode && function_exists('popen'))
            {
                $pipe = @popen($cmd, 'rb');
                if (is_resource($pipe))
                {
                    $outMime = null;
                    $converted = transcodeStream($pipe, $isWebp, $convertMode, $quality, $recompressAll, $outMime);
                    pclose($pipe);
                    if ($converted !== false && sendImageContentType($page, $outMime))
                    {
                        echo $converted;
                        return;
                    }
                }
            }
            if (sendImageContentType($page) && function_exists('passthru'))
            {
                @passthru($cmd);
            }
        }
    }
}

function endsWith($haystack, $needle)
{
    return $needle === "" || substr(strtolower($haystack), -strlen($needle)) === strtolower($needle);
}
?>
