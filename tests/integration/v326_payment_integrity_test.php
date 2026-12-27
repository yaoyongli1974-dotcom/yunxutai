<?php
declare(strict_types=1);

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Settings;
use App\Models\AiJob;
use App\Models\AiOrder;
use App\Models\AiService;
use App\Models\Memorial;
use App\Models\ServiceRequest;
use App\Services\FamilyService;
use App\Services\PaymentGatewayService;
use App\Services\PaymentIntegrityException;
use App\Services\StorageQuotaService;
use App\Services\WechatPayService;

/**
 * v3.2.6 支付交易一致性、订单履约安全、回调完整性与异常恢复测试。
 *
 * 所有用例仅操作隔离测试数据库，使用测试 RSA/AES 凭据，不访问真实微信支付接口。
 */

register_shutdown_function(static function (): void {
    foreach (['trg_v326_fail_ai_jobs', 'trg_v326_fail_payment_update'] as $trigger) {
        try {
            Db::query('DROP TRIGGER IF EXISTS ' . $trigger);
        } catch (\Throwable) {
        }
    }
});

function v326_expect_integrity(callable $fn, string $code, string $label): void
{
    try {
        $fn();
    } catch (PaymentIntegrityException $e) {
        check($e->errorCode === $code, $label . '：错误码应为 ' . $code . '，实际 ' . $e->errorCode);
        return;
    } catch (\Throwable $e) {
        check(false, $label . '：应抛 PaymentIntegrityException，实际 ' . $e::class . '：' . $e->getMessage());
        return;
    }
    check(false, $label . '：未抛出异常');
}

function v326_expect_http(callable $fn, int $status, string $label): void
{
    try {
        $fn();
    } catch (HttpException $e) {
        check($e->getStatusCode() === $status, $label . '：HTTP 状态应为 ' . $status . '，实际 ' . $e->getStatusCode());
        return;
    } catch (\Throwable $e) {
        check(false, $label . '：应抛 HttpException，实际 ' . $e::class . '：' . $e->getMessage());
        return;
    }
    check(false, $label . '：未抛出异常');
}

/** @return array{0:int,1:array<string,mixed>,2:int} */
function v326_create_ai_order(array $user, string $slug = 'life_article', ?array $input = null): array
{
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    check(is_array($memorial), 'v326 测试基础纪念馆缺失');
    $service = AiService::findBySlug($slug);
    check(is_array($service), 'v326 测试 AI 服务缺失：' . $slug);
    $payload = $input ?? ['title' => 'v326 测试订单', 'note' => bin2hex(random_bytes(4))];
    $orderId = AiOrder::create(
        (int) $memorial['id'],
        (int) $user['id'],
        $service,
        $payload,
        'v326_' . bin2hex(random_bytes(8))
    );
    $row = AiOrder::find($orderId);
    check(is_array($row), 'v326 创建 AI 订单失败');
    return [$orderId, $row, (int) $service['price_cents']];
}

/** @return array<string,mixed> */
function v326_storage_tx(array $user, string $plan = 'family_plus', int $amount = 6800, ?int $familyId = null): array
{
    $payload = [
        'owner_type' => $familyId !== null ? 'family' : 'user',
        'owner_id' => $familyId ?? (int) $user['id'],
        'plan_slug' => $plan,
    ];
    return PaymentGatewayService::createTransaction(
        $user,
        'storage_plan',
        0,
        $amount,
        'demo',
        $familyId,
        null,
        $payload
    );
}

/** @return array<string,mixed> */
function v326_quota_row(string $ownerType, int $ownerId): array
{
    $row = Db::fetch(
        'SELECT * FROM storage_quotas WHERE owner_type = ? AND owner_id = ? LIMIT 1',
        [$ownerType, $ownerId]
    );
    check(is_array($row), 'v326 配额行不存在：' . $ownerType . '#' . $ownerId);
    return $row;
}

function v326_create_trigger(string $name, string $table, string $event, string $message): void
{
    Db::query('DROP TRIGGER IF EXISTS ' . $name);
    $safe = str_replace("'", "''", $message);
    Db::query("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$safe}'");
}

function v326_drop_trigger(string $name): void
{
    try {
        Db::query('DROP TRIGGER IF EXISTS ' . $name);
    } catch (\Throwable) {
    }
}

/** @return array{key: OpenSSLAsymmetricKey, private: string, public: string} */
function v326_platform_keypair(): array
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === false) {
        throw new RuntimeException('无法生成测试 RSA 密钥');
    }
    $private = '';
    if (!openssl_pkey_export($key, $private)) {
        throw new RuntimeException('无法导出测试 RSA 私钥');
    }
    $details = openssl_pkey_get_details($key);
    if (!is_array($details) || !isset($details['key'])) {
        throw new RuntimeException('无法读取测试 RSA 公钥');
    }
    return ['key' => $key, 'private' => $private, 'public' => (string) $details['key']];
}

/**
 * @param array{key: OpenSSLAsymmetricKey, private: string, public: string} $keypair
 * @param array<string,mixed> $transaction
 * @param array<string,mixed> $opts
 * @return array{body: string, headers: array<string,string>}
 */
function v326_wechat_notify(array $keypair, string $apiV3Key, array $transaction, array $opts = []): array
{
    $tx = array_merge([
        'appid' => 'wx_test_appid',
        'mchid' => '1900000109',
        'out_trade_no' => 'MISSING',
        'transaction_id' => 'WX' . bin2hex(random_bytes(6)),
        'trade_state' => 'SUCCESS',
        'amount' => ['total' => 6800, 'currency' => 'CNY'],
    ], $transaction);
    $txJson = json_encode($tx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($txJson === false) {
        throw new RuntimeException('测试回调交易 JSON 编码失败');
    }
    $nonce12 = substr(bin2hex(random_bytes(8)), 0, 12);
    $associated = 'transaction';
    $tag = '';
    $cipher = openssl_encrypt($txJson, 'aes-256-gcm', $apiV3Key, OPENSSL_RAW_DATA, $nonce12, $tag, $associated);
    if ($cipher === false) {
        throw new RuntimeException('测试回调 AES 加密失败');
    }
    $packed = $cipher . $tag;
    if (!empty($opts['tamper_cipher'])) {
        $packed = random_bytes(max(32, strlen($packed)));
    }
    $body = json_encode([
        'id' => 'evt_' . bin2hex(random_bytes(6)),
        'event_type' => 'TRANSACTION.SUCCESS',
        'resource_type' => 'encrypt-resource',
        'resource' => [
            'algorithm' => 'AEAD_AES_256_GCM',
            'ciphertext' => base64_encode($packed),
            'nonce' => $nonce12,
            'associated_data' => $associated,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        throw new RuntimeException('测试回调请求体编码失败');
    }
    $ts = (string) ($opts['timestamp'] ?? time());
    $headerNonce = (string) ($opts['header_nonce'] ?? bin2hex(random_bytes(8)));
    $signature = '';
    openssl_sign($ts . "\n" . $headerNonce . "\n" . $body . "\n", $signature, $keypair['key'], OPENSSL_ALGO_SHA256);
    $signatureB64 = base64_encode($signature);
    if (!empty($opts['tamper_signature'])) {
        $signatureB64 = base64_encode(random_bytes(max(32, strlen($signature))));
    }
    $headers = [
        'Wechatpay-Signature' => $signatureB64,
        'Wechatpay-Timestamp' => $ts,
        'Wechatpay-Nonce' => $headerNonce,
        'Wechatpay-Serial' => (string) ($opts['serial'] ?? 'PLAT326'),
    ];
    return ['body' => $body, 'headers' => $headers];
}

/**
 * @param array<string,string> $headers
 * @return array{status: int, body: string}
 */
function v326_curl_raw(string $method, string $url, string $body, array $headers = []): array
{
    $cmd = [
        'curl', '-sS', '--max-time', '25', '-X', $method,
        '-o', '-', '-w', "\n__STATUS__%{http_code}",
        '-H', 'Content-Type: application/json',
    ];
    foreach ($headers as $name => $value) {
        $cmd[] = '-H';
        $cmd[] = $name . ': ' . $value;
    }
    $cmd[] = '--data-binary';
    $cmd[] = $body;
    $cmd[] = $url;
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        throw new RuntimeException('无法启动 curl');
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($p);
    if ($exit !== 0) {
        throw new RuntimeException('curl 执行失败（exit=' . $exit . '）：' . trim($err));
    }
    $pos = strrpos($out, "\n__STATUS__");
    if ($pos === false) {
        throw new RuntimeException('curl 响应缺少状态标记');
    }
    $payload = substr($out, 0, $pos);
    $status = (int) substr($out, $pos + strlen("\n__STATUS__"));
    return ['status' => $status, 'body' => $payload];
}

/** @return array{proc: resource, pipes: array<int, resource>} */
function v326_start_helper(array $args): array
{
    $cmd = array_merge(['php', BASE_PATH . '/tests/concurrency/payment-fulfillment.php'], $args);
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        throw new RuntimeException('无法启动并发测试子进程');
    }
    return ['proc' => $p, 'pipes' => $pipes];
}

/** @return array{exit:int, raw:string, err:string, json:?array<string,mixed>} */
function v326_wait_helper(array $handle): array
{
    $raw = (string) stream_get_contents($handle['pipes'][1]);
    $err = (string) stream_get_contents($handle['pipes'][2]);
    fclose($handle['pipes'][1]);
    fclose($handle['pipes'][2]);
    $exit = proc_close($handle['proc']);
    $decoded = json_decode(trim($raw), true);
    return ['exit' => $exit, 'raw' => $raw, 'err' => $err, 'json' => is_array($decoded) ? $decoded : null];
}

/** @return array{0:array{exit:int,raw:string,err:string,json:?array<string,mixed>},1:array{exit:int,raw:string,err:string,json:?array<string,mixed>}} */
function v326_run_concurrent_mark_paid(string $tradeNo, string $providerTradeNo, int $amount = 6800): array
{
    $lock = v326_start_helper(['hold-lock', $tradeNo, '900']);
    usleep(250000);
    $h1 = v326_start_helper(['markPaid', $tradeNo, $providerTradeNo, 'demo', (string) $amount, 'CNY']);
    $h2 = v326_start_helper(['markPaid', $tradeNo, $providerTradeNo, 'demo', (string) $amount, 'CNY']);
    $r1 = v326_wait_helper($h1);
    $r2 = v326_wait_helper($h2);
    $rl = v326_wait_helper($lock);
    check($rl['exit'] === 0 && ($rl['json']['ok'] ?? false) === true, '并发锁辅助进程失败：' . $rl['raw'] . $rl['err']);
    return [$r1, $r2];
}

/** @return array<string,mixed> 直接插入一条 wechat 渠道 pending 交易（避免触发真实下单网络请求） */
function v326_insert_wechat_tx(array $user, int $amount = 6800): array
{
    $tradeNo = 'YXTWX' . date('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
    Db::insert('payment_transactions', [
        'trade_no' => $tradeNo,
        'user_id' => (int) $user['id'],
        'family_id' => null,
        'memorial_id' => null,
        'biz_type' => 'storage_plan',
        'biz_id' => 0,
        'provider' => 'wechat',
        'amount_cents' => $amount,
        'currency' => 'CNY',
        'status' => 'pending',
        'fulfillment_status' => 'pending',
        'pay_url' => '/billing/pay/' . $tradeNo,
        'payload_json' => json_encode([
            'owner_type' => 'user',
            'owner_id' => (int) $user['id'],
            'plan_slug' => 'family_plus',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $row = PaymentGatewayService::findByTradeNo($tradeNo);
    check(is_array($row), 'v326 插入 wechat 测试交易失败');
    return $row;
}

test('v3.2.6 PAY-001/002/009/010 支付交易一致性、幂等与并发只履约一次', static function (): void {
    $oldSync = $GLOBALS['config']['ai']['sync'] ?? true;
    $GLOBALS['config']['ai']['sync'] = false;
    try {
        // PAY-001 正常支付
        $user = make_family_user('pay001');
        $before = StorageQuotaService::getQuota('user', (int) $user['id']);
        check(($before['plan_slug'] ?? '') === 'free', 'PAY-001 初始套餐应为 free');
        $tx = v326_storage_tx($user);
        $paid = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'V326-PAY-001', ['source' => 'v326_test'], 'demo', 6800, 'CNY');
        check((string) $paid['status'] === 'paid', 'PAY-001 交易应为 paid');
        check((string) $paid['fulfillment_status'] === 'fulfilled', 'PAY-001 履约状态应为 fulfilled');
        check((int) $paid['fulfillment_attempts'] === 1, 'PAY-001 履约尝试次数应为 1');
        check(!empty($paid['fulfilled_at']), 'PAY-001 应记录 fulfilled_at');
        $quota = StorageQuotaService::getQuota('user', (int) $user['id']);
        check(($quota['plan_slug'] ?? '') === 'family_plus', 'PAY-001 支付成功后应升级为 family_plus');
        check((int) $quota['quota_bytes'] === 5368709120, 'PAY-001 套餐额度应正确升级');
        $row1 = v326_quota_row('user', (int) $user['id']);
        $expiry = strtotime((string) $row1['expires_at']);

        // PAY-009 重复回调幂等（同一渠道交易号）
        $replay = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'V326-PAY-001', ['source' => 'v326_test'], 'demo', 6800, 'CNY');
        check((string) $replay['status'] === 'paid' && (string) $replay['fulfillment_status'] === 'fulfilled', 'PAY-009 重复回调应保持已履约');
        check((int) $replay['fulfillment_attempts'] === 1, 'PAY-009 重复回调不得重复履约或增加尝试次数');
        $row2 = v326_quota_row('user', (int) $user['id']);
        check(strtotime((string) $row2['expires_at']) === $expiry, 'PAY-009 重复回调不得重复延长套餐期限');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx['trade_no'], 'V326-OTHER-TRADE', [], 'demo', 6800, 'CNY'),
            PaymentGatewayService::ERR_DUPLICATE_CALLBACK,
            'PAY-009 已支付交易重复回调但渠道交易号不同'
        );

        // PAY-002 交易不存在
        v326_expect_http(
            static fn () => PaymentGatewayService::markPaid('V326-NOT-EXIST', 'X', [], 'demo', 6800, 'CNY'),
            404,
            'PAY-002 交易不存在'
        );

        // PAY-010 并发回调只履约一次（存储套餐到期只顺延一次）
        $user2 = make_family_user('pay010');
        $tx2 = v326_storage_tx($user2);
        [$r1, $r2] = v326_run_concurrent_mark_paid((string) $tx2['trade_no'], 'V326-PAY-010', 6800);
        foreach ([$r1, $r2] as $idx => $r) {
            check($r['exit'] === 0 && ($r['json']['ok'] ?? false) === true, 'PAY-010 并发进程 ' . ($idx + 1) . ' 失败：' . $r['raw'] . $r['err']);
            check(($r['json']['status'] ?? '') === 'paid', 'PAY-010 并发进程结果应为 paid');
            check(($r['json']['fulfillment_status'] ?? '') === 'fulfilled', 'PAY-010 并发进程结果应为 fulfilled');
            check((int) ($r['json']['attempts'] ?? 0) === 1, 'PAY-010 并发进程 attempts 应为 1');
        }
        $rowC = v326_quota_row('user', (int) $user2['id']);
        $expC = strtotime((string) $rowC['expires_at']);
        check(abs($expC - (time() + 365 * 86400)) < 2 * 86400, 'PAY-010 并发回调只应顺延一次 365 天');
        $auditCount = (int) Db::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'payment.paid' AND target_type = 'payment_transaction' AND target_id = ?", [(int) $tx2['id']]);
        check($auditCount === 1, 'PAY-010 并发回调只应写入一次 payment.paid 审计，实际 ' . $auditCount);
        $paidRow = PaymentGatewayService::findByTradeNo((string) $tx2['trade_no']);
        check((int) ($paidRow['fulfillment_attempts'] ?? 0) === 1, 'PAY-010 并发履约 attempts 应保持 1');

        // 正常服务申请履约
        $user3 = make_family_user('pay-sr');
        $requestId = ServiceRequest::create((int) $user3['id'], null, 'v326 服务申请', '13800000000', 'other', '测试');
        Db::update('service_requests', ['quoted_price_cents' => 19900], 'id = ?', [$requestId]);
        $txSr = PaymentGatewayService::createTransaction($user3, 'service_request', $requestId, 19900, 'demo', null, null, ['service_type' => 'other']);
        $paidSr = PaymentGatewayService::markPaid((string) $txSr['trade_no'], 'V326-SR-1', [], 'demo', 19900, 'CNY');
        check((string) $paidSr['status'] === 'paid' && (string) $paidSr['fulfillment_status'] === 'fulfilled', '服务申请正常支付应履约完成');
        $sr = ServiceRequest::find($requestId);
        check(is_array($sr) && (string) $sr['status'] === 'closed' && !empty($sr['handled_at']), '服务申请支付后应 closed 并记录 handled_at');
    } finally {
        $GLOBALS['config']['ai']['sync'] = $oldSync;
    }
});

test('v3.2.6 PAY-003~008 业务订单缺失、错配、金额币种与无效状态均不得虚假履约', static function (): void {
    $oldSync = $GLOBALS['config']['ai']['sync'] ?? true;
    $GLOBALS['config']['ai']['sync'] = false;
    try {
        // PAY-003 业务订单不存在
        $user3 = make_family_user('pay003');
        $tx3 = PaymentGatewayService::createTransaction($user3, 'ai_order', 999999999, 9900, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx3['trade_no'], 'V326-PAY-003', [], 'demo', 9900, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_MISSING,
            'PAY-003 业务订单不存在'
        );
        $row3 = PaymentGatewayService::findByTradeNo((string) $tx3['trade_no']);
        check(is_array($row3) && (string) $row3['status'] === 'pending', 'PAY-003 交易不得标记 paid');
        check((string) $row3['fulfillment_status'] === 'failed' && (string) $row3['fulfillment_error_code'] === PaymentGatewayService::ERR_BUSINESS_ORDER_MISSING, 'PAY-003 应记录履约校验失败原因');
        check((int) $row3['fulfillment_attempts'] === 1, 'PAY-003 应记录尝试次数 1');

        // PAY-004 用户不一致
        $userA = make_family_user('pay004a');
        $userB = make_family_user('pay004b');
        [$orderA, , $priceA] = v326_create_ai_order($userA, 'life_article');
        $tx4 = PaymentGatewayService::createTransaction($userB, 'ai_order', $orderA, $priceA, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx4['trade_no'], 'V326-PAY-004', [], 'demo', $priceA, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_MISMATCH,
            'PAY-004 订单属主与交易用户不一致'
        );
        $row4 = PaymentGatewayService::findByTradeNo((string) $tx4['trade_no']);
        check(is_array($row4) && (string) $row4['status'] === 'pending' && (string) $row4['fulfillment_error_code'] === PaymentGatewayService::ERR_BUSINESS_ORDER_MISMATCH, 'PAY-004 交易保持 pending 并记录错配');
        $orderRowA = AiOrder::find($orderA);
        check(is_array($orderRowA) && (string) $orderRowA['status'] === 'pending' && $orderRowA['task_id'] === null, 'PAY-004 不得改变订单或创建任务');

        // PAY-005 金额不一致（AI 订单与存储套餐）
        $user5 = make_family_user('pay005');
        [$order5, , $price5] = v326_create_ai_order($user5, 'life_article');
        $wrongAmount = $price5 - 100;
        $tx5 = PaymentGatewayService::createTransaction($user5, 'ai_order', $order5, $wrongAmount, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx5['trade_no'], 'V326-PAY-005', [], 'demo', $wrongAmount, 'CNY'),
            PaymentGatewayService::ERR_AMOUNT_MISMATCH,
            'PAY-005 AI 订单金额不一致'
        );
        $row5 = PaymentGatewayService::findByTradeNo((string) $tx5['trade_no']);
        check(is_array($row5) && (string) $row5['status'] === 'pending' && (string) $row5['fulfillment_error_code'] === PaymentGatewayService::ERR_AMOUNT_MISMATCH, 'PAY-005 金额错配不得标记 paid');
        $order5Row = AiOrder::find($order5);
        check(is_array($order5Row) && $order5Row['task_id'] === null, 'PAY-005 金额错配不得创建任务');
        $tx5b = v326_storage_tx($user5, 'family_plus', 6700);
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx5b['trade_no'], 'V326-PAY-005B', [], 'demo', 6700, 'CNY'),
            PaymentGatewayService::ERR_AMOUNT_MISMATCH,
            'PAY-005 存储套餐金额不一致'
        );
        check((int) StorageQuotaService::getQuota('user', (int) $user5['id'])['quota_bytes'] !== 5368709120, 'PAY-005 金额错配不得升级配额');

        // PAY-006 币种不一致
        $user6 = make_family_user('pay006');
        $tx6 = v326_storage_tx($user6);
        Db::update('payment_transactions', ['currency' => 'USD'], 'id = ?', [(int) $tx6['id']]);
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx6['trade_no'], 'V326-PAY-006', [], 'demo', 6800, 'CNY'),
            PaymentGatewayService::ERR_CURRENCY_MISMATCH,
            'PAY-006 币种不一致'
        );
        $row6 = PaymentGatewayService::findByTradeNo((string) $tx6['trade_no']);
        check(is_array($row6) && (string) $row6['status'] === 'pending', 'PAY-006 币种不一致交易保持 pending');
        check((int) StorageQuotaService::getQuota('user', (int) $user6['id'])['quota_bytes'] !== 5368709120, 'PAY-006 币种不一致不得升级配额');

        // PAY-007 订单已取消
        $user7 = make_family_user('pay007');
        [$order7, , $price7] = v326_create_ai_order($user7, 'life_article');
        Db::update('ai_orders', ['status' => 'cancelled'], 'id = ?', [$order7]);
        $tx7 = PaymentGatewayService::createTransaction($user7, 'ai_order', $order7, $price7, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx7['trade_no'], 'V326-PAY-007', [], 'demo', $price7, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_INVALID_STATE,
            'PAY-007 订单已取消'
        );
        $row7 = PaymentGatewayService::findByTradeNo((string) $tx7['trade_no']);
        check(is_array($row7) && (string) $row7['status'] === 'pending' && (string) $row7['fulfillment_status'] === 'failed', 'PAY-007 已取消订单不得履约');

        // PAY-008 服务申请状态不允许履约（非 new）
        $user8 = make_family_user('pay008');
        $requestId8 = ServiceRequest::create((int) $user8['id'], null, 'v326 非新申请', '13800000001', 'other', '测试');
        Db::update('service_requests', ['quoted_price_cents' => 19900, 'status' => 'contacted'], 'id = ?', [$requestId8]);
        $tx8 = PaymentGatewayService::createTransaction($user8, 'service_request', $requestId8, 19900, 'demo', null, null, ['service_type' => 'other']);
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx8['trade_no'], 'V326-PAY-008', [], 'demo', 19900, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_INVALID_STATE,
            'PAY-008 服务申请已非 new'
        );
        $sr8 = ServiceRequest::find($requestId8);
        check(is_array($sr8) && (string) $sr8['status'] === 'contacted', 'PAY-008 不得错误修改服务申请状态');
    } finally {
        $GLOBALS['config']['ai']['sync'] = $oldSync;
    }
});

test('v3.2.6 AI-001~007 AI 服务订单履约、幂等、失败回滚与恢复', static function (): void {
    $oldSync = $GLOBALS['config']['ai']['sync'] ?? true;
    $GLOBALS['config']['ai']['sync'] = false;
    try {
        // AI-001 正常创建唯一 Job
        $user = make_family_user('ai001');
        [$orderId, , $price] = v326_create_ai_order($user, 'life_article');
        $tx = PaymentGatewayService::createTransaction($user, 'ai_order', $orderId, $price, 'demo');
        $paid = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'V326-AI-001', [], 'demo', $price, 'CNY');
        check((string) $paid['status'] === 'paid' && (string) $paid['fulfillment_status'] === 'fulfilled', 'AI-001 支付交易应履约成功');
        $order = AiOrder::find($orderId);
        check(is_array($order) && (string) $order['status'] === 'paid', 'AI-001 订单应变为 paid');
        check((int) ($order['task_id'] ?? 0) > 0, 'AI-001 订单应关联 task_id');
        check((string) ($order['payment_ref'] ?? '') === (string) $tx['trade_no'], 'AI-001 订单应记录 payment_ref');
        check(!empty($order['paid_at']), 'AI-001 订单应记录 paid_at');
        $job = Db::fetch('SELECT * FROM ai_jobs WHERE id = ?', [(int) $order['task_id']]);
        check(is_array($job), 'AI-001 应创建 ai_jobs');
        check((string) $job['service_slug'] === 'life_article', 'AI-001 任务服务应正确');
        check((int) $job['user_id'] === (int) $user['id'], 'AI-001 任务用户应正确');
        check((int) $job['cost_cents'] === $price, 'AI-001 任务金额快照应正确');
        $jobCount = (int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE id = ?', [(int) $job['id']]);

        // AI-002 重复回调不重复创建
        $replay = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'V326-AI-001', [], 'demo', $price, 'CNY');
        check((string) $replay['fulfillment_status'] === 'fulfilled', 'AI-002 重复回调应保持 fulfilled');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user['id']]) === $jobCount, 'AI-002 重复回调不得创建第二个 Job');
        check((int) $jobCount === 1, 'AI-002 应只有一个任务');

        // AI-003 AI Order 不存在
        $user3 = make_family_user('ai003');
        $tx3 = PaymentGatewayService::createTransaction($user3, 'ai_order', 888888888, 19900, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx3['trade_no'], 'V326-AI-003', [], 'demo', 19900, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_MISSING,
            'AI-003 AI 订单不存在'
        );
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user3['id']]) === 0, 'AI-003 不应创建任务');
        $row3 = PaymentGatewayService::findByTradeNo((string) $tx3['trade_no']);
        check(is_array($row3) && (string) $row3['status'] === 'pending' && (string) $row3['fulfillment_status'] === 'failed', 'AI-003 交易保持 pending 并记录失败');

        // AI-004 Service 不存在/停用
        $user4 = make_family_user('ai004');
        [$order4, , $price4] = v326_create_ai_order($user4, 'life_article');
        Db::update('ai_services', ['enabled' => 0], 'slug = ?', ['life_article']);
        try {
            $tx4 = PaymentGatewayService::createTransaction($user4, 'ai_order', $order4, $price4, 'demo');
            v326_expect_integrity(
                static fn () => PaymentGatewayService::markPaid((string) $tx4['trade_no'], 'V326-AI-004', [], 'demo', $price4, 'CNY'),
                PaymentGatewayService::ERR_SERVICE_CONFIGURATION_MISSING,
                'AI-004 服务停用'
            );
        } finally {
            Db::update('ai_services', ['enabled' => 1], 'slug = ?', ['life_article']);
        }
        $order4Row = AiOrder::find($order4);
        check(is_array($order4Row) && (string) $order4Row['status'] === 'pending' && $order4Row['task_id'] === null, 'AI-004 服务停用不得虚假履约');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user4['id']]) === 0, 'AI-004 不得创建任务');
        // 不存在服务
        [$order4b, , $price4b] = v326_create_ai_order($user4, 'life_article');
        Db::update('ai_orders', ['service_slug' => 'no_such_service'], 'id = ?', [$order4b]);
        $tx4b = PaymentGatewayService::createTransaction($user4, 'ai_order', $order4b, $price4b, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx4b['trade_no'], 'V326-AI-004B', [], 'demo', $price4b, 'CNY'),
            PaymentGatewayService::ERR_SERVICE_CONFIGURATION_MISSING,
            'AI-004 服务不存在'
        );

        // AI-005 input_json 损坏/非数组
        $user5 = make_family_user('ai005');
        [$order5, , $price5] = v326_create_ai_order($user5, 'life_article');
        Db::update('ai_orders', ['input_json' => '"broken"'], 'id = ?', [$order5]);
        $tx5 = PaymentGatewayService::createTransaction($user5, 'ai_order', $order5, $price5, 'demo');
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx5['trade_no'], 'V326-AI-005', [], 'demo', $price5, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_INVALID_STATE,
            'AI-005 输入数据损坏'
        );
        $order5Row = AiOrder::find($order5);
        check(is_array($order5Row) && (string) $order5Row['status'] === 'pending' && $order5Row['task_id'] === null, 'AI-005 输入损坏不得虚假履约');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user5['id']]) === 0, 'AI-005 不得创建任务');

        // AI-006 履约创建 Job 失败：回滚并进入 recovery_required；修复后受控重试成功
        $user6 = make_family_user('ai006');
        [$order6, , $price6] = v326_create_ai_order($user6, 'life_article');
        $tx6 = PaymentGatewayService::createTransaction($user6, 'ai_order', $order6, $price6, 'demo');
        v326_create_trigger('trg_v326_fail_ai_jobs', 'ai_jobs', 'INSERT', 'v326 injected ai job failure');
        try {
            $result6 = PaymentGatewayService::markPaid((string) $tx6['trade_no'], 'V326-AI-006', [], 'demo', $price6, 'CNY');
        } finally {
            v326_drop_trigger('trg_v326_fail_ai_jobs');
        }
        check((string) $result6['status'] === 'paid', 'AI-006 付款事实应保留为 paid');
        check((string) $result6['fulfillment_status'] === 'recovery_required', 'AI-006 履约失败应标记 recovery_required');
        check((string) $result6['fulfillment_error_code'] === PaymentGatewayService::ERR_FULFILLMENT_FAILED, 'AI-006 应记录 FULFILLMENT_FAILED');
        check((int) $result6['fulfillment_attempts'] === 1 && empty($result6['fulfilled_at']), 'AI-006 应记录尝试次数且无完成时间');
        $order6Row = AiOrder::find($order6);
        check(is_array($order6Row) && (string) $order6Row['status'] === 'pending' && $order6Row['task_id'] === null, 'AI-006 事务应回滚订单状态');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user6['id']]) === 0, 'AI-006 失败时不得残留任务');

        $retried = PaymentGatewayService::retryFulfillment((string) $tx6['trade_no']);
        check((string) $retried['fulfillment_status'] === 'fulfilled', 'AI-006 重试后应变为 fulfilled');
        check((int) $retried['fulfillment_attempts'] === 2, 'AI-006 重试应累加尝试次数');
        check(empty($retried['fulfillment_error_code']) && !empty($retried['fulfilled_at']), 'AI-006 重试成功应清除错误并记录完成时间');
        $order6After = AiOrder::find($order6);
        check(is_array($order6After) && (string) $order6After['status'] === 'paid' && ($order6After['task_id'] ?? null) !== null, 'AI-006 重试后订单应完成履约');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE id = ?', [(int) $order6After['task_id']]) === 1, 'AI-006 重试后应存在一个任务');

        // AI-007 并发履约只创建一个 Job
        $user7 = make_family_user('ai007');
        [$order7, , $price7] = v326_create_ai_order($user7, 'life_article');
        $tx7 = PaymentGatewayService::createTransaction($user7, 'ai_order', $order7, $price7, 'demo');
        [$r1, $r2] = v326_run_concurrent_mark_paid((string) $tx7['trade_no'], 'V326-AI-007', $price7);
        foreach ([$r1, $r2] as $idx => $r) {
            check($r['exit'] === 0 && ($r['json']['ok'] ?? false) === true, 'AI-007 并发进程 ' . ($idx + 1) . ' 失败：' . $r['raw'] . $r['err']);
            check(($r['json']['status'] ?? '') === 'paid' && ($r['json']['fulfillment_status'] ?? '') === 'fulfilled', 'AI-007 并发结果应为已履约');
            check((int) ($r['json']['attempts'] ?? 0) === 1, 'AI-007 并发 attempts 应为 1');
        }
        $order7Row = AiOrder::find($order7);
        check(is_array($order7Row) && (string) $order7Row['status'] === 'paid' && (int) ($order7Row['task_id'] ?? 0) > 0, 'AI-007 并发后订单应已履约');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user7['id']]) === 1, 'AI-007 并发回调只能创建一个 Job');
        $audit7 = (int) Db::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'payment.paid' AND target_type = 'payment_transaction' AND target_id = ?", [(int) $tx7['id']]);
        check($audit7 === 1, 'AI-007 并发回调只应有一条支付成功审计');
    } finally {
        v326_drop_trigger('trg_v326_fail_ai_jobs');
        $GLOBALS['config']['ai']['sync'] = $oldSync;
    }
});

test('v3.2.6 QUOTA-001~008 存储套餐升级、续费、降级、过期、家族隔离与并发幂等', static function (): void {
    $oldSync = $GLOBALS['config']['ai']['sync'] ?? true;
    $GLOBALS['config']['ai']['sync'] = false;
    try {
        // QUOTA-001 首次购买
        $user = make_family_user('quota001');
        $tx1 = v326_storage_tx($user);
        $paid1 = PaymentGatewayService::markPaid((string) $tx1['trade_no'], 'V326-Q-001', [], 'demo', 6800, 'CNY');
        check((string) $paid1['fulfillment_status'] === 'fulfilled', 'QUOTA-001 应履约成功');
        $row1 = v326_quota_row('user', (int) $user['id']);
        check((string) $row1['plan_slug'] === 'family_plus', 'QUOTA-001 套餐应为 family_plus');
        check((int) $row1['quota_bytes'] === 5368709120, 'QUOTA-001 额度应为 5GB');
        $exp1 = strtotime((string) $row1['expires_at']);
        check(abs($exp1 - (time() + 365 * 86400)) < 2 * 86400, 'QUOTA-001 到期时间应约 365 天后');

        // QUOTA-002 同套餐续费
        $tx2 = v326_storage_tx($user);
        PaymentGatewayService::markPaid((string) $tx2['trade_no'], 'V326-Q-002', [], 'demo', 6800, 'CNY');
        $row2 = v326_quota_row('user', (int) $user['id']);
        $exp2 = strtotime((string) $row2['expires_at']);
        check(abs(($exp2 - $exp1) - 365 * 86400) < 2 * 86400, 'QUOTA-002 续费应顺延约 365 天');

        // QUOTA-003 重复回调不重复延长
        PaymentGatewayService::markPaid((string) $tx2['trade_no'], 'V326-Q-002', [], 'demo', 6800, 'CNY');
        $row3 = v326_quota_row('user', (int) $user['id']);
        check(strtotime((string) $row3['expires_at']) === $exp2, 'QUOTA-003 重复回调不得重复延长有效期');

        // QUOTA-004 降级
        StorageQuotaService::applyPlan('user', (int) $user['id'], 'free');
        $row4 = v326_quota_row('user', (int) $user['id']);
        check((string) $row4['plan_slug'] === 'free', 'QUOTA-004 降级后套餐应为 free');
        check((int) $row4['quota_bytes'] === 524288000, 'QUOTA-004 降级后额度应为免费默认额度');
        check($row4['expires_at'] === null, 'QUOTA-004 降级 free 后到期时间应为空');

        // QUOTA-005 付费套餐过期回退，且 getQuota/reserve 口径一致
        $tx5 = v326_storage_tx($user);
        PaymentGatewayService::markPaid((string) $tx5['trade_no'], 'V326-Q-005', [], 'demo', 6800, 'CNY');
        $past = date('Y-m-d H:i:s', time() - 86400);
        Db::update('storage_quotas', ['expires_at' => $past], "owner_type = 'user' AND owner_id = ?", [(int) $user['id']]);
        $quota5 = StorageQuotaService::getQuota('user', (int) $user['id']);
        check((string) ($quota5['plan_slug'] ?? '') === 'free', 'QUOTA-005 过期套餐 getQuota 应回退 free');
        check((int) $quota5['quota_bytes'] === 524288000, 'QUOTA-005 过期套餐 getQuota 额度应为基础额度');
        $defaultBytes = 524288000;
        v326_expect_http(
            static fn () => StorageQuotaService::assertCanUpload('user', (int) $user['id'], $defaultBytes + 1),
            413,
            'QUOTA-005 过期后 assertCanUpload 应使用基础额度限制'
        );
        v326_expect_http(
            static fn () => StorageQuotaService::reserve('user', (int) $user['id'], $defaultBytes + 1, 'v326-expired-' . bin2hex(random_bytes(4))),
            413,
            'QUOTA-005 过期后 reserve 应使用基础额度限制'
        );
        // 过期后重新购买：应从当前时间起算，而非从已过期时间累加
        $tx5b = v326_storage_tx($user);
        PaymentGatewayService::markPaid((string) $tx5b['trade_no'], 'V326-Q-005B', [], 'demo', 6800, 'CNY');
        $row5b = v326_quota_row('user', (int) $user['id']);
        $exp5b = strtotime((string) $row5b['expires_at']);
        check(abs($exp5b - (time() + 365 * 86400)) < 2 * 86400, 'QUOTA-005 过期后重新购买应从当前时间顺延 365 天');

        // QUOTA-006 家族套餐只更新目标家族，且非管理员交易被拒绝
        $owner = make_family_user('quota006owner');
        $familyId = FamilyService::create($owner, 'v326 测试家族', 'v326-fam-' . bin2hex(random_bytes(4)));
        $otherOwner = make_family_user('quota006other');
        $otherFamilyId = FamilyService::create($otherOwner, 'v326 其他家族', 'v326-fam-' . bin2hex(random_bytes(4)));
        StorageQuotaService::getQuota('user', (int) $owner['id']);
        StorageQuotaService::getQuota('family', $otherFamilyId);
        $familyTx = PaymentGatewayService::createTransaction(
            $owner,
            'storage_plan',
            0,
            6800,
            'demo',
            $familyId,
            null,
            ['owner_type' => 'family', 'owner_id' => $familyId, 'plan_slug' => 'family_plus']
        );
        $paidFamily = PaymentGatewayService::markPaid((string) $familyTx['trade_no'], 'V326-Q-006', [], 'demo', 6800, 'CNY');
        check((string) $paidFamily['fulfillment_status'] === 'fulfilled', 'QUOTA-006 家族套餐应履约成功');
        $famRow = v326_quota_row('family', $familyId);
        check((string) $famRow['plan_slug'] === 'family_plus' && (int) $famRow['quota_bytes'] === 10737418240, 'QUOTA-006 家族应升级为 10GB');
        $otherFamRow = v326_quota_row('family', $otherFamilyId);
        check((int) $otherFamRow['quota_bytes'] === 2147483648, 'QUOTA-006 其他家族配额不得变化');
        $ownerUserRow = v326_quota_row('user', (int) $owner['id']);
        check((int) $ownerUserRow['quota_bytes'] === 524288000, 'QUOTA-006 家族套餐不得影响个人配额');
        $outsider = make_family_user('quota006out');
        $badFamilyTx = PaymentGatewayService::createTransaction(
            $outsider,
            'storage_plan',
            0,
            6800,
            'demo',
            $familyId,
            null,
            ['owner_type' => 'family', 'owner_id' => $familyId, 'plan_slug' => 'family_plus']
        );
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $badFamilyTx['trade_no'], 'V326-Q-006B', [], 'demo', 6800, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_MISMATCH,
            'QUOTA-006 非家族管理员不得为家族升级套餐'
        );
        $famRowAfter = v326_quota_row('family', $familyId);
        check(strtotime((string) $famRowAfter['expires_at']) === strtotime((string) $famRow['expires_at']), 'QUOTA-006 越权交易不得改变家族到期时间');

        // QUOTA-007 用户不匹配
        $user7a = make_family_user('quota007a');
        $user7b = make_family_user('quota007b');
        StorageQuotaService::getQuota('user', (int) $user7b['id']);
        $tx7 = PaymentGatewayService::createTransaction($user7a, 'storage_plan', 0, 6800, 'demo', null, null, [
            'owner_type' => 'user', 'owner_id' => (int) $user7b['id'], 'plan_slug' => 'family_plus',
        ]);
        v326_expect_integrity(
            static fn () => PaymentGatewayService::markPaid((string) $tx7['trade_no'], 'V326-Q-007', [], 'demo', 6800, 'CNY'),
            PaymentGatewayService::ERR_BUSINESS_ORDER_MISMATCH,
            'QUOTA-007 支付用户与配额归属用户不一致'
        );
        $row7b = v326_quota_row('user', (int) $user7b['id']);
        check((string) $row7b['plan_slug'] !== 'family_plus', 'QUOTA-007 不得升级其他用户配额');
        $tx7Row = PaymentGatewayService::findByTradeNo((string) $tx7['trade_no']);
        check(is_array($tx7Row) && (string) $tx7Row['status'] === 'pending', 'QUOTA-007 交易保持 pending');

        // QUOTA-008 并发履约只执行一次
        $user8 = make_family_user('quota008');
        $tx8 = v326_storage_tx($user8);
        [$r1, $r2] = v326_run_concurrent_mark_paid((string) $tx8['trade_no'], 'V326-Q-008', 6800);
        foreach ([$r1, $r2] as $idx => $r) {
            check($r['exit'] === 0 && ($r['json']['ok'] ?? false) === true, 'QUOTA-008 并发进程 ' . ($idx + 1) . ' 失败：' . $r['raw'] . $r['err']);
            check(($r['json']['fulfillment_status'] ?? '') === 'fulfilled' && (int) ($r['json']['attempts'] ?? 0) === 1, 'QUOTA-008 并发结果应为唯一履约');
        }
        $row8 = v326_quota_row('user', (int) $user8['id']);
        $exp8 = strtotime((string) $row8['expires_at']);
        check(abs($exp8 - (time() + 365 * 86400)) < 2 * 86400, 'QUOTA-008 并发回调只应顺延一次 365 天');
        check((string) $row8['plan_slug'] === 'family_plus', 'QUOTA-008 并发后套餐应为 family_plus');
    } finally {
        $GLOBALS['config']['ai']['sync'] = $oldSync;
    }
});

test('v3.2.6 WX-001~005/008/011 微信回调验签、解密与 API 地址安全（离线）', static function (): void {
    $keypair = v326_platform_keypair();
    $pubFile = tempnam(sys_get_temp_dir(), 'yxt-v326-pub-');
    $privFile = tempnam(sys_get_temp_dir(), 'yxt-v326-priv-');
    check(is_string($pubFile) && is_string($privFile), '创建临时密钥文件失败');
    file_put_contents($pubFile, $keypair['public']);
    file_put_contents($privFile, $keypair['private']);
    $apiKey = '0123456789abcdef0123456789abcdef';
    $cfg = [
        'appid' => 'wx_test_appid',
        'mchid' => '1900000109',
        'api_v3_key' => $apiKey,
        'merchant_serial' => 'SERIAL326',
        'platform_serial' => 'PLAT326',
        'platform_public_key_path' => $pubFile,
        'notify_url' => 'https://example.test/payments/notify/wechat',
        'api_base' => 'https://api.mch.weixin.qq.com',
    ];
    $oldWechat = $GLOBALS['config']['payment']['wechat'] ?? null;
    $oldEnv = $GLOBALS['config']['app']['env'] ?? null;
    try {
        $tx = [
            'appid' => 'wx_test_appid',
            'mchid' => '1900000109',
            'out_trade_no' => 'V326-DIRECT-1',
            'transaction_id' => 'WXDIRECT001',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6800, 'currency' => 'CNY'],
        ];
        // WX-001 合法签名与解密
        $n1 = v326_wechat_notify($keypair, $apiKey, $tx);
        $plain = WechatPayService::verifyAndDecryptNotify($n1['headers'], $n1['body'], $cfg);
        check((string) ($plain['out_trade_no'] ?? '') === 'V326-DIRECT-1', 'WX-001 合法签名应解密出商户订单号');
        check((int) ($plain['amount']['total'] ?? 0) === 6800, 'WX-001 合法解密金额应正确');

        // WX-002 签名篡改
        $n2 = v326_wechat_notify($keypair, $apiKey, $tx, ['tamper_signature' => true]);
        v326_expect_http(static fn () => WechatPayService::verifyAndDecryptNotify($n2['headers'], $n2['body'], $cfg), 401, 'WX-002 签名篡改');
        // WX-003 证书序列号错误
        $n3 = v326_wechat_notify($keypair, $apiKey, $tx, ['serial' => 'BAD-SERIAL']);
        v326_expect_http(static fn () => WechatPayService::verifyAndDecryptNotify($n3['headers'], $n3['body'], $cfg), 401, 'WX-003 证书序列号错误');
        // WX-004 时间戳异常
        $n4 = v326_wechat_notify($keypair, $apiKey, $tx, ['timestamp' => time() - 1000]);
        v326_expect_http(static fn () => WechatPayService::verifyAndDecryptNotify($n4['headers'], $n4['body'], $cfg), 400, 'WX-004 时间戳过期');
        // WX-005 AES 解密失败（签名正确但密文被篡改）
        $n5 = v326_wechat_notify($keypair, $apiKey, $tx, ['tamper_cipher' => true]);
        v326_expect_http(static fn () => WechatPayService::verifyAndDecryptNotify($n5['headers'], $n5['body'], $cfg), 400, 'WX-005 AES 解密失败');
        // WX-008 商户号不一致
        $txBadMch = $tx;
        $txBadMch['mchid'] = '1900000999';
        $n8 = v326_wechat_notify($keypair, $apiKey, $txBadMch);
        v326_expect_http(static fn () => WechatPayService::verifyAndDecryptNotify($n8['headers'], $n8['body'], $cfg), 400, 'WX-008 商户号不一致');

        // WX-011 API 地址安全
        check(WechatPayService::apiBaseProblem('', 'production') === null, 'WX-011 空地址默认官方应通过');
        check(WechatPayService::apiBaseProblem('https://api.mch.weixin.qq.com', 'production') === null, 'WX-011 官方地址应通过生产校验');
        check(WechatPayService::apiBaseProblem('https://evil.example.test', 'production') !== null, 'WX-011 生产环境第三方主机必须拒绝');
        check(WechatPayService::apiBaseProblem('http://api.mch.weixin.qq.com', 'production') !== null, 'WX-011 生产环境 HTTP 必须拒绝');
        check(WechatPayService::apiBaseProblem('https://api.mch.weixin.qq.com.evil.test', 'production') !== null, 'WX-011 后缀伪造主机必须拒绝');
        check(WechatPayService::apiBaseProblem('https://user:pass@api.mch.weixin.qq.com', 'production') !== null, 'WX-011 用户信息段必须拒绝');
        check(WechatPayService::apiBaseProblem('https://api.mch.weixin.qq.com:8443', 'production') !== null, 'WX-011 非 443 端口必须拒绝');
        check(WechatPayService::apiBaseProblem('https://api.mch.weixin.qq.com/evil', 'production') !== null, 'WX-011 额外路径必须拒绝');
        check(WechatPayService::apiBaseProblem('https://api.mch.weixin.qq.com?x=1', 'production') !== null, 'WX-011 查询串必须拒绝');
        check(WechatPayService::apiBaseProblem('http://127.0.0.1:9999', 'testing') === null, 'WX-011 非生产回环 HTTP 应允许受控 Mock');
        check(WechatPayService::apiBaseProblem('http://evil.example.test', 'testing') !== null, 'WX-011 非生产非回环 HTTP 必须拒绝');
        check(WechatPayService::apiBaseProblem('https://127.0.0.1:9999', 'production') !== null, 'WX-011 生产环境回环地址必须拒绝');

        // 生产配置下伪造 API 地址：createTransaction 必须 fail-closed 503
        $prodCfg = $cfg;
        $prodCfg['private_key_path'] = $privFile;
        $prodCfg['api_base'] = 'https://evil.example.test';
        $GLOBALS['config']['payment']['wechat'] = $prodCfg;
        $GLOBALS['config']['app']['env'] = 'production';
        $user11 = make_family_user('wx011');
        v326_expect_http(
            static fn () => PaymentGatewayService::createTransaction($user11, 'storage_plan', 0, 6800, 'wechat', null, null, [
                'owner_type' => 'user', 'owner_id' => (int) $user11['id'], 'plan_slug' => 'family_plus',
            ]),
            503,
            'WX-011 生产环境伪造 API 地址创建微信支付必须 503'
        );
    } finally {
        if ($oldWechat === null) {
            unset($GLOBALS['config']['payment']['wechat']);
        } else {
            $GLOBALS['config']['payment']['wechat'] = $oldWechat;
        }
        if ($oldEnv === null) {
            unset($GLOBALS['config']['app']['env']);
        } else {
            $GLOBALS['config']['app']['env'] = $oldEnv;
        }
        @unlink($pubFile);
        @unlink($privFile);
    }
});

test('v3.2.6 WX-001/006~010/012 微信回调 HTTP 端到端、金额币种、状态与数据库失败', static function (): void {
    global $baseUrl;
    $keypair = v326_platform_keypair();
    $pubFile = tempnam(sys_get_temp_dir(), 'yxt-v326-http-pub-');
    $privFile = tempnam(sys_get_temp_dir(), 'yxt-v326-http-priv-');
    check(is_string($pubFile) && is_string($privFile), '创建临时密钥文件失败');
    file_put_contents($pubFile, $keypair['public']);
    file_put_contents($privFile, $keypair['private']);
    $apiKey = '0123456789abcdef0123456789abcdef';
    $cleanup = static function (): void {
        Db::query("DELETE FROM platform_settings WHERE name LIKE 'payment.%'");
        Settings::reset();
    };
    try {
        login('admin@example.com', 'TestAdmin@123');
        $token = csrf_token('/admin/payment-settings');
        $save = http('POST', '/admin/payment-settings', [
            '_token' => $token,
            'commerce_enabled' => '1',
            'payment_driver' => 'wechat',
            'wechat_appid' => 'wx_test_appid',
            'wechat_mchid' => '1900000109',
            'wechat_merchant_serial' => 'SERIAL326',
            'wechat_platform_serial' => 'PLAT326',
            'wechat_api_v3_key' => $apiKey,
            'wechat_private_key_path' => $privFile,
            'wechat_platform_public_key_path' => $pubFile,
            'wechat_platform_cert_path' => '',
            'wechat_notify_url' => 'https://example.test/payments/notify/wechat',
            'wechat_api_base' => 'https://api.mch.weixin.qq.com',
            'wechat_timeout_seconds' => '15',
        ], [], false);
        check(in_array($save['status'], [302, 303], true), 'v326 保存测试微信配置失败，实际 ' . $save['status']);
        logout();

        // 合法回调与重放
        $user1 = make_family_user('wxhttp1');
        $tx1 = v326_insert_wechat_tx($user1, 6800);
        $txData1 = [
            'out_trade_no' => (string) $tx1['trade_no'],
            'transaction_id' => 'WXHTTP-OK-001',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6800, 'currency' => 'CNY'],
        ];
        $n1 = v326_wechat_notify($keypair, $apiKey, $txData1);
        $r1 = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n1['body'], $n1['headers']);
        check($r1['status'] === 200, 'WX-001 HTTP 合法回响应 200，实际 ' . $r1['status'] . ' body=' . $r1['body']);
        $j1 = json_decode($r1['body'], true);
        check(is_array($j1) && ($j1['code'] ?? '') === 'SUCCESS', 'WX-001 回调应返回 SUCCESS');
        $paid1 = PaymentGatewayService::findByTradeNo((string) $tx1['trade_no']);
        check(is_array($paid1) && (string) $paid1['status'] === 'paid' && (string) $paid1['fulfillment_status'] === 'fulfilled', 'WX-001 回调成功后交易应已履约');
        check((string) $paid1['provider_trade_no'] === 'WXHTTP-OK-001', 'WX-001 应记录渠道交易号');
        check((string) Db::value("SELECT plan_slug FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $user1['id']]) === 'family_plus', 'WX-001 回调成功后配额应升级');
        $exp1 = strtotime((string) Db::value("SELECT expires_at FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $user1['id']]));

        // WX-010 重放
        $r1b = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n1['body'], $n1['headers']);
        check($r1b['status'] === 200 && (json_decode($r1b['body'], true)['code'] ?? '') === 'SUCCESS', 'WX-010 重放回调应返回 SUCCESS');
        $paid1b = PaymentGatewayService::findByTradeNo((string) $tx1['trade_no']);
        check((int) ($paid1b['fulfillment_attempts'] ?? 0) === 1, 'WX-010 重放不得重复履约');
        $exp1b = strtotime((string) Db::value("SELECT expires_at FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $user1['id']]));
        check($exp1b === $exp1, 'WX-010 重放不得重复延长套餐');
        check((int) Db::value("SELECT COUNT(*) FROM audit_logs WHERE action='payment.paid' AND target_type='payment_transaction' AND target_id=?", [(int) $tx1['id']]) === 1, 'WX-010 重放不得重复记支付成功审计');

        // 拒绝类回调
        $rejectCases = [
            ['label' => 'WX-002 签名篡改', 'opts' => ['tamper_signature' => true], 'expect' => 401],
            ['label' => 'WX-003 证书序列号错误', 'opts' => ['serial' => 'BAD-SERIAL'], 'expect' => 401],
            ['label' => 'WX-004 时间戳异常', 'opts' => ['timestamp' => time() - 1000], 'expect' => 400],
            ['label' => 'WX-005 解密失败', 'opts' => ['tamper_cipher' => true], 'expect' => 400],
        ];
        foreach ($rejectCases as $case) {
            $u = make_family_user('wxrej');
            StorageQuotaService::getQuota('user', (int) $u['id']);
            $tx = v326_insert_wechat_tx($u, 6800);
            $data = [
                'out_trade_no' => (string) $tx['trade_no'],
                'transaction_id' => 'WXREJ-' . bin2hex(random_bytes(4)),
                'trade_state' => 'SUCCESS',
                'amount' => ['total' => 6800, 'currency' => 'CNY'],
            ];
            $n = v326_wechat_notify($keypair, $apiKey, $data, $case['opts']);
            $res = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n['body'], $n['headers']);
            check($res['status'] === $case['expect'], $case['label'] . ' 应返回 ' . $case['expect'] . '，实际 ' . $res['status'] . ' body=' . $res['body']);
            $row = PaymentGatewayService::findByTradeNo((string) $tx['trade_no']);
            check(is_array($row) && (string) $row['status'] === 'pending', $case['label'] . ' 不得修改交易状态');
            check((string) Db::value("SELECT plan_slug FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $u['id']]) === 'free', $case['label'] . ' 不得履约升级配额');
        }

        // WX-006 金额不一致
        $u6 = make_family_user('wxamount');
        StorageQuotaService::getQuota('user', (int) $u6['id']);
        $tx6 = v326_insert_wechat_tx($u6, 6800);
        $n6 = v326_wechat_notify($keypair, $apiKey, [
            'out_trade_no' => (string) $tx6['trade_no'],
            'transaction_id' => 'WX-AMOUNT-1',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6801, 'currency' => 'CNY'],
        ]);
        $r6 = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n6['body'], $n6['headers']);
        check($r6['status'] === 400, 'WX-006 金额不一致应 400，实际 ' . $r6['status']);
        check((json_decode($r6['body'], true)['code'] ?? '') === 'FAIL', 'WX-006 金额不一致应返回 FAIL');
        $row6 = PaymentGatewayService::findByTradeNo((string) $tx6['trade_no']);
        check(is_array($row6) && (string) $row6['status'] === 'pending', 'WX-006 金额不一致不得标记 paid');
        check((string) Db::value("SELECT plan_slug FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $u6['id']]) === 'free', 'WX-006 不得升级配额');

        // WX-007 币种不一致
        $u7 = make_family_user('wxcurrency');
        StorageQuotaService::getQuota('user', (int) $u7['id']);
        $tx7 = v326_insert_wechat_tx($u7, 6800);
        $n7 = v326_wechat_notify($keypair, $apiKey, [
            'out_trade_no' => (string) $tx7['trade_no'],
            'transaction_id' => 'WX-CURRENCY-1',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6800, 'currency' => 'USD'],
        ]);
        $r7 = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n7['body'], $n7['headers']);
        check($r7['status'] === 400, 'WX-007 币种不一致应 400，实际 ' . $r7['status']);
        check((json_decode($r7['body'], true)['code'] ?? '') === 'FAIL', 'WX-007 币种不一致应返回 FAIL');
        $row7 = PaymentGatewayService::findByTradeNo((string) $tx7['trade_no']);
        check(is_array($row7) && (string) $row7['status'] === 'pending', 'WX-007 币种不一致不得标记 paid');

        // WX-008 商户号不一致
        $u8 = make_family_user('wxmchid');
        $tx8 = v326_insert_wechat_tx($u8, 6800);
        $n8 = v326_wechat_notify($keypair, $apiKey, [
            'mchid' => '1900000999',
            'out_trade_no' => (string) $tx8['trade_no'],
            'transaction_id' => 'WX-MCHID-1',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6800, 'currency' => 'CNY'],
        ]);
        $r8 = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n8['body'], $n8['headers']);
        check($r8['status'] === 400, 'WX-008 商户号不一致应 400，实际 ' . $r8['status']);
        $row8 = PaymentGatewayService::findByTradeNo((string) $tx8['trade_no']);
        check(is_array($row8) && (string) $row8['status'] === 'pending', 'WX-008 商户号不一致不得标记 paid');

        // WX-009 非成功交易状态
        $u9 = make_family_user('wxclosed');
        StorageQuotaService::getQuota('user', (int) $u9['id']);
        $tx9 = v326_insert_wechat_tx($u9, 6800);
        $n9 = v326_wechat_notify($keypair, $apiKey, [
            'out_trade_no' => (string) $tx9['trade_no'],
            'transaction_id' => 'WX-CLOSED-1',
            'trade_state' => 'CLOSED',
            'amount' => ['total' => 6800, 'currency' => 'CNY'],
        ]);
        $r9 = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n9['body'], $n9['headers']);
        check($r9['status'] === 200 && (json_decode($r9['body'], true)['code'] ?? '') === 'SUCCESS', 'WX-009 非成功状态应返回 200 SUCCESS 忽略');
        $row9 = PaymentGatewayService::findByTradeNo((string) $tx9['trade_no']);
        check(is_array($row9) && (string) $row9['status'] === 'pending' && (string) $row9['fulfillment_status'] !== 'fulfilled', 'WX-009 非成功状态不得履约');
        check((string) Db::value("SELECT plan_slug FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $u9['id']]) === 'free', 'WX-009 不得升级配额');

        // WX-012 数据库提交失败不得返回错误的成功响应
        $u12 = make_family_user('wxdbfail');
        StorageQuotaService::getQuota('user', (int) $u12['id']);
        $tx12 = v326_insert_wechat_tx($u12, 6800);
        $n12 = v326_wechat_notify($keypair, $apiKey, [
            'out_trade_no' => (string) $tx12['trade_no'],
            'transaction_id' => 'WX-DBFAIL-1',
            'trade_state' => 'SUCCESS',
            'amount' => ['total' => 6800, 'currency' => 'CNY'],
        ]);
        v326_create_trigger('trg_v326_fail_payment_update', 'payment_transactions', 'UPDATE', 'v326 injected payment update failure');
        try {
            $r12 = v326_curl_raw('POST', $baseUrl . '/payments/notify/wechat', $n12['body'], $n12['headers']);
        } finally {
            v326_drop_trigger('trg_v326_fail_payment_update');
        }
        check($r12['status'] === 500, 'WX-012 数据库失败应返回 500，实际 ' . $r12['status']);
        check((json_decode($r12['body'], true)['code'] ?? '') === 'FAIL', 'WX-012 数据库失败应返回 FAIL');
        $row12 = PaymentGatewayService::findByTradeNo((string) $tx12['trade_no']);
        check(is_array($row12) && (string) $row12['status'] === 'pending', 'WX-012 事务应回滚交易状态为 pending');
        check((string) Db::value("SELECT plan_slug FROM storage_quotas WHERE owner_type='user' AND owner_id=?", [(int) $u12['id']]) === 'free', 'WX-012 数据库失败应回滚配额升级');
    } finally {
        v326_drop_trigger('trg_v326_fail_payment_update');
        $cleanup();
        logout();
        @unlink($pubFile);
        @unlink($privFile);
    }
});

test('v3.2.6 后台异常履约查询、权限控制、CSRF 与受控重试恢复', static function (): void {
    $oldSync = $GLOBALS['config']['ai']['sync'] ?? true;
    $GLOBALS['config']['ai']['sync'] = false;
    try {
        $user = make_family_user('adminrecover');
        [$orderId, , $price] = v326_create_ai_order($user, 'life_article');
        $tx = PaymentGatewayService::createTransaction($user, 'ai_order', $orderId, $price, 'demo');
        v326_create_trigger('trg_v326_fail_ai_jobs', 'ai_jobs', 'INSERT', 'v326 admin recovery failure');
        try {
            $recovery = PaymentGatewayService::markPaid((string) $tx['trade_no'], 'V326-RECOVER-1', [], 'demo', $price, 'CNY');
        } finally {
            v326_drop_trigger('trg_v326_fail_ai_jobs');
        }
        check((string) $recovery['status'] === 'paid' && (string) $recovery['fulfillment_status'] === 'recovery_required', '后台恢复用例应先生成 recovery_required 交易');
        $tradeNo = (string) $tx['trade_no'];

        // 普通用户不得访问管理恢复入口
        login((string) $user['email'], 'FamilyTest@123');
        $forbidden = http('GET', '/admin/payment-transactions');
        check($forbidden['status'] === 403, '普通用户不得查询后台支付交易，实际 ' . $forbidden['status']);
        $forbiddenPost = http('POST', '/admin/payment-transactions/' . rawurlencode($tradeNo) . '/retry', ['_token' => 'x'], [], false);
        check($forbiddenPost['status'] === 403, '普通用户不得调用恢复重试，实际 ' . $forbiddenPost['status']);
        $still = PaymentGatewayService::findByTradeNo($tradeNo);
        check(is_array($still) && (string) $still['fulfillment_status'] === 'recovery_required', '普通用户请求不得改变履约状态');
        logout();

        login('admin@example.com', 'TestAdmin@123');
        $page = http('GET', '/admin/payment-transactions?fulfillment_status=recovery_required&q=' . rawurlencode($tradeNo));
        check($page['status'] === 200, '管理员访问支付交易履约页应 200');
        check_contains((string) $page['body'], $tradeNo, '后台列表应展示目标交易号');
        check_contains((string) $page['body'], '待人工恢复', '后台列表应展示待人工恢复状态');
        check_contains((string) $page['body'], 'FULFILLMENT_FAILED', '后台列表应展示失败错误码');
        check_contains((string) $page['body'], '重试履约', '后台列表应提供重试入口');

        $noCsrf = http('POST', '/admin/payment-transactions/' . rawurlencode($tradeNo) . '/retry', ['_token' => ''], [], false);
        check($noCsrf['status'] === 419, '后台重试缺少 CSRF 应 419，实际 ' . $noCsrf['status']);
        $still2 = PaymentGatewayService::findByTradeNo($tradeNo);
        check(is_array($still2) && (string) $still2['fulfillment_status'] === 'recovery_required', '无 CSRF 重试不得改变履约状态');

        $token = csrf_token('/admin/payment-transactions');
        $retry = http('POST', '/admin/payment-transactions/' . rawurlencode($tradeNo) . '/retry', ['_token' => $token], [], false);
        check(in_array($retry['status'], [302, 303], true), '管理员带 CSRF 重试应重定向，实际 ' . $retry['status']);
        $fulfilled = PaymentGatewayService::findByTradeNo($tradeNo);
        check(is_array($fulfilled) && (string) $fulfilled['fulfillment_status'] === 'fulfilled', '重试后履约状态应为 fulfilled');
        check((int) ($fulfilled['fulfillment_attempts'] ?? 0) === 2, '重试后尝试次数应为 2');
        check((string) $fulfilled['fulfillment_error_code'] === '', '重试成功后应清除错误码');
        $order = AiOrder::find($orderId);
        check(is_array($order) && (string) $order['status'] === 'paid' && (int) ($order['task_id'] ?? 0) > 0, '重试后 AI 订单应完成履约');
        check((int) Db::value('SELECT COUNT(*) FROM ai_jobs WHERE user_id = ?', [(int) $user['id']]) === 1, '重试后应只有一个 AI 任务');
        $retryAudit = (int) Db::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'payment.fulfillment_retried' AND target_type = 'payment_transaction' AND target_id = ?", [(int) $tx['id']]);
        check($retryAudit === 1, '重试应写入 payment.fulfillment_retried 审计');
        $adminAudit = (int) Db::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.payment_fulfillment_retry' AND target_type = 'payment_transaction' AND target_id = ?", [(int) $tx['id']]);
        check($adminAudit === 1, '后台重试应写入管理员审计');
    } finally {
        v326_drop_trigger('trg_v326_fail_ai_jobs');
        logout();
        $GLOBALS['config']['ai']['sync'] = $oldSync;
    }
});
