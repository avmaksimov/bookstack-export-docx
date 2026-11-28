<?php
require __DIR__ . '/../src/SafeHtml.php';
use DocxExport\SafeHtml;
$html = '<html><body><div class="page-content"><div dir="auto"><h1 id="bkmrk-page-title">Test</h1><h2>Проверка</h2><p style="background:url(file:///secret)" onclick="bad()">Текст</p><img src="file:///secret"><img src="http://127.0.0.1/a"><a href="javascript:bad()">x</a><a href="https://example.org">link</a><svg><image href="file:///secret"/></svg><script>bad()</script><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII="></div></div></body></html>';
$html = str_replace('</div></div></body>', '<p><a href="https://private.example.org/image.png"><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII="></a> <a href="mailto:test@example.org">Email</a></p></div></div></body>', $html);
$out = SafeHtml::fromContained($html, 'Test', 'page');
foreach (['file://','127.0.0.1','javascript:','onclick','<svg','<script','background:', 'private.example.org'] as $bad) {
    if (str_contains($out, $bad)) throw new RuntimeException('Unexpected: '.$bad);
}
foreach (['Проверка','https://example.org','data:image/png;base64,', 'mailto:test@example.org'] as $good) {
    if (!str_contains($out, $good)) throw new RuntimeException('Missing: '.$good);
}
if (substr_count($out, '<img ') !== 2) throw new RuntimeException('Embedded images missing');
echo "HTML sanitizer smoke test: OK\n";
