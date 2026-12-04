<?php
// Local test server only. The streaming response deliberately ignores Range.
if (str_contains($_SERVER['REQUEST_URI'], 'sorry/index')) {
    // A provider's rate-limit holding page, reached by redirect, as YouTube sends to google.com/sorry.
    http_response_code(429);
    header('Content-Type: text/html');
    echo '<html><head><title>Sorry...</title></head><body>Our systems have detected unusual traffic.</body></html>';
} elseif (str_contains($_SERVER['REQUEST_URI'], 'rate-limited')) {
    header('Location: http://sorry.test/sorry/index?continue=' . rawurlencode('http://synthetic.test' . $_SERVER['REQUEST_URI']), true, 302);
} elseif (str_contains($_SERVER['REQUEST_URI'], 'unavailable-oembed')) {
    http_response_code(503);
    header('Content-Type: text/html');
    echo '<html><body>Service unavailable</body></html>';
} elseif (str_contains($_SERVER['REQUEST_URI'], 'unavailable-page')) {
    header('Content-Type: text/html');
    echo '<html><head><title>Synthetic page</title><link rel="alternate" type="application/json+oembed" href="http://synthetic.test/unavailable-oembed"></head><body></body></html>';
} elseif (str_contains($_SERVER['REQUEST_URI'], 'compressed')) {
    header('Content-Encoding: gzip');
    header('Content-Type: text/plain');
    echo gzencode(str_repeat('x', 3 * 1024 * 1024));
} elseif (str_contains($_SERVER['REQUEST_URI'], 'headers')) {
    for ($i = 0; $i < 80; $i++) header('X-Synthetic-' . $i . ': ' . str_repeat('x', 1024));
    echo '{}';
} elseif (str_contains($_SERVER['REQUEST_URI'], 'oversize')) {
    header('Content-Type: text/plain');
    for ($i = 0; $i < 2200; $i++) echo str_repeat('x', 1024);
} elseif (str_contains($_SERVER['REQUEST_URI'], 'embed-oembed')) {
    header('Content-Type: application/json');
    echo json_encode([
        'version' => '1.0',
        'type' => 'video',
        'title' => 'Synthetic video',
        'provider_name' => 'Synthetic',
        'html' => '<iframe src="https://player.test/embed/1" width="640" height="360"></iframe><script>alert(1)</script>',
    ]);
} elseif (str_contains($_SERVER['REQUEST_URI'], 'embed-page')) {
    header('Content-Type: text/html');
    echo '<html><head><title>Synthetic page</title><link rel="alternate" type="application/json+oembed" href="http://synthetic.test/embed-oembed"></head><body></body></html>';
} else {
    header('Content-Type: application/json');
    echo '{"synthetic":true}';
}
