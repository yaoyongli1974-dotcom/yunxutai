<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\PaymentGatewayService;

/**
 * 管理后台 · 支付交易与履约状态管理。
 * 仅允许平台管理员查看交易履约状态并对 recovery_required 交易执行受控重试；
 * 重试不会修改金额、币种、用户、渠道或支付状态。
 */
final class PaymentTransactionController
{
    public function index(Request $request): Response
    {
        $this->guard();

        $status = (string) $request->input('status', '');
        if (!in_array($status, ['', 'pending', 'paid', 'failed', 'refunded', 'closed'], true)) {
            $status = '';
        }
        $fulfillment = (string) $request->input('fulfillment_status', '');
        if (!in_array($fulfillment, ['', 'pending', 'processing', 'fulfilled', 'failed', 'recovery_required', 'not_required'], true)) {
            $fulfillment = '';
        }
        $q = trim((string) $request->input('q', ''));
        if (mb_strlen($q) > 80) {
            $q = mb_substr($q, 0, 80);
        }

        $where = '1 = 1';
        $params = [];
        if ($status !== '') {
            $where .= ' AND t.status = ?';
            $params[] = $status;
        }
        if ($fulfillment !== '') {
            $where .= ' AND t.fulfillment_status = ?';
            $params[] = $fulfillment;
        }
        if ($q !== '') {
            $where .= ' AND (t.trade_no LIKE ? OR t.provider_trade_no LIKE ? OR t.provider_trade_no = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $q;
        }

        $total = (int) (Db::value("SELECT COUNT(*) FROM payment_transactions t WHERE {$where}", $params) ?? 0);
        $paginator = Paginator::fromRequest($request, $total, 20);
        $rows = Db::fetchAll(
            "SELECT t.*, u.email AS user_email, u.display_name AS user_name
             FROM payment_transactions t
             LEFT JOIN users u ON u.id = t.user_id
             WHERE {$where}
             ORDER BY FIELD(t.fulfillment_status, 'recovery_required', 'failed', 'pending', 'processing', 'fulfilled', 'not_required'),
                      t.id DESC
             LIMIT {$paginator->perPage} OFFSET {$paginator->offset}",
            $params
        );

        foreach ($rows as &$row) {
            $row['biz_summary'] = $this->bizSummary($row);
            $row['recent_audits'] = $this->recentAudits((int) $row['id']);
        }
        unset($row);

        return View::render('admin/payment-transactions', [
            'title' => '支付交易履约',
            'noindex' => true,
            'active' => 'payment-transactions',
            'rows' => $rows,
            'status' => $status,
            'fulfillmentStatus' => $fulfillment,
            'q' => $q,
            'paginator' => $paginator,
            'total' => $total,
        ]);
    }

    public function retry(Request $request, string $tradeNo): Response
    {
        Csrf::verify($request);
        $this->guard();

        $tradeNo = trim($tradeNo);
        if ($tradeNo === '') {
            throw new HttpException(404, '交易单不存在');
        }

        $tx = PaymentGatewayService::retryFulfillment($tradeNo);
        $fulfillment = (string) ($tx['fulfillment_status'] ?? PaymentGatewayService::FULFILLMENT_PENDING);
        if ($fulfillment === PaymentGatewayService::FULFILLMENT_FULFILLED) {
            Audit::log('admin.payment_fulfillment_retry', 'payment_transaction', (int) ($tx['id'] ?? 0), [
                'trade_no' => $tradeNo,
                'result' => 'fulfilled',
            ]);
            Flash::success('履约重试成功，交易 ' . $tradeNo . ' 的业务权益已确认。');
        } else {
            $code = (string) ($tx['fulfillment_error_code'] ?? 'RECOVERY_REQUIRED');
            $message = (string) ($tx['fulfillment_error'] ?? '履约仍待恢复');
            Audit::log('admin.payment_fulfillment_retry', 'payment_transaction', (int) ($tx['id'] ?? 0), [
                'trade_no' => $tradeNo,
                'result' => 'recovery_required',
                'error_code' => $code,
                'error' => $message,
            ]);
            Flash::error('履约重试尚未成功（' . $code . '）：' . $message . '，请核对业务订单后再次处理。');
        }

        return Response::redirect('/admin/payment-transactions');
    }

    /** @param array<string,mixed> $row */
    private function bizSummary(array $row): string
    {
        $bizType = (string) ($row['biz_type'] ?? '');
        $bizId = (int) ($row['biz_id'] ?? 0);
        if ($bizType === 'ai_order' && $bizId > 0) {
            $order = Db::fetch('SELECT id, status, service_slug, task_id FROM ai_orders WHERE id = ? LIMIT 1', [$bizId]);
            if ($order === null) {
                return 'AI 订单 #' . $bizId . '（不存在）';
            }
            return sprintf(
                'AI 订单 #%d · %s · %s · job#%s',
                $bizId,
                (string) $order['service_slug'],
                (string) $order['status'],
                (int) ($order['task_id'] ?? 0) > 0 ? (string) (int) $order['task_id'] : '-'
            );
        }
        if ($bizType === 'service_request' && $bizId > 0) {
            $request = Db::fetch('SELECT id, status, quoted_price_cents FROM service_requests WHERE id = ? LIMIT 1', [$bizId]);
            if ($request === null) {
                return '服务申请 #' . $bizId . '（不存在）';
            }
            return sprintf('服务申请 #%d · %s · 报价 %d 分', $bizId, (string) $request['status'], (int) $request['quoted_price_cents']);
        }
        if ($bizType === 'storage_plan') {
            $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
            if (is_array($payload)) {
                return sprintf(
                    '存储套餐 %s · %s#%d',
                    (string) ($payload['plan_slug'] ?? '?'),
                    (string) ($payload['owner_type'] ?? '?'),
                    (int) ($payload['owner_id'] ?? 0)
                );
            }
            return '存储套餐（订单数据缺失）';
        }
        return $bizType . ($bizId > 0 ? ' #' . $bizId : '');
    }

    /** @return list<array<string,mixed>> */
    private function recentAudits(int $txId): array
    {
        return Db::fetchAll(
            "SELECT action, meta, created_at
             FROM audit_logs
             WHERE target_type = 'payment_transaction' AND target_id = ?
             ORDER BY id DESC LIMIT 5",
            [$txId]
        );
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
