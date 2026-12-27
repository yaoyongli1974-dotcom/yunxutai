<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;

/**
 * 支付交易与业务订单一致性校验失败：付款未被确认，禁止将交易标记为 PAID。
 */
final class PaymentIntegrityException extends HttpException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        int $statusCode = 409
    ) {
        parent::__construct($statusCode, $message);
    }
}
