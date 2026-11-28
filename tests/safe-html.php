<?php
require __DIR__ . '/../src/SafeHtml.php';
use DocxExport\SafeHtml;
$html = '<html><body><h1>Проверка</h1><p style="background:url(file:///secret)" onclick="bad()">Текст</p><img src="file:///secret"><img src="http://127.0.0.1/a"><a href="javascript:bad()">x</a><a href="https://example.org">link</a><svg><image href="file:///secret"/></svg><script>bad()</script><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII="></body></html>';
$out = SafeHtml::fromContained($html, 'Test');
foreach (['file://','127.0.0.1','javascript:','onclick','<svg','<script','background:'] as $bad) {
    if (str_contains($out, $bad)) throw new RuntimeException('Unexpected: '.$bad);
}
foreach (['Проверка','https://example.org','data:image/png;base64,'] as $good) {
    if (!str_contains($out, $good)) throw new RuntimeException('Missing: '.$good);
}
echo "HTML sanitizer smoke test: OK\n";
