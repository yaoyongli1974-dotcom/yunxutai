<?php
declare(strict_types=1);

namespace App\Core;

/**
 * v2.1.6 专项 D：统一文件路径安全策略。
 *
 * 所有用户/生成文件的解析、读取、删除必须经过这里，禁止调用方自行用
 * str_contains($path, '..') 或 str_starts_with($path, $root) 做最终判断。
 */
final class FilePathPolicy
{
    private const MAX_DECODE_ROUNDS = 3;

    /**
     * 解析已存在文件，返回规范化后的真实绝对路径。
     *
     * @throws HttpException
     */
    public static function resolveExisting(string $base, string $relative, ?int $maxBytes = null): string
    {
        $clean = self::normalizeRelative($relative);
        $root = self::resolveRoot($base);
        $path = self::joinAndVerify($root, $clean, false);
        if (!is_file($path)) {
            throw new HttpException(404, '文件不存在或不可访问');
        }
        self::enforceSize($path, $maxBytes);
        return $path;
    }

    /**
     * 解析待创建文件的目标路径：父目录必须在根目录内且无符号链接逃逸，
     * 目标文件本身不得已存在（避免覆盖既有资料）。
     *
     * @throws HttpException
     */
    public static function resolveTarget(string $base, string $relative): string
    {
        $clean = self::normalizeRelative($relative);
        $root = self::resolveRoot($base);
        $parts = explode('/', $clean);
        array_pop($parts);
        $parent = implode('/', $parts);
        $parentReal = $parent === '' ? $root : self::joinAndVerify($root, $parent, true);
        $name = basename($clean);
        if ($name === '' || $name === '.' || $name === '..') {
            throw new HttpException(422, '无效的文件名');
        }
        $target = $parentReal . DIRECTORY_SEPARATOR . $name;
        if (file_exists($target) || is_link($target)) {
            throw new HttpException(409, '目标文件已存在');
        }
        return $target;
    }

    /**
     * 安全删除：解析后只允许删除根目录下的普通文件，不允许删除目录或符号链接。
     *
     * @throws HttpException
     */
    public static function deleteExisting(string $base, string $relative): bool
    {
        try {
            $path = self::resolveExisting($base, $relative, PHP_INT_MAX);
        } catch (HttpException $e) {
            if ($e->getCode() === 404) {
                return false;
            }
            throw $e;
        }
        return @unlink($path);
    }

    /**
     * 校验真实 MIME 与文件签名，防止扩展名伪装和 HTML/SVG 冒充图片。
     *
     * @return string 真实 MIME
     * @throws HttpException
     */
    public static function assertFileContent(string $path, ?string $declaredMime = null): string
    {
        if (!is_file($path) || filesize($path) === 0) {
            throw new HttpException(422, '文件内容为空或不可读');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($path);
        if ($declaredMime !== null && $mime !== $declaredMime) {
            throw new HttpException(422, '文件真实类型与记录不符');
        }
        $head = '';
        $fh = @fopen($path, 'rb');
        if ($fh !== false) {
            $head = (string) fread($fh, 32);
            fclose($fh);
        }
        $expected = self::signatureMime($head);
        if ($expected !== null && $expected !== $mime) {
            throw new HttpException(422, '文件签名与类型不符');
        }
        if (str_starts_with($mime, 'image/') && $expected === null && !self::decodesAsImage($path, $mime)) {
            throw new HttpException(422, '图片内容无效');
        }
        // SVG 与 HTML 具备脚本执行风险，禁止当作图片直接提供。
        if (in_array($mime, ['image/svg+xml', 'text/html', 'application/xhtml+xml', 'text/javascript', 'application/javascript'], true)) {
            throw new HttpException(422, '不支持该文件类型');
        }
        return $mime;
    }

    /** 规范化并拒绝所有已知绕过形式。 */
    private static function normalizeRelative(string $relative): string
    {
        if ($relative === '' || str_contains($relative, "\0")) {
            throw new HttpException(422, '无效的文件路径');
        }
        $value = $relative;
        for ($i = 0; $i < self::MAX_DECODE_ROUNDS; $i++) {
            $decoded = rawurldecode($value);
            if ($decoded === $value) {
                break;
            }
            $value = $decoded;
        }
        if ($value !== $relative || str_contains($value, '%') || str_contains($value, '\\')) {
            throw new HttpException(422, '无效的文件路径');
        }
        if (str_starts_with($value, '/') || preg_match('/^[A-Za-z]:/', $value) === 1) {
            throw new HttpException(422, '无效的文件路径');
        }
        $segments = explode('/', $value);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new HttpException(422, '无效的文件路径');
            }
        }
        return $value;
    }

    private static function resolveRoot(string $base): string
    {
        $root = realpath($base);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException('文件根目录不可用');
        }
        return rtrim($root, DIRECTORY_SEPARATOR);
    }

    /** 逐段验证，拒绝符号链接逃逸，并用 realpath 确认最终路径位于根目录内。 */
    private static function joinAndVerify(string $root, string $relative, bool $allowDirectory): string
    {
        $current = $root;
        foreach (explode('/', $relative) as $segment) {
            $current .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($current)) {
                throw new HttpException(422, '不允许通过符号链接访问文件');
            }
        }
        $real = realpath($current);
        if ($real === false) {
            throw new HttpException(404, '文件不存在或不可访问');
        }
        if ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new HttpException(422, '文件路径超出允许范围');
        }
        if ($allowDirectory ? !is_dir($real) : !is_file($real)) {
            throw new HttpException(404, '文件不存在或不可访问');
        }
        return $real;
    }

    private static function enforceSize(string $path, ?int $maxBytes): void
    {
        $limit = $maxBytes ?? (int) config('uploads.max_bytes');
        $size = filesize($path);
        if ($size === false || $size < 1 || ($limit > 0 && $size > $limit)) {
            throw new HttpException(422, '文件大小超出允许范围');
        }
    }

    private static function signatureMime(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($head, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'image/gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($head, '%PDF-') => 'application/pdf',
            default => null,
        };
    }

    private static function decodesAsImage(string $path, string $mime): bool
    {
        if ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
            $image = @imagecreatefromgif($path);
            if ($image instanceof \GdImage) {
                imagedestroy($image);
                return true;
            }
            return false;
        }
        return @getimagesize($path) !== false;
    }
}
