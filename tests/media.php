<?php
require __DIR__ . '/../src/Media.php';
require __DIR__ . '/../src/Converter.php';
require __DIR__ . '/../src/Limits.php';
require __DIR__ . '/../src/Toc.php';

use DocxExport\Media;
use DocxExport\Converter;
use DocxExport\Limits;
use DocxExport\Toc;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function convert(string $dir, string $type, string $file = 'out.docx'): int {
    $process = proc_open(Converter::arguments('pandoc', $dir.'/in.html', $dir.'/'.$file, $type, true),
        [0=>['pipe','r'],1=>['file', $dir.'/stdout.log','w'],2=>['file',$dir.'/stderr.log','w']], $pipes, $dir);
    check(is_resource($process), 'Start Pandoc');
    fclose($pipes[0]);
    return proc_close($process);
}
function textOf(DOMXPath $xp, DOMNode $node): string {
    $text = '';
    foreach ($xp->query('.//w:t', $node) as $t) $text .= $t->textContent;
    return $text;
}

check(Limits::bounded('120',45,15,600) === 120, 'Configured timeout');
foreach (['0','601','12.5','-1','abc','123456',true,null] as $invalid) {
    check(Limits::bounded($invalid,45,15,600) === 45, 'Reject invalid limit');
}
check(Limits::bounded('512',512,128,4096) === 512, 'Configured heap');

$dir = sys_get_temp_dir().'/bs-docx-media-test-'.bin2hex(random_bytes(12));
check(mkdir($dir, 0700), 'Create test directory');
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=';
$data = base64_decode($png, true);
$name = 'media/'.hash('sha256', $data).'.png';
try {
    $image = '<img src="data:image/png;base64,'.$png.'" alt="Test" width="100">';
    // Include a pre-existing anchor with the new TOC prefix and duplicate headings.
    $html = '<html><head><title>Media test</title></head><body><h1 id="_bs_toc_1">Duplicate</h1>'
        .'<p>'.$image.'</p><h2 id="existing-anchor">Duplicate</h2><p>'.$image.'</p>'
        .'<p><a href="#existing-anchor">Existing link</a></p><h3>No explicit ID</h3></body></html>';
    $media = Media::prepare($html, $dir);
    check($media['references'] === 2 && $media['unique'] === 1 && $media['bytes'] === strlen($data), 'Image deduplication');
    check(file_get_contents($dir.'/'.$name) === $data, 'Exact binary image');
    check(substr_count($media['html'], 'src="'.$name.'"') === 2, 'Image references rewritten');
    check(!str_contains($media['html'], 'data:image'), 'No Base64 in Pandoc input');
    check(str_contains($media['html'], 'alt="Test" width="100"'), 'Image attributes retained');
    check(str_contains($media['html'], '<a href="#existing-anchor">Existing link</a>'), 'Original links retained');
    $args = Converter::arguments('pandoc', $dir.'/in.html', $dir.'/out.docx', 'book', true, 512);
    check(in_array('--sandbox', $args, true) && in_array('-M512M', $args, true), 'Sandbox and heap limit');
    echo "Media extraction and limits: OK\n";
    $emptyDir = $dir . '/no-images';
    check(mkdir($emptyDir, 0700), 'Create image-free test directory');
    try {
        $empty = Media::prepare('<p>Text only</p>', $emptyDir);
        check($empty === ['html'=>'<p>Text only</p>', 'references'=>0, 'unique'=>0, 'bytes'=>0], 'Image-free document');
    } finally { Media::cleanup($emptyDir); }
    if (in_array('--pandoc', $argv, true)) {
        // Also check the native BookStack layout through the real sanitizer.
        require_once __DIR__ . '/../src/SafeHtml.php';
        $sanitized = DocxExport\SafeHtml::fromContained(
            '<html><body><div class="page-content"><h1>Book</h1><h2>Section</h2><p>'.$image.$image.'</p><img src="file:///etc/passwd"></div></body></html>',
            'Book', 'book'
        );
        $sanitizedDir = $dir.'/sanitized';
        check(mkdir($sanitizedDir, 0700), 'Create sanitizer test directory');
        try {
            $safeMedia = Media::prepare($sanitized, $sanitizedDir);
            check($safeMedia['references'] === 2 && $safeMedia['unique'] === 1, 'Sanitized image extraction');
            check(!str_contains($safeMedia['html'], 'file:///'), 'Unsafe source removed before extraction');
        } finally { Media::cleanup($sanitizedDir); }
        file_put_contents($dir.'/in.html', $media['html']);
        check(convert($dir, 'book') === 0, 'Pandoc failed: '.file_get_contents($dir.'/stderr.log'));
        // Pandoc may normalize source anchor names; force a real collision in
        // the generated fixture before testing our bookmark allocator.
        $fixture = new ZipArchive();
        check($fixture->open($dir.'/out.docx') === true, 'Open bookmark fixture');
        $fixtureDoc = new DOMDocument();
        check($fixtureDoc->loadXML($fixture->getFromName('word/document.xml'), LIBXML_NONET), 'Read bookmark fixture');
        $fixtureXp = new DOMXPath($fixtureDoc);
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $fixtureXp->registerNamespace('w', $w);
        // Capture the actual target before TOC processing. Pandoc versions use
        // different bookmark names, so compare the link and its destination.
        $originalLinks = $fixtureXp->query('//w:hyperlink[@w:anchor][not(ancestor::w:sdtContent)]');
        check($originalLinks->length === 1, 'Original internal link in fixture');
        $originalLink = $originalLinks->item(0);
        check(textOf($fixtureXp, $originalLink) === 'Existing link', 'Original link text');
        $originalAnchor = $originalLink->getAttributeNS($w, 'anchor');
        check($originalAnchor !== '', 'Original link has a target');
        $originalBookmark = null;
        $firstBookmark = null;
        foreach ($fixtureXp->query('//w:bookmarkStart') as $bookmark) {
            $bookmarkName = $bookmark->getAttributeNS($w, 'name');
            if ($bookmarkName === $originalAnchor) {
                $originalBookmark = $bookmark;
            } elseif ($bookmarkName === '_bs_toc_1' || $firstBookmark === null) {
                $firstBookmark = $bookmark;
            }
        }
        check($originalBookmark instanceof DOMElement, 'Original bookmark exists');
        $originalId = $originalBookmark->getAttributeNS($w, 'id');
        check($firstBookmark instanceof DOMElement, 'Bookmark collision fixture');
        $firstBookmark->setAttributeNS($w, 'w:name', '_bs_toc_1');
        check($fixture->addFromString('word/document.xml', $fixtureDoc->saveXML()), 'Write bookmark fixture');
        check($fixture->close(), 'Close bookmark fixture');
        Toc::prepare($dir.'/out.docx', 'book');
        $zip = new ZipArchive();
        check($zip->open($dir.'/out.docx') === true, 'Open DOCX');
        $embedded = 0;
        for ($i=0; $i<$zip->numFiles; $i++) {
            if (str_starts_with($zip->getNameIndex($i), 'word/media/')) {
                check($zip->getFromIndex($i) === $data, 'Image bytes preserved');
                $embedded++;
            }
        }
        check($embedded === 1, 'One unique embedded image');
        $doc = new DOMDocument();
        check($doc->loadXML($zip->getFromName('word/document.xml'), LIBXML_NONET), 'Read DOCX');
        $zip->close();
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $xp->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        check($xp->query('//a:blip')->length === 2, 'Both image occurrences retained');
        $names = [];
        $ids = [];
        foreach ($xp->query('//w:bookmarkStart') as $b) {
            $anchor = $xp->evaluate('string(@w:name)', $b);
            $id = $xp->evaluate('string(@w:id)', $b);
            check(!isset($names[strtolower($anchor)]) && !isset($ids[$id]), 'Unique bookmark name and ID');
            $names[strtolower($anchor)] = $b;
            $ids[$id] = true;
            check($xp->query('//w:bookmarkEnd[@w:id="'.$id.'"]')->length === 1, 'Paired bookmark');
        }
        check(isset($names['_bs_toc_1']), 'Original colliding bookmark retained');
        $links = $xp->query('//w:sdtContent//w:hyperlink[@w:anchor]');
        check($links->length === 3, 'Three cached TOC hyperlinks');
        $targets = [];
        foreach ($links as $link) {
            $anchor = $xp->evaluate('string(@w:anchor)', $link);
            check(isset($names[strtolower($anchor)]), 'Existing bookmark target');
            check($anchor !== '_bs_toc_1', 'TOC does not reuse an existing bookmark name');
            check(!isset($targets[$anchor]), 'Duplicate headings have separate targets');
            $targets[$anchor] = true;
            $heading = $names[strtolower($anchor)]->parentNode;
            check(str_starts_with($xp->evaluate('string(w:pPr/w:pStyle/@w:val)', $heading), 'Heading'), 'Target is a heading');
            check(textOf($xp, $heading) === textOf($xp, $link), 'TOC text matches target');
        }
        check($xp->query('//w:instrText[starts-with(normalize-space(.), "TOC ")]')->length === 1, 'Native TOC field preserved');
        $originalLinks = $xp->query('//w:hyperlink[@w:anchor][not(ancestor::w:sdtContent)]');
        check($originalLinks->length === 1, 'Original internal link preserved');
        $originalLink = $originalLinks->item(0);
        check(textOf($xp, $originalLink) === 'Existing link', 'Original link text preserved');
        check($originalLink->getAttributeNS($w, 'anchor') === $originalAnchor, 'Original link destination preserved');
        $originalBookmark = $names[strtolower($originalAnchor)] ?? null;
        check($originalBookmark instanceof DOMElement && $originalBookmark->getAttributeNS($w, 'name') === $originalAnchor && $originalBookmark->getAttributeNS($w, 'id') === $originalId, 'Original bookmark preserved');
        echo "Optimized DOCX and clickable TOC: OK\n";
        // Bypass the sanitizer deliberately to test the filter itself. It must not read arbitrary paths.
        foreach (['../secret.png', 'file:///etc/passwd', 'https://example.org/a.png', 'media/'.str_repeat('a',64).'.svg', 'media/'.str_repeat('b',64).'.png'] as $bad) {
            file_put_contents($dir.'/in.html', '<p><img src="'.$bad.'"></p>');
            check(convert($dir, 'page', 'bad.docx') !== 0, 'Unexpected image accepted: '.$bad);
        }
        echo "Lua media allowlist and missing-file rejection: OK\n";
    }
} finally {
    Media::cleanup($dir);
}
check(!is_dir($dir), 'Private temporary files cleaned up');
echo "Temporary directory cleanup: OK\n";
