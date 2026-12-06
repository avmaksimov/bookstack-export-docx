<?php
require __DIR__ . '/../src/SafeHtml.php';

use DocxExport\SafeHtml;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$widths = [7.27056, 21.2157, 5.95706, 38.8582, 5.84029, 4.88677, 5.95948, 5.00596, 5.00596];
$cols = implode('', array_map(fn($w) => '<col style="width:' . $w . '%; height:12px; background:url(file:///secret)">', $widths));
$cells = str_repeat('<td>cell</td>', count($widths));
$markup = '<table style="width:100%;height:500px"><colgroup>' . $cols . '</colgroup>'
    . '<tbody><tr><td colspan="9">Merged title</td></tr><tr>' . $cells . '</tr></tbody></table>';
$markup .= <<<'HTML'
<table style="width:75%;"><colgroup><col style="width:25%"><col width="75%"></colgroup>
<thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>one</td><td>two</td></tr></tbody></table>
<table><colgroup><col width="100"><col style="width:300px"></colgroup><tr><td>one</td><td>two</td></tr></table>
<table><colgroup><col style="width:30%"><col style="width:calc(70%);background:url(file:///secret)"></colgroup><tr><td>one</td><td>two</td></tr></table>
<table><colgroup><col style="width:30%"><col style="width:200px"></colgroup><tr><td>one</td><td>two</td></tr></table>
<div class="cm-editor saved-editor" id="saved-code"><div class="cm-announced">UI-ANNOUNCEMENT</div>
<div class="cm-scroller"><div class="cm-gutters"><div class="cm-lineNumbers"><div>UI-GUTTER-1</div><div>UI-GUTTER-2</div></div></div>
<div class="cm-content" contenteditable="true"><div class="cm-line">Тип правила: "Для порта".</div>
<div class="cm-line"><br></div><div class="cm-line">    <span class="highlight">a &lt; b &amp;&amp; x</span></div>
<div class="cm-line">Имя</div></div><div class="cm-layer">UI-CURSOR</div></div></div>
<pre><code class="language-bash">sudo dnf install -y pkg</code></pre>
<div class="cm-editor"><p>UNRECOGNIZED-CONTENT</p></div>
HTML;
$code = "Тип правила: \"Для порта\".\n\n    a < b && x\nИмя";
// Match the native BookStack page export wrapper and title expected by Headings.
$html = '<html><body><div class="page-content" dir="auto"><div dir="auto">'
    . '<h1 id="bkmrk-page-title">Layout test</h1>' . $markup . '</div></div></body></html>';
$out = SafeHtml::fromContained($html, 'Layout test', 'page');
foreach (['file://', 'height:', 'background:', 'UI-GUTTER', 'UI-ANNOUNCEMENT', 'UI-CURSOR', 'contenteditable'] as $bad) {
    check(!str_contains($out, $bad), 'Unsafe or unwanted HTML: ' . $bad);
}
foreach (['language-bash', 'UNRECOGNIZED-CONTENT', 'colspan="9"'] as $good) {
    check(str_contains($out, $good), 'Missing: ' . $good);
}
$doc = new DOMDocument();
$doc->loadHTML('<?xml encoding="UTF-8">' . $out, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
$xp = new DOMXPath($doc);
check($xp->query('//pre/code')->length === 2, 'Expected exactly two code blocks');
check($xp->query('//pre/code')->item(0)->textContent === $code, 'Code text or whitespace changed');
$tables = $xp->query('//table');
check($tables->length === 5, 'Table count changed');
foreach ([$widths, [18.75,56.25], [25,75], [], []] as $i => $expected) {
    $actual = $xp->query('./colgroup/col[@style]', $tables->item($i));
    check($actual->length === count($expected), 'Incorrect width count in table ' . $i);
    foreach ($actual as $j => $col) {
        check(abs((float) substr($col->getAttribute('style'), 6) - $expected[$j]) < 0.001, 'Incorrect HTML width');
    }
}
echo "Layout sanitizer: OK\n";

if (!in_array('--pandoc', $argv, true)) {
    exit(0);
}
$dir = sys_get_temp_dir() . '/bs-docx-layout-test-' . bin2hex(random_bytes(12));
check(mkdir($dir, 0700), 'Cannot create test directory');
try {
    $input = $dir . '/input.html';
    $output = $dir . '/output.docx';
    file_put_contents($input, $out);
    $cmd = 'pandoc --sandbox --from=html --to=docx --output=' . escapeshellarg($output) . ' ' . escapeshellarg($input);
    passthru($cmd, $status);
    check($status === 0, 'Pandoc failed');
    $zip = new ZipArchive();
    check($zip->open($output) === true, 'Cannot open DOCX');
    $xml = $zip->getFromName('word/document.xml');
    $zip->close();
    check(is_string($xml), 'Missing document.xml');
    $doc = new DOMDocument();
    check($doc->loadXML($xml, LIBXML_NONET), 'Invalid DOCX XML');
    $xp = new DOMXPath($doc);
    $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xp->registerNamespace('w', $ns);
    $tables = $xp->query('//w:tbl');
    check($tables->length === 5, 'DOCX table count changed');
    foreach ([$widths, [25,75], [25,75]] as $i => $expected) {
        $grid = [];
        foreach ($xp->query('./w:tblGrid/w:gridCol', $tables->item($i)) as $col) {
            $grid[] = (int) $col->getAttributeNS($ns, 'w');
        }
        check(count($grid) === count($expected) && array_sum($grid) > 0, 'Unexpected DOCX grid');
        foreach ($grid as $j => $width) {
            check(abs(100 * $width / array_sum($grid) - 100 * $expected[$j] / array_sum($expected)) < 0.15, 'DOCX column proportions lost');
        }
    }
    $tableWidth = $xp->query('./w:tblPr/w:tblW', $tables->item(1))->item(0);
    check($tableWidth && $tableWidth->getAttributeNS($ns, 'type') === 'pct'
        && abs((int) $tableWidth->getAttributeNS($ns, 'w') - 3750) <= 2, 'DOCX table width lost');
    check($xp->query('./w:tr[1]/w:trPr/w:tblHeader', $tables->item(1))->length === 1, 'Explicit header not repeated');
    check($xp->query('.//w:tblHeader', $tables->item(0))->length === 0, 'Ordinary rows promoted to headers');
    check($xp->query('//w:p[w:pPr/w:pStyle[@w:val="SourceCode"]]')->length >= 2, 'Missing code paragraph style');
    foreach (['UI-GUTTER', 'UI-CURSOR', 'UI-ANNOUNCEMENT'] as $bad) {
        check(!str_contains($xml, $bad), 'Editor control leaked into DOCX');
    }
    echo "Layout DOCX regression: OK\n";
} finally {
    @unlink($dir . '/input.html');
    @unlink($dir . '/output.docx');
    @rmdir($dir);
}
