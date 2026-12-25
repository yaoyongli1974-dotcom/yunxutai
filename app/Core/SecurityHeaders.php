<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 安全响应头：CSP 的 img/media 白名单按当前启用的对象存储端点动态生成。
 *
 * 媒体经 /media/{id} 302 跳转到对象存储预签名 URL 或公开 CDN，
 * 因此必须把实际对象存储 origin 加入 img-src/media-src，否则浏览器会拦截图片。
 */
final class SecurityHeaders
{
    public static function sendCsp(): void
    {
        $imgSources = [];
        $mediaSources = [];
        foreach (self::objectStorageOrigins() as $origin) {
            $imgSources[] = $origin;
            $mediaSources[] = $origin;
        }
        $img = trim("'self' data: blob: " . implode(' ', array_unique($imgSources)));
        $media = trim("'self' blob: " . implode(' ', array_unique($mediaSources)));
        header(
            "Content-Security-Policy: default-src 'self'; img-src {$img}; media-src {$media}; "
            . "style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'self'; "
            . "base-uri 'self'; form-action 'self'"
        );
    }

    /** @return list<string> 形如 https://host 的对象存储 origin */
    public static function objectStorageOrigins(): array
    {
        $origins = [];
        try {
            if (!ObjectStorage::isEnabled()) {
                return [];
            }
            $s3 = (array) config('storage.s3', []);
            $origins = array_merge($origins, self::originsFromEndpoint((string) ($s3['endpoint'] ?? ''), $s3));
            $cdn = trim((string) ($s3['public_cdn_base'] ?? ''));
            if ($cdn !== '') {
                $origins = array_merge($origins, self::originOf($cdn));
            }
        } catch (\Throwable) {
            // CSP 白名单构造失败时保持最小 'self'，不影响正常响应。
        }
        return array_values(array_unique(array_filter($origins, static fn ($v) => is_string($v) && $v !== '')));
    }

    /** @param array<string,mixed> $s3 */
    private static function originsFromEndpoint(string $endpoint, array $s3): array
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['host'])) {
            return [];
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $scheme = 'https';
        }
        $host = (string) $parts['host'];
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $origin = $scheme . '://' . $host . $port;
        $origins = [$origin];

        $bucket = trim((string) ($s3['bucket'] ?? ''));
        if ($bucket !== '' && !str_starts_with($host, $bucket . '.')) {
            $virtual = $scheme . '://' . $bucket . '.' . $host . $port;
            $origins[] = $virtual;
        }
        return $origins;
    }

    /** @return list<string> */
    private static function originOf(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return [];
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return [];
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        return [$scheme . '://' . (string) $parts['host'] . $port];
    }
}
