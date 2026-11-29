<?php
declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

/**
 * 统一备份对象清单（专项 F）。
 *
 * 仅登记可安全恢复的对象；密钥、.env 与日志不进入备份包，密钥必须由独立密钥托管保存。
 */
final class BackupInventory
{
    public const MAX_FILES = 200000;
    public const MAX_TOTAL_BYTES = 8589934592; // 8 GiB

    /** @return array{objects: list<array{object: string, path: string}>, file_count: int, total_bytes: int, files: list<array{path:string,bytes:int,sha256:string}>} */
    public static function collect(): array
    {
        $roots = [
            'user_uploads' => (string) config('storage.uploads_path'),
            'verification_documents' => (string) config('storage.verification_path'),
        ];
        $objects = [];
        $files = [];
        $total = 0;

        foreach ($roots as $label => $root) {
            $objects[] = ['object' => $label, 'path' => self::relativeRoot($root)];
            if (!is_dir($root)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isLink()) {
                    throw new RuntimeException('backup_symlink_rejected: 备份对象包含符号链接');
                }
                if (!$item->isFile()) {
                    continue;
                }
                if (count($files) >= self::MAX_FILES) {
                    throw new RuntimeException('backup_too_many_files: 备份对象数量超过安全上限');
                }
                $bytes = (int) $item->getSize();
                $total += $bytes;
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new RuntimeException('backup_too_large: 备份对象总大小超过安全上限');
                }
                $path = (string) $item->getPathname();
                $files[] = [
                    'path' => self::relativeRoot($path),
                    'bytes' => $bytes,
                    'sha256' => (string) hash_file('sha256', $path),
                ];
            }
        }

        // 数据库与资产元数据由 SQL dump 覆盖，显式登记避免遗漏。
        $objects[] = ['object' => 'database_schema_and_data', 'path' => 'database.sql.gz'];
        $objects[] = ['object' => 'file_asset_metadata', 'path' => 'database.sql.gz（file_assets / file_asset_events / file_asset_approvals）'];
        $objects[] = ['object' => 'ai_generated_files', 'path' => 'user_uploads/ai'];

        usort($files, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return [
            'objects' => $objects,
            'file_count' => count($files),
            'total_bytes' => $total,
            'files' => $files,
        ];
    }

    /** 非敏感配置快照：不写入密钥、口令、Webhook 地址或用户隐私。 */
    public static function configSnapshot(): array
    {
        return [
            'captured_at' => date(DATE_ATOM),
            'app_version' => APP_VERSION,
            'app_env' => (string) config('app.env', ''),
            'php_version' => PHP_VERSION,
            'database_driver' => self::databaseType((string) \App\Core\Db::value('SELECT VERSION()')),
            'schema_version' => self::latestMigration(),
            'storage' => [
                'uploads' => self::relativeRoot((string) config('storage.uploads_path')),
                'verifications' => self::relativeRoot((string) config('storage.verification_path')),
            ],
            'uploads' => [
                'max_bytes' => (int) config('uploads.max_bytes', 0),
                'video_max_bytes' => (int) config('uploads.video_max_bytes', 0),
            ],
            'ai_provider' => (string) config('ai.provider', ''),
            'encryption' => [
                'backup_encryption_configured' => ((string) (getenv('BACKUP_ENCRYPTION_KEY') ?: '')) !== '',
                'key_version' => (string) (getenv('BACKUP_KEY_VERSION') ?: 'v1'),
                'key_material' => 'external secret manager only',
            ],
        ];
    }

    public static function databaseType(string $version): string
    {
        return stripos($version, 'mariadb') !== false ? 'mariadb' : 'mysql';
    }

    public static function latestMigration(): ?string
    {
        $row = \App\Core\Db::fetch("SELECT version FROM schema_migrations WHERE status = 'applied' ORDER BY version DESC LIMIT 1");
        return $row === null ? null : (string) $row['version'];
    }

    private static function relativeRoot(string $path): string
    {
        $base = dirname(__DIR__, 2) . '/';
        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }
}
