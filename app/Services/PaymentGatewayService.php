<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Models\AiJob;
use App\Models\AiOrder;
use App\Models\AiService;

/**
 * 统一在线支付网关服务（支持 demo 本地收银台 / wechat 微信支付 / alipay 支付宝）。
 * 回调核销采用行级锁 + 条件更新，保证绝对幂等。
 */
final class PaymentGatewayService
{
    /**
     * @param array<string,mixed> $user
     * @return array<string,mixed>
     */
    public static function createTransaction(
        array $user,
        string $bizType,
        int $bizId,
        int $amountCents,
        string $provider = '',
        ?int $familyId = null,
        ?int $memorialId = null,
        array $extraPayload = []
    ): array {
        if (!(bool) config('payment.commerce_enabled', true)) {
            throw new HttpException(503, '当前环境未启用在线商业化支付入口');
        }
        if (!in_array($bizType, ['ai_order', 'storage_plan', 'service_request'], true)) {
            throw new HttpException(422, '不支持的支付业务类型');
        }
        if ($amountCents <= 0) {
            throw new HttpException(422, '支付金额必须大于 0');
        }
        if ($provider === '') {
            $provider = (string) config('payment.driver', 'demo');
        }
        // 真实支付渠道未开通时显式拒绝，禁止静默降级为 demo 造成账目错认。
        // 微信支付 v3 Native 已实现协议适配，但仅当商户配置完整时才允许创建交易。
        if ($provider === 'demo' && (string) config('app.env', '') === 'production') {
            throw new HttpException(403, '生产环境禁止使用演示支付');
        }
        if ($provider === 'wechat') {
            WechatPayService::assertConfigured();
        } elseif ($provider !== 'demo') {
            throw new HttpException(409, '该支付渠道尚未开通，请使用演示支付或等待正式接入');
        }

        $tradeNo = 'YXT' . date('YmdHis') . strtoupper(bin2hex(random_bytes(5)));
        $payUrl = url('/billing/pay/' . $tradeNo);

        $id = Db::insert('payment_transactions', [
            'trade_no' => $tradeNo,
            'user_id' => (int) $user['id'],
            'family_id' => $familyId,
            'memorial_id' => $memorialId,
            'biz_type' => $bizType,
            'biz_id' => $bizId,
            'provider' => $provider,
            'amount_cents' => $amountCents,
            'currency' => 'CNY',
            'status' => 'pending',
            'pay_url' => $payUrl,
            'payload_json' => $extraPayload === [] ? null : json_encode($extraPayload, JSON_UNESCAPED_UNICODE),
        ]);

        Audit::log('payment.created', 'payment_transaction', $id, [
            'trade_no' => $tradeNo,
            'biz_type' => $bizType,
            'biz_id' => $bizId,
            'amount_cents' => $amountCents,
            'provider' => $provider,
        ], (int) $user['id']);

        $tx = Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [$id]) ?? [];
        if ($provider === 'wechat') {
            try {
                $order = WechatPayService::createNativeOrder($tx);
                $payload = array_merge($extraPayload, [
                    'wechat_code_url' => $order['code_url'],
                    'wechat_prepay_id' => $order['prepay_id'],
                ]);
                Db::update('payment_transactions', [
                    'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ], 'id = ?', [$id]);
                Audit::log('payment.wechat.native_created', 'payment_transaction', $id, [
                    'trade_no' => $tradeNo,
                    'amount_cents' => $amountCents,
                ], (int) $user['id']);
                $tx = Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [$id]) ?? $tx;
            } catch (\Throwable $e) {
                Db::update('payment_transactions', [
                    'status' => 'failed',
                ], "id = ? AND status = 'pending'", [$id]);
                Audit::log('payment.wechat.create_failed', 'payment_transaction', $id, [
                    'trade_no' => $tradeNo,
                    'error' => $e instanceof HttpException ? $e->getMessage() : '上游异常',
                ], (int) $user['id']);
                if ($e instanceof HttpException) {
                    throw $e;
                }
                throw new HttpException(502, '微信支付下单失败');
            }
        }
        return $tx;
    }

    /** @return array<string,mixed>|null */
    public static function findByTradeNo(string $tradeNo): ?array
    {
        return Db::fetch('SELECT * FROM payment_transactions WHERE trade_no = ? LIMIT 1', [trim($tradeNo)]);
    }

    /** @return list<array<string,mixed>> */
    public static function forUser(int $userId): array
    {
        return Db::fetchAll(
            'SELECT * FROM payment_transactions WHERE user_id = ? ORDER BY id DESC LIMIT 50',
            [$userId]
        );
    }

    public static function verifyWebhookSignature(string $provider, string $rawBody, string $signature): bool
    {
        $signature = trim($signature);
        if ($signature === '') {
            return false;
        }
        $secret = (string) config('payment.webhook_secret', '');
        if ($secret === '') {
            // 未配置专用回调密钥时回退应用密钥仅限本地/测试；生产环境拒绝验签，避免 APP_KEY 轮换/泄露导致伪造回调。
            if ((string) config('app.env', '') === 'production') {
                return false;
            }
            $secret = (string) config('app.key', '');
        }
        $expected = hash_hmac('sha256', $provider . '|' . $rawBody, $secret);
        return hash_equals($expected, $signature);
    }

    /**
     * 幂等确认支付完成并自动履行对应业务（确认 AI 订单或升级存储配额）。
     *
     * @param array<string,mixed> $notifyPayload
     * @return array<string,mixed>
     */
    public static function markPaid(string $tradeNo, string $providerTradeNo = '', array $notifyPayload = []): array
    {
        $createdAiJobId = null;

        $tx = Db::transaction(static function () use ($tradeNo, $providerTradeNo, $notifyPayload, &$createdAiJobId): array {
            $row = Db::fetch('SELECT * FROM payment_transactions WHERE trade_no = ? LIMIT 1 FOR UPDATE', [$tradeNo]);
            if ($row === null) {
                throw new HttpException(404, '支付交易单不存在');
            }
            if ((string) $row['status'] === 'paid') {
                return $row; // 幂等重放
            }
            if ((string) $row['status'] !== 'pending') {
                throw new HttpException(409, '交易状态不可核销');
            }

            $now = date('Y-m-d H:i:s');
            $updated = Db::update('payment_transactions', [
                'status' => 'paid',
                'provider_trade_no' => $providerTradeNo !== '' ? mb_substr($providerTradeNo, 0, 128) : ('SIM-' . $tradeNo),
                'paid_at' => $now,
            ], "id = ? AND status = 'pending'", [(int) $row['id']]);
            if ($updated === 0) {
                throw new HttpException(409, '支付单并发核销冲突');
            }

            $extra = [];
            if (!empty($row['payload_json'])) {
                $decoded = json_decode((string) $row['payload_json'], true);
                if (is_array($decoded)) {
                    $extra = $decoded;
                }
            }

            if ($row['biz_type'] === 'storage_plan') {
                $ownerType = (string) ($extra['owner_type'] ?? ($row['family_id'] ? 'family' : 'user'));
                $ownerId = (int) ($extra['owner_id'] ?? ($row['family_id'] ?: $row['user_id']));
                $planSlug = (string) ($extra['plan_slug'] ?? 'family_plus');
                StorageQuotaService::applyPlan($ownerType, $ownerId, $planSlug);
            } elseif ($row['biz_type'] === 'ai_order') {
                $order = AiOrder::find((int) $row['biz_id']);
                if ($order !== null && (string) $order['status'] === 'pending') {
                    $service = AiService::findBySlug((string) $order['service_slug']);
                    $input = json_decode((string) $order['input_json'], true);
                    if ($service !== null && is_array($input)) {
                        $jobId = AiJob::create(
                            (int) $order['memorial_id'],
                            (int) $order['user_id'],
                            (string) $order['service_slug'],
                            $input,
                            (int) $order['price_cents']
                        );
                        Db::update('ai_orders', [
                            'status' => 'paid',
                            'task_id' => $jobId,
                            'payment_ref' => $tradeNo,
                            'paid_at' => $now,
                        ], "id = ? AND status = 'pending'", [(int) $order['id']]);
                        $createdAiJobId = $jobId;
                    }
                }
            } elseif ($row['biz_type'] === 'service_request' && (int) $row['biz_id'] > 0) {
                $serviceRequest = Db::fetch(
                    'SELECT id FROM service_requests WHERE id = ? LIMIT 1 FOR UPDATE',
                    [(int) $row['biz_id']]
                );
                if ($serviceRequest === null) {
                    throw new HttpException(404, '服务申请不存在，无法完成支付核销');
                }
                Db::update('service_requests', [
                    'status' => 'closed',
                    'handled_at' => $now,
                ], 'id = ?', [(int) $row['biz_id']]);
            }

            Audit::log('payment.paid', 'payment_transaction', (int) $row['id'], [
                'trade_no' => $tradeNo,
                'biz_type' => (string) $row['biz_type'],
                'biz_id' => (int) $row['biz_id'],
                'amount_cents' => (int) $row['amount_cents'],
                'notify_keys' => array_keys($notifyPayload),
            ], (int) $row['user_id']);

            return Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [(int) $row['id']]) ?? $row;
        });

        if ($createdAiJobId !== null && (bool) config('ai.sync', true)) {
            try {
                AiStudioService::process($createdAiJobId);
            } catch (\Throwable) {
                // AI 执行失败不回滚已支付账单，可在任务页重试
            }
        }

        return $tx;
    }
}
