<?php
// tests/web.php が php -S で立てるテスト用のサーバー
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
parse_str((string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_QUERY), $q);
switch ($path) {
    case '/text':
        header('X-Test: a');
        header('X-Test: b', false);
        echo 'こんにちは';
        break;
    case '/json':
        header('Content-Type: application/json');
        echo json_encode(['n' => 1, 'list' => [1, 2], 'empty' => new stdClass()]);
        break;
    case '/sleep':
        usleep((int)($q['ms'] ?? 100) * 1000);
        echo 'slept ' . ($q['id'] ?? '');
        break;
    case '/echo':
        header('Content-Type: application/json');
        echo json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'type' => $_SERVER['CONTENT_TYPE'] ?? '', 'body' => file_get_contents('php://input'), 'x' => $_SERVER['HTTP_X_CUSTOM'] ?? '', 'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '']);
        break;
    case '/redirect':
        header('Location: ' . ($q['to'] ?? '/text'), true, (int)($q['code'] ?? 302));
        break;
    case '/big':
        echo str_repeat('x', (int)($q['n'] ?? 1000));
        break;
    case '/missing':
        http_response_code(404);
        echo 'nope';
        break;
    default:
        http_response_code(500);
        echo 'unknown';
}
