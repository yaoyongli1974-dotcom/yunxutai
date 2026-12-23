<?php
declare(strict_types=1);


use App\Core\Db;
use App\Services\FamilySearchService;
use App\Services\PaymentGatewayService;
use App\Core\HttpException;

/**
 * v3.1 U2 / U4 回归测试。
 *
 * U2：全文检索架构下的中文关键词检索仍应命中，且隐私口径不因改为 MATCH 而放宽。
 * U4：非 demo 支付渠道必须显式拒绝，不得静默降级为演示支付。
 */

test('v3.1 U2 全文检索开关为布尔可读', function (): void {
    $v = config('search.fulltext_enabled', null);
    check(is_bool($v), 'search.fulltext_enabled 应为布尔值，实际 ' . var_export($v, true));
});

test('v3.1 U2 中文关键词命中家族人物', function (): void {
    $owner = make_family_user('v31-u2');
    $familyId = \App\Services\FamilyService::create(
        $owner,
        'v3.1 检索家族',
        'v31-u2-' . bin2hex(random_bytes(3)),
        ['privacy' => 'private']
    );
    $personId = \App\Services\FamilyPersonService::create($owner, $familyId, [
        'name' => '检索验证人物',
        'is_deceased' => 1,
        'privacy' => 'family',
        'biography' => '生平记载见于江南水乡的族谱抄本',
    ]);
    check($personId > 0, '人物创建失败');

    $res = FamilySearchService::search($owner, $familyId, ['q' => '检索', 'scope' => 'persons']);
    $hit = false;
    foreach ($res['persons'] as $row) {
        if ((int) $row['id'] === $personId) {
            $hit = true;
        }
    }
    check($hit, '全文/LIKE 检索应命中刚创建的人物');
});

test('v3.1 U2 检索对局外人仍保持 404', function (): void {
    $owner = make_family_user('v31-u2-own');
    $outsider = make_family_user('v31-u2-out');
    $familyId = \App\Services\FamilyService::create(
        $owner,
        'v3.1 私密家族',
        'v31-u2p-' . bin2hex(random_bytes(3)),
        ['privacy' => 'private']
    );
    $blocked = false;
    try {
        FamilySearchService::search($outsider, $familyId, ['q' => '检索', 'scope' => 'all']);
    } catch (HttpException $e) {
        $blocked = $e->getStatusCode() === 404;
    }
    check($blocked, '局外人检索私密家族应 404');
});

test('v3.1 U4 非 demo 未支持支付渠道显式拒绝', function (): void {
    $user = make_family_user('v31-u4');
    $rejected = false;
    try {
        PaymentGatewayService::createTransaction($user, 'storage_plan', 1, 100, 'alipay');
    } catch (HttpException $e) {
        $rejected = $e->getStatusCode() === 409;
    }
    check($rejected, 'alipay 渠道未接入应 409 拒绝，不得静默降级 demo');
});

test('v3.1 U4 demo 支付渠道仍可创建交易且默认驱动为 demo', function (): void {
    check((string) config('payment.driver', '') === 'demo', '默认支付驱动应为 demo');
    $user = make_family_user('v31-u4-demo');
    $tx = PaymentGatewayService::createTransaction($user, 'storage_plan', 1, 100, 'demo');
    check((string) ($tx['provider'] ?? '') === 'demo', 'demo 交易 provider 应为 demo');
    check((string) ($tx['status'] ?? '') === 'pending', 'demo 交易初始状态应为 pending');
    check(trim((string) ($tx['trade_no'] ?? '')) !== '', 'demo 交易应生成交易号');
});

test('v3.1 U4 支付死配置已移除', function (): void {
    foreach (['wechat_mchid', 'wechat_api_v3_key', 'alipay_app_id', 'alipay_private_key', 'alipay_public_key'] as $key) {
        check(config('payment.' . $key, '__missing__') === '__missing__', 'payment.' . $key . ' 应已移除');
    }
});
