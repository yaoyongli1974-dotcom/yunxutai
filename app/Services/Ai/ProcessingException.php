<?php
declare(strict_types=1);

namespace App\Services\Ai;

use RuntimeException;

/**
 * Provider/处理链路统一异常分类。
 *
 * retryable 只表示"可以安全重试"：DNS 解析失败、TCP 建连失败、明确的 429 等。
 * 请求已发出但结果不明的类别（read_timeout/total_timeout/unknown_result 等）
 * 必须保持 false，避免重复提交造成重复收费。
 *
 * v2.1.6：从 ProcessingClient.php 拆出为独立文件，保证 PSR-4 自动加载在
 * 仅引用 OpenAiClient / AiWorkflowService / ProviderNetworkPolicy 时也能工作。
 */
final class ProcessingException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        string $message,
        public readonly bool $retryable = false
    ) {
        parent::__construct($message);
    }
}
