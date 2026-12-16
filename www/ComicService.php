<?php
// Development settings -- comment out the next three lines in production
header('Access-Control-Allow-Origin: *'); // CORS All-Access
error_reporting(E_ALL);
ini_set('display_errors', 'on');

@setlocale(LC_CTYPE, 'C.UTF-8', 'en_US.UTF-8', '');

/////////////////////////////////////////////////////////////////////////////////
// Entry point for getting JSON
// action=books
// action=toc&comic=file.cbz
// action=image&comic=file.cbz&page=image.jpg[&convert_webp=png|jpg&quality=60&recompress_all=1]

$action = isset($_GET["action"]) ? $_GET["action"] : "";

if ($action == "books")
{
    header('Content-type: application/json');
    print json_encode(getFileList(dirname(__FILE__)));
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
function resolveArchivePath($comicParam)
{
    if (!is_string($comicParam) || $comicParam === "")
    {
        return false;
    }

    $baseDir = realpath(dirname(__FILE__));
    $cleanName = basename($comicParam);
    if ($baseDir === false || $cleanName === "" || $cleanName === "." || $cleanName === "..")
    {
        return false;
    }

    $candidate = $baseDir . DIRECTORY_SEPARATOR . $cleanName;
    $real = realpath($candidate);
    if ($real === false || !is_file($real))
    {
        return is_file($candidate) ? $candidate : false;
    }

    return $real;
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

function ppmBytesToGdImage($ppm)
{
    // Parse binary P6 PPM header: "P6\n<width> <height>\n<maxval>\n<RGB bytes>"
    if (!is_string($ppm) || substr($ppm, 0, 2) !== 'P6')
    {
        return false;
    }

    $pos = 2;
    $len = strlen($ppm);
    $tokens = array();

    while (count($tokens) < 3 && $pos < $len)
    {
        $ch = $ppm[$pos];
        if ($ch === '#')
        {
            while ($pos < $len && $ppm[$pos] !== "\n")
            {
                $pos++;
            }
            $pos++;
            continue;
        }
        if ($ch === ' ' || $ch === "\t" || $ch === "\r" || $ch === "\n")
        {
            $pos++;
            continue;
        }
        $start = $pos;
        while ($pos < $len && $ppm[$pos] !== ' ' && $ppm[$pos] !== "\t" && $ppm[$pos] !== "\r" && $ppm[$pos] !== "\n" && $ppm[$pos] !== '#')
        {
            $pos++;
        }
        $tokens[] = substr($ppm, $start, $pos - $start);
    }

    if (count($tokens) < 3 || $pos >= $len)
    {
        return false;
    }

    // Skip single whitespace delimiter before raw binary pixel data
    $pos++;

    $width = intval($tokens[0]);
    $height = intval($tokens[1]);
    $maxval = intval($tokens[2]);
    if ($width <= 0 || $height <= 0 || $maxval !== 255)
    {
        return false;
    }

    $expectedBytes = $width * $height * 3;
    if (($len - $pos) < $expectedBytes)
    {
        return false;
    }

    $img = @imagecreatetruecolor($width, $height);
    if ($img === false)
    {
        return false;
    }

    $rowStride = $width * 3;
    for ($y = 0; $y < $height; $y++)
    {
        $rowOffset = $pos + ($y * $rowStride);
        $pixels = unpack('C*', substr($ppm, $rowOffset, $rowStride));
        $idx = 1;
        for ($x = 0; $x < $width; $x++)
        {
            $color = ($pixels[$idx] << 16) | ($pixels[$idx + 1] << 8) | $pixels[$idx + 2];
            imagesetpixel($img, $x, $y, $color);
            $idx += 3;
        }
    }

    return $img;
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

    // Fill with solid white so transparent areas do not shift to yellow/black in JPEG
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
    if ($q < 1)
    {
        $q = 1;
    }
    else if ($q > 100)
    {
        $q = 100;
    }

    $dwebp = findBinary(array('dwebp'));
    $cjpeg = findBinary(array('cjpeg', 'pnmtojpeg'));

    // Primary path: dwebp (-ppm to stdout) -> cjpeg (-quality to stdout) in memory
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

    // Fallback path: dwebp (PNG to stdout) -> GD imagecreatefromstring + imagejpeg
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
    // Case 1: WebP -> PNG via dwebp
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

    // Case 2: WebP -> JPEG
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

    // Case 3: Optional low-bitrate JPEG recompression for non-WebP pages (JPG/PNG/GIF)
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
        if ($entry === '')
        {
            continue;
        }
        $lastChar = substr($entry, -1);
        if ($lastChar === '/' || $lastChar === '\\')
        {
            continue;
        }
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

function getFileList($path)
{
    $files = scandir($path);
    $jsonfiles = array();
    if ($files === false)
    {
        return $jsonfiles;
    }

    for ($i = 0; $i < count($files); $i++)
    {
        if (endsWith($files[$i], ".cbz") || endsWith($files[$i], ".cbr"))
        {
            $jsonfiles[] = $files[$i];
        }
    }
    natcasesort($jsonfiles);
    $jsonfiles = array_values($jsonfiles);
    return $jsonfiles;
}

function isImageEntry($name)
{
    if (!is_string($name) || $name === "" || substr($name, -1) === "/")
    {
        return false;
    }
    if (strpos($name, "__MACOSX/") === 0 || preg_match('#(^|/)\\.DS_Store$#', $name))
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
    if ($fh !== false)
    {
        fclose($fh);
    }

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
    if ($idx !== false)
    {
        return $idx;
    }

    $normalizedTarget = str_replace("\\", "/", $page);
    for ($i = 0; $i < $zip->numFiles; $i++)
    {
        $name = $zip->getNameIndex($i);
        if ($name ===$page || str_replace("\\", "/", $name) ===$normalizedTarget)
        {
            return $i;
        }
    }

    return false;
}

function passImage($archive, $page,$convertMode = "", $quality = 60,$recompressAll = false)
{
    if (!isImageEntry($page))
    {
        return;
    }

    $isWebp = endsWith($page, ".webp");
    $needsTranscode = ($isWebp && $convertMode !== "") || (!$isWebp && $recompressAll &&$convertMode === "jpg");

    $lastModified = filemtime($archive);
    $etagSuffix =$needsTranscode ? ('-' . $convertMode . '-q' .$quality) : '';
    $etagFile = md5_file(__FILE__) .$etagSuffix;
    $ifModifiedSince = (isset($_SERVER['HTTP_IF_MODIFIED_SINCE']) ? $_SERVER['HTTP_IF_MODIFIED_SINCE'] : false);$etagHeader = (isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : false);
    header("Last-Modified: " . gmdate("D, d M Y H:i:s", $lastModified) . " GMT");
    header("Etag: $etagFile");
    header('Cache-Control: public');
    header("Expires: " . gmdate('D, d M Y H:i:s', strtotime("+1 year")) . " GMT");

    if (($ifModifiedSince !== false && @strtotime($ifModifiedSince) == $lastModified) || ($etagHeader !== false && $etagHeader ==$etagFile))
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
                $idx = findZipEntryIndex($zip,$page);
                if ($idx !== false)
                {
                    $stream = $zip->getStreamIndex($idx);
                }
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
    // If transcoding failed, still send original so image isn't blank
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
                fclose($stream);$zip->close();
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
                    $converted = transcodeStream($pipe,$isWebp, $convertMode,$quality, $recompressAll,$outMime);
                    pclose($pipe);
                    if ($converted !== false && sendImageContentType($page,$outMime))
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
    {$bin = getSevenZrBinary();
        if ($bin !== null)
        {
            $cmd = escapeshellarg($bin) . ' e -so ' . escapeshellarg($archive) . ' ' . escapeshellarg($page) . ' 2>/dev/null';
            if ($needsTranscode && function_exists('popen'))
            {
                $pipe = @popen($cmd, 'rb');
                if (is_resource($pipe))
                {
                    $outMime = null;
                    $converted = transcodeStream($pipe,$isWebp, $convertMode,$quality, $recompressAll,$outMime);
                    pclose($pipe);
                    if ($converted !== false && sendImageContentType($page,$outMime))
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
                    $converted = transcodeStream($pipe,$isWebp, $convertMode,$quality, $recompressAll,$outMime);
                    pclose($pipe);
                    if ($converted !== false && sendImageContentType($page,$outMime))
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

function endsWith($haystack,$needle)
{
    return $needle === "" || substr(strtolower($haystack), -strlen($needle)) === strtolower($needle);
}
?>
