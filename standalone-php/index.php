<?php
// Development settings -- comment out the next three lines in production
header('Access-Control-Allow-Origin: *'); // CORS All-Access
error_reporting(E_ALL);
ini_set('display_errors', 'on');

@setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', '');

/////////////////////////////////////////////////////////////////////////////////
// Entry point for getting JSON / images / downloads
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
    exit;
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
    exit;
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
    exit;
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
    exit;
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
            return false;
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
?><!DOCTYPE html>
<html>
<head>
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta charset="utf-8">
	<title>Web Comic Book Archive Reader</title>
	<script type="text/javascript" src="https://ajax.googleapis.com/ajax/libs/jquery/1.7.1/jquery.min.js"></script>
	<script type="text/javascript">
	var API_URL = <?php echo json_encode(basename(__FILE__)); ?>;
	var comics = {};
	var bookList = [];
	var currentFolder = null;
	var currentBookId = null;
	var currentOffset = 1; // pages array is 1-indexed (index 0 is comic relative path)
	var BOOKMARK_MAX_AGE_DAYS = 90; // ~3 months

	function isNaturalSizeEnabled() {
		return $("#naturalSizeChk").is(":checked");
	}

	function isPageLimitEnabled() {
		return $("#limitPagesChk").is(":checked");
	}

	function isSeamlessModeEnabled() {
		return $("#seamlessChk").is(":checked");
	}

	function isConvertWebpPngEnabled() {
		return $("#convertWebpPngChk").is(":checked");
	}

	function isConvertWebpJpgEnabled() {
		return $("#convertWebpJpgChk").is(":checked");
	}

	function isRecompressAllEnabled() {
		return $("#recompressAllChk").is(":checked");
	}

	function getJpegQuality() {
		var q = parseInt($("#jpegQualityInput").val(), 10);
		if (isNaN(q) || q < 10) q = 60;
		else if (q > 95) q = 95;
		return q;
	}

	function getPageLimit() {
		return parseInt($("#pageLimitSelect").val(), 10) || 20;
	}

	function getDisplayName(comicPath) {
		var parts = String(comicPath).split("/");
		var file = parts[parts.length - 1];
		return file.replace(/\.(cbz|cbr)$/i, "");
	}

	function buildImageUrl(comicName, pageName, forceBust) {
		var url = API_URL + "?action=image&comic=" + encodeURIComponent(comicName) + "&page=" + encodeURIComponent(pageName);
		var isWebp = /\.webp$/i.test(pageName);

		if (isConvertWebpJpgEnabled()) {
			var q = getJpegQuality();
			if (isWebp) {
				url += "&convert_webp=jpg&quality=" + q;
			} else if (isRecompressAllEnabled()) {
				url += "&convert_webp=jpg&recompress_all=1&quality=" + q;
			}
		} else if (isWebp && isConvertWebpPngEnabled()) {
			url += "&convert_webp=png";
		}

		if (forceBust) {
			url += "&_r=" + (new Date().getTime());
		}
		return url;
	}

	function setCookie(name, value, days) {
		try {
			var maxAge = Math.floor(days * 24 * 60 * 60);
			var expires = new Date(Date.now() + maxAge * 1000).toUTCString();
			document.cookie =
				encodeURIComponent(name) + "=" + encodeURIComponent(String(value)) +
				"; max-age=" + maxAge +
				"; expires=" + expires +
				"; path=/" +
				"; SameSite=Lax";
		} catch (e) {}
	}

	function getCookie(name) {
		try {
			var target = encodeURIComponent(name) + "=";
			var parts = document.cookie ? document.cookie.split("; ") : [];
			for (var i = 0; i < parts.length; i++) {
				if (parts[i].indexOf(target) === 0) {
					return decodeURIComponent(parts[i].substring(target.length));
				}
			}
		} catch (e) {}
		return null;
	}

	function bookCookieKey(comicPath) {
		return "comic_book_page_" + encodeURIComponent(comicPath);
	}

	function saveBookmark(comicPath, pageNum) {
		setCookie("comic_last_book", comicPath, BOOKMARK_MAX_AGE_DAYS);
		setCookie("comic_last_page", String(pageNum), BOOKMARK_MAX_AGE_DAYS);
		setCookie(bookCookieKey(comicPath), String(pageNum), BOOKMARK_MAX_AGE_DAYS);
		updateResumeBanner();
	}

	function getSavedPageForBook(comicPath) {
		var p = parseInt(getCookie(bookCookieKey(comicPath)), 10);
		return (!isNaN(p) && p >= 1) ? p : 1;
	}

	function updateResumeBanner() {
		var lastBook = getCookie("comic_last_book");
		var lastPage = parseInt(getCookie("comic_last_page"), 10);
		if (lastBook && !isNaN(lastPage) && lastPage >= 1) {
			$("#resumeLink")
				.text("Resume: " + getDisplayName(lastBook) + " (Page " + lastPage + ")")
				.attr("data-book", lastBook)
				.attr("data-page", lastPage)
				.show();
		}
	}

	function escapeHtml(str) {
		return String(str)
			.replace(/&/g, "&amp;")
			.replace(/</g, "&lt;")
			.replace(/>/g, "&gt;")
			.replace(/"/g, "&quot;");
	}

	function escapeAttr(str) {
		return String(str)
			.replace(/&/g, "&amp;")
			.replace(/"/g, "&quot;")
			.replace(/'/g, "&#39;")
			.replace(/</g, "&lt;")
			.replace(/>/g, "&gt;");
	}

	function applyImageSizeMode() {
		if (isNaturalSizeEnabled()) {
			$("#pages img").css({ "width": "auto", "max-width": "none", "height": "auto" });
		} else {
			$("#pages img").css({ "width": "100%", "max-width": "100%", "height": "auto" });
		}
	}

	function applySeamlessMode() {
		if (isSeamlessModeEnabled()) {
			$("#pages .page-num").hide();
			$("#pages .page-item").css("margin", "0");
		} else {
			$("#pages .page-num").show();
			$("#pages .page-item").css("margin", "10px 0");
		}
	}

	function refreshBookCovers(forceBust) {
		for (var bookId in comics) {
			if (comics.hasOwnProperty(bookId) && comics[bookId] && comics[bookId].length > 1) {
				var coverPage = comics[bookId][1];
				$("#book" + bookId + " img").attr("src", buildImageUrl(comics[bookId][0], coverPage, forceBust));
			}
		}
	}

	function showFoldersView() {
		currentBookId = null;
		$("#pages").hide().empty();
		$("#books").hide();
		$("#folders").show();
	}

	function loadFolders() {
		$("#folders").html(
			"<div class=\"book-card folder-intro\">" +
			"<h1>Comics</h1>" +
			"Pick a folder to browse its archives." +
			"</div>"
		).show();

		$.ajax({
			url: API_URL,
			dataType: "json",
			data: { action: "folders" }
		}).done(function(folders) {
			if (!folders || folders.length === 0) {
				$("#folders").append("<div class=\"book-card\">No comic folders found.</div>");
				return;
			}
			for (var i = 0; i < folders.length; i++) {
				var f = folders[i];
				$("#folders").append(
					"<div class=\"book-card folder-card\" data-folder=\"" + escapeAttr(f.path) + "\">" +
					"<div class=\"folder-icon\">&#128193;</div>" +
					"<div class=\"folder-name\">" + escapeHtml(f.name) + "</div>" +
					"<div class=\"folder-count\">" + f.count + (f.count === 1 ? " book" : " books") + "</div>" +
					"</div>"
				);
			}
		});
	}

	function loadBooksForFolder(folderPath, folderLabel) {
		currentFolder = folderPath;
		currentBookId = null;
		comics = {};
		bookList = [];

		$("#folders").hide();
		$("#pages").hide().empty();
		$("#books").html(
			"<div class=\"book-card\">" +
			"<h1>" + escapeHtml(folderLabel || folderPath) + "</h1>" +
			"<a href=\"#\" id=\"backToFoldersLink\">&larr; Back to Folders</a><br><br>" +
			"Click image to read. Click title to download." +
			"</div>"
		).show();

		$.ajax({
			url: API_URL,
			dataType: "json",
			data: { action: "books", folder: folderPath }
		}).done(function(books) {
			bookList = books;
			for (var i = 0; i < books.length; i++) {
				$("#books").append("<div id=\"book" + i + "\" class=\"book-card\"></div>");
				(function(booknum, comicPath) {
					$.ajax({
						url: API_URL,
						dataType: "json",
						data: { action: "toc", comic: comicPath }
					}).done(function(pages) {
						comics[booknum] = pages;
						comics[booknum].unshift(comicPath);
						var coverUrl = (pages.length > 1) ? buildImageUrl(comicPath, pages[1]) : "";
						var dlUrl = API_URL + "?action=download&comic=" + encodeURIComponent(comicPath);
						var titleText = getDisplayName(comicPath);
						var savedPg = getSavedPageForBook(comicPath);
						var resumeTag = (savedPg > 1)
							? (" <a href=\"#\" class=\"book-resume\" data-id=\"" + booknum + "\" data-page=\"" + savedPg + "\">[p." + savedPg + "]</a>")
							: "";
						$("#book" + booknum).html(
							"<img id=\"" + booknum + "\" src=\"" + escapeAttr(coverUrl) + "\">" +
							"<div class=\"title\"><a href=\"" + escapeAttr(dlUrl) + "\">" + escapeHtml(titleText) + "</a>" + resumeTag + "</div>"
						);
					});
				})(i, books[i]);
			}
		});
	}

	function buildJumpOptions(totalPages, startIdx, endIdx) {
		var opts = [];
		var limit = isPageLimitEnabled() ? getPageLimit() : 25;
		if (limit < 1) limit = 20;

		if (isPageLimitEnabled()) {
			for (var p = 1; p <= totalPages; p += limit) {
				var chunkEnd = Math.min(totalPages, p + limit - 1);
				var selected = (startIdx >= p && startIdx <= chunkEnd) ? " selected=\"selected\"" : "";
				opts.push("<option value=\"" + p + "\"" + selected + ">Pages " + p + "–" + chunkEnd + " / " + totalPages + "</option>");
			}
		} else {
			var step = totalPages > 400 ? 25 : (totalPages > 150 ? 10 : 5);
			for (var i = 1; i <= totalPages; i += step) {
				var sel = (Math.abs(startIdx - i) < step) ? " selected=\"selected\"" : "";
				opts.push("<option value=\"" + i + "\"" + sel + ">Page " + i + " / " + totalPages + "</option>");
			}
			if ((totalPages - 1) % step !== 0) {
				opts.push("<option value=\"" + totalPages + "\">Page " + totalPages + " / " + totalPages + "</option>");
			}
		}
		return opts.join("");
	}

	function buildNavBar(comicPath, totalPages, startIdx, endIdx) {
		var nav = [];
		nav.push("<div class=\"nav-bar\">");
		nav.push("<div class=\"nav-line\"><a href=\"#\" class=\"back-to-books\">Back to Books</a> | <a href=\"#\" class=\"back-to-folders\">Back to Folders</a></div>");
		nav.push("<div class=\"nav-line nav-title\">" + escapeHtml(getDisplayName(comicPath)) + "</div>");

		if (totalPages > 0) {
			nav.push("<div class=\"nav-line nav-jump-row\">");
			nav.push("<label>Jump to: <select class=\"page-jump\">" + buildJumpOptions(totalPages, startIdx, endIdx) + "</select></label>");
			nav.push("</div>");
		}

		if (isPageLimitEnabled() && totalPages > 0) {
			var limit = getPageLimit();
			var prevStart = Math.max(1, startIdx - limit);
			var nextStart = endIdx + 1;

			nav.push("<div class=\"nav-line nav-pager\">");
			if (startIdx > 1) nav.push("<a href=\"#\" class=\"page-prev\" data-start=\"" + prevStart + "\">[Prev]</a>");
			else nav.push("<span class=\"nav-placeholder\"></span>");

			nav.push("<span class=\"nav-status\">Showing pages " + startIdx + "-" + endIdx + " of " + totalPages + "</span>");

			if (nextStart <= totalPages) nav.push("<a href=\"#\" class=\"page-next\" data-start=\"" + nextStart + "\">[Next]</a>");
			else nav.push("<span class=\"nav-placeholder\"></span>");
			nav.push("</div>");
		}

		nav.push("</div>");
		return nav.join("");
	}

	function renderPages(bookId, startPageIdx, forceBust) {
		var pages = comics[bookId];
		if (!pages || pages.length < 2) return;

		var comicPath = pages[0];
		var totalPages = pages.length - 1;
		var startIdx = startPageIdx || 1;
		if (startIdx < 1) startIdx = 1;
		if (startIdx > totalPages) startIdx = totalPages;

		var renderStart = 1;
		var endIdx = totalPages;
		if (isPageLimitEnabled()) {
			renderStart = startIdx;
			endIdx = Math.min(totalPages, startIdx + getPageLimit() - 1);
		}

		currentBookId = bookId;
		currentOffset = startIdx;
		saveBookmark(comicPath, startIdx);

		var html = [];
		var navHtml = buildNavBar(comicPath, totalPages, startIdx, endIdx);
		html.push(navHtml);

		for (var i = renderStart; i <= endIdx; i++) {
			var imgUrl = buildImageUrl(comicPath, pages[i], forceBust);
			html.push("<div id=\"page-" + i + "\" class=\"page-item\">");
			html.push("<div class=\"page-num\">Page " + i + " / " + totalPages + "</div>");
			html.push("<img src=\"" + escapeAttr(imgUrl) + "\">");
			html.push("</div>");
		}

		html.push(navHtml);
		$("#pages").html(html.join("")).show();
		applyImageSizeMode();
		applySeamlessMode();

		if (!isPageLimitEnabled() && startIdx > 1 && $("#page-" + startIdx).length) {
			window.scrollTo(0, $("#page-" + startIdx).offset().top);
		} else {
			window.scrollTo(0, 0);
		}
	}

	function openBookByPath(comicPath, targetPage) {
		for (var i = 0; i < bookList.length; i++) {
			if (bookList[i] === comicPath) {
				var bookId = String(i);
				if (comics[bookId] && comics[bookId].length > 1) {
					$("#folders").hide();
					$("#books").hide();
					renderPages(bookId, targetPage || 1);
					return;
				}
			}
		}
		$.ajax({
			url: API_URL,
			dataType: "json",
			data: { action: "toc", comic: comicPath }
		}).done(function(pages) {
			var tempId = "resume";
			comics[tempId] = pages;
			comics[tempId].unshift(comicPath);
			$("#folders").hide();
			$("#books").hide();
			renderPages(tempId, targetPage || 1);
		});
	}

	$(function() {
		updateResumeBanner();
		loadFolders();

		$("#folders").on("click", ".folder-card", function() {
			var folderPath = $(this).attr("data-folder");
			var folderLabel = $(this).find(".folder-name").text();
			loadBooksForFolder(folderPath, folderLabel);
		});

		$("#books").on("click", "#backToFoldersLink", function(e) {
			e.preventDefault();
			showFoldersView();
		});

		$("#pages").on("click", ".back-to-books", function(e) {
			e.preventDefault();
			$("#pages").hide().empty();
			if (currentFolder !== null && bookList.length > 0) {
				$("#books").show();
			} else {
				showFoldersView();
			}
		});

		$("#pages").on("click", ".back-to-folders", function(e) {
			e.preventDefault();
			showFoldersView();
		});

		$("#resumeLink").on("click", function(e) {
			e.preventDefault();
			var bPath = $(this).attr("data-book");
			var bPage = parseInt($(this).attr("data-page"), 10) || 1;
			openBookByPath(bPath, bPage);
		});

		$("#books").on("click", "img", function() {
			var bookId = $(this).attr("id");
			var savedPg = (comics[bookId] && comics[bookId][0]) ? getSavedPageForBook(comics[bookId][0]) : 1;
			$("#books").hide();
			renderPages(bookId, savedPg);
		});

		$("#books").on("click", ".book-resume", function(e) {
			e.preventDefault();
			var bookId = $(this).attr("data-id");
			var savedPg = parseInt($(this).attr("data-page"), 10) || 1;
			$("#books").hide();
			renderPages(bookId, savedPg);
		});

		$("#pages").on("click", ".page-prev, .page-next", function(e) {
			e.preventDefault();
			var nextStart = parseInt($(this).attr("data-start"), 10);
			if (currentBookId !== null && !isNaN(nextStart)) {
				renderPages(currentBookId, nextStart);
			}
		});

		$("#pages").on("change", ".page-jump", function() {
			var targetPage = parseInt($(this).val(), 10);
			if (currentBookId !== null && !isNaN(targetPage)) {
				renderPages(currentBookId, targetPage);
			}
		});

		$("#naturalSizeChk").on("change", function() {
			if (currentBookId !== null) applyImageSizeMode();
		});

		$("#seamlessChk").on("change", function() {
			if (currentBookId !== null) applySeamlessMode();
		});

		$("#convertWebpPngChk").on("change", function() {
			if ($(this).is(":checked")) $("#convertWebpJpgChk").prop("checked", false);
			refreshBookCovers(true);
			if (currentBookId !== null) renderPages(currentBookId, currentOffset, true);
		});

		$("#convertWebpJpgChk").on("change", function() {
			if ($(this).is(":checked")) $("#convertWebpPngChk").prop("checked", false);
			refreshBookCovers(true);
			if (currentBookId !== null) renderPages(currentBookId, currentOffset, true);
		});

		$("#recompressAllChk").on("change", function() {
			if ($(this).is(":checked") && !isConvertWebpJpgEnabled()) {
				$("#convertWebpJpgChk").prop("checked", true);
				$("#convertWebpPngChk").prop("checked", false);
			}
			refreshBookCovers(true);
			if (currentBookId !== null) renderPages(currentBookId, currentOffset, true);
		});

		$("#jpegQualityInput").on("change", function() {
			if (isConvertWebpJpgEnabled()) {
				refreshBookCovers(true);
				if (currentBookId !== null) renderPages(currentBookId, currentOffset, true);
			}
		});

		$("#limitPagesChk, #pageLimitSelect").on("change", function() {
			if (currentBookId !== null) renderPages(currentBookId, currentOffset);
		});
	});
	</script>
	<style type="text/css">
		html, body {
			min-height: 100%;
			padding: 0;
			margin: 0;
			background-color: #eee;
			font-family: sans-serif;
		}
		#controls {
			background-color: #dce4f2;
			border-bottom: 1px solid #4577d4;
			padding: 8px 10px;
			font-size: 14px;
		}
		#controls label {
			margin-right: 12px;
			display: inline-block;
			margin-bottom: 4px;
		}
		#resumeLink {
			display: none;
			font-weight: bold;
			color: #133c8b;
			margin-right: 14px;
		}
		#folders, #books {
			padding: 6px;
			overflow: hidden;
		}
		#folders .book-card, #books .book-card {
			float: left;
			position: relative;
			width: 160px;
			height: 245px;
			border: 1px solid #4577d4;
			border-radius: 3px;
			background-color: #6b90d4;
			margin: 5px;
			padding: 6px;
			box-sizing: border-box;
			text-align: center;
		}
		#folders .folder-card {
			cursor: pointer;
			display: flex;
			flex-direction: column;
			justify-content: center;
			align-items: center;
		}
		#folders .folder-icon {
			font-size: 48px;
			margin-bottom: 10px;
		}
		#folders .folder-name {
			font-weight: bold;
			font-size: 14px;
			word-break: break-word;
			margin-bottom: 6px;
		}
		#folders .folder-count {
			font-size: 12px;
			color: #111;
		}
		#folders .book-card:hover, #books .book-card:hover {
			border-color: #4577d4;
			background-color: #9bf094;
		}
		#books img {
			cursor: pointer;
			max-width: 100%;
			max-height: 185px;
			width: auto;
			height: auto;
		}
		#books div.title {
			position: absolute;
			left: 4px;
			right: 4px;
			bottom: 4px;
			height: 40px;
			overflow: hidden;
			font-size: 12px;
			line-height: 1.2;
		}
		#books div.title a {
			text-decoration: none;
			color: #000;
			cursor: pointer;
		}
		#books div.title a.book-resume {
			font-weight: bold;
			color: #0b2459;
		}
		#pages {
			width: 100%;
		}
		#pages .page-item {
			text-align: center;
			margin: 10px 0;
		}
		#pages .page-num {
			font-size: 12px;
			color: #333;
			margin-bottom: 4px;
		}
		#pages img {
			width: 100%;
			height: auto;
			display: block;
			margin: 0 auto;
		}
		#pages .nav-bar {
			text-align: center;
			padding: 10px;
			font-size: 14px;
		}
		#pages .nav-line {
			margin: 4px 0;
			overflow: hidden;
		}
		#pages .nav-title {
			font-weight: bold;
			word-break: break-word;
		}
		#pages .nav-jump-row {
			margin: 6px 0;
		}
		#pages .nav-pager {
			position: relative;
			min-height: 20px;
		}
		#pages .page-prev {
			float: left;
		}
		#pages .page-next {
			float: right;
		}
		#pages .nav-status {
			display: inline-block;
		}
	</style>
</head>
<body>
<div id="controls">
	<a href="#" id="resumeLink"></a>
	<label><input type="checkbox" id="naturalSizeChk"> Natural image size (default: 100% width)</label>
	<label><input type="checkbox" id="seamlessChk"> Hide page numbers (seamless vertical strip)</label>
	<label><input type="checkbox" id="convertWebpPngChk"> WebP &rarr; PNG</label>
	<label><input type="checkbox" id="convertWebpJpgChk"> WebP &rarr; JPEG</label>
	<label>Quality: <input type="number" id="jpegQualityInput" value="60" min="10" max="95" step="5" style="width: 48px;">%</label>
	<label><input type="checkbox" id="recompressAllChk"> Low-bitrate all pages</label>
	<label><input type="checkbox" id="limitPagesChk" checked> Limit pages per view:</label>
	<select id="pageLimitSelect">
		<option value="1000">1000</option>
		<option value="100">100</option>
		<option value="50">50</option>
		<option value="20" selected="selected">20</option>
		<option value="10">10</option>
		<option value="5">5</option>
	</select>
</div>
<div id="folders"></div>
<div id="books" style="display:none;"></div>
<div id="pages"></div>
</body>
</html>