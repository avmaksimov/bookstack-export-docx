<?php
require __DIR__ . '/../src/SafeHtml.php';
use DocxExport\SafeHtml;
require __DIR__ . '/../src/Converter.php';
use DocxExport\Converter;
require __DIR__ . '/../src/Toc.php';
use DocxExport\Toc;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function wrap(string $content): string {
    return '<html><head><title>Native title</title></head><body><div class="page-content" dir="auto">' . $content . '</div></body></html>';
}
function headings(string $prefix): string {
    return '<h2 id="'.strtolower($prefix).'-large">'.$prefix.' Large</h2><div><h3>'.$prefix.' Medium</h3></div><h4>'.$prefix.' Small</h4><h5>'.$prefix.' Tiny</h5>';
}
function item(string $id, string $name, bool $nested = false): string {
    return '<div class="page-break"></div>' . ($nested ? '<div class="chapter-hint">Chapter A</div>' : '') . '<h1 id="'.$id.'">'.$name.'</h1>';
}
$cases = [
    'page' => [wrap('<div dir="auto"><h1 class="break-text" id="bkmrk-page-title">Page title</h1><div style="clear:left;"></div>'.headings('Page').'<p><a href="https://private.example.org/image.png"><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII="></a> <a href="https://example.org">Web link</a> <a href="mailto:test@example.org">Email</a></p><p><a href="#page-large">Local link</a> <a href="#bkmrk-page-title">Top</a></p></div><hr>'), 'Page title', ['Page Large'=>1, 'Page Medium'=>2, 'Page Small'=>3, 'Page Tiny'=>4]],
    'chapter' => [wrap('<h1 style="font-size:4.8em">Chapter title</h1><div><h2>Chapter description</h2></div><ul class="contents"><li><a href="#page-10">First page</a></li></ul>'.item('page-10','First page').headings('First').'<ul class="contents"><li>Author list</li></ul>'.item('page-11','Second page').headings('Second')), 'Chapter title', ['Chapter description'=>1,'First page'=>1,'First Large'=>2,'First Medium'=>3,'First Small'=>4,'First Tiny'=>5,'Second page'=>1,'Second Large'=>2,'Second Medium'=>3,'Second Small'=>4,'Second Tiny'=>5]],
    'book' => [wrap('<h1>Book title</h1><div><h2>Book description</h2><ul class="contents"><li>Author list</li></ul></div><ul class="contents"><li><a href="#page-20">Native contents</a></li></ul>'.item('page-20','Before chapter').headings('Before').item('chapter-30','Chapter A').'<div><h2>Chapter A description</h2></div>'.item('page-31','Nested page',true).headings('Nested').item('page-32','Next nested page',true).headings('Next').item('page-40','After chapter').headings('After').item('chapter-50','Empty chapter').'<div><h2>Empty description</h2></div>'.item('chapter-60','Chapter B').item('page-61','Last nested page',true).headings('Last')), 'Book title', ['Book description'=>1,'Before chapter'=>1,'Before Large'=>2,'Before Medium'=>3,'Before Small'=>4,'Before Tiny'=>5,'Chapter A'=>1,'Chapter A description'=>2,'Nested page'=>2,'Nested Large'=>3,'Nested Medium'=>4,'Nested Small'=>5,'Nested Tiny'=>6,'Next nested page'=>2,'Next Large'=>3,'Next Medium'=>4,'Next Small'=>5,'Next Tiny'=>6,'After chapter'=>1,'After Large'=>2,'After Medium'=>3,'After Small'=>4,'After Tiny'=>5,'Empty chapter'=>1,'Empty description'=>2,'Chapter B'=>1,'Last nested page'=>2,'Last Large'=>3,'Last Medium'=>4,'Last Small'=>5,'Last Tiny'=>6]],
];
foreach ($cases as $type => [$html, $title, $expected]) {
    $safe = SafeHtml::fromContained($html, $title, $type);
    $doc = new DOMDocument();
    $doc->loadHTML($safe, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($doc);
    $actual = [];
    foreach ($xp->query('//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]') as $h) {
        $actual[$h->textContent] = (int) substr($h->tagName, 1);
    }
    check($actual === $expected, "$type HTML headings: " . json_encode($actual));
    check($doc->getElementsByTagName('title')->item(0)->textContent === $title, "$type metadata title");
    if ($type === 'page') {
        check($xp->query('//*[@id="bkmrk-page-title"]')->length === 1, 'Page title bookmark');
        check($xp->query('//*[@id="page-large"]')->item(0)?->tagName === 'h1', 'Heading bookmark');
        check($xp->query('//a[@href="#page-large"]')->length === 1, 'Local link');
        check($xp->query('//img')->length === 1, 'Embedded image');
        check($xp->query('//a[@href][.//img]')->length === 0, 'Image link removed');
        check($xp->query('//a[@href="https://example.org"]')->length === 1, 'Web link');
        check($xp->query('//a[@href="mailto:test@example.org"]')->length === 1, 'Email link');
    } else {
        check($xp->query('//ul[@class="contents"]')->length === 1, "$type native contents removed, author list preserved");
        check(trim($xp->query('//ul[@class="contents"]')->item(0)->textContent) === 'Author list', "$type author list text");
    }
    echo "$type HTML hierarchy: OK\n";
    if (!in_array('--pandoc', $argv, true)) continue;
    check(class_exists(ZipArchive::class), 'PHP ZipArchive required for DOCX test');
    $dir = sys_get_temp_dir() . '/bs-docx-test-' . bin2hex(random_bytes(12));
    check(mkdir($dir, 0700), 'Create test directory');
    try {
        file_put_contents($dir . '/in.html', $safe);
        $process = proc_open(Converter::arguments('pandoc', $dir.'/in.html', $dir.'/out.docx', $type), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $dir);
        check(is_resource($process), 'Start Pandoc');
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]); fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
        check(proc_close($process) === 0, 'Pandoc failed: '.$stderr);
        Toc::prepare($dir.'/out.docx', $type);
        $zip = new ZipArchive();
        check($zip->open($dir.'/out.docx') === true, 'Open DOCX');
        $xml = $zip->getFromName('word/document.xml');
        $rels = $zip->getFromName('word/_rels/document.xml.rels');
        $styles = $zip->getFromName('word/styles.xml');
        $settings = $zip->getFromName('word/settings.xml');
        $zip->close();
        check(is_string($xml), 'Read document.xml');
        $word = new DOMDocument(); check($word->loadXML($xml, LIBXML_NONET), 'Parse DOCX');
        $x = new DOMXPath($word);
        $x->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $actual = []; $titles = [];
        foreach ($x->query('//w:body/w:p') as $p) {
            $style = $x->evaluate('string(w:pPr/w:pStyle/@w:val)', $p);
            $text = ''; foreach ($x->query('.//w:t', $p) as $t) $text .= $t->textContent;
            if ($style === 'Title') $titles[] = $text;
            if (preg_match('/^Heading([1-6])$/D', $style, $m)) $actual[$text] = (int)$m[1];
        }
        check($titles === [$title], "$type DOCX title: " . json_encode($titles));
        check($actual === $expected, "$type DOCX headings: " . json_encode($actual));
        $toc = $x->query('//w:instrText[starts-with(normalize-space(.), "TOC ")]');
        check($toc->length === ($type === 'page' ? 0 : 1), "$type TOC field count");
        if ($type !== 'page') {
            $styleDoc = new DOMDocument();
            check(is_string($styles) && $styleDoc->loadXML($styles, LIBXML_NONET), 'Read TOC styles');
            $sx = new DOMXPath($styleDoc);
            $sx->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            for ($level = 1; $level <= 6; $level++) {
                $path = '/w:styles/w:style[@w:styleId="TOC'.$level.'"]';
                check($sx->query($path)->length === 1, "$type TOC style $level");
                check($sx->evaluate('string('.$path.'/w:pPr/w:ind/@w:left)') === (string)(($level-1)*240), "$type TOC style indentation $level");
                check($sx->evaluate('string('.$path.'/w:pPr/w:spacing/@w:after)') === '60', "$type TOC compact spacing $level");
            }
            $settingsDoc = new DOMDocument();
            check(is_string($settings) && $settingsDoc->loadXML($settings, LIBXML_NONET), 'Read DOCX settings');
            $ux = new DOMXPath($settingsDoc);
            $ux->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            check($ux->query('/w:settings/w:updateFields[@w:val="true"]')->length === 1, "$type update fields on open");
            check(str_contains($toc->item(0)->textContent, '\o "1-6"'), "$type TOC depth");
            check($x->query('//w:p[w:pPr/w:pStyle/@w:val="TOCHeading"]')->length === 0, "$type TOC has no heading");
            $cached = [];
            foreach ($x->query('//w:sdtContent/w:p[starts-with(w:pPr/w:pStyle/@w:val, "TOC")]') as $p) {
                $label = ''; foreach ($x->query('.//w:t', $p) as $t) $label .= $t->textContent;
                $cached[$label] = (int) substr($x->evaluate('string(w:pPr/w:pStyle/@w:val)', $p), 3);
            }
            check($cached === $expected, "$type cached TOC entries: " . json_encode($cached));
            check($x->query('//w:sdtContent//w:fldChar[@w:fldCharType="begin"]')->length === 1, "$type TOC begin");
            check($x->query('//w:sdtContent//w:fldChar[@w:fldCharType="separate"]')->length === 1, "$type TOC separator");
            check($x->query('//w:sdtContent//w:fldChar[@w:fldCharType="end"]')->length === 1, "$type TOC end");
        } else {
            check($x->query('//w:drawing')->length === 1, 'DOCX image retained');
            check($x->query('//w:hyperlink[.//w:drawing]')->length === 0, 'DOCX image hyperlink removed');
            check(is_string($rels) && !str_contains($rels, 'private.example.org'), 'DOCX image URL removed');
            check(str_contains($rels, 'https://example.org') && str_contains($rels, 'mailto:test@example.org'), 'DOCX text links retained');
        }
        echo "$type DOCX hierarchy, TOC and links: OK\n";
    } finally {
        foreach (glob($dir.'/*') ?: [] as $f) unlink($f);
        rmdir($dir);
    }
}
