<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\ObjectStorage;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\View;

/**
 * 管理后台 · 对象存储（OSS / S3 兼容）配置。
 *
 * 媒体文件可挂载到阿里云 OSS、AWS S3、腾讯云 COS、Cloudflare R2 或 MinIO。
 * 配置写入 platform_settings 后覆盖 .env，上传、删除与预签名读取即时生效。
 */
final class OssSettingsController
{
    private const MAX_SECRET_LENGTH = 256;

    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/oss-settings', array_merge($this->viewData(), [
            'errors' => [],
            'old' => [],
        ]));
    }

    public function save(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $post = $request->post;
        $errors = [];
        $enabled = isset($post['enabled']) && (string) $post['enabled'] === '1';

        $endpoint = trim((string) ($post['endpoint'] ?? ''));
        if ($endpoint !== '' && preg_match('#^https?://#i', $endpoint) !== 1) {
            $endpoint = 'https://' . ltrim($endpoint, '/');
        }
        $endpoint = rtrim($endpoint, '/');
        if ($endpoint === '') {
            if ($enabled) {
                $errors['endpoint'] = '启用对象存储后必须填写 Endpoint。';
            }
        } elseif (mb_strlen($endpoint) > 255) {
            $errors['endpoint'] = 'Endpoint 长度不能超过 255 字符。';
        } elseif (!$this->validBaseUrl($endpoint)) {
            $errors['endpoint'] = 'Endpoint 必须是有效的 http(s) 地址，且不能包含路径、查询参数或锚点。';
        }

        $bucket = trim((string) ($post['bucket'] ?? ''));
        if ($bucket === '') {
            if ($enabled) {
                $errors['bucket'] = '启用对象存储后必须填写 Bucket 名称。';
            }
        } elseif (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/', $bucket) !== 1) {
            $errors['bucket'] = 'Bucket 名称只能包含字母、数字、点、下划线和短横线，长度不超过 63。';
        }

        $region = trim((string) ($post['region'] ?? ''));
        $region = $region !== '' ? $region : 'us-east-1';
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $region) !== 1) {
            $errors['region'] = 'Region 只能包含字母、数字、点、下划线和短横线。';
        }

        $prefix = trim((string) ($post['prefix'] ?? ''), '/');
        $prefix = $prefix !== '' ? $prefix : 'media';
        if (mb_strlen($prefix) > 128 || preg_match('#^[A-Za-z0-9._/-]+$#', $prefix) !== 1 || str_contains($prefix, '..')) {
            $errors['prefix'] = '对象前缀只能包含字母、数字、点、下划线、斜杠和短横线，且不能包含 ..。';
        }

        $ttlRaw = trim((string) ($post['presign_ttl'] ?? ''));
        $ttlRaw = $ttlRaw !== '' ? $ttlRaw : '300';
        $ttl = preg_match('/^\d+$/', $ttlRaw) === 1 ? (int) $ttlRaw : 0;
        if ($ttl < 30 || $ttl > 3600) {
            $errors['presign_ttl'] = '预签名有效期须为 30–3600 秒。';
        }

        $newAccessKey = trim((string) ($post['access_key'] ?? ''));
        if (mb_strlen($newAccessKey) > self::MAX_SECRET_LENGTH) {
            $errors['access_key'] = 'Access Key 长度不能超过 ' . self::MAX_SECRET_LENGTH . ' 字符。';
        }
        $newSecretKey = trim((string) ($post['secret_key'] ?? ''));
        if (mb_strlen($newSecretKey) > self::MAX_SECRET_LENGTH) {
            $errors['secret_key'] = 'Secret Key 长度不能超过 ' . self::MAX_SECRET_LENGTH . ' 字符。';
        }

        $clearAccessKey = isset($post['clear_access_key']) && (string) $post['clear_access_key'] === '1';
        $clearSecretKey = isset($post['clear_secret_key']) && (string) $post['clear_secret_key'] === '1';
        $effectiveAccessKey = $clearAccessKey
            ? trim((string) (getenv('S3_ACCESS_KEY') ?: ''))
            : ($newAccessKey !== '' ? $newAccessKey : trim((string) config('storage.s3.access_key', '')));
        $effectiveSecretKey = $clearSecretKey
            ? trim((string) (getenv('S3_SECRET_KEY') ?: ''))
            : ($newSecretKey !== '' ? $newSecretKey : trim((string) config('storage.s3.secret_key', '')));

        if ($enabled && $effectiveAccessKey === '') {
            $errors['access_key'] = '启用对象存储后必须填写 Access Key。';
        }
        if ($enabled && $effectiveSecretKey === '') {
            $errors['secret_key'] = '启用对象存储后必须填写 Secret Key。';
        }

        if ($errors !== []) {
            return View::render('admin/oss-settings', array_merge($this->viewData(), [
                'errors' => $errors,
                'old' => [
                    'enabled' => $enabled ? '1' : '',
                    'endpoint' => (string) ($post['endpoint'] ?? ''),
                    'bucket' => (string) ($post['bucket'] ?? ''),
                    'region' => (string) ($post['region'] ?? ''),
                    'prefix' => (string) ($post['prefix'] ?? ''),
                    'presign_ttl' => (string) ($post['presign_ttl'] ?? ''),
                ],
            ]), 'layout', 422);
        }

        Settings::set('storage.driver', $enabled ? 's3' : 'local');
        Settings::set('storage.s3.endpoint', $endpoint);
        Settings::set('storage.s3.bucket', $bucket);
        Settings::set('storage.s3.region', $region);
        Settings::set('storage.s3.prefix', $prefix);
        Settings::set('storage.s3.presign_ttl', (string) $ttl);

        $changed = [];
        if ($clearAccessKey) {
            Settings::set('storage.s3.access_key', null);
            $changed[] = 'access_key:cleared';
        } elseif ($newAccessKey !== '') {
            Settings::set('storage.s3.access_key', $newAccessKey);
            $changed[] = 'access_key:updated';
        }
        if ($clearSecretKey) {
            Settings::set('storage.s3.secret_key', null);
            $changed[] = 'secret_key:cleared';
        } elseif ($newSecretKey !== '') {
            Settings::set('storage.s3.secret_key', $newSecretKey);
            $changed[] = 'secret_key:updated';
        }

        Audit::log('admin.oss_settings_updated', 'platform_settings', null, [
            'enabled' => $enabled,
            'endpoint' => $endpoint,
            'bucket' => $bucket,
            'region' => $region,
            'prefix' => $prefix,
            'secrets_changed' => $changed,
        ]);
        Flash::success($enabled
            ? '对象存储已启用并保存，新上传文件将写入 OSS。'
            : '对象存储配置已保存，当前仍使用本地存储。');

        return Response::redirect('/admin/oss-settings');
    }

    /**
     * 使用当前已保存的配置上传并删除一个探测对象，验证挂载是否可用。
     */
    public function test(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        if (!ObjectStorage::isEnabled()) {
            Flash::error('请先填写并保存完整的对象存储配置，再测试连接。');
            return Response::redirect('/admin/oss-settings');
        }

        $local = tempnam(sys_get_temp_dir(), 'yxt-oss-test-');
        $key = '_healthcheck/' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4)) . '.txt';
        try {
            if ($local === false) {
                throw new \RuntimeException('无法创建临时测试文件');
            }
            file_put_contents($local, 'YunXuTai OSS health check ' . gmdate('c'));
            ObjectStorage::putObject($key, $local, 'text/plain');
            ObjectStorage::deleteObject($key);
            Flash::success('连接测试通过：已成功上传并删除探测对象。');
        } catch (\Throwable $e) {
            Flash::error('连接测试失败：' . $e->getMessage());
        } finally {
            if (is_string($local)) {
                @unlink($local);
            }
        }

        return Response::redirect('/admin/oss-settings');
    }

    /**
     * @return array<string,mixed>
     */
    private function viewData(): array
    {
        $driver = strtolower(trim((string) config('storage.driver', 'local')));
        $secretKey = trim((string) config('storage.s3.secret_key', ''));
        $accessKey = trim((string) config('storage.s3.access_key', ''));

        return [
            'title' => '对象存储（OSS）',
            'noindex' => true,
            'active' => 'oss-settings',
            'cfg' => [
                'driver' => $driver,
                'enabled' => $driver === 's3',
                'ready' => ObjectStorage::isEnabled(),
                'endpoint' => (string) config('storage.s3.endpoint', ''),
                'bucket' => (string) config('storage.s3.bucket', ''),
                'region' => (string) config('storage.s3.region', 'us-east-1'),
                'prefix' => (string) config('storage.s3.prefix', 'media'),
                'presign_ttl' => (int) config('storage.s3.presign_ttl', 300),
                'access_key_set' => $accessKey !== '',
                'access_key_tail' => $accessKey !== '' ? mb_substr($accessKey, -4) : '',
                'access_key_from' => Settings::get('storage.s3.access_key') !== null ? '后台设置' : '环境变量',
                'secret_key_set' => $secretKey !== '',
                'secret_key_tail' => $secretKey !== '' ? mb_substr($secretKey, -4) : '',
                'secret_key_from' => Settings::get('storage.s3.secret_key') !== null ? '后台设置' : '环境变量',
            ],
        ];
    }

    private function validBaseUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return false;
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['path']) && !in_array($parts['path'], ['', '/'], true)) {
            return false;
        }
        return true;
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
