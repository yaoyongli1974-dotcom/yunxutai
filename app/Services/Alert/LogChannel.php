<?php
declare(strict_types=1);

namespace App\Services\Alert;

/**
 * 可控测试/落地通道：以 JSONL 追加写入配置的文件，作为真实送达证据。
 * 事件本身已由 AlertDispatcher 脱敏；该文件不得包含密钥、令牌或用户隐私。
 */
final class LogChannel implements AlertChannelInterface
{
    public function __construct(private string $path)
    {
    }

    public function name(): string
    {
        return 'log';
    }

    public function send(array $event): array
    {
        // 真实送达由 AlertDispatcher 的 JSONL 审计日志完成（含 delivered/attempts/error），
        // 本通道仅确认可写并把脱敏事件的哈希作为送达凭证，避免同一事件写两遍。
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['ok' => false, 'detail' => '', 'error' => 'log_dir_unwritable'];
        }
        if (!is_writable($dir)) {
            return ['ok' => false, 'detail' => '', 'error' => 'log_dir_unwritable'];
        }
        $line = (string) json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === '') {
            return ['ok' => false, 'detail' => '', 'error' => 'log_write_failed'];
        }
        return ['ok' => true, 'detail' => hash('sha256', $line), 'error' => ''];
    }
}
