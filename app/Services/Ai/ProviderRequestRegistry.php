<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Db;
use RuntimeException;
use Throwable;

/**
 * v2.1.6 专项 B：Provider 请求结果状态与费用核对登记处。
 *
 * 设计要点：
 * - 每个 Provider 请求有独立 request_id；业务幂等标识 business_key 跨重试保持稳定。
 * - 同一 business_key 用数据库命名锁串行化预约；SUCCEEDED / SENT_UNKNOWN /
 *   RECONCILIATION_REQUIRED 等未决结果禁止再次提交，绝不因客户端超时盲目重发。
 * - 状态转换在单事务内完成（行锁 + version 乐观锁），并将每次变更写入操作审计。
 * - 不虚构用户扣费/退款：本项目 Provider 实际成本未进入用户账务体系，
 *   这里只记录 cost_status，供人工对账使用。
 */
final class ProviderRequestRegistry
{
    public const NOT_SENT = 'NOT_SENT';
    public const SENT_UNKNOWN = 'SENT_UNKNOWN';
    public const ACCEPTED = 'ACCEPTED';
    public const SUCCEEDED = 'SUCCEEDED';
    public const FAILED_FINAL = 'FAILED_FINAL';
    public const RETRYABLE = 'RETRYABLE';
    public const RECONCILIATION_REQUIRED = 'RECONCILIATION_REQUIRED';

    private const TRANSITIONS = [
        self::NOT_SENT => [self::ACCEPTED, self::SUCCEEDED, self::FAILED_FINAL, self::RETRYABLE, self::RECONCILIATION_REQUIRED, self::SENT_UNKNOWN],
        self::SENT_UNKNOWN => [self::ACCEPTED, self::SUCCEEDED, self::FAILED_FINAL, self::RETRYABLE, self::RECONCILIATION_REQUIRED],
        self::ACCEPTED => [self::SUCCEEDED, self::FAILED_FINAL, self::RECONCILIATION_REQUIRED],
        self::SUCCEEDED => [],
        self::FAILED_FINAL => [],
        self::RETRYABLE => [],
        self::RECONCILIATION_REQUIRED => [self::SUCCEEDED, self::FAILED_FINAL, self::RETRYABLE],
    ];

    /** 构造跨重试稳定的业务幂等键：不含 execution_id / request_id。 */
    public static function businessKey(
        int $workflowId,
        int $stepId,
        string $type,
        string $kind,
        array $input
    ): string {
        $payload = json_encode(
            ['workflow' => $workflowId, 'step' => $stepId, 'type' => $type, 'kind' => $kind, 'input' => $input],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        return substr(hash('sha256', $payload === false ? $workflowId . '|' . $stepId . '|' . $kind : $payload), 0, 64);
    }

    /**
     * 预约一次 Provider 调用。返回含 request_id 的记录。
     * 同键已有未决/成功结果时抛 ProcessingException（retryable=false），调用方不得发出网络请求。
     *
     * @return array<string,mixed>
     */
    public static function start(
        string $businessKey,
        string $provider,
        string $kind = 'text',
        ?int $workflowId = null,
        ?int $stepId = null,
        ?string $executionId = null
    ): array {
        $lockName = 'v216.pr.' . substr(hash('sha256', $businessKey), 0, 32);
        $locked = (int) Db::value('SELECT GET_LOCK(?, 5)', [$lockName]);
        if ($locked !== 1) {
            throw new RuntimeException('Provider 请求登记锁获取失败，禁止发送未登记请求');
        }
        try {
            $previous = Db::fetch(
                'SELECT id, request_id, status, error_class FROM ai_provider_requests
                 WHERE business_key = ? ORDER BY id DESC LIMIT 1',
                [$businessKey]
            );
            if ($previous !== null) {
                $status = (string) $previous['status'];
                if (in_array($status, [
                    self::NOT_SENT, self::SENT_UNKNOWN, self::ACCEPTED,
                    self::SUCCEEDED, self::RECONCILIATION_REQUIRED,
                ], true)) {
                    throw new ProcessingException(
                        'duplicate_provider_request',
                        '同一业务幂等键存在结果未决或已成功的 Provider 请求，禁止重复提交',
                        false
                    );
                }
                if ($status === self::FAILED_FINAL) {
                    throw new ProcessingException(
                        'rejected_final',
                        '同一业务幂等键的 Provider 请求已明确失败，禁止重复提交',
                        false
                    );
                }
            }
            $requestId = bin2hex(random_bytes(16));
            Db::insert('ai_provider_requests', [
                'request_id' => $requestId,
                'business_key' => $businessKey,
                'workflow_id' => $workflowId,
                'step_id' => $stepId,
                'execution_id' => $executionId,
                'provider' => mb_substr($provider, 0, 40),
                'kind' => mb_substr($kind, 0, 24),
                'status' => self::NOT_SENT,
                'request_at' => date('Y-m-d H:i:s'),
            ]);
            $row = Db::fetch('SELECT * FROM ai_provider_requests WHERE request_id = ?', [$requestId]);
            if ($row === null) {
                throw new RuntimeException('Provider 请求登记写入失败');
            }
            return $row;
        } finally {
            Db::value('SELECT RELEASE_LOCK(?)', [$lockName]);
        }
    }

    /**
     * 单事务状态转换：行锁 + version 乐观并发 + 审计日志。
     *
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    public static function transition(
        string $requestId,
        string $to,
        array $extra = [],
        string $actor = 'system',
        string $reason = ''
    ): array {
        if (!isset(self::TRANSITIONS[$to])) {
            throw new RuntimeException('未知的 Provider 请求状态：' . $to);
        }
        return Db::transaction(static function () use ($requestId, $to, $extra, $actor, $reason): array {
            $row = Db::fetch('SELECT * FROM ai_provider_requests WHERE request_id = ? FOR UPDATE', [$requestId]);
            if ($row === null) {
                throw new RuntimeException('Provider 请求记录不存在');
            }
            $from = (string) $row['status'];
            if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
                throw new RuntimeException('非法的 Provider 请求状态转换：' . $from . ' -> ' . $to);
            }
            $allowed = ['http_status', 'error_class', 'remote_task_id', 'cost_status', 'cost_reference', 'response_at'];
            $set = [];
            foreach ($allowed as $column) {
                if (array_key_exists($column, $extra)) {
                    $set[$column] = $extra[$column];
                }
            }
            $set['status'] = $to;
            $set['version'] = (int) $row['version'] + 1;
            if (!isset($set['response_at'])) {
                $set['response_at'] = date('Y-m-d H:i:s');
            }
            $updated = Db::update('ai_provider_requests', $set, 'request_id = ? AND version = ?', [$requestId, $row['version']]);
            if ($updated !== 1) {
                throw new RuntimeException('Provider 请求状态并发更新冲突');
            }
            Db::insert('ai_provider_request_ops', [
                'request_id' => $requestId,
                'actor' => mb_substr($actor, 0, 128),
                'action' => 'transition',
                'from_status' => $from,
                'to_status' => $to,
                'reason' => mb_substr($reason, 0, 255),
            ]);
            $fresh = Db::fetch('SELECT * FROM ai_provider_requests WHERE request_id = ?', [$requestId]);
            if ($fresh === null) {
                throw new RuntimeException('Provider 请求状态回读失败');
            }
            return $fresh;
        });
    }

    /** 把 Provider 异常映射为显式结果状态；不确定结果绝不当成可安全重试。 */
    public static function classify(Throwable $e): string
    {
        if ($e instanceof ProcessingException) {
            // 请求已发出的不确定结果优先于 legacy retryable 标志：
            // 5xx / 超时 / 408 / 响应异常不得因布尔标志被自动重放。
            if (in_array($e->category, [
                'server_error', 'unknown_result', 'read_timeout', 'total_timeout',
            ], true)) {
                return self::RECONCILIATION_REQUIRED;
            }
            if ($e->category === 'rate_limited' || $e->retryable) {
                return self::RETRYABLE;
            }
            if (in_array($e->category, [
                'auth_error', 'validation_error', 'unsupported_file',
                'file_too_large', 'input_error',
            ], true)) {
                return self::FAILED_FINAL;
            }
            // 请求已发出：读取超时、5xx、响应异常、部分写入等均需对账，不自动重放。
            return self::RECONCILIATION_REQUIRED;
        }
        return self::RECONCILIATION_REQUIRED;
    }

    /** Provider 调用成功后登记；成本未进入用户账务体系时只标记 not_tracked。 */
    public static function markSucceeded(string $requestId, ?string $remoteTaskId = null): array
    {
        return self::transition($requestId, self::SUCCEEDED, [
            'remote_task_id' => $remoteTaskId,
            'cost_status' => 'not_tracked',
            'error_class' => null,
        ], 'worker', 'provider_success');
    }

    /** Provider 调用异常后登记；不改变工作流侧原有异常传播行为。 */
    public static function markFailure(string $requestId, Throwable $e, ?int $httpStatus = null): string
    {
        $status = self::classify($e);
        $errorClass = $e instanceof ProcessingException ? $e->category : get_class($e);
        self::transition($requestId, $status, [
            'http_status' => $httpStatus,
            'error_class' => mb_substr($errorClass, 0, 64),
            'cost_status' => $status === self::RETRYABLE ? 'not_charged' : 'unknown',
        ], 'worker', 'provider_failure');
        return $status;
    }

    public static function current(string $requestId): string
    {
        $status = Db::value('SELECT status FROM ai_provider_requests WHERE request_id = ?', [$requestId]);
        return $status === null ? '' : (string) $status;
    }

    /** 人工对账：重复执行相同结论不产生二次状态变更。 */
    public static function reconcile(
        string $requestId,
        string $to,
        string $actor,
        string $reason,
        ?string $remoteTaskId = null
    ): array {
        if (!in_array($to, [self::SUCCEEDED, self::FAILED_FINAL, self::RETRYABLE], true)) {
            throw new RuntimeException('对账结论必须是 SUCCEEDED / FAILED_FINAL / RETRYABLE');
        }
        if (trim($reason) === '') {
            throw new RuntimeException('对账必须填写原因');
        }
        $current = self::current($requestId);
        if ($current === $to) {
            $row = Db::fetch('SELECT * FROM ai_provider_requests WHERE request_id = ?', [$requestId]);
            if ($row === null) {
                throw new RuntimeException('Provider 请求记录不存在');
            }
            return $row; // 重复对账幂等
        }
        return self::transition($requestId, $to, [
            'remote_task_id' => $remoteTaskId,
            'cost_status' => 'reconciled',
            'error_class' => null,
        ], $actor, $reason);
    }

    /** @return list<array<string,mixed>> */
    public static function pendingReconciliation(int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return Db::fetchAll(
            "SELECT request_id, business_key, workflow_id, step_id, provider, kind, status,
                    error_class, request_at, created_at
             FROM ai_provider_requests
             WHERE status IN (?, ?) ORDER BY id ASC LIMIT {$limit}",
            [self::SENT_UNKNOWN, self::RECONCILIATION_REQUIRED]
        );
    }
}
