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
    . '<table><colgroup><col style="width:5%"><col style="width:6%"><col style="width:89%"></colgroup>'
    . '<tr><td class="align-center">A</td><td>B</td><td class="align-center">Centered</td></tr>'
    . '<tr><td>' . $img(80, 'narrow1') . '</td><td>' . $img(80, 'narrow2') . '</td><td>Left by default</td></tr>'
    . '<tr><td colspan="3"><pre><code class="language-bash">sudo dnf install -y pkg</code></pre></td></tr></table>'
    . '<div class="cm-editor language-bash"><div class="cm-scroller"><div class="cm-content">'
    . '<div class="cm-line">sudo dnf install -y pkg</div></div></div></div>';
$html = '<html><body><div class="page-content"><div><h1 id="bkmrk-page-title">Layout test</h1>' . $markup . '</div></div></body></html>';
$safe = SafeHtml::fromContained($html, 'Layout test', 'page');
check(str_contains($safe, 'align="center"') && str_contains($safe, 'align="right"'), 'Missing cell alignment');
check(str_contains($safe, '<code class="language-bash">sudo'), 'Missing explicit CodeMirror language');
check(str_contains($safe, '<td align="left">Left by default</td>'), 'Missing explicit default cell alignment');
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
function bodyPictureExtents(DOMXPath $xp): array {
    $sizes = [];
    foreach ($xp->query('/w:document/w:body/w:p//wp:inline') as $inline) {
        $picture = [];
        foreach ($xp->query('./wp:extent | .//pic:spPr/a:xfrm/a:ext', $inline) as $size) {
            $picture[] = [$size->getAttribute('cx'), $size->getAttribute('cy')];
        }
        $sizes[] = $picture;
    }
    return $sizes;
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
    $mixed = '//w:tbl[3]';
    check($after->evaluate('string(' . $mixed . '/w:tr[1]/w:tc[3]/w:p/w:pPr/w:jc/@w:val)') === 'center', 'Explicit center alignment lost');
    check($after->evaluate('string(' . $mixed . '/w:tr[2]/w:tc[3]/w:p/w:pPr/w:jc/@w:val)') === 'left', 'Default alignment inherited from column');
    $icon1 = $mixed . '/w:tr[2]/w:tc[1]';
    $icon2 = $mixed . '/w:tr[2]/w:tc[2]';
    check(dimensions($after, $icon1) === dimensions($after, $icon2), 'Narrow icons have different size caps');
    foreach ([$icon1, $icon2] as $i => $cell) {
        $width = $after->evaluate('string(' . $mixed . '/w:tblGrid/w:gridCol[' . ($i + 1) . ']/@w:w)');
        check($after->evaluate('string(' . $cell . '/w:tcPr/w:tcW/@w:w)') === $width, 'Explicit cell width differs from grid');
        check($after->query($cell . '//wp:inline[@distL="0" and @distR="0"]')->length === 1, 'Image wrap distance not reset');
        check($after->query($cell . '/w:p/w:pPr/w:jc[@w:val="center"]')->length === 1, 'Icon is not centered');
    }
    check($after->query($mixed . '//w:p[w:pPr/w:pStyle[@w:val="SourceCode"]]/w:pPr/w:shd[@w:fill="F5F5F5"]')->length === 1, 'Missing code background in table');
    check($after->query($mixed . '//w:p[w:pPr/w:pStyle[@w:val="SourceCode"]]/w:pPr/w:pBdr/w:top')->length === 1, 'Missing code border in table');
    $screens = $after->query($body . '/w:p[count(.//wp:inline)=1 and w:pPr/w:spacing[@w:before="60" and @w:after="60"]]');
    check($screens->length === 2, 'Adjacent screenshot spacing not compacted');
    check(bodyPictureExtents($after) === bodyPictureExtents($before), 'Body picture dimensions changed');
    check($after->query('//wp:inline')->length === $before->query('//wp:inline')->length, 'Image occurrence count changed');
    check(!DocxLayout::adjust($afterDoc), 'Layout adjustment is not idempotent');

    // Exercise both forms regardless of the Pandoc version's reference DOCX.
    // Use the unprocessed output so the tests cover splitting and compaction.
    foreach ([false, true] as $explicitGeometry) {
        $variant = new DOMDocument();
        check($variant->loadXML($beforeDoc->saveXML(), LIBXML_NONET), 'Cannot clone fixture');
        $vx = new DOMXPath($variant);
        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $vx->registerNamespace('w', $ns);
        $vx->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
        $sect = $vx->query('/w:document/w:body/w:sectPr')->item(0);
        check($sect instanceof DOMElement, 'Missing section fixture');
        foreach (iterator_to_array($vx->query('./w:pgSz | ./w:pgMar', $sect)) as $prop) {
            $sect->removeChild($prop);
        }
        if ($explicitGeometry) {
            // Valid custom geometry, with usable height 12000 twips.
            foreach (['pgSz'=>['w'=>'12240','h'=>'14880'], 'pgMar'=>['top'=>'1440','bottom'=>'1440','left'=>'1440','right'=>'1440','header'=>'720','footer'=>'720','gutter'=>'0']] as $name => $attrs) {
                $prop = $variant->createElementNS($ns, 'w:' . $name);
                foreach ($attrs as $key => $val) {
                    $prop->setAttributeNS($ns, 'w:' . $key, $val);
                }
                $sect->appendChild($prop);
            }
        }
        $vx->registerNamespace('pic', 'http://schemas.openxmlformats.org/drawingml/2006/picture');
        $vx->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $originalExtents = bodyPictureExtents($vx);
        check(DocxLayout::adjust($variant), 'Variant not adjusted');
        $compact = $vx->query($body . '/w:p[count(.//wp:inline)=1 and w:pPr/w:spacing[@w:before="60" and @w:after="60"]]');
        check($compact->length === 2, 'Screenshot spacing missing in section variant');
        check(bodyPictureExtents($vx) === $originalExtents, 'Section geometry changed body picture dimensions');
        check($vx->query($body . '/w:p[count(.//wp:inline)=2]')->length === 1, 'Small image group changed in variant');
        check(!DocxLayout::adjust($variant), 'Section variant adjustment is not idempotent');
    }
    // Real-world series may have trailing soft breaks, blank paragraphs and
    // bookmarks between screenshots. Explicit page breaks must survive.
    $variant = new DOMDocument();
    check($variant->loadXML($beforeDoc->saveXML(), LIBXML_NONET), 'Cannot clone screenshot fixture');
    $vx = new DOMXPath($variant);
    $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $vx->registerNamespace('w', $ns);
    $vx->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
    $bodyNode = $vx->query($body)->item(0);
    $group = $vx->query($body . '/w:p[count(.//wp:inline)=2]')->item(0);
    $imageRuns = iterator_to_array($vx->query('./w:r[.//wp:inline]', $group));
    check(count($imageRuns) === 2, 'Missing screenshot runs');
    $make = static function (string $name, array $attributes = []) use ($variant, $ns): DOMElement {
        $node = $variant->createElementNS($ns, 'w:' . $name);
        foreach ($attributes as $key => $value) {
            $node->setAttributeNS($ns, 'w:' . $key, $value);
        }
        return $node;
    };
    $first = $make('p');
    $first->appendChild($imageRuns[0]->cloneNode(true));
    $first->appendChild($make('r'))->appendChild($make('br'));
    $blank = $make('p');
    $blank->appendChild($make('bookmarkStart', ['id'=>'99999','name'=>'screenshot_separator']));
    $blank->appendChild($make('r'))->appendChild($make('t'))->appendChild($variant->createTextNode("\u{00A0}"));
    $blank->appendChild($make('bookmarkEnd', ['id'=>'99999']));
    $second = $make('p');
    $second->appendChild($imageRuns[1]->cloneNode(true));
    $second->appendChild($make('r'))->appendChild($make('br'));
    $pageBreak = $make('p');
    $pageBreak->appendChild($make('r'))->appendChild($make('br', ['type'=>'page']));
    foreach ([$first, $blank, $second, $pageBreak] as $node) {
        $bodyNode->insertBefore($node, $group);
    }
    $bodyNode->removeChild($group);
    $vx->registerNamespace('pic', 'http://schemas.openxmlformats.org/drawingml/2006/picture');
    $vx->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
    $originalExtents = bodyPictureExtents($vx);
    check(DocxLayout::adjust($variant), 'Separated screenshot series not adjusted');
    check(bodyPictureExtents($vx) === $originalExtents, 'Separated screenshot dimensions changed');
    foreach ([$first, $second] as $p) {
        check($vx->query('./w:pPr/w:spacing[@w:before="60" and @w:after="60" and @w:lineRule="auto"]', $p)->length === 1, 'Separated screenshot spacing not compacted');
        check($vx->query('.//w:br', $p)->length === 0, 'Redundant soft break not removed');
        check($vx->query('.//wp:inline', $p)->length === 1, 'Screenshot lost');
    }
    check($vx->query('./w:pPr/w:spacing[@w:line="20"]', $blank)->length === 1, 'Blank separator not compacted');
    check($vx->query('./w:bookmarkStart[@w:name="screenshot_separator"] | ./w:bookmarkEnd[@w:id="99999"]', $blank)->length === 2, 'Separator bookmark lost');
    check($vx->query('.//w:br[@w:type="page"]', $pageBreak)->length === 1, 'Explicit page break lost');
    check(!DocxLayout::adjust($variant), 'Separated screenshot adjustment is not idempotent');
    // Regression: a real BookStack export can contain five full-width
    // screenshots in one paragraph separated only by ordinary space runs.
    // Reproduce the OOXML shape without including private source documents.
    $spaceDoc = new DOMDocument();
    check($spaceDoc->loadXML('<w:document xmlns:w="' . $ns . '"><w:body><w:sectPr/></w:body></w:document>', LIBXML_NONET), 'Cannot create screenshot fixture');
    $sx = new DOMXPath($spaceDoc);
    $sx->registerNamespace('w', $ns);
    $sx->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
    $sx->registerNamespace('pic', 'http://schemas.openxmlformats.org/drawingml/2006/picture');
    $sx->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
    $sb = $sx->query('/w:document/w:body')->item(0);
    $sect = $sx->query('./w:sectPr', $sb)->item(0);
    $el = static function (string $name, array $attrs = []) use ($spaceDoc, $ns): DOMElement {
        $node = $spaceDoc->createElementNS($ns, 'w:' . $name);
        foreach ($attrs as $key => $value) {
            $node->setAttributeNS($ns, 'w:' . $key, $value);
        }
        return $node;
    };
    $group = $el('p');
    $group->appendChild($el('pPr'))->appendChild($el('pStyle', ['val'=>'FirstParagraph']));
    $sb->insertBefore($el('bookmarkStart', ['id'=>'42','name'=>'screenshot_group']), $sect);
    $sb->insertBefore($group, $sect);
    $sb->insertBefore($el('bookmarkEnd', ['id'=>'42']), $sect);
    for ($i = 0; $i < 5; $i++) {
        if ($i > 0) {
            $text = $el('t');
            $text->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $text->appendChild($spaceDoc->createTextNode($i === 2 ? "\u{00A0}" : ' '));
            $group->appendChild($el('r'))->appendChild($text);
        }
        $run = $spaceDoc->importNode($imageRuns[0], true);
        $group->appendChild($run);
        $drawing = $sx->query('.//wp:inline/wp:docPr', $run)->item(0);
        if ($drawing) $drawing->setAttribute('id', (string)($i + 1));
        foreach ($sx->query('.//wp:inline/wp:extent | .//pic:spPr/a:xfrm/a:ext', $run) as $extent) {
            $extent->setAttribute('cx', '5334000');
            $extent->setAttribute('cy', '4320000');
        }
    }
    // Mixed text and explicit page breaks must not be converted to a series.
    foreach (['text', 'page'] as $kind) {
        $mixed = $group->cloneNode(true);
        $separator = $sx->query('./w:r[w:t]', $mixed)->item(0);
        if ($kind === 'text') {
            $separator->firstChild->textContent = 'Keep this text';
        } else {
            $separator->replaceChild($el('br', ['type'=>'page']), $separator->firstChild);
        }
        $sb->insertBefore($mixed, $sect);
    }
    $originalExtents = bodyPictureExtents($sx);
    check(DocxLayout::adjust($spaceDoc), 'Space-separated screenshots were not adjusted');
    check(bodyPictureExtents($sx) === $originalExtents, 'Space-separated screenshot dimensions changed');
    $singles = $sx->query('/w:document/w:body/w:p[count(.//wp:inline)=1]');
    check($singles->length === 5, 'Space-separated group did not split into five paragraphs');
    foreach ($singles as $p) {
        check($sx->query('./w:pPr/w:spacing[@w:before="60" and @w:after="60"]', $p)->length === 1, 'Screenshot spacing not compacted');
        $extent = $sx->query('.//wp:inline/wp:extent', $p)->item(0);
        check($extent->getAttribute('cx') === '5334000' && $extent->getAttribute('cy') === '4320000', 'Original screenshot size not preserved');
    }
    check($sx->query('/w:document/w:body/w:p[count(.//wp:inline)=5]')->length === 2, 'Mixed text or explicit break group was split');
    check($sx->query('//w:t[.="Keep this text"]')->length === 1, 'Mixed text lost');
    check($sx->query('//w:br[@w:type="page"]')->length === 1, 'Explicit page break lost');
    check($sx->query('//w:bookmarkStart[@w:name="screenshot_group"] | //w:bookmarkEnd[@w:id="42"]')->length === 2, 'Outer bookmark lost');
    check($sx->query('//wp:inline')->length === 15, 'Screenshot occurrence count changed');
    check(!DocxLayout::adjust($spaceDoc), 'Space-separated screenshot adjustment is not idempotent');
    echo "DOCX table geometry, header grouping, image alignment and pagination hints: OK\n";
} finally {
    @unlink($dir . '/input.html');
    @unlink($dir . '/output.docx');
    @rmdir($dir);
}
