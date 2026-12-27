<?php
declare(strict_types=1);

namespace App\Services;

/**
 * 业务校验已通过，但履约执行阶段发生运行时异常。
 * 付款事实不可丢弃，交易落为 recovery_required，由管理员受控重试。
 */
final class PaymentFulfillmentFailure extends \RuntimeException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
