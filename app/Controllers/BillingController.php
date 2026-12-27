<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\QrCode;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\AiOrder;
use App\Services\FamilyService;
use App\Services\PaymentGatewayService;
use App\Services\StorageQuotaService;
use App\Services\WechatPayService;

final class BillingController
{
    public function index(Request $request): Response
    {
        self::assertCommerceAvailable();
        $user = Auth::user();
        $userId = (int) ($user['id'] ?? 0);
        $families = FamilyService::forUser($user);
        $familyQuotas = [];
        foreach ($families as $fam) {
            $familyQuotas[(int) $fam['id']] = StorageQuotaService::getQuota('family', (int) $fam['id']);
        }

        return View::render('billing/index', [
            'title' => '存储配额与账单中心 · 云叙台',
            'userQuota' => StorageQuotaService::getQuota('user', $userId),
            'families' => $families,
            'familyQuotas' => $familyQuotas,
            'plans' => StorageQuotaService::plans(),
            'transactions' => PaymentGatewayService::forUser($userId),
            'paymentDriver' => (string) config('payment.driver', 'demo'),
            'commerceEnabled' => (bool) config('payment.commerce_enabled', true),
            'noindex' => true,
        ]);
    }

    public function checkout(Request $request): Response
    {
        self::assertCommerceAvailable();
        Csrf::verify($request);
        $user = Auth::user();
        $userId = (int) ($user['id'] ?? 0);
        $bizType = (string) $request->input('biz_type', 'storage_plan');
        $provider = (string) $request->input('provider', (string) config('payment.driver', 'demo'));

        if ($bizType === 'ai_order') {
            $orderId = $request->int('order_id');
            $order = AiOrder::find($orderId);
            if ($order === null || (int) $order['user_id'] !== $userId || (string) $order['status'] !== 'pending') {
                throw new HttpException(404, '待支付 AI 订单不存在');
            }
            $amountCents = (int) $order['price_cents'];
            if ($amountCents <= 0) {
                throw new HttpException(422, 'AI 订单金额不合法，请联系管理员核价后重试');
            }
            $tx = PaymentGatewayService::createTransaction(
                $user,
                'ai_order',
                $orderId,
                $amountCents,
                $provider,
                null,
                (int) $order['memorial_id']
            );
            return Response::redirect('/billing/pay/' . (string) $tx['trade_no']);
        }

        // 人工服务书面报价支付：金额只能取后台报价，禁止客户端传入金额。
        if ($bizType === 'service_request') {
            $requestId = $request->int('request_id');
            $serviceRequest = $requestId > 0
                ? Db::fetch('SELECT * FROM service_requests WHERE id = ? LIMIT 1', [$requestId])
                : null;
            if ($serviceRequest === null || (int) ($serviceRequest['user_id'] ?? 0) !== $userId) {
                throw new HttpException(404, '服务申请不存在');
            }
            if ((string) $serviceRequest['status'] !== 'new') {
                throw new HttpException(409, '该服务申请已关闭或不可支付');
            }
            $amountCents = (int) ($serviceRequest['quoted_price_cents'] ?? 0);
            if ($amountCents <= 0) {
                throw new HttpException(422, '该服务申请尚未生成书面报价');
            }

            $existing = Db::fetch(
                "SELECT trade_no, status FROM payment_transactions
                 WHERE biz_type = 'service_request' AND biz_id = ? AND user_id = ? AND status IN ('pending','paid')
                 ORDER BY id DESC LIMIT 1",
                [$requestId, $userId]
            );
            if ($existing !== null && (string) $existing['status'] === 'paid') {
                throw new HttpException(409, '该服务申请已完成支付');
            }
            if ($existing !== null && (string) $existing['status'] === 'pending') {
                return Response::redirect('/billing/pay/' . (string) $existing['trade_no']);
            }

            $tx = PaymentGatewayService::createTransaction(
                $user,
                'service_request',
                $requestId,
                $amountCents,
                $provider,
                null,
                isset($serviceRequest['memorial_id']) ? (int) $serviceRequest['memorial_id'] : null,
                ['service_type' => (string) $serviceRequest['service_type']]
            );
            return Response::redirect('/billing/pay/' . (string) $tx['trade_no']);
        }

        // 存储扩容套餐购买
        $planSlug = (string) $request->input('plan_slug', 'family_plus');
        $plans = StorageQuotaService::plans();
        if (!isset($plans[$planSlug]) || (int) ($plans[$planSlug]['price_cents'] ?? 0) <= 0) {
            throw new HttpException(422, '请选择有效的付费扩容套餐');
        }
        $ownerType = (string) $request->input('owner_type', 'user') === 'family' ? 'family' : 'user';
        $ownerId = $ownerType === 'family' ? $request->int('family_id') : $userId;
        if ($ownerType === 'family') {
            $family = FamilyService::find($ownerId);
            if ($family === null || !Policy::can('family.manage', ['family_id' => $ownerId, 'family' => $family], $user)) {
                throw new HttpException(403, '仅家族管理员可为家族空间购买扩容');
            }
        }

        $tx = PaymentGatewayService::createTransaction(
            $user,
            'storage_plan',
            0,
            (int) $plans[$planSlug]['price_cents'],
            $provider,
            $ownerType === 'family' ? $ownerId : null,
            null,
            ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'plan_slug' => $planSlug]
        );
        return Response::redirect('/billing/pay/' . (string) $tx['trade_no']);
    }

    public function pay(Request $request, string $tradeNo): Response
    {
        self::assertCommerceAvailable();
        $user = Auth::user();
        $tx = PaymentGatewayService::findByTradeNo($tradeNo);
        if ($tx === null || (int) $tx['user_id'] !== (int) ($user['id'] ?? 0)) {
            throw new HttpException(404, '交易单不存在');
        }
        $codeUrl = (string) $tx['provider'] === 'wechat' ? WechatPayService::extractNotifyCodeUrl($tx) : '';
        $wechatQrSvg = null;
        if ($codeUrl !== '' && (string) $tx['status'] === 'pending') {
            try {
                $wechatQrSvg = QrCode::svg($codeUrl, 4, '#111111', '#ffffff');
            } catch (\Throwable) {
                $wechatQrSvg = null;
            }
        }
        return View::render('billing/checkout', [
            'title' => '收银台 · ' . (string) $tx['trade_no'],
            'tx' => $tx,
            'isDemoAllowed' => (string) config('payment.driver', 'demo') === 'demo' && !self::isProductionLike(),
            'wechatQrSvg' => $wechatQrSvg,
            'noindex' => true,
        ]);
    }

    public function confirmDemo(Request $request, string $tradeNo): Response
    {
        self::assertCommerceAvailable();
        Csrf::verify($request);
        $user = Auth::user();
        $tx = PaymentGatewayService::findByTradeNo($tradeNo);
        if ($tx === null || (int) $tx['user_id'] !== (int) ($user['id'] ?? 0)) {
            throw new HttpException(404, '交易单不存在');
        }
        if ((string) $tx['provider'] !== 'demo') {
            throw new HttpException(403, '仅演示支付交易允许使用模拟支付确认');
        }
        if ((string) config('payment.driver', 'demo') !== 'demo' || self::isProductionLike()) {
            throw new HttpException(403, '生产环境禁止使用模拟支付确认');
        }
        $paid = PaymentGatewayService::markPaid(
            $tradeNo,
            'DEMO-' . bin2hex(random_bytes(4)),
            ['source' => 'demo_checkout'],
            'demo',
            (int) $tx['amount_cents'],
            (string) $tx['currency']
        );
        $fulfillmentStatus = (string) ($paid['fulfillment_status'] ?? PaymentGatewayService::FULFILLMENT_FULFILLED);
        if ($fulfillmentStatus === PaymentGatewayService::FULFILLMENT_RECOVERY_REQUIRED
            || $fulfillmentStatus === PaymentGatewayService::FULFILLMENT_FAILED) {
            Flash::error('支付已完成，但权益履约暂未完成，系统已登记待人工核验恢复，请勿重复支付。');
        } else {
            Flash::success('模拟支付已完成，相应权益与存储配额已即时生效。');
        }
        return Response::redirect('/billing');
    }

    /** 微信支付 / 支付宝异步回调核销端点（带签名校验）。 */
    public function notify(Request $request, string $provider): Response
    {
        if ($provider === 'wechat') {
            return $this->notifyWechat($request);
        }
        self::assertCommerceAvailable();
        if ($provider !== 'demo' || self::isProductionLike()) {
            // v3.1 U4：仅演示支付对外开放；真实渠道未接入时不得接受任何回调（生产环境关闭）。
            return Response::json(['error' => 'unsupported_provider'], 404);
        }
        $rawBody = @file_get_contents('php://input');
        $raw = (is_string($rawBody) && $rawBody !== '') ? $rawBody : (string) json_encode($request->post, JSON_UNESCAPED_UNICODE);
        $sig = (string) ($request->header('X-Payment-Signature') ?? ($request->post['signature'] ?? ''));
        if (!PaymentGatewayService::verifyWebhookSignature($provider, $raw, $sig)) {
            return Response::json(['error' => 'invalid_signature'], 403);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = $request->post;
        }
        $tradeNo = trim((string) ($data['trade_no'] ?? ''));
        if ($tradeNo === '') {
            return Response::json(['error' => 'missing_trade_no'], 422);
        }
        $providerTradeNo = trim((string) ($data['provider_trade_no'] ?? ''));
        $tx = PaymentGatewayService::markPaid($tradeNo, $providerTradeNo, $data, 'demo');
        return Response::json(['ok' => true, 'trade_no' => $tx['trade_no'], 'status' => $tx['status']]);
    }

    private function notifyWechat(Request $request): Response
    {
        try {
            $rawBody = (string) file_get_contents('php://input');
            $headers = [
                'wechatpay-signature' => (string) ($request->header('Wechatpay-Signature') ?? ''),
                'wechatpay-timestamp' => (string) ($request->header('Wechatpay-Timestamp') ?? ''),
                'wechatpay-nonce' => (string) ($request->header('Wechatpay-Nonce') ?? ''),
                'wechatpay-serial' => (string) ($request->header('Wechatpay-Serial') ?? ''),
            ];
            $transaction = WechatPayService::verifyAndDecryptNotify($headers, $rawBody);
            if ((string) ($transaction['trade_state'] ?? '') !== 'SUCCESS') {
                \App\Core\Audit::log('payment.wechat.notify_ignored', 'payment_transaction', null, [
                    'trade_state' => mb_substr((string) ($transaction['trade_state'] ?? 'unknown'), 0, 32),
                    'out_trade_no' => mb_substr(trim((string) ($transaction['out_trade_no'] ?? '')), 0, 64),
                ]);
                return Response::json(['code' => 'SUCCESS', 'message' => '已忽略非成功状态'], 200);
            }
            $tradeNo = trim((string) ($transaction['out_trade_no'] ?? ''));
            $providerTradeNo = trim((string) ($transaction['transaction_id'] ?? ''));
            if ($tradeNo === '') {
                throw new HttpException(400, '微信支付回调缺少商户订单号');
            }
            if ($providerTradeNo === '') {
                throw new HttpException(400, '微信支付回调缺少微信交易号');
            }
            $tx = PaymentGatewayService::findByTradeNo($tradeNo);
            if ($tx === null) {
                throw new HttpException(404, '交易单不存在');
            }
            if ((string) $tx['provider'] !== 'wechat') {
                throw new HttpException(400, '交易单支付渠道不匹配');
            }
            $paidTotalRaw = $transaction['amount']['total'] ?? null;
            if (!is_int($paidTotalRaw) || $paidTotalRaw <= 0) {
                throw new HttpException(400, '微信支付回调金额不合法');
            }
            $currency = strtoupper(trim((string) ($transaction['amount']['currency'] ?? '')));
            if ($currency === '') {
                throw new HttpException(400, '微信支付回调缺少币种');
            }
            // 金额与币种先做结构校验，随后在 markPaid 的事务锁内与交易单权威比对；
            // 任何不一致都会拒绝确认 PAID，并把失败原因记录在该交易履约状态上。
            $paid = PaymentGatewayService::markPaid($tradeNo, $providerTradeNo, [
                'source' => 'wechat_notify',
                'notification_id' => (string) ($transaction['transaction_id'] ?? ''),
                'trade_state' => 'SUCCESS',
            ], 'wechat', $paidTotalRaw, $currency);
            if ((string) ($paid['status'] ?? '') !== 'paid') {
                throw new HttpException(500, '支付交易确认状态异常');
            }
            if ((string) ($paid['fulfillment_status'] ?? '') === PaymentGatewayService::FULFILLMENT_RECOVERY_REQUIRED) {
                return Response::json(['code' => 'SUCCESS', 'message' => '已收款，履约待人工恢复'], 200);
            }
            return Response::json(['code' => 'SUCCESS', 'message' => '成功'], 200);
        } catch (HttpException $e) {
            return Response::json(['code' => 'FAIL', 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable) {
            return Response::json(['code' => 'FAIL', 'message' => '处理失败'], 500);
        }
    }

    private static function assertCommerceAvailable(): void
    {
        if (!(bool) config('payment.commerce_enabled', true)) {
            throw new HttpException(503, '当前环境未启用在线商业化支付入口；基础纪念与家族记忆功能永久免费且不受影响。');
        }
    }

    private static function isProductionLike(): bool
    {
        return (string) config('app.env', '') === 'production' || !(bool) config('app.debug', false);
    }
}
