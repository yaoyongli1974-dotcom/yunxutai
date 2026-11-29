<?php
declare(strict_types=1);

namespace App\Services\Alert;

/**
 * 告警发送通道接口。配置决定启用哪种实现，禁止在业务代码中写死地址或密钥。
 */
interface AlertChannelInterface
{
    /**
     * @param array<string,mixed> $event 已脱敏的告警事件
     * @return array{ok:bool,detail:string,error:string,retry_after_seconds?:int} error 为脱敏后的错误摘要
     */
    public function send(array $event): array;

    public function name(): string;
}
