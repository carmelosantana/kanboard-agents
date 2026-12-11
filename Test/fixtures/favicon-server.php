<?php
// Router for `php -S` in FaviconCacheTest: the bad responses a compromised vendor could send.
switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
    case '/icon.png':
        header('Content-Type: image/png');
        echo "\x89PNG\r\n\x1a\nok";
        break;
    case '/redirect':
        header('Location: /icon.png', true, 302);
        break;
    case '/huge':
        // No Content-Length, so only the streaming cap can stop it.
        header('Content-Type: image/png');
        for ($i = 0; $i < 64; $i++) {
            echo str_repeat('x', 65536);
            flush();
        }
        break;
    case '/huge-declared':
        header('Content-Type: image/png');
        header('Content-Length: 10485760');
        echo str_repeat('x', 1024);
        break;
    default:
        http_response_code(404);
}
