<?php
require __DIR__ . '/../src/SafeHtml.php';
require __DIR__ . '/../src/Converter.php';
require __DIR__ . '/../src/Toc.php';
use DocxExport\SafeHtml;
use DocxExport\Converter;
use DocxExport\Toc;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function wrap(string $html): string {
    return '<html><body><div class="page-content">'.$html.'</div></body></html>';
}
$base = 'https://docs.example.org/kb';
$pages = [
    10 => ['url' => $base.'/books/demo/page/first', 'permalink' => $base.'/link/10'],
    11 => ['url' => $base.'/books/demo/page/second', 'permalink' => $base.'/link/11'],
    12 => ['url' => $base.'/books/demo/page/not-exported', 'permalink' => $base.'/link/12'],
];
$first = '<h2 id="bkmrk-overview">Overview</h2><p id="bkmrk-text">First paragraph.</p>';
$hrefs = [
    'Second page' => $pages[11]['url'],
    'Second overview' => $pages[11]['permalink'].'#bkmrk-overview',
    'Second heading by URL' => $pages[11]['url'].'#bkmrk-overview',
    'Same overview' => '#bkmrk-overview',
    'Same via permalink' => $pages[10]['permalink'].'#bkmrk-overview',
    'Same page top' => $pages[10]['url'],
    'Paragraph' => '#bkmrk-text',
    'Unexported page' => $pages[12]['url'],
    'Missing anchor' => $pages[11]['url'].'#missing',
    'Local missing anchor' => '#missing',
    'External site' => 'https://other.example.org/kb/books/demo/page/second',
    'Attachment' => $base.'/attachments/42',
    'Email' => 'mailto:test@example.org',
    'Query' => $pages[11]['url'].'?x=1',
    'Encoded fragment' => $pages[11]['permalink'].'#bkmrk-a%2520b',
];
foreach ($hrefs as $label => $href) $first .= '<p><a href="'.htmlspecialchars($href, ENT_QUOTES, 'UTF-8').'">'.$label.'</a></p>';
$second = '<h2 id="bkmrk-overview">Overview</h2><h3 id="bkmrk-a%20b">Encoded heading</h3><p><a href="#bkmrk-overview">Second local</a></p>';
$cases = [
    'page' => [wrap('<div><h1 id="bkmrk-page-title">First page</h1>'.$first.'</div>'), [10 => $pages[10]]],
    'chapter' => [wrap('<h1>Chapter</h1><div class="page-break"></div><h1 id="page-10">First page</h1>'.$first.'<div class="page-break"></div><h1 id="page-11">Second page</h1>'.$second), $pages],
    'book' => [wrap('<h1>Book</h1><div class="page-break"></div><h1 id="page-10">First page</h1>'.$first.'<div class="page-break"></div><h1 id="chapter-20">Chapter</h1><div class="page-break"></div><div class="chapter-hint">Chapter</div><h1 id="page-11">Second page</h1>'.$second), $pages],
];
foreach ($cases as $type => [$html, $map]) {
    $safe = SafeHtml::fromContained($html, 'Demo', $type, $map);
    $doc = new DOMDocument(); $doc->loadHTML($safe, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $x = new DOMXPath($doc);
    $actual = []; foreach ($x->query('//a[@href]') as $a) $actual[$a->textContent] = $a->getAttribute('href');
    $expected = $hrefs;
    $expected['Same overview'] = $expected['Same via permalink'] = '#bs_p10_1';
    $expected['Same page top'] = $type === 'page' ? '#bkmrk-page-title' : '#page-10';
    $expected['Paragraph'] = '#bs_p10_2';
    $expected['Local missing anchor'] = $pages[10]['url'].'#missing';
    if ($type !== 'page') {
        $expected['Second page'] = '#page-11';
        $expected['Second overview'] = $expected['Second heading by URL'] = $expected['Second local'] = '#bs_p11_1';
        $expected['Encoded fragment'] = '#bs_p11_2';
    }
    foreach ($expected as $label => $href) check(($actual[$label] ?? null) === $href, "$type HTML link $label: ".($actual[$label] ?? 'missing'));
    $ids = []; foreach ($x->query('//*[@id]') as $n) $ids[] = $n->getAttribute('id');
    check(count($ids) === count(array_unique($ids)), "$type unique IDs");
    echo "$type HTML internal links: OK\n";
    if (!in_array('--pandoc', $argv, true)) continue;
    $dir = sys_get_temp_dir().'/bs-docx-links-'.bin2hex(random_bytes(12));
    check(mkdir($dir, 0700), 'Create test directory');
    try {
        file_put_contents($dir.'/in.html', $safe);
        $process = proc_open(Converter::arguments('pandoc', $dir.'/in.html', $dir.'/out.docx', $type), [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, $dir);
        check(is_resource($process), 'Start Pandoc'); fclose($pipes[0]);
        stream_get_contents($pipes[1]); fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]); fclose($pipes[2]);
        check(proc_close($process) === 0, 'Pandoc failed: '.$stderr);
        Toc::prepare($dir.'/out.docx', $type);
        $zip = new ZipArchive(); check($zip->open($dir.'/out.docx') === true, 'Open DOCX');
        $xml = $zip->getFromName('word/document.xml'); $rels = $zip->getFromName('word/_rels/document.xml.rels'); $zip->close();
        $word = new DOMDocument(); check($word->loadXML($xml, LIBXML_NONET), 'Parse DOCX');
        $xp = new DOMXPath($word); $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'); $xp->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $rd = new DOMDocument(); check($rd->loadXML($rels, LIBXML_NONET), 'Parse relationships');
        $relationships = []; foreach ($rd->getElementsByTagNameNS('*', 'Relationship') as $r) $relationships[$r->getAttribute('Id')] = $r->getAttribute('Target');
        $bookmarks = []; foreach ($xp->query('//w:bookmarkStart/@w:name') as $a) $bookmarks[] = $a->value;
        check(count($bookmarks) === count(array_unique($bookmarks)), "$type unique Word bookmark names");
        $actual = []; foreach ($xp->query('//w:hyperlink') as $a) {
            $label = ''; foreach ($xp->query('.//w:t', $a) as $t) $label .= $t->textContent;
            $anchor = $xp->evaluate('string(@w:anchor)', $a);
            if ($anchor !== '') { check(in_array($anchor, $bookmarks, true), "$type missing Word bookmark $anchor"); $actual[$label] = '#'.$anchor; }
            else $actual[$label] = $relationships[$xp->evaluate('string(@r:id)', $a)] ?? '';
        }
        foreach ($expected as $label => $href) {
			$allowed = [$href];

			if (str_starts_with($href, '#')) {
				$id = substr($href, 1);

				// Pandoc 3.12+ uses hidden Word bookmarks.
				$allowed[] = preg_match('/^[a-zA-Z0-9_]{1,39}$/D', $id)
					? '#_' . $id
					: '#_' . substr(sha1($id), 1);
			}

			check(
				in_array($actual[$label] ?? null, $allowed, true),
				"$type DOCX link $label: " . ($actual[$label] ?? 'missing')
			);
		}
        echo "$type DOCX internal links: OK\n";
    } finally { foreach (glob($dir.'/*') ?: [] as $f) unlink($f); rmdir($dir); }
}
