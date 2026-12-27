<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Models\AiJob;
use App\Models\AiOrder;
use App\Models\AiService;

/**
 * 统一在线支付网关服务（支持 demo 本地收银台 / wechat 微信支付 / alipay 支付宝）。
 *
 * 支付状态与业务履约状态严格分离：
 * - 业务校验失败（用户/金额/币种/订单状态/服务配置不匹配）不确认 PAID，记录 failed 审计；
 * - 校验通过但履约执行异常时，保留真实付款事实并落为 recovery_required，提供受控重试；
 * - 行级锁 + 条件更新 + 条件状态回写保证重复/并发回调只会履约一次。
 */
final class PaymentGatewayService
{
    public const FULFILLMENT_PENDING = 'pending';
    public const FULFILLMENT_FULFILLED = 'fulfilled';
    public const FULFILLMENT_FAILED = 'failed';
    public const FULFILLMENT_RECOVERY_REQUIRED = 'recovery_required';
    public const FULFILLMENT_NOT_REQUIRED = 'not_required';

    public const ERR_PAYMENT_VERIFICATION_FAILED = 'PAYMENT_VERIFICATION_FAILED';
    public const ERR_BUSINESS_ORDER_MISSING = 'BUSINESS_ORDER_MISSING';
    public const ERR_BUSINESS_ORDER_MISMATCH = 'BUSINESS_ORDER_MISMATCH';
    public const ERR_AMOUNT_MISMATCH = 'AMOUNT_MISMATCH';
    public const ERR_CURRENCY_MISMATCH = 'CURRENCY_MISMATCH';
    public const ERR_BUSINESS_ORDER_INVALID_STATE = 'BUSINESS_ORDER_INVALID_STATE';
    public const ERR_SERVICE_CONFIGURATION_MISSING = 'SERVICE_CONFIGURATION_MISSING';
    public const ERR_FULFILLMENT_FAILED = 'FULFILLMENT_FAILED';
    public const ERR_DUPLICATE_CALLBACK = 'DUPLICATE_CALLBACK';
    public const ERR_RECOVERY_REQUIRED = 'RECOVERY_REQUIRED';
    public const ERR_LEGACY_UNVERIFIED = 'LEGACY_UNVERIFIED';

    private const SUPPORTED_BIZ_TYPES = ['ai_order', 'storage_plan', 'service_request'];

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
        if (!in_array($bizType, self::SUPPORTED_BIZ_TYPES, true)) {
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
            'fulfillment_status' => self::FULFILLMENT_PENDING,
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
                    'fulfillment_status' => self::FULFILLMENT_NOT_REQUIRED,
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
     * 幂等确认支付完成并自动履行对应业务（确认 AI 订单 / 升级存储配额 / 关闭服务申请）。
     *
     * @param array<string,mixed> $notifyPayload
     * @return array<string,mixed>
     */
    public static function markPaid(
        string $tradeNo,
        string $providerTradeNo = '',
        array $notifyPayload = [],
        ?string $expectedProvider = null,
        ?int $expectedAmountCents = null,
        ?string $expectedCurrency = null
    ): array {
        $tradeNo = trim($tradeNo);
        $createdAiJobId = null;
        $attempted = false;
        $syncAiJobId = null;

        try {
            $tx = Db::transaction(static function () use (
                $tradeNo,
                $providerTradeNo,
                $notifyPayload,
                $expectedProvider,
                $expectedAmountCents,
                $expectedCurrency,
                &$createdAiJobId,
                &$attempted
            ): array {
                $row = self::lockTransaction($tradeNo);
                self::assertTransactionMatches($row, $expectedProvider, $expectedAmountCents, $expectedCurrency, $providerTradeNo);

                if ((string) $row['status'] === 'paid') {
                    if (self::fulfillmentStatus($row) === self::FULFILLMENT_RECOVERY_REQUIRED) {
                        Audit::log('payment.duplicate_callback', 'payment_transaction', (int) $row['id'], [
                            'trade_no' => $tradeNo,
                            'source' => (string) ($notifyPayload['source'] ?? 'callback'),
                            'fulfillment_status' => self::FULFILLMENT_RECOVERY_REQUIRED,
                        ], (int) $row['user_id']);
                    }
                    return $row; // 幂等重放
                }
                if ((string) $row['status'] !== 'pending') {
                    throw new HttpException(409, '交易状态不可核销');
                }

                $attempted = true;
                $now = date('Y-m-d H:i:s');
                $resolvedProviderTradeNo = $providerTradeNo !== ''
                    ? mb_substr($providerTradeNo, 0, 128)
                    : ('SIM-' . $tradeNo);
                self::assertProviderTradeNoUnique($resolvedProviderTradeNo, (int) $row['id']);

                // 业务订单校验与履约全部在同一事务内完成；校验失败直接回滚，绝不先提交 PAID。
                $extra = self::decodePayload($row);
                $validated = self::validateBusinessOrder($row, $extra);
                // 校验通过后若履约执行异常，抛出的不是 HttpException，外层会记录付款事实并落为 recovery_required。
                $createdAiJobId = self::performFulfillment($row, $extra, $validated, $now, $tradeNo);

                $updated = Db::update('payment_transactions', [
                    'status' => 'paid',
                    'provider_trade_no' => $resolvedProviderTradeNo,
                    'paid_at' => $now,
                    'fulfillment_status' => self::FULFILLMENT_FULFILLED,
                    'fulfillment_error_code' => null,
                    'fulfillment_error' => null,
                    'fulfillment_attempts' => (int) ($row['fulfillment_attempts'] ?? 0) + 1,
                    'fulfilled_at' => $now,
                ], "id = ? AND status = 'pending'", [(int) $row['id']]);
                if ($updated !== 1) {
                    throw new PaymentFulfillmentFailure('支付单并发核销冲突');
                }

                Audit::log('payment.paid', 'payment_transaction', (int) $row['id'], [
                    'trade_no' => $tradeNo,
                    'biz_type' => (string) $row['biz_type'],
                    'biz_id' => (int) $row['biz_id'],
                    'amount_cents' => (int) $row['amount_cents'],
                    'currency' => (string) $row['currency'],
                    'provider' => (string) $row['provider'],
                    'provider_trade_no' => $resolvedProviderTradeNo,
                    'fulfillment_status' => self::FULFILLMENT_FULFILLED,
                    'notify_keys' => array_keys($notifyPayload),
                ], (int) $row['user_id']);

                return Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [(int) $row['id']]) ?? $row;
            });
        } catch (\Throwable $e) {
            $createdAiJobId = null;
            if ($attempted && $e instanceof PaymentIntegrityException) {
                self::recordValidationFailure($tradeNo, $e->errorCode, $e->getMessage());
                throw $e;
            }
            if ($attempted && $e instanceof PaymentFulfillmentFailure) {
                return self::recordRecoveryRequired(
                    $tradeNo,
                    $providerTradeNo,
                    $notifyPayload,
                    self::ERR_FULFILLMENT_FAILED,
                    $e->getMessage()
                );
            }
            throw $e;
        }

        $syncAiJobId = $createdAiJobId;
        self::dispatchSyncAiJob($syncAiJobId);
        return $tx;
    }

    /**
     * 管理员受控重试真实付款但履约失败/待核验的交易。
     * 只重跑业务履约与履约状态，绝不修改原始金额、币种、用户、渠道或支付状态。
     *
     * @return array<string,mixed>
     */
    public static function retryFulfillment(string $tradeNo): array
    {
        $tradeNo = trim($tradeNo);
        $createdAiJobId = null;
        $attempted = false;
        $syncAiJobId = null;

        try {
            $tx = Db::transaction(static function () use ($tradeNo, &$createdAiJobId, &$attempted): array {
                $row = self::lockTransaction($tradeNo);
                if ((string) $row['status'] !== 'paid') {
                    throw new HttpException(409, '仅已支付交易允许执行履约重试');
                }
                $status = self::fulfillmentStatus($row);
                if ($status === self::FULFILLMENT_FULFILLED || $status === self::FULFILLMENT_NOT_REQUIRED) {
                    return $row;
                }
                $attempted = true;
                $now = date('Y-m-d H:i:s');
                $extra = self::decodePayload($row);
                $validated = self::validateBusinessOrder($row, $extra);
                $createdAiJobId = self::performFulfillment($row, $extra, $validated, $now, $tradeNo, true);

                $updated = Db::update('payment_transactions', [
                    'fulfillment_status' => self::FULFILLMENT_FULFILLED,
                    'fulfillment_error_code' => null,
                    'fulfillment_error' => null,
                    'fulfillment_attempts' => (int) ($row['fulfillment_attempts'] ?? 0) + 1,
                    'fulfilled_at' => $now,
                ], "id = ? AND status = 'paid'", [(int) $row['id']]);
                if ($updated !== 1) {
                    throw new PaymentFulfillmentFailure('履约重试并发冲突');
                }

                Audit::log('payment.fulfillment_retried', 'payment_transaction', (int) $row['id'], [
                    'trade_no' => $tradeNo,
                    'previous_status' => $status,
                    'fulfillment_status' => self::FULFILLMENT_FULFILLED,
                    'attempts' => (int) ($row['fulfillment_attempts'] ?? 0) + 1,
                ]);

                return Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [(int) $row['id']]) ?? $row;
            });
        } catch (\Throwable $e) {
            $createdAiJobId = null;
            if ($attempted && ($e instanceof PaymentIntegrityException || $e instanceof PaymentFulfillmentFailure)) {
                $code = $e instanceof PaymentIntegrityException ? $e->errorCode : self::ERR_FULFILLMENT_FAILED;
                return self::recordRecoveryFailed($tradeNo, $code, $e->getMessage());
            }
            throw $e;
        }

        $syncAiJobId = $createdAiJobId;
        self::dispatchSyncAiJob($syncAiJobId);
        return $tx;
    }

    /** @return array<string,mixed> */
    private static function lockTransaction(string $tradeNo): array
    {
        $row = Db::fetch('SELECT * FROM payment_transactions WHERE trade_no = ? LIMIT 1 FOR UPDATE', [$tradeNo]);
        if ($row === null) {
            throw new HttpException(404, '支付交易单不存在');
        }
        return $row;
    }

    private static function fulfillmentStatus(array $row): string
    {
        return (string) ($row['fulfillment_status'] ?? self::FULFILLMENT_PENDING);
    }

    /**
     * 校验外部回调传入的 provider/amount/currency 与数据库权威交易记录一致。
     *
     * @param array<string,mixed> $row
     */
    private static function assertTransactionMatches(
        array $row,
        ?string $expectedProvider,
        ?int $expectedAmountCents,
        ?string $expectedCurrency,
        string $providerTradeNo
    ): void {
        if ($expectedProvider !== null && strtolower($expectedProvider) !== strtolower((string) $row['provider'])) {
            throw new PaymentIntegrityException(self::ERR_PAYMENT_VERIFICATION_FAILED, '支付渠道与交易单不匹配', 400);
        }
        if ($expectedAmountCents !== null && $expectedAmountCents !== (int) $row['amount_cents']) {
            throw new PaymentIntegrityException(self::ERR_AMOUNT_MISMATCH, '回调金额与交易单不一致', 400);
        }
        if ($expectedCurrency !== null && strtoupper($expectedCurrency) !== strtoupper((string) $row['currency'])) {
            throw new PaymentIntegrityException(self::ERR_CURRENCY_MISMATCH, '回调币种与交易单不一致', 400);
        }
        if ($providerTradeNo !== '') {
            $existing = Db::value(
                'SELECT trade_no FROM payment_transactions WHERE provider_trade_no = ? AND trade_no <> ? LIMIT 1',
                [$providerTradeNo, (string) $row['trade_no']]
            );
            if ($existing !== null) {
                throw new PaymentIntegrityException(self::ERR_PAYMENT_VERIFICATION_FAILED, '微信交易号已关联其他支付单', 409);
            }
            if ((string) $row['status'] === 'paid' && trim((string) ($row['provider_trade_no'] ?? '')) !== ''
                && strcasecmp((string) $row['provider_trade_no'], $providerTradeNo) !== 0) {
                throw new PaymentIntegrityException(self::ERR_DUPLICATE_CALLBACK, '重复回调交易号与已确认交易不一致', 409);
            }
        }
        if ((int) $row['amount_cents'] <= 0) {
            throw new PaymentIntegrityException(self::ERR_AMOUNT_MISMATCH, '交易金额不合法', 422);
        }
        if (strtoupper((string) $row['currency']) !== 'CNY') {
            throw new PaymentIntegrityException(self::ERR_CURRENCY_MISMATCH, '不支持的支付币种', 422);
        }
    }

    private static function assertProviderTradeNoUnique(string $providerTradeNo, int $txId): void
    {
        $existing = Db::value(
            'SELECT trade_no FROM payment_transactions WHERE provider_trade_no = ? AND id <> ? LIMIT 1',
            [$providerTradeNo, $txId]
        );
        if ($existing !== null) {
            throw new PaymentIntegrityException(self::ERR_PAYMENT_VERIFICATION_FAILED, '支付交易号重复，已拒绝履约', 409);
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private static function decodePayload(array $row): array
    {
        if (empty($row['payload_json'])) {
            return [];
        }
        $decoded = json_decode((string) $row['payload_json'], true);
        if (!is_array($decoded)) {
            throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_INVALID_STATE, '支付单附加业务数据损坏', 422);
        }
        return $decoded;
    }

    /**
     * 锁定并严格核验业务订单，失败绝不返回成功。
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private static function validateBusinessOrder(array $row, array $extra): array
    {
        $bizType = (string) $row['biz_type'];
        $bizId = (int) $row['biz_id'];
        $txUserId = (int) $row['user_id'];
        $amount = (int) $row['amount_cents'];

        if (!in_array($bizType, self::SUPPORTED_BIZ_TYPES, true)) {
            throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_INVALID_STATE, '不支持的支付业务类型', 422);
        }
        if ($bizType !== 'storage_plan' && $bizId <= 0) {
            throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISSING, '关联业务订单编号无效', 422);
        }

        if ($bizType === 'ai_order') {
            $order = Db::fetch('SELECT * FROM ai_orders WHERE id = ? LIMIT 1 FOR UPDATE', [$bizId]);
            if ($order === null) {
                throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISSING, '关联 AI 订单不存在，已拒绝履约');
            }
            if ((int) $order['user_id'] !== $txUserId) {
                throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISMATCH, 'AI 订单所属用户与交易不一致');
            }
            if ((int) $order['price_cents'] !== $amount) {
                throw new PaymentIntegrityException(self::ERR_AMOUNT_MISMATCH, 'AI 订单金额与交易金额不一致');
            }
            // 已履约订单重复回调：只在 task_id 与 payment_ref 均匹配时视为幂等。
            if ((string) $order['status'] === 'paid' && (int) $order['task_id'] > 0
                && (string) $order['payment_ref'] === (string) $row['trade_no']) {
                return ['type' => 'ai_order', 'order' => $order, 'already_fulfilled' => true];
            }
            if ((string) $order['status'] !== 'pending' || (int) $order['task_id'] > 0) {
                throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_INVALID_STATE, 'AI 订单状态不允许履约');
            }
            $service = AiService::findBySlug((string) $order['service_slug']);
            if ($service === null || (int) ($service['enabled'] ?? 0) !== 1) {
                throw new PaymentIntegrityException(self::ERR_SERVICE_CONFIGURATION_MISSING, 'AI 服务不存在或已停用，已拒绝履约');
            }
            $input = json_decode((string) $order['input_json'], true);
            if (!is_array($input) || $input === []) {
                throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_INVALID_STATE, 'AI 订单输入数据损坏，已拒绝履约');
            }
            return ['type' => 'ai_order', 'order' => $order, 'service' => $service, 'input' => $input, 'already_fulfilled' => false];
        }

        if ($bizType === 'storage_plan') {
            $ownerType = (string) ($extra['owner_type'] ?? '');
            $ownerId = (int) ($extra['owner_id'] ?? 0);
            $planSlug = (string) ($extra['plan_slug'] ?? '');
            if (!in_array($ownerType, ['user', 'family'], true) || $ownerId <= 0 || $planSlug === '') {
                throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_INVALID_STATE, '存储套餐订单参数不完整');
            }
            if ($ownerType === 'user') {
                if ($ownerId !== $txUserId || (int) ($row['family_id'] ?? 0) > 0) {
                    throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISMATCH, '存储套餐归属用户与交易不一致');
                }
            } else {
                if ((int) ($row['family_id'] ?? 0) !== $ownerId) {
                    throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISMATCH, '存储套餐归属家族与交易不一致');
                }
                $family = Db::fetch('SELECT id, status FROM families WHERE id = ? LIMIT 1', [$ownerId]);
                if ($family === null || (string) $family['status'] !== 'active'
                    || !Policy::can('family.manage', ['family_id' => $ownerId, 'family' => $family], ['id' => $txUserId])) {
                    throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISMATCH, '交易用户无权为该家族空间履约');
                }
            }
            $plan = StorageQuotaService::plans()[$planSlug] ?? null;
            if (!is_array($plan) || (int) ($plan['price_cents'] ?? 0) <= 0) {
                throw new PaymentIntegrityException(self::ERR_SERVICE_CONFIGURATION_MISSING, '存储套餐配置不存在或不可购买');
            }
            if ((int) $plan['price_cents'] !== $amount) {
                throw new PaymentIntegrityException(self::ERR_AMOUNT_MISMATCH, '存储套餐价格与交易金额不一致');
            }
            return ['type' => 'storage_plan', 'owner_type' => $ownerType, 'owner_id' => $ownerId, 'plan_slug' => $planSlug];
        }

        $serviceRequest = Db::fetch('SELECT * FROM service_requests WHERE id = ? LIMIT 1 FOR UPDATE', [$bizId]);
        if ($serviceRequest === null) {
            throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISSING, '关联服务申请不存在，已拒绝履约');
        }
        if ((int) $serviceRequest['user_id'] !== $txUserId) {
            throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_MISMATCH, '服务申请所属用户与交易不一致');
        }
        if ((int) ($serviceRequest['quoted_price_cents'] ?? 0) !== $amount) {
            throw new PaymentIntegrityException(self::ERR_AMOUNT_MISMATCH, '服务申请报价与交易金额不一致');
        }
        if ((string) $serviceRequest['status'] !== 'new') {
            throw new PaymentIntegrityException(self::ERR_BUSINESS_ORDER_INVALID_STATE, '服务申请状态不允许履约');
        }
        return ['type' => 'service_request', 'request' => $serviceRequest];
    }

    /**
     * 执行业务履约；所有运行异常统一包装为 PaymentFulfillmentFailure。
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $extra
     * @param array<string,mixed> $validated
     */
    private static function performFulfillment(
        array $row,
        array $extra,
        array $validated,
        string $now,
        string $tradeNo,
        bool $isRetry = false
    ): ?int {
        $createdAiJobId = null;
        try {
            if ($validated['type'] === 'ai_order') {
                if (!empty($validated['already_fulfilled'])) {
                    return null;
                }
                $order = $validated['order'];
                $jobId = AiJob::create(
                    (int) $order['memorial_id'],
                    (int) $order['user_id'],
                    (string) $order['service_slug'],
                    $validated['input'],
                    (int) $order['price_cents']
                );
                $updated = Db::update('ai_orders', [
                    'status' => 'paid',
                    'task_id' => $jobId,
                    'payment_ref' => $tradeNo,
                    'paid_at' => $now,
                ], "id = ? AND status = 'pending' AND task_id IS NULL", [(int) $order['id']]);
                if ($updated !== 1) {
                    throw new \RuntimeException('AI 订单条件更新失败，已回滚任务创建');
                }
                $createdAiJobId = $jobId;
            } elseif ($validated['type'] === 'storage_plan') {
                StorageQuotaService::applyPlan(
                    (string) $validated['owner_type'],
                    (int) $validated['owner_id'],
                    (string) $validated['plan_slug']
                );
            } elseif ($validated['type'] === 'service_request') {
                $updated = Db::update('service_requests', [
                    'status' => 'closed',
                    'handled_at' => $now,
                ], "id = ? AND status = 'new'", [(int) $validated['request']['id']]);
                if ($updated !== 1) {
                    throw new \RuntimeException('服务申请条件更新失败');
                }
            }
        } catch (\Throwable $e) {
            if ($e instanceof PaymentIntegrityException || $e instanceof HttpException) {
                throw $e;
            }
            throw new PaymentFulfillmentFailure('业务履约执行失败：' . $e->getMessage(), $e);
        }
        return $createdAiJobId;
    }

    /** 事务提交后才触发外部 AI 执行；执行失败不回滚已支付账单，可在任务页重试。 */
    private static function dispatchSyncAiJob(?int $jobId): void
    {
        if ($jobId !== null && $jobId > 0 && (bool) config('ai.sync', true)) {
            try {
                AiStudioService::process($jobId);
            } catch (\Throwable) {
                // AI 执行失败不回滚已支付账单，可在任务页重试
            }
        }
    }

    private static function recordValidationFailure(string $tradeNo, string $errorCode, string $message): void
    {
        try {
            $row = Db::fetch('SELECT * FROM payment_transactions WHERE trade_no = ? LIMIT 1', [$tradeNo]);
            if ($row === null || (string) $row['status'] !== 'pending') {
                return;
            }
            Db::update('payment_transactions', [
                'fulfillment_status' => self::FULFILLMENT_FAILED,
                'fulfillment_error_code' => mb_substr($errorCode, 0, 64),
                'fulfillment_error' => mb_substr($message, 0, 500),
                'fulfillment_attempts' => (int) ($row['fulfillment_attempts'] ?? 0) + 1,
            ], "id = ? AND status = 'pending'", [(int) $row['id']]);
            Audit::log('payment.fulfillment_validation_failed', 'payment_transaction', (int) $row['id'], [
                'trade_no' => $tradeNo,
                'error_code' => $errorCode,
                'error' => mb_substr($message, 0, 200),
            ], (int) $row['user_id']);
        } catch (\Throwable) {
            // 审计/失败状态记录不得覆盖原始校验异常
        }
    }

    /**
     * @param array<string,mixed> $notifyPayload
     * @return array<string,mixed>
     */
    private static function recordRecoveryRequired(
        string $tradeNo,
        string $providerTradeNo,
        array $notifyPayload,
        string $errorCode,
        string $message
    ): array {
        $now = date('Y-m-d H:i:s');
        $row = Db::transaction(static function () use ($tradeNo, $providerTradeNo, $notifyPayload, $errorCode, $message, $now): array {
            $row = self::lockTransaction($tradeNo);
            if ((string) $row['status'] !== 'pending') {
                return $row;
            }
            $resolved = $providerTradeNo !== '' ? mb_substr($providerTradeNo, 0, 128) : ('SIM-' . $tradeNo);
            $existing = Db::value(
                'SELECT trade_no FROM payment_transactions WHERE provider_trade_no = ? AND id <> ? LIMIT 1',
                [$resolved, (int) $row['id']]
            );
            if ($existing !== null) {
                return $row;
            }
            Db::update('payment_transactions', [
                'status' => 'paid',
                'provider_trade_no' => $resolved,
                'paid_at' => $now,
                'fulfillment_status' => self::FULFILLMENT_RECOVERY_REQUIRED,
                'fulfillment_error_code' => mb_substr($errorCode, 0, 64),
                'fulfillment_error' => mb_substr($message, 0, 500),
                'fulfillment_attempts' => (int) ($row['fulfillment_attempts'] ?? 0) + 1,
                'fulfilled_at' => null,
            ], "id = ? AND status = 'pending'", [(int) $row['id']]);
            Audit::log('payment.fulfillment_recovery_required', 'payment_transaction', (int) $row['id'], [
                'trade_no' => $tradeNo,
                'error_code' => $errorCode,
                'error' => mb_substr($message, 0, 200),
                'notify_keys' => array_keys($notifyPayload),
            ], (int) $row['user_id']);
            return Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [(int) $row['id']]) ?? $row;
        });
        return $row;
    }

    /** @return array<string,mixed> */
    private static function recordRecoveryFailed(string $tradeNo, string $errorCode, string $message): array
    {
        return Db::transaction(static function () use ($tradeNo, $errorCode, $message): array {
            $row = self::lockTransaction($tradeNo);
            if ((string) $row['status'] !== 'paid') {
                return $row;
            }
            Db::update('payment_transactions', [
                'fulfillment_status' => self::FULFILLMENT_RECOVERY_REQUIRED,
                'fulfillment_error_code' => mb_substr($errorCode, 0, 64),
                'fulfillment_error' => mb_substr($message, 0, 500),
                'fulfillment_attempts' => (int) ($row['fulfillment_attempts'] ?? 0) + 1,
                'fulfilled_at' => null,
            ], "id = ? AND status = 'paid'", [(int) $row['id']]);
            Audit::log('payment.fulfillment_recovery_failed', 'payment_transaction', (int) $row['id'], [
                'trade_no' => $tradeNo,
                'error_code' => $errorCode,
                'error' => mb_substr($message, 0, 200),
            ]);
            return Db::fetch('SELECT * FROM payment_transactions WHERE id = ? LIMIT 1', [(int) $row['id']]) ?? $row;
        });
    }
}
