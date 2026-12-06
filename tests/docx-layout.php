<?php
require __DIR__ . '/../src/SafeHtml.php';
require __DIR__ . '/../src/DocxLayout.php';
use DocxExport\SafeHtml;
use DocxExport\DocxLayout;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

// Use the same valid fixture as the existing security tests.
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGO8o6HBQApgIkn1qIZRDUNKAwDJWQFMZVTPnAAAAABJRU5ErkJggg==';
$img = fn($width, $alt) => '<img width="' . $width . '" height="' . $width . '" src="' . $png . '" alt="' . $alt . '">';
$markup = '<p>' . $img(150, 'outside') . '</p>'
    . '<table style="width:100%"><colgroup><col style="width:6%"><col style="width:94%"></colgroup>'
    . '<thead><tr><th>A</th><th>B</th></tr></thead><tbody>'
    . '<tr><td class="align-center">' . $img(100, 'oversized') . '</td><td>Compact row</td></tr>'
    . '<tr><td class="align-right">' . $img(8, 'small') . '</td><td>Small image</td></tr>'
    . '<tr><td colspan="2">' . $img(100, 'merged') . '</td></tr>'
    . '<tr><td>A</td><td>' . str_repeat('<p>Long row content</p>', 20) . '</td></tr>'
    . '</tbody></table>'
    . '<table><colgroup><col style="width:30%"><col style="width:70%"></colgroup>'
    . '<tr><td colspan="2"><strong>Table title</strong></td></tr>'
    . '<tr><td><strong>Column A</strong></td><td><strong>Column B</strong></td></tr>'
    . '<tr><td>Data A</td><td>Data B</td></tr></table>'
    . '<p>Screenshot explanation</p><p>' . $img(400, 'screen1') . '<br>' . $img(400, 'screen2') . '</p>'
    . '<p>' . $img(8, 'icon1') . '<br>' . $img(8, 'icon2') . '</p>'
    . '<div class="cm-editor language-bash"><div class="cm-scroller"><div class="cm-content">'
    . '<div class="cm-line">sudo dnf install -y pkg</div></div></div></div>';
$html = '<html><body><div class="page-content"><div><h1 id="bkmrk-page-title">Layout test</h1>' . $markup . '</div></div></body></html>';
$safe = SafeHtml::fromContained($html, 'Layout test', 'page');
check(str_contains($safe, 'align="center"') && str_contains($safe, 'align="right"'), 'Missing cell alignment');
check(str_contains($safe, '<code class="language-bash">sudo'), 'Missing explicit CodeMirror language');
$dir = sys_get_temp_dir() . '/bs-docx-geometry-test-' . bin2hex(random_bytes(12));
check(mkdir($dir, 0700), 'Cannot create test directory');
function readDoc(string $path): array {
    $zip = new ZipArchive();
    check($zip->open($path) === true, 'Cannot open DOCX fixture');
    $xml = $zip->getFromName('word/document.xml');
    $media = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (str_starts_with($name, 'word/media/') && !str_ends_with($name, '/')) {
            $media[$name] = hash('sha256', $zip->getFromIndex($i));
        }
    }
    ksort($media);
    $zip->close();
    $doc = new DOMDocument();
    check(is_string($xml) && $doc->loadXML($xml, LIBXML_NONET), 'Invalid DOCX fixture');
    $xp = new DOMXPath($doc);
    foreach (['w'=>'http://schemas.openxmlformats.org/wordprocessingml/2006/main',
        'wp'=>'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing',
        'a'=>'http://schemas.openxmlformats.org/drawingml/2006/main',
        'pic'=>'http://schemas.openxmlformats.org/drawingml/2006/picture'] as $prefix => $ns) {
        $xp->registerNamespace($prefix, $ns);
    }
    return [$doc, $xp, $media];
}
function dimensions(DOMXPath $xp, string $path): array {
    $e = $xp->query($path . '//wp:inline/wp:extent')->item(0);
    check($e instanceof DOMElement, 'Missing picture extent: ' . $path);
    return [(int) $e->getAttribute('cx'), (int) $e->getAttribute('cy')];
}
try {
    $input = $dir . '/input.html';
    $output = $dir . '/output.docx';
    file_put_contents($input, $safe);
    passthru('pandoc --sandbox --from=html --to=docx --output=' . escapeshellarg($output) . ' ' . escapeshellarg($input), $status);
    check($status === 0, 'Pandoc failed');
    [$beforeDoc, $before, $media] = readDoc($output);
    check(count($media) > 0, 'No embedded media');
    $table = '//w:tbl[1]';
    $row = $table . '/w:tr[2]';
    $large = $row . '/w:tc[1]';
    $small = $table . '/w:tr[3]/w:tc[1]';
    $merged = $table . '/w:tr[4]/w:tc[1]';
    $outside = '//w:body/w:p[.//wp:inline]';
    $old = dimensions($before, $large);
    $grid = (int) $before->evaluate('string(' . $table . '/w:tblGrid/w:gridCol[1]/@w:w)');
    check($grid > 100 && $old[0] > ($grid - 100) * 635, 'Fixture picture is not oversized');
    DocxLayout::prepare($output);
    [$afterDoc, $after, $afterMedia] = readDoc($output);
    $new = dimensions($after, $large);
    check($new[0] < $old[0] && $new[0] <= ($grid - 100) * 635, 'Picture does not fit narrow cell');
    check(abs($new[1] / $new[0] - $old[1] / $old[0]) < 0.001, 'Picture aspect ratio changed');
    $ext = $after->query($large . '//pic:spPr/a:xfrm/a:ext')->item(0);
    check($ext && [(int)$ext->getAttribute('cx'), (int)$ext->getAttribute('cy')] === $new, 'Picture extents disagree');
    foreach ([$small, $merged, $outside] as $path) {
        check(dimensions($after, $path) === dimensions($before, $path), 'Unexpected image resizing: ' . $path);
    }
    check($media === $afterMedia, 'Embedded image bytes changed');
    check($after->evaluate('string(' . $large . '/w:p/w:pPr/w:jc/@w:val)') === 'center', 'Center alignment lost');
    check($after->evaluate('string(' . $small . '/w:p/w:pPr/w:jc/@w:val)') === 'center', 'Single-picture cell not centered');
    foreach ([$large, $small, $merged] as $cell) {
        check($after->evaluate('string(' . $cell . '/w:tcPr/w:vAlign/@w:val)') === 'center', 'Vertical image alignment missing');
        check($after->query($cell . '/w:p/w:pPr/w:ind[@w:left="0" and @w:right="0" and @w:firstLine="0"]')->length === 1, 'Picture indentation not reset');
    }
    check($after->query($row . '/w:trPr/w:cantSplit')->length === 1, 'Compact row can split');
    check($after->query($table . '/w:tr[5]/w:trPr/w:cantSplit')->length === 0, 'Long row cannot split');
    check($after->query($table . '/w:tr[1]/w:trPr/w:tblHeader')->length === 1, 'Header flag lost');
    check($after->query('//w:p[w:pPr/w:pStyle[@w:val="SourceCode"]]')->length >= 1, 'Code style lost');
    check($after->query($table . '/w:tr[1]/w:tc/w:p/w:pPr/w:keepNext[@w:val="1"]')->length === 2, 'Explicit header can be orphaned');
    $boldTable = '//w:tbl[2]';
    check($after->query($boldTable . '/w:tr[1]/w:tc/w:p/w:pPr/w:keepNext[@w:val="1"]')->length === 1, 'Table title can be orphaned');
    check($after->query($boldTable . '/w:tr[2]/w:tc/w:p/w:pPr/w:keepNext[@w:val="1"]')->length === 2, 'Bold column headings can be orphaned');
    check($after->query($boldTable . '//w:tblHeader')->length === 0, 'Implicit headings incorrectly marked for repetition');
    $body = '/w:document/w:body';
    check($before->query($body . '/w:p[count(.//wp:inline)=2]')->length === 2, 'Unexpected screenshot fixture');
    check($after->query($body . '/w:p[count(.//wp:inline)=2]')->length === 1, 'Large image group not split or small group changed');
    check($after->query($body . '/w:p[count(.//wp:inline)=1]')->length === 3, 'Screenshot paragraphs missing');
    check($after->query($body . '/w:p[.//w:t="Screenshot explanation"]/w:pPr/w:keepNext[@w:val="1"]')->length === 1, 'Short explanation not kept with picture');
    check($after->query($body . '/w:p[count(.//wp:inline)=1]/w:pPr/w:keepNext[@w:val="0"]')->length === 3, 'Independent pictures still chained');
    check($after->query('//wp:inline')->length === $before->query('//wp:inline')->length, 'Image occurrence count changed');
    check(!DocxLayout::adjust($afterDoc), 'Layout adjustment is not idempotent');
    echo "DOCX table geometry, header grouping, image alignment and pagination hints: OK\n";
} finally {
    @unlink($dir . '/input.html');
    @unlink($dir . '/output.docx');
    @rmdir($dir);
}
