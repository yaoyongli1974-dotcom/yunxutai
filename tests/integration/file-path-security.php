<?php
declare(strict_types=1);

/**
 * v2.1.6 专项 D：统一文件路径安全策略测试。
 * 覆盖路径穿越、编码绕过、绝对路径、符号链接逃逸、真实 MIME/签名与删除边界。
 */

use App\Core\FilePathPolicy;
use App\Core\HttpException;
use App\Core\Response;
use App\Core\Storage;

echo "\n[v2.1.6 专项 D：文件访问安全]\n";

test('v216：文件路径穿越与编码绕过一律拒绝', static function (): void {
    $base = Storage::uploadsPath();
    foreach ([
        '../config.php',
        'a/../../config.php',
        '..\\config.php',
        '/etc/passwd',
        'C:\\secret.txt',
        '%2e%2e/config.php',
        '%252e%252e/config.php',
        "ok\x00.jpg",
        'a//b.txt',
        './ok.txt',
        '',
    ] as $path) {
        try {
            FilePathPolicy::resolveExisting($base, $path);
            check(false, '危险路径未被拒绝：' . $path);
        } catch (HttpException $e) {
            check(in_array($e->getCode(), [404, 422], true), '异常码异常：' . $e->getCode());
        }
    }
});

test('v216：合法文件可解析且真实路径位于根目录内', static function (): void {
    $dir = Storage::uploadsPath('v216-path-tests');
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $relative = 'v216-path-tests/valid.txt';
    file_put_contents(Storage::uploadsPath($relative), 'v216-safe-content');
    $real = FilePathPolicy::resolveExisting(Storage::uploadsPath(), $relative);
    $root = realpath(Storage::uploadsPath());
    check($root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR), '真实路径越界');
    check(Storage::absolute($relative) === $real, 'Storage::absolute 未走统一策略');
});

test('v216：符号链接逃逸被拒绝', static function (): void {
    $dir = Storage::uploadsPath('v216-path-tests');
    $outside = BASE_PATH . '/storage/logs/v216-outside-secret.txt';
    file_put_contents($outside, 'outside');
    $link = $dir . '/escape.txt';
    if (is_link($link)) {
        unlink($link);
    }
    symlink($outside, $link);
    try {
        FilePathPolicy::resolveExisting(Storage::uploadsPath(), 'v216-path-tests/escape.txt');
        check(false, '符号链接逃逸未被拒绝');
    } catch (HttpException $e) {
        check($e->getCode() === 422, '应归类为路径校验失败');
    }
    check(Storage::absolute('v216-path-tests/escape.txt') === null, 'Storage::absolute 应拒绝符号链接');
    unlink($link);
});

test('v216：根目录必须是真实目录，文件不能充当根目录', static function (): void {
    $file = Storage::uploadsPath('v216-path-tests/valid.txt');
    try {
        FilePathPolicy::resolveExisting($file, 'anything.txt');
        check(false, '文件不能作为文件根目录');
    } catch (\RuntimeException $e) {
        check(true, '根目录校验生效');
    }
});

test('v216：伪造 MIME、SVG/HTML 与空文件被拒绝', static function (): void {
    $dir = Storage::uploadsPath('v216-path-tests');
    $html = $dir . '/fake.png';
    file_put_contents($html, '<html><script>alert(1)</script></html>');
    try {
        FilePathPolicy::assertFileContent($html, 'image/png');
        check(false, 'HTML 伪装图片未被拒绝');
    } catch (HttpException $e) {
        check($e->getCode() === 422, '应拒绝伪造内容');
    }
    $svg = $dir . '/bad.svg';
    file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    try {
        FilePathPolicy::assertFileContent($svg, 'image/svg+xml');
        check(false, '恶意 SVG 未被拒绝');
    } catch (HttpException $e) {
        check($e->getCode() === 422, '应拒绝 SVG');
    }
    $empty = $dir . '/empty.jpg';
    file_put_contents($empty, '');
    try {
        FilePathPolicy::assertFileContent($empty, 'image/jpeg');
        check(false, '空文件未被拒绝');
    } catch (HttpException $e) {
        check($e->getCode() === 422, '应拒绝空文件');
    }
});

test('v216：真实 PNG 通过内容校验', static function (): void {
    $dir = Storage::uploadsPath('v216-path-tests');
    $png = $dir . '/real.png';
    file_put_contents($png, base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
    ));
    $mime = FilePathPolicy::assertFileContent($png, 'image/png');
    check($mime === 'image/png', '真实 PNG 应通过，实际 ' . $mime);
});

test('v216：文件响应默认禁用嗅探与公共缓存，危险 MIME 强制下载', static function (): void {
    $path = Storage::uploadsPath('v216-path-tests/real.png');
    $reflection = new \ReflectionProperty(Response::class, 'headers');
    $safe = Response::file($path, 'image/png');
    $headers = $reflection->getValue($safe);
    check(($headers['X-Content-Type-Options'] ?? '') === 'nosniff', '缺少 nosniff');
    check(($headers['Cache-Control'] ?? '') === 'private, no-store', '私有文件不得进入公共缓存');

    $html = Response::file($path, 'text/html', 200, ['Content-Disposition' => 'inline']);
    $headers = $reflection->getValue($html);
    check(($headers['Content-Type'] ?? '') === 'application/octet-stream', '危险 MIME 必须降级');
    check(($headers['Content-Disposition'] ?? '') === 'attachment', '危险内容必须强制下载');
});

test('v216：删除操作不能逃逸根目录', static function (): void {
    $outside = BASE_PATH . '/storage/logs/v216-delete-outside.txt';
    file_put_contents($outside, 'keep-me');
    Storage::delete('../logs/v216-delete-outside.txt');
    check(is_file($outside), '越权删除不得影响根目录外文件');
    unlink($outside);

    $relative = 'v216-path-tests/delete-me.txt';
    file_put_contents(Storage::uploadsPath($relative), 'delete');
    Storage::delete($relative);
    check(!is_file(Storage::uploadsPath($relative)), '合法删除应生效');
});

test('v216：新文件目标父目录必须真实存在且不覆盖已有文件', static function (): void {
    $root = realpath(Storage::uploadsPath());
    check($root !== false, '上传根目录不可用');
    @unlink(Storage::uploadsPath('v216-path-tests/new-file.txt'));
    $target = FilePathPolicy::resolveTarget(Storage::uploadsPath(), 'v216-path-tests/new-file.txt');
    check(str_starts_with($target, $root . DIRECTORY_SEPARATOR), '目标路径越界');
    file_put_contents($target, 'new');
    try {
        FilePathPolicy::resolveTarget(Storage::uploadsPath(), 'v216-path-tests/new-file.txt');
        check(false, '不得覆盖既有文件');
    } catch (HttpException $e) {
        check($e->getCode() === 409, '应返回冲突');
    }
});
