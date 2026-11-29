<?php
declare(strict_types=1);

/**
 * v2.1.4 Provider 超时矩阵专用 Mock HTTP Server（仅测试使用）。
 * 由 tests/integration/provider-timeout-matrix.php 启动，绑定 127.0.0.1 随机端口。
 */

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
$case = preg_match('~/case/([^/?]+)~', $uri, $matched) ? (string) $matched[1] : (string) ($_GET['case'] ?? 'ok');
$log = (string) getenv('MOCK_REQUEST_LOG');
if ($log !== '') {
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    file_put_contents($log, json_encode([
        'case' => $case,
        'method' => $_SERVER['REQUEST_METHOD'] ?? '',
        'uri' => $_SERVER['REQUEST_URI'] ?? '',
        'auth_present' => $auth !== '',
        'auth_length' => strlen($auth),
        'at' => microtime(true),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
}
header('Content-Type: application/json');
$ok = static function (): void {
    echo json_encode([
        'choices' => [['message' => ['content' => 'mock provider ok']]],
    ], JSON_UNESCAPED_UNICODE);
};

switch ($case) {
    case 'invalid_json':
        echo '{not-json';
        break;
    case 'empty':
        break;
    case 'http401':
        http_response_code(401);
        echo '{"error":"unauthorized"}';
        break;
    case 'http429':
        http_response_code(429);
        echo '{"error":"rate limited"}';
        break;
    case 'http500':
        http_response_code(500);
        echo '{"error":"server error"}';
        break;
    case 'http503':
        http_response_code(503);
        echo '{"error":"unavailable"}';
        break;
    case 'slow':
        usleep(3000000);
        $ok();
        break;
    case 'hang':
        usleep(10000000);
        $ok();
        break;
    case 'truncated':
        // 声明长度大于实际写入长度，模拟响应中断
        header('Content-Length: 200');
        echo '{"choices":[';
        break;
    case 'ok':
    default:
        $ok();
        break;
}
