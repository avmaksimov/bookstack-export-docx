<?php
require __DIR__ . '/../src/SafeHtml.php';
require __DIR__ . '/../src/Media.php';
require __DIR__ . '/../src/Converter.php';

use DocxExport\SafeHtml;
use DocxExport\Media;
use DocxExport\Converter;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function fixture(string $format, int $color): string {
    $image = imagecreatetruecolor(32, 24);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, $color);
    if ($format === 'webp') {
        imagesetpixel($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    }
    ob_start();
    $ok = match ($format) {
        'png' => imagepng($image),
        'jpeg' => imagejpeg($image, null, 90),
        'gif' => imagegif($image),
        'webp' => imagewebp($image, null, 90),
        'avif' => imageavif($image, null, 80, 6),
    };
    $data = ob_get_clean();
    check($ok && is_string($data) && $data !== '', 'Encode '.$format);
    check(getimagesizefromstring($data)['mime'] === 'image/'.$format, 'Fixture MIME '.$format);
    return $data;
}
check(function_exists('gd_info'), 'PHP GD is required for format tests');
foreach (['PNG Support','JPEG Support','GIF Create Support','WebP Support','AVIF Support'] as $support) {
    check((bool)(gd_info()[$support] ?? false), 'GD must support '.$support);
}
$fixtures = [
    'png' => fixture('png', 0x2266AA),
    'jpeg' => fixture('jpeg', 0xAA6622),
    'gif' => fixture('gif', 0x44AA66),
    'webp' => fixture('webp', 0xAA2255),
    'avif' => fixture('avif', 0x55AA22),
];
// Simulate the ancillary diagram metadata in a draw.io PNG.
$metadata = "mxfile\0<mxfile><diagram>test</diagram></mxfile>";
$chunk = pack('N', strlen($metadata)).'tEXt'.$metadata.pack('N', crc32('tEXt'.$metadata));
$fixtures['drawio'] = substr($fixtures['png'], 0, -12).$chunk.substr($fixtures['png'], -12);
$fixtures['animated'] = base64_decode('R0lGODlhEAAQAIEAAP8AAAAAAAAAAAAAACH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAAEAAQAAAIHQABCBxIsKDBgwgTKlzIsKHDhxAjSpxIsaLFgQEBACH5BAEKAAEALAAAAAAQABAAgQAA/wAAAAAAAAAAAAgdAAEIHEiwoMGDCBMqXMiwocOHECNKnEixosWBAQEAOw==', true);
$fixtures['jpg'] = $fixtures['jpeg'];
$fixtures['webp-repeat'] = $fixtures['webp'];
$fixtures['avif-repeat'] = $fixtures['avif'];
$html = '<html><body><div class="page-content"><div><h1 id="bkmrk-page-title">Formats</h1><h2>Images</h2>';
foreach ($fixtures as $key => $data) {
    $mime = match ($key) { 'drawio' => 'png', 'animated' => 'gif', 'webp-repeat' => 'webp', 'avif-repeat' => 'avif', default => $key };
    $html .= '<p><img src="data:image/'.$mime.';base64,'.base64_encode($data).'" alt="'.$key.'" width="32" height="24"></p>';
}
$html .= '<p><img src="file:///etc/passwd"><img src="https://example.org/a.png"><img src="data:image/svg+xml;base64,'.base64_encode('<svg/>').'"></p></div></div></body></html>';
$dir = sys_get_temp_dir().'/bs-docx-formats-'.bin2hex(random_bytes(12));
check(mkdir($dir, 0700), 'Create test directory');
try {
    $safe = SafeHtml::fromContained($html, 'Formats', 'page');
    check(substr_count($safe, '<img ') === count($fixtures), 'All supported image references retained, unsafe sources removed');
    $media = Media::prepare($safe, $dir);
    check($media['references'] === 10 && $media['unique'] === 7, 'All image formats and deduplication');
    $doc = new DOMDocument();
    check($doc->loadHTML($media['html'], LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'Read optimized HTML');
    $paths = [];
    $expectedMedia = [];
    foreach ($doc->getElementsByTagName('img') as $img) {
        $key = $img->getAttribute('alt');
        $path = $img->getAttribute('src');
        check((bool)preg_match('~^media/[0-9a-f]{64}\.(png|jpeg|gif)$~D', $path), 'Safe normalized path');
        $paths[$key] = $path;
        $data = file_get_contents($dir.'/'.$path);
        check(is_string($data), 'Read extracted image');
        $expectedMedia[hash('sha256', $data)] = true;
        if (str_starts_with($key, 'webp') || str_starts_with($key, 'avif')) {
            $info = getimagesizefromstring($data);
            check($info['mime'] === 'image/png' && $info[0] === 32 && $info[1] === 24, 'PNG conversion dimensions '.$key);
            if (str_starts_with($key, 'webp')) {
                $image = imagecreatefromstring($data);
                check((imagecolorat($image, 0, 0) >> 24 & 0x7f) === 127, 'WebP transparency retained');
            }
        } else {
            check($data === $fixtures[$key], 'Original image bytes retained: '.$key);
        }
        check($img->getAttribute('width') === '32' && $img->getAttribute('height') === '24', 'Image size attributes retained');
    }
    check($paths['jpeg'] === $paths['jpg'] && $paths['webp'] === $paths['webp-repeat'] && $paths['avif'] === $paths['avif-repeat'], 'Duplicate format references');
    echo "PNG, JPEG/JPG, GIF (including animated), WebP, AVIF and diagram PNG: OK\n";
    if (in_array('--pandoc', $argv, true)) {
        file_put_contents($dir.'/in.html', $media['html']);
        $process = proc_open(Converter::arguments('pandoc', $dir.'/in.html', $dir.'/out.docx', 'page', true),
            [0=>['pipe','r'],1=>['file',$dir.'/stdout.log','w'],2=>['file',$dir.'/stderr.log','w']], $pipes, $dir);
        check(is_resource($process), 'Start Pandoc');
        fclose($pipes[0]);
        check(proc_close($process) === 0, 'Pandoc failed: '.file_get_contents($dir.'/stderr.log'));
        $zip = new ZipArchive();
        check($zip->open($dir.'/out.docx') === true, 'Open DOCX');
        try {
            $actualMedia = [];
            for ($i=0; $i<$zip->numFiles; $i++) {
                if (str_starts_with($zip->getNameIndex($i), 'word/media/')) {
                    $actualMedia[hash('sha256', $zip->getFromIndex($i))] = true;
                }
            }
            check(count($actualMedia) === 7 && !array_diff_key($expectedMedia, $actualMedia), 'All seven normalized files embedded without byte changes');
            $word = new DOMDocument();
            check($word->loadXML($zip->getFromName('word/document.xml'), LIBXML_NONET), 'Read DOCX');
            $xp = new DOMXPath($word);
            $xp->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
            check($xp->query('//a:blip')->length === 10, 'All ten image occurrences embedded');
        } finally { $zip->close(); }
        echo "All image formats embedded in sandboxed DOCX: OK\n";
    }
} finally { Media::cleanup($dir); }
check(!is_dir($dir), 'Private directory cleaned');
