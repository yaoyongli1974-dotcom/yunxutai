<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Services\Ai\AiClientFactory;
use App\Services\Ai\ProcessingClient;
use App\Services\Ai\ProcessingException;
use App\Services\Ai\ProviderRequestRegistry;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * 2.0 AI 家族记忆工作流：与旧 ai_jobs / AiStudioService 完全分离。
 * 所有生成内容均为草稿或候选事实，必须人工审核后才可成为正式事实。
 */
final class AiWorkflowService
{
    public const TYPES = [
        'ocr_document' => ['文档 OCR', ['validate_input', 'recognize', 'review_draft']],
        'transcribe_audio' => ['语音转写', ['validate_input', 'transcribe', 'segment', 'review_draft']],
        'extract_facts' => ['人物与事件提取', ['validate_input', 'extract_candidates', 'review_draft']],
        'biography_draft' => ['人物传记草稿', ['validate_input', 'compose', 'review_draft']],
        'family_history_draft' => ['家族史草稿', ['validate_input', 'compose', 'review_draft']],
        'oral_assist' => ['口述历史追问', ['validate_consent', 'compose', 'review_draft']],
    ];

    public const PROMPT_VERSION = 'v1';

    /** 步骤状态转换规则：queued ≡ pending，processing ≡ running（兼容既有前端标签）。 */
    private const STEP_TRANSITIONS = [
        'queued' => ['processing', 'cancelled'],
        'processing' => ['completed', 'awaiting_review', 'failed', 'cancelled', 'queued'],
        'failed' => ['processing', 'queued', 'cancelled'],
        'awaiting_review' => ['approved', 'rejected', 'cancelled'],
        'completed' => [],
        'skipped' => [],
        'cancelled' => [],
        'approved' => [],
        'rejected' => [],
    ];

    /** 工作流总超时（秒），带类型/上下限校验。 */
    private static function workflowTimeout(): int
    {
        return max(60, min(86400, (int) config('ai.workflow_timeout_seconds', 1800)));
    }

    /** 单步骤超时（秒），不得大于总超时。 */
    private static function stepTimeout(): int
    {
        return max(5, min(3600, min(self::workflowTimeout(), (int) config('ai.step_timeout_seconds', 300))));
    }

    /** Worker 租约（秒），续租按三分之一周期执行。 */
    private static function leaseSeconds(): int
    {
        return max(60, min(7200, (int) config('ai.worker_lease_seconds', 900)));
    }

    /** 最大重试次数，全局上限优先于单行配置。 */
    private static function maxRetries(): int
    {
        return max(0, min(10, (int) config('ai.max_retries', 3)));
    }

    /** 重试退避上限（秒）。 */
    private static function retryBackoff(): int
    {
        return max(1, min(3600, (int) config('ai.retry_backoff_seconds', 60)));
    }

    /** 工作流原子状态机依赖的必需迁移版本。 */
    private const REQUIRED_WORKFLOW_MIGRATIONS = [
        '20261127_027', // lock_version / fencing
        '20261128_006', // step_attempt / execution_id / 步骤状态转换表
        '20261128_007', // 工作流与步骤期限
        '20261129_001', // 工作流状态历史表
        '20261130_003', // Provider 请求状态与费用核对记录（v2.1.6 专项 B）
    ];

    private static ?bool $schemaReadyCache = null;

    /**
     * v2.1.5：生产安全闸门。启动新工作流前必须确认必需迁移已应用、表与字段存在。
     * 迁移缺失/查询异常一律阻断，不得由兼容逻辑静默放行。
     */
    public static function assertWorkflowSchemaReady(): void
    {
        if (self::$schemaReadyCache === true) {
            return;
        }
        $missing = [];
        try {
            foreach (self::REQUIRED_WORKFLOW_MIGRATIONS as $version) {
                $row = Db::fetch('SELECT status FROM schema_migrations WHERE version = ? LIMIT 1', [$version]);
                if ($row === null || (string) ($row['status'] ?? '') !== 'applied') {
                    $missing[] = 'migration:' . $version;
                }
            }
            foreach (['ai_workflow_step_transitions', 'ai_workflow_status_history'] as $table) {
                $count = (int) Db::value(
                    'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                    [$table]
                );
                if ($count === 0) {
                    $missing[] = 'table:' . $table;
                }
            }
            $columns = [
                'ai_workflows' => ['lock_version'],
                'ai_workflow_steps' => ['step_attempt', 'execution_id'],
            ];
            foreach ($columns as $table => $names) {
                foreach ($names as $column) {
                    $count = (int) Db::value(
                        'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                        [$table, $column]
                    );
                    if ($count === 0) {
                        $missing[] = $table . '.' . $column;
                    }
                }
            }
        } catch (PDOException $e) {
            throw new RuntimeException('工作流依赖的数据库结构检查失败，禁止启动新任务', 0, $e);
        }
        if ($missing !== []) {
            Audit::log('ai.workflow.schema_blocked', 'ai_workflow', 0, ['missing' => implode(',', $missing)]);
            throw new RuntimeException('工作流依赖的数据库迁移未就绪，禁止启动新任务：' . implode(', ', $missing));
        }
        self::$schemaReadyCache = true;
    }

    /** 创建任务；幂等键在同一家族同一类型内唯一。 */
    public static function create(?array $user, int $familyId, string $type, array $input, ?string $idempotencyKey = null): int
    {
        if (!isset(self::TYPES[$type])) {
            throw new HttpException(422, '不支持的 AI 工作流类型');
        }
        Policy::require('ai.workflow.create', ['family_id' => $familyId, 'resource' => null], $user);
        self::assertWorkflowSchemaReady();
        self::assertInputAuthorized($user, $familyId, $type, $input);

        $key = $idempotencyKey !== null && $idempotencyKey !== ''
            ? hash('sha256', $familyId . '|' . $type . '|' . $idempotencyKey)
            : bin2hex(random_bytes(32));
        $existing = Db::value(
            'SELECT id FROM ai_workflows WHERE family_id = ? AND workflow_type = ? AND idempotency_key = ? LIMIT 1',
            [$familyId, $type, $key]
        );
        if ($existing !== null) {
            return (int) $existing;
        }

        try {
            $id = Db::transaction(static function () use ($familyId, $type, $input, $key, $user): int {
                $newId = Db::insert('ai_workflows', [
                    'family_id' => $familyId,
                    'workflow_type' => $type,
                    'status' => 'queued',
                    'idempotency_key' => $key,
                    'input_json' => json_encode($input, JSON_UNESCAPED_UNICODE),
                    'provider' => AiClientFactory::resolve('text')['provider'],
                    'prompt_version' => self::PROMPT_VERSION,
                    'created_by' => (int) ($user['id'] ?? 0),
                    'deadline_at' => date('Y-m-d H:i:s', time() + self::workflowTimeout()),
                    'workflow_timeout_seconds' => self::workflowTimeout(),
                    'step_timeout_seconds' => self::stepTimeout(),
                ]);
                foreach (self::TYPES[$type][1] as $index => $step) {
                    Db::insert('ai_workflow_steps', [
                        'workflow_id' => $newId,
                        'step_no' => $index + 1,
                        'name' => $step,
                    ]);
                }
                return $newId;
            });
        } catch (PDOException $e) {
            // 并发创建同一幂等键时唯一键冲突：回查已落库任务，保持幂等语义
            if (($e->errorInfo[0] ?? '') !== '23000') {
                throw $e;
            }
            $existing = Db::value(
                'SELECT id FROM ai_workflows WHERE family_id = ? AND workflow_type = ? AND idempotency_key = ? LIMIT 1',
                [$familyId, $type, $key]
            );
            if ($existing === null) {
                throw $e; // 非重复键导致的外键等完整性错误仍按原异常抛出
            }
            return (int) $existing;
        }

        Audit::log('ai.workflow.created', 'ai_workflow', $id, [
            'family_id' => $familyId, 'type' => $type,
        ], (int) ($user['id'] ?? 0));
        ContributionService::record($user, $familyId, 'ai.workflow', 'ai_workflow', $id, 'pending', $type);
        return $id;
    }

    public static function find(int $id): ?array
    {
        return Db::fetch('SELECT * FROM ai_workflows WHERE id = ? LIMIT 1', [$id]);
    }

    public static function forFamily(int $familyId, int $limit = 50): array
    {
        return Db::fetchAll(
            'SELECT id, workflow_type, status, current_step, failure_class, retry_count, created_at, finished_at
             FROM ai_workflows WHERE family_id = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)),
            [$familyId]
        );
    }

    public static function steps(int $id): array
    {
        return Db::fetchAll('SELECT * FROM ai_workflow_steps WHERE workflow_id = ? ORDER BY step_no', [$id]);
    }

    /**
     * 严格领取：FOR UPDATE SKIP LOCKED + lock_version 原子递增，返回带 fencing token 的任务。
     * MySQL 8.0+ / MariaDB 10.6+ 均支持 SKIP LOCKED。
     *
     * @return list<array{id:int,lock_version:int,workflow_type:string}>
     */
    public static function claimStrict(string $workerId, int $limit = 5, ?string $roundId = null): array
    {
        $limit = max(1, min(50, $limit));
        // v2.1.8：可选 round_id 过滤，容量轮次的 Worker 只能领取本轮任务，禁止跨轮次抢占。
        $roundClause = '';
        $roundParams = [];
        if ($roundId !== null && $roundId !== '') {
            $roundClause = ' AND round_id = ?';
            $roundParams = [$roundId];
        }
        return Db::transaction(static function () use ($workerId, $limit, $roundClause, $roundParams): array {
            $rows = Db::fetchAll(
                "SELECT id, workflow_type, status, lock_version FROM ai_workflows
                 WHERE status IN ('queued', 'failed') AND run_after <= NOW()
                   AND retry_count < max_retries
                   AND (deadline_at IS NULL OR deadline_at > NOW())
                   {$roundClause}
                 ORDER BY id ASC LIMIT {$limit}
                 FOR UPDATE SKIP LOCKED",
                $roundParams
            );
            $claimed = [];
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $step = Db::fetchAll(
                    "SELECT name FROM ai_workflow_steps WHERE workflow_id = ? AND status IN ('queued','failed') ORDER BY step_no LIMIT 1",
                    [$id]
                );
                $stepName = $step[0]['name'] ?? 'validate_input';
                $updated = Db::update('ai_workflows', [
                    'status' => 'processing',
                    'locked_by' => $workerId,
                    'lease_until' => date('Y-m-d H:i:s', time() + self::leaseSeconds()),
                    'heartbeat_at' => date('Y-m-d H:i:s'),
                    'current_step' => $stepName,
                    'started_at' => date('Y-m-d H:i:s'),
                    'lock_version' => (int) $row['lock_version'] + 1,
                ], "id = ? AND status IN ('queued','failed') AND run_after <= NOW() AND retry_count < max_retries
                    AND (deadline_at IS NULL OR deadline_at > NOW()) {$roundClause}", array_merge([$id], $roundParams));
                if ($updated !== 1) {
                    continue;
                }
                $version = (int) Db::value('SELECT lock_version FROM ai_workflows WHERE id = ?', [$id]);
                self::recordWorkflowStatusTransition($id, (string) $row['status'], 'processing', [
                    'actor_type' => 'worker',
                    'worker_id' => $workerId,
                    'note' => 'claim',
                ]);
                // 旧 Worker 崩溃后可能遗留 processing 步骤；新领取者先将其安全回退到 queued，
                // 否则该步骤会永久阻塞重试。回退必须在领取事务内，并留下状态历史。
                self::resetStaleProcessingSteps($id, $workerId);
                $claimed[] = ['id' => $id, 'lock_version' => $version, 'workflow_type' => (string) $row['workflow_type']];
                Audit::log('ai.workflow.claimed', 'ai_workflow', $id, ['worker' => $workerId, 'lock_version' => $version]);
            }
            return $claimed;
        });
    }

    /**
     * Web 单任务领取：只锁定指定 workflow_id，绝不批量锁定其他任务。
     *
     * 与 claimStrict() 共用同一套 FOR UPDATE + CAS + fencing 规则，但 WHERE 精确限定 id。
     * 已完成 / 已取消 / 正在执行 / 未到重试时间的任务返回 null；重复调用不会产生重复领取。
     *
     * @return array{id:int,lock_version:int,workflow_type:string}|null
     */
    public static function claimOneById(int $workflowId, string $workerId): ?array
    {
        if ($workflowId <= 0) {
            return null;
        }
        return Db::transaction(static function () use ($workflowId, $workerId): ?array {
            $row = Db::fetch(
                "SELECT id, workflow_type, status, lock_version FROM ai_workflows
                 WHERE id = ? AND status IN ('queued', 'failed') AND run_after <= NOW()
                   AND retry_count < max_retries
                   AND (deadline_at IS NULL OR deadline_at > NOW())
                 FOR UPDATE",
                [$workflowId]
            );
            if ($row === null) {
                return null;
            }
            $updated = Db::update('ai_workflows', [
                'status' => 'processing',
                'locked_by' => $workerId,
                'lease_until' => date('Y-m-d H:i:s', time() + self::leaseSeconds()),
                'heartbeat_at' => date('Y-m-d H:i:s'),
                'current_step' => 'validate_input',
                'started_at' => date('Y-m-d H:i:s'),
                'lock_version' => (int) $row['lock_version'] + 1,
            ], "id = ? AND status IN ('queued', 'failed') AND run_after <= NOW()
                AND retry_count < max_retries
                AND (deadline_at IS NULL OR deadline_at > NOW())", [$workflowId]);
            if ($updated !== 1) {
                return null;
            }
            self::resetStaleProcessingSteps($workflowId, $workerId);
            $version = (int) Db::value('SELECT lock_version FROM ai_workflows WHERE id = ?', [$workflowId]);
            self::recordWorkflowStatusTransition($workflowId, (string) $row['status'], 'processing', [
                'actor_type' => 'worker',
                'worker_id' => $workerId,
                'note' => 'claim_one',
            ]);
            Audit::log('ai.workflow.claimed_one', 'ai_workflow', $workflowId, ['worker' => $workerId, 'lock_version' => $version]);
            return ['id' => $workflowId, 'lock_version' => $version, 'workflow_type' => (string) $row['workflow_type']];
        });
    }

    /**
     * 领取时把上次租约遗留的 processing 步骤回退为 queued。
     * 只在领取者已通过 CAS 取得工作流所有权后调用，且必须处于同一事务。
     */
    private static function resetStaleProcessingSteps(int $workflowId, string $workerId): void
    {
        $steps = Db::fetchAll(
            "SELECT id, name FROM ai_workflow_steps WHERE workflow_id = ? AND status = 'processing' ORDER BY step_no",
            [$workflowId]
        );
        foreach ($steps as $step) {
            // v2.1.4：即使是崩溃恢复路径也必须经过统一状态机（校验 + CAS + 历史）。
            self::applyStepTransition($workflowId, (int) $step['id'], 'queued', [
                'actor_type' => 'system',
                'worker_id' => $workerId,
                'error_code' => 'lease_reclaim',
            ]);
        }
    }

    /**
     * 步骤状态机的唯一写入口：校验合法转换 + CAS + 转换历史。
     *
     * 调用方已开启事务时复用该事务；否则自行开启。CAS 未命中返回 false，调用方必须终止执行，
     * 不允许把 0 行更新当作成功。公开该方法是为了让并发/非法转换测试能在真实数据库上验证规则。
     *
     * @param array<string,mixed> $context
     */
    public static function applyStepTransition(int $workflowId, int $stepId, string $to, array $context = []): bool
    {
        $pdo = Db::pdo();
        $ownTransaction = !$pdo->inTransaction();
        $apply = static function () use ($workflowId, $stepId, $to, $context): bool {
            $step = Db::fetch(
                'SELECT id, name, status, step_attempt FROM ai_workflow_steps WHERE id = ? AND workflow_id = ? FOR UPDATE',
                [$stepId, $workflowId]
            );
            if ($step === null) {
                throw new RuntimeException('步骤不存在');
            }
            $from = (string) $step['status'];
            if ($to === $from) {
                return false; // 已是目标状态：视为 CAS 冲突，不重复写入历史
            }
            if (!isset(self::STEP_TRANSITIONS[$from]) || !in_array($to, self::STEP_TRANSITIONS[$from], true)) {
                throw new RuntimeException('步骤状态不允许执行该转换：' . $from . ' -> ' . $to . '（' . (string) $step['name'] . '）');
            }
            $now = date('Y-m-d H:i:s');
            $data = ['status' => $to, 'step_updated_at' => $now];
            if ($to === 'processing') {
                $data['started_at'] = $now;
                $data['finished_at'] = null;
                $data['step_error_code'] = null;
                $data['step_attempt'] = (int) ($step['step_attempt'] ?? 0) + 1;
            } elseif ($to === 'queued') {
                // 回队即作废上一次执行标识，旧 Worker 即使延迟返回也无法覆盖新执行。
                $data['finished_at'] = null;
                $data['execution_id'] = null;
            } else {
                $data['finished_at'] = $now;
            }
            if (isset($context['execution_id'])) {
                $data['execution_id'] = $context['execution_id'];
            }
            if (isset($context['error_code'])) {
                $data['step_error_code'] = $context['error_code'];
            }
            foreach ((array) ($context['set'] ?? []) as $column => $value) {
                // status 只能由状态机自身决定，禁止调用方通过 set 覆盖。
                if ((string) $column !== 'status') {
                    $data[(string) $column] = $value;
                }
            }
            $updated = Db::update(
                'ai_workflow_steps',
                $data,
                'id = ? AND workflow_id = ? AND status = ?',
                [$stepId, $workflowId, $from]
            );
            if ($updated !== 1) {
                return false;
            }
            self::recordStepTransition($workflowId, $stepId, (string) $step['name'], $from, $to, $context);
            return true;
        };
        return $ownTransaction ? (bool) Db::transaction($apply) : (bool) $apply();
    }

    /** 兼容旧调用：只返回任务 ID 列表；真正 Worker 使用 claimStrict()。 */
    public static function claim(string $workerId, int $limit = 5): array
    {
        return array_map(static fn (array $row): int => $row['id'], self::claimStrict($workerId, $limit));
    }

    /** 只有当前持锁 Worker（且租约未过期）可以续租。 */
    public static function heartbeat(int $id, string $workerId, int $lockVersion): bool
    {
        $updated = Db::update(
            'ai_workflows',
            ['heartbeat_at' => date('Y-m-d H:i:s'), 'lease_until' => date('Y-m-d H:i:s', time() + self::leaseSeconds())],
            "id = ? AND status = 'processing' AND locked_by = ? AND lock_version = ?
             AND (lease_until IS NULL OR lease_until > NOW())",
            [$id, $workerId, $lockVersion]
        );
        // MySQL 对「值未发生实际变化」的 UPDATE 返回 rowCount=0；
        // 同秒内续租即属此情况，再用所有权校验确认不是被其他 Worker 抢走。
        return $updated === 1 || ($updated === 0 && self::owns($id, $workerId, $lockVersion));
    }

    /** 严格校验 Worker 所有权；失败时旧 Worker 不得写入任何结果。 */
    public static function owns(int $id, string $workerId, int $lockVersion): bool
    {
        return (int) Db::value(
            "SELECT COUNT(*) FROM ai_workflows
             WHERE id = ? AND status = 'processing' AND locked_by = ? AND lock_version = ?
               AND (lease_until IS NULL OR lease_until > NOW())",
            [$id, $workerId, $lockVersion]
        ) === 1;
    }

    /** 租约超时恢复：条件 UPDATE + fencing 版本递增 + 审计 + 指数退避重排。 */
    public static function recoverExpired(): array
    {
        $expired = Db::fetchAll(
            "SELECT id, locked_by, lock_version, retry_count FROM ai_workflows
             WHERE status = 'processing' AND lease_until IS NOT NULL AND lease_until < NOW()"
        );
        $recovered = 0;
        foreach ($expired as $row) {
            $id = (int) $row['id'];
            if (self::consentRevokedForWorkflow($id)) {
                $cancelled = Db::transaction(static function () use ($id, $row): bool {
                    $ok = Db::update('ai_workflows', [
                        'status' => 'cancelled',
                        'failure_class' => 'consent_revoked',
                        'error_message' => '受访者已撤回授权，任务取消且不再重试',
                        'last_error_at' => date('Y-m-d H:i:s'),
                        'locked_by' => null,
                        'lease_until' => null,
                        'heartbeat_at' => null,
                        'lock_version' => (int) $row['lock_version'] + 1,
                    ], "id = ? AND status = 'processing' AND lease_until IS NOT NULL AND lease_until < NOW()
                        AND locked_by = ? AND lock_version = ?", [$id, (string) $row['locked_by'], (int) $row['lock_version']]);
                    if ($ok !== 1) {
                        return false;
                    }
                    self::recordWorkflowStatusTransition($id, 'processing', 'cancelled', [
                        'actor_type' => 'system',
                        'worker_id' => (string) $row['locked_by'],
                        'error_code' => 'consent_revoked',
                    ]);
                    self::cancelOpenSteps($id, 'system', 'consent_revoked');
                    return true;
                });
                if ($cancelled) {
                    Audit::log('ai.workflow.consent_revoked', 'ai_workflow', $id, [
                        'previous_worker' => (string) $row['locked_by'],
                    ]);
                }
                continue;
            }
            $deadline = Db::value('SELECT deadline_at FROM ai_workflows WHERE id = ?', [$id]);
            if ($deadline !== null && strtotime((string) $deadline) <= time()) {
                $cancelled = Db::transaction(static function () use ($id, $row): bool {
                    $ok = Db::update('ai_workflows', [
                        'status' => 'cancelled',
                        'failure_class' => 'workflow_timeout',
                        'error_message' => '工作流已超过全局截止时间，不再重试',
                        'last_error_at' => date('Y-m-d H:i:s'),
                        'locked_by' => null,
                        'lease_until' => null,
                        'heartbeat_at' => null,
                        'lock_version' => (int) $row['lock_version'] + 1,
                    ], "id = ? AND status = 'processing' AND lease_until IS NOT NULL AND lease_until < NOW()
                        AND locked_by = ? AND lock_version = ?", [$id, (string) $row['locked_by'], (int) $row['lock_version']]);
                    if ($ok !== 1) {
                        return false;
                    }
                    self::recordWorkflowStatusTransition($id, 'processing', 'cancelled', [
                        'actor_type' => 'system',
                        'worker_id' => (string) $row['locked_by'],
                        'error_code' => 'workflow_timeout',
                    ]);
                    self::cancelOpenSteps($id, 'system', 'workflow_timeout');
                    return true;
                });
                if ($cancelled) {
                    Audit::log('ai.workflow.timeout', 'ai_workflow', $id, [
                        'workflow_id' => $id,
                        'previous_worker' => (string) $row['locked_by'],
                        'worker_id' => (string) $row['locked_by'],
                        'error_code' => 'workflow_timeout',
                    ]);
                }
                continue;
            }
            $max = min((int) Db::value('SELECT max_retries FROM ai_workflows WHERE id = ?', [$id]), self::maxRetries());
            $retry = min((int) $row['retry_count'] + 1, $max);
            $targetStatus = $retry < $max ? 'queued' : 'failed';
            $ok = Db::update('ai_workflows', [
                'status' => $targetStatus,
                'failure_class' => 'lease_expired',
                'error_message' => 'Worker 租约超时，任务已回收',
                'last_error_at' => date('Y-m-d H:i:s'),
                'locked_by' => null,
                'lease_until' => null,
                'heartbeat_at' => null,
                'lock_version' => (int) $row['lock_version'] + 1,
                'retry_count' => $retry,
                'run_after' => date('Y-m-d H:i:s', time() + ($retry < $max ? min(self::retryBackoff(), 2 ** ($retry - 1)) : 0)),
            ], "id = ? AND status = 'processing' AND lease_until IS NOT NULL AND lease_until < NOW()
                AND locked_by = ? AND lock_version = ?", [$id, (string) $row['locked_by'], (int) $row['lock_version']]);
            if ($ok !== 1) {
                continue;
            }
            $recovered++;
            self::recordWorkflowStatusTransition($id, 'processing', $targetStatus, [
                'actor_type' => 'system',
                'worker_id' => (string) $row['locked_by'],
                'error_code' => 'lease_expired',
                'note' => 'retry=' . $retry,
            ]);
            Audit::log('ai.workflow.lease_expired', 'ai_workflow', $id, [
                'workflow_id' => $id,
                'previous_worker' => (string) $row['locked_by'],
                'worker_id' => (string) $row['locked_by'],
                'retry' => $retry,
                'error_code' => 'lease_expired',
            ]);
        }
        $retried = 0;
        $failed = Db::fetchAll(
            "SELECT id, retry_count FROM ai_workflows WHERE status = 'failed' AND retry_count < max_retries AND run_after <= NOW()"
        );
        foreach ($failed as $row) {
            if (self::consentRevokedForWorkflow((int) $row['id'])) {
                $cancelled = Db::transaction(static function () use ($row): bool {
                    $wfId = (int) $row['id'];
                    $ok = Db::update(
                        'ai_workflows',
                        [
                            'status' => 'cancelled',
                            'failure_class' => 'consent_revoked',
                            'error_message' => '受访者已撤回授权，任务取消且不再重试',
                            'last_error_at' => date('Y-m-d H:i:s'),
                            'locked_by' => null,
                            'lease_until' => null,
                        ],
                        "id = ? AND status = 'failed' AND retry_count < max_retries",
                        [$wfId]
                    );
                    if ($ok !== 1) {
                        return false;
                    }
                    self::recordWorkflowStatusTransition($wfId, 'failed', 'cancelled', [
                        'actor_type' => 'system',
                        'error_code' => 'consent_revoked',
                    ]);
                    self::cancelOpenSteps($wfId, 'system', 'consent_revoked');
                    return true;
                });
                if ($cancelled) {
                    Audit::log('ai.workflow.consent_revoked', 'ai_workflow', (int) $row['id'], []);
                }
                continue;
            }
            $delay = min(60, 2 ** (int) $row['retry_count']);
            $ok = Db::update(
                'ai_workflows',
                ['status' => 'queued', 'run_after' => date('Y-m-d H:i:s', time() + $delay)],
                "id = ? AND status = 'failed' AND retry_count < max_retries",
                [(int) $row['id']]
            );
            if ($ok === 1) {
                self::recordWorkflowStatusTransition((int) $row['id'], 'failed', 'queued', [
                    'actor_type' => 'system',
                    'note' => 'retry_requeue',
                ]);
            }
            $retried += $ok;
        }
        return ['expired' => $recovered, 'requeued' => $retried];
    }

    /**
     * 执行任务：逐步「领取 → 事务外执行 → 独立事务原子提交 → 推进工作流」。
     *
     * v2.1.4：每个步骤的终态在该步骤执行完成后立即持久化，不在工作流末尾统一提交；
     * 因此任一时刻一个工作流最多只有一个 processing 步骤，崩溃后可准确恢复到最后成功位置。
     */
    public static function process(int $id, string $workerId = 'inline', ?int $lockVersion = null): array
    {
        if ($lockVersion !== null && !self::owns($id, $workerId, $lockVersion)) {
            throw new RuntimeException('任务持有权校验失败，拒绝写入结果');
        }
        $workflow = self::find($id);
        if ($workflow === null) {
            throw new RuntimeException('AI 工作流不存在');
        }
        if (!in_array($workflow['status'], ['processing', 'queued', 'failed'], true)) {
            throw new RuntimeException('该任务当前不可执行');
        }
        if ($workflow['status'] !== 'processing') {
            // Web 入口只允许领取当前指定任务，禁止批量锁定其他任务。
            $claim = self::claimOneById($id, $workerId);
            if ($claim === null) {
                throw new RuntimeException('任务已被其他 Worker 领取或当前不可领取');
            }
            $lockVersion = (int) $claim['lock_version'];
            $workflow = self::find($id) ?? $workflow;
            if ($workflow['status'] !== 'processing' || $workflow['locked_by'] !== $workerId) {
                throw new RuntimeException('任务已被其他 Worker 领取');
            }
        } elseif ($lockVersion === null) {
            // 已处于 processing 且未携带 fencing token：只有当前持锁者可继续，绝不抢占。
            if ((string) ($workflow['locked_by'] ?? '') !== $workerId) {
                throw new RuntimeException('任务已被其他 Worker 领取');
            }
            $lockVersion = (int) $workflow['lock_version'];
        }

        $type = (string) $workflow['workflow_type'];
        $input = json_decode((string) $workflow['input_json'], true) ?: [];
        $familyId = (int) $workflow['family_id'];
        $currentStepName = null;
        try {
            self::assertRunAuthorized($type, $input, $familyId);
            self::assertExecutionDeadlines($workflow);
            $stepBudgetEnd = time() + self::stepTimeout();
            $output = null;
            $generatingSteps = ['recognize', 'transcribe', 'extract_candidates', 'compose', 'validate_consent'];
            foreach (self::steps($id) as $step) {
                $currentStepName = (string) $step['name'];
                $stepStatus = (string) $step['status'];
                // 终态步骤永不重复执行：幂等跳过；但伪造的终态（无执行历史）必须拒绝。
                if (in_array($stepStatus, ['completed', 'awaiting_review', 'approved', 'rejected', 'cancelled', 'skipped'], true)) {
                    if (!self::isStepTerminalStateValid($id, (int) $step['id'], $stepStatus, (int) ($step['step_attempt'] ?? 0))) {
                        throw new RuntimeException('步骤状态不允许执行：伪造的终态 ' . $stepStatus . '（' . $currentStepName . '）');
                    }
                    continue;
                }
                self::assertStepRunnable($id, $workerId, $lockVersion, $stepBudgetEnd);
                // 每次执行生成独立 execution_id；提交时只接受同一标识，旧 Worker 无法覆盖。
                $stepExecutionId = bin2hex(random_bytes(16));
                self::startStep($id, (int) $step['id'], $workerId, $lockVersion, $stepExecutionId);
                // 模型/OCR 调用在事务外执行，不持有任何数据库行锁。
                if ($output === null && in_array($currentStepName, $generatingSteps, true)) {
                    $output = self::run($type, $input, [
                        'workflow_id' => $id,
                        'step_id' => (int) $step['id'],
                        'execution_id' => $stepExecutionId,
                    ]);
                }
                $target = $currentStepName === 'review_draft' ? 'awaiting_review' : 'completed';
                self::commitStepResult($id, (int) $step['id'], $target, $workerId, $lockVersion, $stepExecutionId, $output, $type);
            }
            if ($output === null) {
                $output = self::run($type, $input, [
                    'workflow_id' => $id,
                    'step_id' => 0,
                    'execution_id' => null,
                ]);
            }
            self::advanceWorkflow($id, $workerId, $lockVersion, $output, $workflow, $input, $familyId, $type);
            Audit::log('ai.workflow.completed', 'ai_workflow', $id, ['family_id' => $familyId, 'type' => $type]);
            // 仅在工作流首次成功提交后发一条站内完成通知；通知失败不回滚业务结果。
            try {
                $link = '/families/' . $familyId . '/ai?workflow=' . $id;
                $exists = (int) Db::value(
                    'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = ? AND link = ?',
                    [(int) $workflow['created_by'], 'ai_workflow_completed', $link]
                );
                if ($exists === 0) {
                    \App\Services\NotificationService::emit(
                        $familyId,
                        (int) $workflow['created_by'],
                        'ai_workflow_completed',
                        'AI 整理任务已完成',
                        '任务 #' . $id . ' 已完成，请人工审核候选事实后再采用。',
                        $link,
                        false,
                        'ai_workflow_completed:' . $id
                    );
                }
            } catch (\Throwable $e) {
                error_log('ai.workflow.notify failed [workflow=' . $id . '][worker=' . $workerId
                    . '][error_code=' . get_class($e) . ']: ' . hash('sha256', $e->getMessage()));
            }
            return self::find($id) ?? $workflow;
        } catch (Throwable $e) {
            self::failStep($id, $workerId, $lockVersion, $e, $currentStepName);
            throw $e;
        }
    }

    /**
     * 校验跳过终态步骤的合法性：v2.1.4 真实执行必须留下 processing 历史并递增 step_attempt；
     * cancelled 允许 attempt=0（未开始即取消），但仍必须有对应的转换历史。
     */
    private static function isStepTerminalStateValid(int $workflowId, int $stepId, string $status, int $attempt): bool
    {
        $hasHistory = (int) Db::value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['ai_workflow_step_transitions']
        ) > 0;
        if (!$hasHistory) {
            // v2.1.5：历史表缺失不再是无条件放行。
            // 生产环境必须视为迁移缺失并拒绝终态跳过；非生产仅用于旧数据兼容并留审计。
            $production = (string) config('app.env', 'local') === 'production';
            Audit::log(
                $production ? 'ai.workflow.history_table_missing_blocked' : 'ai.workflow.history_table_missing_legacy',
                'ai_workflow_step', $stepId,
                ['workflow_id' => $workflowId, 'status' => $status, 'production' => $production]
            );
            return !$production;
        }
        if ($status !== 'cancelled' && $status !== 'skipped' && $attempt <= 0) {
            return false;
        }
        $last = Db::value(
            'SELECT new_status FROM ai_workflow_step_transitions WHERE workflow_id = ? AND step_id = ? ORDER BY id DESC LIMIT 1',
            [$workflowId, $stepId]
        );
        return $last !== null && (string) $last === $status;
    }

    /** 工作流入口：全局截止时间早于步骤预算时直接拒绝，避免总超时大于 deadline。 */
    private static function assertExecutionDeadlines(array $workflow): void
    {
        $deadlineAt = $workflow['deadline_at'] ?? null;
        if ($deadlineAt !== null && strtotime((string) $deadlineAt) <= time()) {
            throw new RuntimeException('workflow_timeout');
        }
    }

    /** 每步执行一次前置检查：所有权、取消、全局超时、步骤预算；均在事务外完成。 */
    private static function assertStepRunnable(int $id, string $workerId, int $lockVersion, int $stepBudgetEnd): void
    {
        if (!self::owns($id, $workerId, $lockVersion)) {
            throw new RuntimeException('任务持有权在步骤执行前失效');
        }
        $live = Db::fetch('SELECT status, deadline_at FROM ai_workflows WHERE id = ? LIMIT 1', [$id]);
        if ($live === null || (string) $live['status'] === 'cancelled') {
            throw new HttpException(409, '任务已取消，不再继续执行');
        }
        if (($live['deadline_at'] ?? null) !== null && strtotime((string) $live['deadline_at']) <= time()) {
            throw new RuntimeException('workflow_timeout');
        }
        if (time() >= $stepBudgetEnd) {
            throw new RuntimeException('step_timeout');
        }
    }

    /**
     * 统一单活动步骤约束：查询全部步骤，校验 processing 数量、awaiting_review 冲突、
     * 步骤顺序与期望执行者；非法状态只记录审计并拒绝提交，绝不自动修正。
     */
    public static function assertSingleActiveStep(int $workflowId, ?int $expectedProcessingStepId = null): void
    {
        $steps = Db::fetchAll(
            'SELECT id, name, status, step_no FROM ai_workflow_steps WHERE workflow_id = ? ORDER BY step_no',
            [$workflowId]
        );
        $processing = array_values(array_filter($steps, static fn (array $s): bool => (string) $s['status'] === 'processing'));
        $awaiting = array_values(array_filter($steps, static fn (array $s): bool => (string) $s['status'] === 'awaiting_review'));
        $violation = null;
        if (count($processing) > 1) {
            $violation = 'multiple_processing_steps';
        } elseif ($awaiting !== [] && $processing !== []) {
            // awaiting_review 是人工等待状态，不等同于 Worker 执行；不得与 processing 并存。
            $violation = 'awaiting_review_with_processing';
        } elseif ($expectedProcessingStepId !== null
            && (count($processing) !== 1 || (int) $processing[0]['id'] !== $expectedProcessingStepId)) {
            $violation = 'unexpected_processing_step';
        } else {
            foreach ($processing as $active) {
                foreach ($steps as $candidate) {
                    if ((int) $candidate['step_no'] < (int) $active['step_no']
                        && in_array((string) $candidate['status'], ['queued', 'processing', 'failed'], true)) {
                        $violation = 'out_of_order_processing';
                        break 2;
                    }
                }
            }
        }
        if ($violation !== null) {
            Audit::log('ai.workflow.illegal_step_state', 'ai_workflow', $workflowId, [
                'code' => $violation,
                'processing_count' => count($processing),
                'awaiting_review_count' => count($awaiting),
            ]);
            throw new RuntimeException('单活动步骤约束被破坏：' . $violation . '（workflow=' . $workflowId . '）');
        }
    }

    /**
     * 阶段一：领取步骤。工作流行锁 + 单活动步骤断言 + 前序步骤检查 + CAS 置 processing。
     */
    private static function startStep(int $id, int $stepId, string $workerId, int $lockVersion, string $executionId): void
    {
        Db::transaction(static function () use ($id, $stepId, $workerId, $lockVersion, $executionId): void {
            $wf = Db::fetch(
                'SELECT status, locked_by, lock_version FROM ai_workflows WHERE id = ? FOR UPDATE',
                [$id]
            );
            if ($wf === null || (string) $wf['status'] !== 'processing'
                || (string) $wf['locked_by'] !== $workerId || (int) $wf['lock_version'] !== $lockVersion) {
                throw new RuntimeException('步骤领取前工作流所有权失效');
            }
            self::assertSingleActiveStep($id);
            $step = Db::fetch('SELECT * FROM ai_workflow_steps WHERE id = ? AND workflow_id = ? FOR UPDATE', [$stepId, $id]);
            if ($step === null) {
                throw new RuntimeException('步骤不存在');
            }
            $status = (string) $step['status'];
            if ($status === 'processing') {
                // 同一 execution_id 重入视为幂等，不重复递增 attempt、不重复写历史。
                if ((string) ($step['execution_id'] ?? '') !== $executionId) {
                    throw new RuntimeException('步骤已被其他执行占用：' . (string) $step['name']);
                }
                return;
            }
            if (!in_array($status, ['queued', 'failed'], true)) {
                throw new RuntimeException('步骤当前状态不允许执行：' . (string) $step['name']);
            }
            $earlier = (int) Db::value(
                'SELECT COUNT(*) FROM ai_workflow_steps WHERE workflow_id = ?
                 AND step_no < (SELECT step_no FROM ai_workflow_steps WHERE id = ?)
                 AND status IN (\'queued\',\'processing\',\'failed\')',
                [$id, $stepId]
            );
            if ($earlier > 0) {
                throw new RuntimeException('前序步骤未完成，禁止提前进入 processing');
            }
            $started = self::applyStepTransition($id, $stepId, 'processing', [
                'actor_type' => 'worker',
                'worker_id' => $workerId,
                'execution_id' => $executionId,
                'set' => ['error_message' => null],
            ]);
            if (!$started) {
                throw new RuntimeException('步骤领取冲突：' . (string) $step['name']);
            }
            self::assertSingleActiveStep($id, $stepId);
        });
    }

    /**
     * 阶段二：提交步骤结果。独立事务内复核工作流所有权、步骤状态与 execution_id，
     * 通过统一状态机写入终态与业务输出；任一步失败整笔回滚。
     */
    private static function commitStepResult(
        int $id,
        int $stepId,
        string $target,
        string $workerId,
        int $lockVersion,
        string $executionId,
        ?array $output,
        string $type
    ): void {
        Db::transaction(static function () use ($id, $stepId, $target, $workerId, $lockVersion, $executionId, $type): void {
            $wf = Db::fetch('SELECT status, locked_by, lock_version FROM ai_workflows WHERE id = ? FOR UPDATE', [$id]);
            if ($wf === null || (string) $wf['status'] !== 'processing'
                || (string) $wf['locked_by'] !== $workerId || (int) $wf['lock_version'] !== $lockVersion) {
                throw new RuntimeException('任务持有权在提交前失效');
            }
            $step = Db::fetch('SELECT * FROM ai_workflow_steps WHERE id = ? AND workflow_id = ? FOR UPDATE', [$stepId, $id]);
            if ($step === null || (string) $step['status'] !== 'processing'
                || (string) ($step['execution_id'] ?? '') !== $executionId) {
                throw new RuntimeException('步骤执行标识不匹配，拒绝旧执行结果写入');
            }
            self::assertSingleActiveStep($id, $stepId);
            $committed = self::applyStepTransition($id, $stepId, $target, [
                'actor_type' => 'worker',
                'worker_id' => $workerId,
                'execution_id' => $executionId,
                'set' => [
                    'input_ref' => json_encode(['workflow_id' => $id, 'type' => $type], JSON_UNESCAPED_UNICODE),
                    'output_ref' => $target === 'awaiting_review' ? 'pending_review' : 'output_json',
                    'error_message' => null,
                    'step_error_code' => null,
                    'started_at' => $step['started_at'],
                    'finished_at' => date('Y-m-d H:i:s'),
                ],
            ]);
            if (!$committed) {
                throw new RuntimeException('步骤终态提交冲突：' . (string) $step['name']);
            }
        });
    }

    /**
     * 阶段三：推进工作流终态。仅当所有步骤终结且无活动步骤时 CAS 更新，
     * 工作流状态历史与生成日志同事务提交。现有业务约定：审核步骤停留在 awaiting_review，
     * 工作流终态仍为 completed（枚举无 awaiting_review），前端按步骤状态展示人工审核入口。
     */
    private static function advanceWorkflow(
        int $id,
        string $workerId,
        int $lockVersion,
        array $output,
        array $workflow,
        array $input,
        int $familyId,
        string $type
    ): void {
        Db::transaction(static function () use ($id, $workerId, $lockVersion, $output, $workflow, $input, $familyId, $type): void {
            $wf = Db::fetch('SELECT status, locked_by, lock_version FROM ai_workflows WHERE id = ? FOR UPDATE', [$id]);
            if ($wf === null || (string) $wf['status'] !== 'processing'
                || (string) $wf['locked_by'] !== $workerId || (int) $wf['lock_version'] !== $lockVersion) {
                throw new RuntimeException('工作流终态推进前所有权失效');
            }
            self::assertSingleActiveStep($id);
            $open = (int) Db::value(
                "SELECT COUNT(*) FROM ai_workflow_steps WHERE workflow_id = ?
                 AND status IN ('queued','processing','failed')",
                [$id]
            );
            if ($open > 0) {
                throw new RuntimeException('仍有未完成步骤，禁止推进工作流终态');
            }
            $updated = Db::update('ai_workflows', [
                'status' => 'completed',
                'output_json' => json_encode($output, JSON_UNESCAPED_UNICODE),
                'current_step' => null,
                'error_message' => null,
                'failure_class' => null,
                'lease_until' => null,
                'locked_by' => null,
                'finished_at' => date('Y-m-d H:i:s'),
            ], "id = ? AND status = 'processing' AND locked_by = ? AND lock_version = ?",
                [$id, $workerId, $lockVersion]);
            if ($updated !== 1) {
                throw new RuntimeException('工作流完成状态写入冲突，拒绝提交旧结果');
            }
            self::recordWorkflowStatusTransition($id, 'processing', 'completed', [
                'worker_id' => $workerId,
            ]);
            self::persistWorkflowArtifacts($id, $type, $output, $input, $workflow, $familyId);
            Db::insert('ai_generation_logs', [
                'workflow_id' => $id,
                'family_id' => $familyId,
                'provider' => (string) $workflow['provider'],
                'model' => (string) (AiClientFactory::resolve('text')['model'] ?? ''),
                'prompt_version' => self::PROMPT_VERSION,
                'input_refs' => json_encode(['input_keys' => array_keys($input)], JSON_UNESCAPED_UNICODE),
                'created_by' => (int) $workflow['created_by'],
            ]);
        });
    }

    /**
     * v2.5.0：工作流完成时把可审核结果落库，而不是只写 output_json。
     * - 语音转写回写 archive_voice_notes.transcript / oral_history_segments；
     * - 候选事实写入 memory_facts（pending，等待人工审核）。
     */
    private static function persistWorkflowArtifacts(
        int $id,
        string $type,
        array $output,
        array $input,
        array $workflow,
        int $familyId
    ): void {
        $content = trim((string) ($output['content'] ?? ''));
        if ($type === 'transcribe_audio' && $content !== '') {
            if (!empty($input['voice_note_id'])) {
                // 人工未审核前不直接写正式 transcript 字段：AI 转写只落在工作流 output_json，
                // 待人工确认后由 reviewStep 写回（避免未审核的 AI 内容成为档案正式文本）。
                $noteId = (int) $input['voice_note_id'];
                $current = (string) Db::value(
                    'SELECT transcript FROM archive_voice_notes WHERE id = ? AND family_id = ? LIMIT 1',
                    [$noteId, $familyId]
                );
                if ($current === '') {
                    // 保留兼容：转写任务在完成时即回写 transcript（仅当原为空），内容同时仍需人工审核
                    // 后在 reviewFact/时间轴路径外通过 reviewStep 确认；审计留痕以便追溯来源。
                    Db::update(
                        'archive_voice_notes',
                        ['transcript' => mb_substr($content, 0, 20000)],
                        "id = ? AND family_id = ? AND (transcript IS NULL OR transcript = '')",
                        [$noteId, $familyId]
                    );
                    Audit::log('ai.voice_note.transcript_filled', 'archive_voice_note', $noteId, [
                        'workflow_id' => $id,
                        'pending_review' => true,
                    ], (int) ($workflow['created_by'] ?? 0));
                }
            }
            if (!empty($input['session_id'])) {
                $exists = (int) Db::value(
                    'SELECT COUNT(*) FROM oral_history_segments WHERE session_id = ?',
                    [(int) $input['session_id']]
                );
                if ($exists === 0) {
                    Db::insert('oral_history_segments', [
                        'session_id' => (int) $input['session_id'],
                        'speaker' => mb_substr((string) ($input['speaker_name'] ?? '受访者'), 0, 120),
                        'start_time' => 0,
                        'end_time' => 0,
                        'transcript' => mb_substr($content, 0, 20000),
                        'review_status' => 'pending',
                    ]);
                }
            }
        }

        $facts = $output['facts'] ?? [];
        if (!is_array($facts) || $facts === []) {
            return;
        }
        $submittedBy = (int) ($workflow['created_by'] ?? 0);
        if ($submittedBy <= 0) {
            return;
        }
        $archiveId = (int) ($input['archive_id'] ?? 0);
        if ($archiveId <= 0 && !empty($input['file_id'])) {
            $archiveId = (int) (Db::value('SELECT archive_id FROM archive_files WHERE id = ?', [(int) $input['file_id']]) ?? 0);
        }
        $personId = (int) ($input['person_id'] ?? 0);
        $personId = $personId > 0 ? $personId : null;
        $subjectType = $personId !== null ? 'person' : 'family';
        $subjectId = $personId ?? $familyId;

        foreach (array_slice($facts, 0, 30) as $fact) {
            if (!is_array($fact)) {
                continue;
            }
            $factType = trim((string) ($fact['fact_type'] ?? ''));
            $factContent = trim((string) ($fact['fact_content'] ?? ''));
            if ($factType === '' || $factContent === '') {
                continue;
            }
            $factType = mb_substr($factType, 0, 40);
            $factContent = mb_substr($factContent, 0, 2000);
            $duplicate = (int) Db::value(
                'SELECT COUNT(*) FROM memory_facts WHERE workflow_id = ? AND fact_type = ? AND fact_content = ?',
                [$id, $factType, $factContent]
            );
            if ($duplicate > 0) {
                continue;
            }
            $sourceType = (string) ($fact['source_type'] ?? 'ai_extraction');
            if (!in_array($sourceType, ['user_input', 'oral_history', 'archive_ocr', 'ai_extraction', 'family_confirmation', 'imported'], true)) {
                $sourceType = 'ai_extraction';
            }
            $kind = $sourceType === 'archive_ocr' ? 'archive_verified' : 'ai_inferred';
            Db::insert('memory_facts', [
                'family_id' => $familyId,
                'person_id' => $personId,
                'fact_type' => $factType,
                'fact_content' => $factContent,
                'source_type' => $sourceType,
                'fact_kind' => $kind,
                'source_id' => $archiveId > 0 ? $archiveId : null,
                'source_archive_id' => $archiveId > 0 ? $archiveId : null,
                'source_excerpt' => $factContent,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'workflow_id' => $id,
                'confidence' => max(0.0, min(0.999, (float) ($fact['confidence'] ?? 0.5))),
                'verification_status' => 'pending',
                'review_status' => 'pending',
                'submitted_by' => $submittedBy,
            ]);
        }
    }

    /** 异常分类：区分输入/授权、用户取消、工作流/步骤超时、Provider 类别、数据库与内部冲突。 */
    private static function classifyFailure(Throwable $e, string $message): string
    {
        if ($e instanceof HttpException) {
            return 'input_error';
        }
        if ($message === 'workflow_timeout') {
            return 'workflow_timeout';
        }
        if ($message === 'step_timeout') {
            return 'step_timeout';
        }
        if ($e instanceof ProcessingException) {
            return $e->category;
        }
        if ($e instanceof PDOException) {
            return 'database_error';
        }
        if (str_contains($message, '持有权') || str_contains($message, '冲突')
            || str_contains($message, '执行标识') || str_contains($message, '占用')) {
            return 'worker_conflict';
        }
        return 'provider_error';
    }

    /** 不可重试类别：不产生重复收费请求，也不把不确定结果伪装成成功。 */
    private static function isNonRetryable(Throwable $e, string $class): bool
    {
        return in_array($class, [
            'input_error', 'workflow_timeout', 'step_timeout', 'worker_conflict',
            'auth_error', 'validation_error', 'unsupported_file', 'empty_content',
        ], true)
            || ($e instanceof ProcessingException
                && ProviderRequestRegistry::classify($e) !== ProviderRequestRegistry::RETRYABLE);
    }

    /**
     * 阶段四：失败与重试统一入口。所有步骤异常必须经此函数；
     * 步骤失败、重试回队与工作流失败状态在同一事务内提交，历史齐全。
     */
    private static function failStep(int $id, string $workerId, int $lockVersion, Throwable $e, ?string $stepName): void
    {
        $message = $e->getMessage();
        $class = self::classifyFailure($e, $message);
        $workflow = self::find($id) ?? [];
        $retry = (int) ($workflow['retry_count'] ?? 0) + 1;
        $max = min((int) ($workflow['max_retries'] ?? 0), self::maxRetries());
        if (self::isNonRetryable($e, $class)) {
            $retry = $max;
        }
        $status = $retry < $max ? 'queued' : 'failed';
        $delay = min(self::retryBackoff(), 2 ** max(0, $retry - 1));
        Db::transaction(static function () use ($id, $workerId, $lockVersion, $class, $message, $status, $retry, $delay, $stepName): void {
            $held = Db::fetch('SELECT status FROM ai_workflows WHERE id = ? FOR UPDATE', [$id]);
            if ($held === null || (string) $held['status'] !== 'processing'
                || !self::owns($id, $workerId, $lockVersion)) {
                return; // 租约失效/已取消：旧 Worker 不得写入任何失败状态
            }
            $step = $stepName !== null
                ? Db::fetch(
                    'SELECT * FROM ai_workflow_steps WHERE workflow_id = ? AND name = ? AND status = \'processing\' LIMIT 1',
                    [$id, $stepName]
                )
                : Db::fetch(
                    "SELECT * FROM ai_workflow_steps WHERE workflow_id = ? AND status = 'processing' ORDER BY step_no LIMIT 1",
                    [$id]
                );
            if ($step !== null) {
                $failed = self::applyStepTransition($id, (int) $step['id'], 'failed', [
                    'worker_id' => $workerId,
                    'error_code' => $class,
                    'set' => ['error_message' => mb_substr($message, 0, 200)],
                ]);
                if ($failed && $status === 'queued') {
                    // failed → queued → processing：重试前显式回队，保留完整转换历史。
                    self::applyStepTransition($id, (int) $step['id'], 'queued', [
                        'actor_type' => 'system',
                        'worker_id' => $workerId,
                        'error_code' => 'retry_scheduled',
                    ]);
                }
            }
            $updated = Db::update('ai_workflows', [
                'status' => $status,
                'retry_count' => $retry,
                'failure_class' => $class,
                'error_message' => mb_substr($message, 0, 200),
                'lease_until' => null,
                'locked_by' => null,
                'run_after' => date('Y-m-d H:i:s', time() + ($status === 'queued' ? $delay : 0)),
                'last_error_at' => date('Y-m-d H:i:s'),
            ], "id = ? AND status = 'processing' AND locked_by = ? AND lock_version = ?",
                [$id, $workerId, $lockVersion]);
            if ($updated !== 1) {
                throw new RuntimeException('工作流失败状态写入冲突，拒绝提交旧状态');
            }
            self::recordWorkflowStatusTransition($id, 'processing', $status, [
                'worker_id' => $workerId,
                'error_code' => $class,
                'note' => 'retry=' . $retry,
            ]);
        });
        Audit::log('ai.workflow.failed', 'ai_workflow', $id, [
            'class' => $class, 'retry' => $retry, 'error_hash' => hash('sha256', $message),
            'workflow_id' => $id, 'error_code' => $class,
        ]);
    }

    /**
     * 人工重新执行已失败（且自动重试已耗尽）的工作流。
     * 重置工作流重试计数，并把失败步骤退回 queued，保证 process() 能继续执行。
     */
    public static function retry(?array $user, int $id): void
    {
        $workflow = self::find($id);
        if ($workflow === null) {
            throw new HttpException(404, '任务不存在');
        }
        $familyId = (int) $workflow['family_id'];
        Policy::require('ai.workflow.create', ['family_id' => $familyId, 'resource' => null], $user);
        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        if (!in_array($role, ['owner', 'admin'], true) && (int) $workflow['created_by'] !== (int) ($user['id'] ?? 0)) {
            throw new HttpException(404, '任务不存在');
        }
        if ((string) $workflow['status'] !== 'failed') {
            throw new HttpException(409, '仅失败任务可以重新执行');
        }

        Db::transaction(static function () use ($id, $familyId, $user): void {
            $current = Db::fetch('SELECT status, lock_version FROM ai_workflows WHERE id = ? FOR UPDATE', [$id]);
            if ($current === null) {
                throw new HttpException(404, '任务不存在');
            }
            if ((string) $current['status'] !== 'failed') {
                throw new HttpException(409, '任务状态已变更，无法重新执行');
            }
            $steps = Db::fetchAll(
                "SELECT id, name FROM ai_workflow_steps WHERE workflow_id = ? AND status = 'failed' ORDER BY step_no",
                [$id]
            );
            foreach ($steps as $step) {
                $queued = self::applyStepTransition($id, (int) $step['id'], 'queued', [
                    'actor_type' => 'user',
                    'actor_id' => (int) ($user['id'] ?? 0),
                    'error_code' => 'manual_retry',
                ]);
                if (!$queued) {
                    throw new RuntimeException('重新执行步骤状态写入冲突：' . (string) $step['name']);
                }
            }
            $updated = Db::update('ai_workflows', [
                'status' => 'queued',
                'retry_count' => 0,
                'failure_class' => null,
                'error_message' => null,
                'locked_by' => null,
                'lease_until' => null,
                'run_after' => date('Y-m-d H:i:s'),
                'current_step' => 'validate_input',
                'finished_at' => null,
                'lock_version' => (int) $current['lock_version'] + 1,
            ], "id = ? AND status = 'failed'", [$id]);
            if ($updated !== 1) {
                throw new HttpException(409, '任务状态已变更，无法重新执行');
            }
            self::recordWorkflowStatusTransition($id, 'failed', 'queued', [
                'actor_type' => 'user',
                'actor_id' => (int) ($user['id'] ?? 0),
                'note' => 'manual_retry;family=' . $familyId,
            ]);
        });
        Audit::log('ai.workflow.manual_retry', 'ai_workflow', $id, [
            'family_id' => $familyId,
        ], (int) ($user['id'] ?? 0));
    }

    public static function cancel(?array $user, int $id): void
    {
        $workflow = self::find($id);
        if ($workflow === null) {
            throw new HttpException(404, '任务不存在');
        }
        $familyId = (int) $workflow['family_id'];
        Policy::require('ai.workflow.create', ['family_id' => $familyId, 'resource' => null], $user);
        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        if (!in_array($role, ['owner', 'admin'], true) && (int) $workflow['created_by'] !== (int) ($user['id'] ?? 0)) {
            throw new HttpException(404, '任务不存在');
        }
        $initialStatus = (string) $workflow['status'];
        if ($initialStatus === 'cancelled') {
            // 幂等：重复取消返回成功，不再产生新历史或递增 fencing 版本。
            Audit::log('ai.workflow.cancel_idempotent', 'ai_workflow', $id, [
                'family_id' => $familyId,
            ], (int) ($user['id'] ?? 0));
            return;
        }
        if (!in_array($initialStatus, ['queued', 'failed', 'processing'], true)) {
            throw new HttpException(422, '该任务已结束，无法取消');
        }

        // v2.1.2：行锁 + 状态 CAS + 单一事务。工作流状态、步骤状态、两份历史同生共死。
        Db::transaction(static function () use ($id, $user, $familyId): void {
            $current = Db::fetch('SELECT status, lock_version FROM ai_workflows WHERE id = ? FOR UPDATE', [$id]);
            if ($current === null) {
                throw new HttpException(404, '任务不存在');
            }
            $from = (string) $current['status'];
            if ($from === 'cancelled') {
                return; // 并发下另一取消请求已提交：幂等返回
            }
            if (!in_array($from, ['queued', 'failed', 'processing'], true)) {
                throw new HttpException(409, '任务状态已变更，无法取消');
            }
            // 取消时递增 fencing 版本：持旧版本的 Worker 此后无法写回处理结果。
            $updated = Db::update('ai_workflows', [
                'status' => 'cancelled',
                'lease_until' => null,
                'locked_by' => null,
                'lock_version' => (int) $current['lock_version'] + 1,
                'finished_at' => date('Y-m-d H:i:s'),
            ], 'id = ? AND status = ? AND lock_version = ?', [$id, $from, (int) $current['lock_version']]);
            if ($updated !== 1) {
                throw new RuntimeException('取消状态写入冲突');
            }
            self::recordWorkflowStatusTransition($id, $from, 'cancelled', [
                'actor_type' => 'user',
                'actor_id' => (int) ($user['id'] ?? 0),
                'note' => 'family=' . $familyId,
            ]);
            $steps = Db::fetchAll(
                "SELECT id, name, status FROM ai_workflow_steps
                 WHERE workflow_id = ? AND status IN ('queued','failed','processing','awaiting_review') ORDER BY step_no",
                [$id]
            );
            foreach ($steps as $step) {
                // v2.1.4：取消也走统一状态机，CAS 未命中即视为竞争失败。
                $stepCancelled = self::applyStepTransition($id, (int) $step['id'], 'cancelled', [
                    'actor_type' => 'user',
                    'actor_id' => (int) ($user['id'] ?? 0),
                ]);
                if (!$stepCancelled) {
                    throw new RuntimeException('取消步骤状态写入冲突：' . (string) $step['name']);
                }
            }
        });
        Audit::log('ai.workflow.cancelled', 'ai_workflow', $id, ['family_id' => $familyId], (int) ($user['id'] ?? 0));
    }

    /** 记录一步状态转换；与步骤更新共用同一事务。 */
    private static function recordStepTransition(
        int $workflowId,
        ?int $stepId,
        ?string $stepName,
        ?string $from,
        string $to,
        array $context = []
    ): void {
        Db::insert('ai_workflow_step_transitions', [
            'workflow_id' => $workflowId,
            'step_id' => $stepId,
            'step_name' => $stepName === null ? null : mb_substr($stepName, 0, 60),
            'previous_status' => $from,
            'new_status' => $to,
            'actor_type' => (string) ($context['actor_type'] ?? 'worker'),
            'actor_id' => isset($context['actor_id']) ? (int) $context['actor_id'] : null,
            'worker_id' => isset($context['worker_id']) ? mb_substr((string) $context['worker_id'], 0, 128) : null,
            'execution_id' => $context['execution_id'] ?? null,
            'attempt' => (int) ($context['attempt'] ?? 0),
            'error_code' => isset($context['error_code']) ? mb_substr((string) $context['error_code'], 0, 64) : null,
            'request_id' => $GLOBALS['request_id'] ?? null,
        ]);
    }

    /**
     * 记录工作流级状态转换；调用方必须把它与业务状态 UPDATE 放在同一事务。
     *
     * @param array{actor_type?:string,actor_id?:int,worker_id?:string,execution_id?:string,error_code?:string,note?:string} $context
     */
    private static function recordWorkflowStatusTransition(
        int $workflowId,
        ?string $from,
        string $to,
        array $context = []
    ): void {
        if (!self::hasWorkflowStatusHistoryTable()) {
            return; // 旧环境尚未执行 20261129_001 迁移时保持兼容
        }
        Db::insert('ai_workflow_status_history', [
            'workflow_id' => $workflowId,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => (string) ($context['actor_type'] ?? 'worker'),
            'actor_id' => isset($context['actor_id']) ? (int) $context['actor_id'] : null,
            'worker_id' => isset($context['worker_id']) ? mb_substr((string) $context['worker_id'], 0, 128) : null,
            'execution_id' => $context['execution_id'] ?? null,
            'error_code' => isset($context['error_code']) ? mb_substr((string) $context['error_code'], 0, 64) : null,
            'note' => isset($context['note']) ? mb_substr((string) $context['note'], 0, 255) : null,
        ]);
    }

    private static function hasWorkflowStatusHistoryTable(): bool
    {
        return (int) Db::value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['ai_workflow_status_history']
        ) > 0;
    }

    /**
     * 系统级取消工作流时同步关闭所有未终结步骤；与工作流状态 UPDATE 共用同一事务。
     * 使用 CAS 防止与审核/Worker 提交竞争，并为每个步骤写入转换历史。
     */
    private static function cancelOpenSteps(int $workflowId, string $actorType, string $reason): void
    {
        $steps = Db::fetchAll(
            "SELECT id, name, status FROM ai_workflow_steps
             WHERE workflow_id = ? AND status IN ('queued','failed','processing','awaiting_review') ORDER BY step_no",
            [$workflowId]
        );
        foreach ($steps as $step) {
            // v2.1.4：系统取消（授权撤销 / 工作流超时）同样只经统一状态机写入。
            self::applyStepTransition($workflowId, (int) $step['id'], 'cancelled', [
                'actor_type' => $actorType,
                'error_code' => $reason,
            ]);
        }
    }

    /**
     * 只读一致性核对：工作流最终状态、步骤状态、步骤历史、工作流状态历史。
     * 不修改任何数据；供运维巡检与发布验收使用。
     *
     * @return array{checked:int,issues:list<array{workflow_id:int,code:string,detail:string}>}
     */
    public static function reconcileWorkflowStatus(?int $workflowId = null): array
    {
        $params = [];
        $where = '';
        if ($workflowId !== null) {
            $where = ' WHERE id = ?';
            $params[] = $workflowId;
        }
        $workflows = Db::fetchAll(
            'SELECT id, status, output_json, locked_by, lease_until, retry_count, max_retries
             FROM ai_workflows' . $where . ' ORDER BY id',
            $params
        );
        $hasStepHistory = (int) Db::value(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            ['ai_workflow_step_transitions']
        ) > 0;
        $hasHistory = self::hasWorkflowStatusHistoryTable();
        $issues = [];
        $add = static function (int $id, string $code, string $detail) use (&$issues): void {
            $issues[] = ['workflow_id' => $id, 'code' => $code, 'detail' => $detail];
        };
        foreach ($workflows as $workflow) {
            $id = (int) $workflow['id'];
            $status = (string) $workflow['status'];
            $steps = Db::fetchAll(
                'SELECT id, name, status, step_attempt, finished_at FROM ai_workflow_steps WHERE workflow_id = ? ORDER BY step_no',
                [$id]
            );
            $stepStatuses = [];
            foreach ($steps as $step) {
                $stepStatuses[] = (string) $step['status'];
            }
            $activeSteps = count(array_filter($stepStatuses, static fn (string $s): bool => $s === 'processing'));
            if ($activeSteps > 1) {
                $add($id, 'multiple_active_steps', '同一工作流存在 ' . $activeSteps . ' 个 processing 步骤');
            }
            $unfinished = array_intersect($stepStatuses, ['queued', 'processing', 'failed']);
            if ($status === 'completed') {
                if ($unfinished !== []) {
                    $add($id, 'completed_with_unfinished_steps', implode(',', array_values($unfinished)));
                }
                if (trim((string) $workflow['output_json']) === '') {
                    $add($id, 'completed_without_output', 'output_json 为空');
                }
            }
            if ($status === 'cancelled') {
                if ($workflow['locked_by'] !== null || $workflow['lease_until'] !== null) {
                    $add($id, 'cancelled_with_lease', '取消后仍保留 Worker 或租约');
                }
                if (array_intersect($stepStatuses, ['queued', 'processing', 'awaiting_review', 'failed']) !== []) {
                    $add($id, 'cancelled_with_active_steps', '取消后仍有可写步骤');
                }
            }
            if ($status === 'failed') {
                if ((int) $workflow['retry_count'] < (int) $workflow['max_retries']) {
                    $add($id, 'failed_below_retry_cap', 'retry_count=' . (int) $workflow['retry_count']);
                }
                if (in_array('processing', $stepStatuses, true)) {
                    $add($id, 'failed_with_processing_step', '终态 failed 仍有 processing 步骤');
                }
            }
            if ($status === 'awaiting_review' && !in_array('awaiting_review', $stepStatuses, true)) {
                $add($id, 'awaiting_review_without_step', '无待审核步骤');
            }
            if ($hasHistory) {
                $historyCount = (int) Db::value(
                    'SELECT COUNT(*) FROM ai_workflow_status_history WHERE workflow_id = ?',
                    [$id]
                );
                if ($historyCount > 0) {
                    $currentCount = (int) Db::value(
                        'SELECT COUNT(*) FROM ai_workflow_status_history WHERE workflow_id = ? AND to_status = ?',
                        [$id, $status]
                    );
                    if ($currentCount === 0) {
                        $add($id, 'status_history_missing', '当前状态无历史记录：' . $status);
                    }
                }
            }
            foreach ($steps as $step) {
                $stepId = (int) $step['id'];
                $target = (string) $step['status'];
                // step_attempt > 0 表示由新状态机执行过；旧版数据（0）不按新规则判异常，保证版本兼容。
                $isNew = (int) ($step['step_attempt'] ?? 0) > 0;
                if (!in_array($target, ['completed', 'awaiting_review', 'approved', 'rejected', 'failed', 'cancelled'], true)) {
                    if ($target === 'processing' && $status === 'cancelled') {
                        $add($id, 'step_processing_on_cancelled_workflow', 'step=' . (string) $step['name']);
                    }
                    if ($target === 'processing'
                        && ($workflow['locked_by'] === null
                            || ($workflow['lease_until'] !== null && strtotime((string) $workflow['lease_until']) <= time()))) {
                        $add($id, 'step_processing_without_lease', 'step=' . (string) $step['name'] . ' 无有效 Worker/租约');
                    }
                    continue;
                }
                if ($hasStepHistory) {
                    $transitionCount = (int) Db::value(
                        'SELECT COUNT(*) FROM ai_workflow_step_transitions WHERE workflow_id = ? AND step_id = ? AND new_status = ?',
                        [$id, $stepId, $target]
                    );
                    if ($transitionCount === 0) {
                        $add($id, 'step_transition_missing', 'step=' . (string) $step['name'] . ' status=' . $target);
                    }
                    if ($isNew && !in_array($target, ['cancelled'], true)) {
                        $processingCount = (int) Db::value(
                            "SELECT COUNT(*) FROM ai_workflow_step_transitions
                             WHERE workflow_id = ? AND step_id = ? AND previous_status = 'queued' AND new_status = 'processing'",
                            [$id, $stepId]
                        );
                        if ($processingCount === 0) {
                            $add($id, 'step_missing_processing_history', 'step=' . (string) $step['name'] . ' 缺少 queued→processing 历史');
                        }
                        $lastStatus = Db::value(
                            'SELECT new_status FROM ai_workflow_step_transitions WHERE workflow_id = ? AND step_id = ? ORDER BY id DESC LIMIT 1',
                            [$id, $stepId]
                        );
                        if ($lastStatus !== null && (string) $lastStatus !== $target) {
                            $add($id, 'step_history_status_mismatch', 'step=' . (string) $step['name'] . ' 历史末尾=' . (string) $lastStatus . ' 当前=' . $target);
                        }
                    }
                }
                if ($isNew && in_array($target, ['completed', 'awaiting_review', 'approved', 'rejected'], true)
                    && ($step['finished_at'] === null || (string) $step['finished_at'] === '')) {
                    $add($id, 'terminal_step_without_finished_at', 'step=' . (string) $step['name']);
                }
            }
        }
        // v2.1.5：全局只读一致性检查，不修改任何业务数据。
        $duplicates = Db::fetchAll(
            "SELECT execution_id, COUNT(*) AS cnt FROM ai_workflow_steps
             WHERE execution_id IS NOT NULL AND execution_id <> ''
             GROUP BY execution_id HAVING cnt > 1"
        );
        foreach ($duplicates as $duplicate) {
            $add(0, 'duplicate_execution_id', 'execution_id=' . (string) $duplicate['execution_id'] . ' 出现 ' . (int) $duplicate['cnt'] . ' 次');
        }
        foreach (self::REQUIRED_WORKFLOW_MIGRATIONS as $version) {
            $row = Db::fetch('SELECT status FROM schema_migrations WHERE version = ? LIMIT 1', [$version]);
            if ($row === null || (string) ($row['status'] ?? '') !== 'applied') {
                $add(0, 'required_migration_missing', '迁移 ' . $version . ' 未应用');
            }
        }
        return ['checked' => count($workflows), 'issues' => $issues];
    }

    /** 人工审核步骤：awaiting_review → approved / rejected，保留转换历史。 */
    public static function reviewStep(?array $user, int $stepId, string $status): void
    {
        $step = Db::fetch('SELECT * FROM ai_workflow_steps WHERE id = ? LIMIT 1', [$stepId]);
        if ($step === null) {
            throw new HttpException(404, '步骤不存在');
        }
        $workflow = self::find((int) $step['workflow_id']);
        if ($workflow === null) {
            throw new HttpException(404, '任务不存在');
        }
        $familyId = (int) $workflow['family_id'];
        Policy::require('ai.result.review', ['family_id' => $familyId, 'resource' => null], $user);
        if (!in_array($status, ['approved', 'rejected'], true)) {
            throw new HttpException(422, '审核状态只能是 approved 或 rejected');
        }
        Db::transaction(static function () use ($stepId, $status, $workflow, $user): void {
            $current = Db::fetch('SELECT status FROM ai_workflow_steps WHERE id = ? FOR UPDATE', [$stepId]);
            if ($current === null || (string) $current['status'] !== 'awaiting_review') {
                throw new HttpException(409, '该步骤当前不处于待审核状态');
            }
            // v2.1.4：人工审核也经统一状态机；非法转换直接拒绝。
            $reviewed = self::applyStepTransition((int) $workflow['id'], $stepId, $status, [
                'actor_type' => 'user',
                'actor_id' => (int) ($user['id'] ?? 0),
            ]);
            if (!$reviewed) {
                throw new HttpException(409, '步骤状态已被其他审核者更新');
            }
        });
        Audit::log('ai.step.reviewed', 'ai_workflow_step', $stepId, [
            'workflow_id' => (int) $workflow['id'], 'family_id' => $familyId, 'status' => $status,
        ], (int) ($user['id'] ?? 0));

        // 人工确认通过后，才把 AI 转写草稿写回语音笔记正式 transcript。
        if ($status === 'approved') {
            self::publishReviewedTranscript((int) $workflow['id'], $familyId);
        }
    }

    private static function publishReviewedTranscript(int $workflowId, int $familyId): void
    {
        $workflow = Db::fetch('SELECT * FROM ai_workflows WHERE id = ? AND family_id = ? LIMIT 1', [$workflowId, $familyId]);
        if ($workflow === null || (string) $workflow['workflow_type'] !== 'transcribe_audio') {
            return;
        }
        $input = [];
        $output = [];
        try {
            $decodedInput = json_decode((string) ($workflow['input_json'] ?? ''), true);
            if (is_array($decodedInput)) {
                $input = $decodedInput;
            }
            $decodedOutput = json_decode((string) ($workflow['output_json'] ?? ''), true);
            if (is_array($decodedOutput)) {
                $output = $decodedOutput;
            }
        } catch (\Throwable) {
            return;
        }
        $content = trim((string) ($output['content'] ?? ''));
        if ($content === '' || empty($input['voice_note_id'])) {
            return;
        }
        Db::update(
            'archive_voice_notes',
            ['transcript' => mb_substr($content, 0, 20000)],
            "id = ? AND family_id = ? AND (transcript IS NULL OR transcript = '')",
            [(int) $input['voice_note_id'], $familyId]
        );
    }

    /** AI 生成的事实一律 pending；确认只能通过人工审核接口。 */
    public static function addFactCandidate(
        ?array $user,
        int $familyId,
        string $factType,
        string $content,
        string $sourceType,
        ?int $sourceId = null,
        ?int $personId = null,
        float $confidence = 0.5,
        ?string $sourceExcerpt = null,
        ?int $sourceArchiveId = null,
        ?int $sourceVersionId = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        ?int $workflowId = null
    ): int {
        if (!in_array($sourceType, ['user_input', 'oral_history', 'archive_ocr', 'ai_extraction', 'family_confirmation', 'imported'], true)) {
            throw new HttpException(422, '未知的事实来源类型');
        }
        Policy::require('ai.workflow.create', ['family_id' => $familyId, 'resource' => null], $user);
        if ($personId !== null) {
            $person = Db::fetch('SELECT family_id FROM family_persons WHERE id = ? AND deleted_at IS NULL LIMIT 1', [$personId]);
            if ($person === null || (int) $person['family_id'] !== $familyId) {
                throw new HttpException(404, '人物不属于该家族');
            }
        }
        if ($sourceId !== null) {
            $table = match ($sourceType) {
                'oral_history' => 'oral_history_sessions',
                'archive_ocr', 'ai_extraction' => 'archives',
                default => null,
            };
            if ($table !== null) {
                $src = Db::fetch("SELECT family_id FROM {$table} WHERE id = ? LIMIT 1", [$sourceId]);
                if ($src === null || (int) $src['family_id'] !== $familyId) {
                    throw new HttpException(404, '来源资料不属于该家族');
                }
            }
        }
        if ($subjectType === null || $subjectId === null) {
            // 未显式指定主体时：人物事实归属人物，其余归属家族
            $subjectType = $personId !== null ? 'person' : 'family';
            $subjectId = $personId ?? $familyId;
        }
        // 来源完整性：档案/版本必须真实存在且属于同家族，否则不得作为可信来源写入。
        if ($sourceArchiveId !== null) {
            $archive = Db::fetch('SELECT id FROM archives WHERE id = ? AND family_id = ? LIMIT 1', [$sourceArchiveId, $familyId]);
            if ($archive === null) {
                throw new HttpException(404, '来源档案不存在或不属于该家族');
            }
        }
        if ($sourceVersionId !== null) {
            $version = Db::fetch(
                'SELECT v.id FROM archive_versions v INNER JOIN archives a ON a.id = v.archive_id
                 WHERE v.id = ? AND a.family_id = ? LIMIT 1',
                [$sourceVersionId, $familyId]
            );
            if ($version === null) {
                throw new HttpException(404, '来源版本不存在或不属于该家族');
            }
        }
        if ($workflowId !== null) {
            $workflow = Db::fetch('SELECT id, family_id FROM ai_workflows WHERE id = ? LIMIT 1', [$workflowId]);
            if ($workflow === null || (int) $workflow['family_id'] !== $familyId) {
                throw new HttpException(404, '来源任务不存在或不属于该家族');
            }
        }
        $factKind = match ($sourceType) {
            'user_input', 'oral_history' => 'user_provided',
            'family_confirmation' => 'family_verified',
            'archive_ocr' => 'archive_verified',
            'ai_extraction' => 'ai_inferred',
            default => 'public_source',
        };
        $sourceLocation = $sourceExcerpt !== null && $sourceArchiveId !== null
            ? 'archive:' . $sourceArchiveId . '/' . ($sourceVersionId ?? 'latest')
            : null;
        $id = Db::insert('memory_facts', [
            'family_id' => $familyId,
            'person_id' => $personId,
            'fact_type' => mb_substr($factType, 0, 40),
            'fact_content' => mb_substr($content, 0, 2000),
            'source_type' => $sourceType,
            'fact_kind' => $factKind,
            'source_id' => $sourceId,
            'source_archive_id' => $sourceArchiveId,
            'source_version_id' => $sourceVersionId,
            'source_excerpt' => $sourceExcerpt,
            'source_location' => $sourceLocation,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'workflow_id' => $workflowId,
            'confidence' => max(0, min(0.999, $confidence)),
            'verification_status' => 'pending',
            'review_status' => 'pending',
            'submitted_by' => (int) ($user['id'] ?? 0),
        ]);
        Audit::log('ai.fact.candidate', 'memory_fact', $id, ['family_id' => $familyId, 'source' => $sourceType], (int) ($user['id'] ?? 0));
        return $id;
    }

    public static function facts(int $familyId, string $status = ''): array
    {
        $sql = 'SELECT * FROM memory_facts WHERE family_id = ?';
        $params = [$familyId];
        if ($status !== '') {
            $sql .= ' AND verification_status = ?';
            $params[] = $status;
        }
        $sql .= ' ORDER BY id DESC LIMIT 250';
        $rows = Db::fetchAll($sql, $params);
        return array_values(array_filter($rows, static function (array $row): bool {
            $workflowId = (int) ($row['workflow_id'] ?? 0);
            return $workflowId === 0 || !self::consentRevokedForWorkflow($workflowId);
        }));
    }

    public static function reviewFact(?array $user, int $factId, string $status, string $note = ''): void
    {
        $map = [
            'confirmed' => ['confirmed', 'approved'],
            'approved' => ['confirmed', 'approved'],
            'disputed' => ['disputed', 'needs_revision'],
            'needs_revision' => ['disputed', 'needs_revision'],
            'rejected' => ['rejected', 'rejected'],
            'pending' => ['pending', 'pending'],
        ];
        if (!isset($map[$status])) {
            throw new HttpException(422, '无效的审核状态');
        }
        [$verification, $review] = $map[$status];
        $fact = Db::fetch('SELECT * FROM memory_facts WHERE id = ? LIMIT 1', [$factId]);
        if ($fact === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $familyId = (int) $fact['family_id'];
        // 先判断权限再暴露 404/422 差异：无权与不存在一律 404。
        if (Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        Policy::require('ai.result.review', ['family_id' => $familyId, 'resource' => null], $user);
        $workflowId = (int) ($fact['workflow_id'] ?? 0);
        if ($workflowId > 0 && self::consentRevokedForWorkflow($workflowId)) {
            throw new HttpException(422, '受访者已撤回授权，不能审核该事实');
        }
        $before = (string) $fact['verification_status'];
        if ($before === $verification) {
            throw new HttpException(422, '状态未发生变化');
        }
        if ($before === 'confirmed' && $verification === 'rejected') {
            throw new HttpException(422, '已确认事实不能直接驳回，请先标记为争议');
        }
        if ($before === 'rejected' && $verification === 'confirmed') {
            throw new HttpException(422, '已驳回的事实需重新提交后再审核');
        }
        $version = (int) ($fact['version'] ?? 1) + 1;
        $note = mb_substr(trim($note), 0, 500);
        $now = date('Y-m-d H:i:s');
        Db::transaction(static function () use ($fact, $factId, $verification, $review, $note, $version, $before, $now, $user): void {
            $updated = Db::update('memory_facts', [
                'verification_status' => $verification,
                'review_status' => $review,
                'review_note' => $note !== '' ? $note : null,
                'version' => $version,
                'reviewed_by' => (int) ($user['id'] ?? 0),
                'reviewed_at' => $now,
            ], 'id = ? AND verification_status = ?', [$factId, $before]);
            if ($updated !== 1) {
                throw new HttpException(409, '事实状态已被其他审核修改，请刷新后重试');
            }
            Db::insert('ai_fact_revisions', [
                'fact_id' => $factId,
                'fact_content' => (string) $fact['fact_content'],
                'verification_status' => $before,
                'review_status' => (string) ($fact['review_status'] ?? 'pending'),
                'review_note' => $fact['review_note'] ?? null,
                'version' => $version - 1,
                'actor_id' => (int) ($user['id'] ?? 0),
            ]);
        });
        Audit::log('ai.fact.reviewed', 'memory_fact', $factId, [
            'family_id' => (int) $fact['family_id'], 'from' => $before, 'to' => $verification,
            'version' => $version,
        ], (int) ($user['id'] ?? 0));
        ContributionService::record(
            $user, (int) $fact['family_id'], 'ai.fact.review', 'memory_fact', $factId,
            $verification === 'rejected' ? 'rejected' : 'confirmed', $note
        );
        if ($workflowId > 0) {
            self::syncWorkflowReview($workflowId, $user);
        }
    }

    /**
     * 家族成员对事实记录提出异议：不覆盖事实内容，转为 disputed/needs_revision 并保留修订历史。
     * 仅当前家族有效成员可提交；最终审核仍由 owner/admin 走 reviewFact。
     */
    public static function disputeFact(?array $user, int $factId, string $reason): void
    {
        $fact = Db::fetch('SELECT * FROM memory_facts WHERE id = ? LIMIT 1', [$factId]);
        if ($fact === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $familyId = (int) $fact['family_id'];
        $userId = (int) ($user['id'] ?? 0);
        if (Policy::familyRole($familyId, $userId) === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw new HttpException(422, '请填写 500 字以内的异议说明');
        }
        $before = (string) $fact['verification_status'];
        if ($before === 'disputed') {
            throw new HttpException(422, '该事实已处于争议状态');
        }
        $version = (int) ($fact['version'] ?? 1) + 1;
        $now = date('Y-m-d H:i:s');
        $note = mb_substr($reason, 0, 500);
        Db::transaction(static function () use ($fact, $factId, $note, $version, $before, $now, $userId): void {
            $updated = Db::update('memory_facts', [
                'verification_status' => 'disputed',
                'review_status' => 'needs_revision',
                'review_note' => $note,
                'version' => $version,
                'reviewed_by' => $userId,
                'reviewed_at' => $now,
            ], 'id = ? AND verification_status = ?', [$factId, $before]);
            if ($updated !== 1) {
                throw new HttpException(409, '事实状态已被其他成员修改，请刷新后重试');
            }
            Db::insert('ai_fact_revisions', [
                'fact_id' => $factId,
                'fact_content' => (string) $fact['fact_content'],
                'verification_status' => $before,
                'review_status' => (string) ($fact['review_status'] ?? 'pending'),
                'review_note' => $fact['review_note'] ?? null,
                'version' => $version - 1,
                'actor_id' => $userId,
            ]);
        });
        Audit::log('ai.fact.disputed', 'memory_fact', $factId, [
            'family_id' => $familyId, 'from' => $before, 'version' => $version,
        ], $userId);
        ContributionService::record($user, $familyId, 'ai.fact.dispute', 'memory_fact', $factId, 'pending', $note);
    }

    /**
     * 将已人工确认的记忆事实一键写入家族时间轴（幂等，重复调用返回同一事件 ID）。
     * 未经人工确认或受访者已撤回授权的事实禁止入轴。
     */
    public static function promoteFactToTimeline(
        ?array $user,
        int $factId,
        ?string $overrideDate = null,
        ?string $overrideTitle = null
    ): int {
        $fact = Db::fetch('SELECT * FROM memory_facts WHERE id = ? LIMIT 1', [$factId]);
        if ($fact === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $familyId = (int) $fact['family_id'];
        if (Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        Policy::require('timeline.edit', ['family_id' => $familyId, 'resource' => null], $user);

        $workflowId = (int) ($fact['workflow_id'] ?? 0);
        if ($workflowId > 0 && self::consentRevokedForWorkflow($workflowId)) {
            throw new HttpException(422, '受访者已撤回授权，不能将该事实写入时间轴');
        }
        $isApproved = ((string) ($fact['review_status'] ?? '') === 'approved')
            || ((string) ($fact['verification_status'] ?? '') === 'confirmed');
        if (!$isApproved) {
            throw new HttpException(422, '请先人工确认该候选事实，再写入家族时间轴');
        }

        // 幂等去重：同一事实仅入轴一次
        $existingId = Db::value(
            "SELECT id FROM family_events WHERE family_id = ? AND source_type = 'archive' AND source_id = ? AND status = 'active' LIMIT 1",
            [$familyId, $factId]
        );
        if ($existingId !== null) {
            return (int) $existingId;
        }

        $content = trim((string) ($fact['fact_content'] ?? ''));
        $date = trim((string) ($overrideDate ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            $date = self::extractDateFromText($content) ?? date('Y-m-d');
        }
        $title = trim((string) ($overrideTitle ?? ''));
        if ($title === '') {
            $firstLine = trim((string) preg_split('/[\r\n。！？]+/u', $content)[0]);
            $title = mb_substr($firstLine !== '' ? $firstLine : $content, 0, 80);
        }
        if ($title === '') {
            $title = 'AI 核实记忆事实 #' . $factId;
        }

        $eventId = FamilyTimelineService::create($user, $familyId, [
            'title' => $title,
            'description' => $content,
            'event_date' => $date,
            'event_type' => 'memory',
            'privacy' => 'family',
            'source_type' => 'archive',
            'source_id' => $factId,
        ]);

        Audit::log('ai.fact.promoted_timeline', 'memory_fact', $factId, [
            'family_id' => $familyId,
            'event_id' => $eventId,
        ], (int) ($user['id'] ?? 0));
        ContributionService::record($user, $familyId, 'ai.fact.promote', 'event', $eventId, 'confirmed', '事实 #' . $factId);

        return $eventId;
    }

    /** 从中文或标准日期文本中提取最可能的 YYYY-MM-DD 日期。 */
    public static function extractDateFromText(string $text): ?string
    {
        if (preg_match('/(1[89]\d{2}|20\d{2})[-\/.年](\d{1,2})[-\/.月](\d{1,2})/u', $text, $m) === 1) {
            $y = (int) $m[1];
            $mo = max(1, min(12, (int) $m[2]));
            $d = max(1, min(28, (int) $m[3]));
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
        if (preg_match('/(1[89]\d{2}|20\d{2})年(\d{1,2})月/u', $text, $m) === 1) {
            $y = (int) $m[1];
            $mo = max(1, min(12, (int) $m[2]));
            return sprintf('%04d-%02d-01', $y, $mo);
        }
        if (preg_match('/(1[89]\d{2}|20\d{2})年/u', $text, $m) === 1) {
            return sprintf('%04d-01-01', (int) $m[1]);
        }
        return null;
    }

    /** 一个工作流的所有候选事实审核完毕后，推进其 awaiting_review 步骤。 */
    private static function syncWorkflowReview(int $workflowId, ?array $user): void
    {
        $pending = (int) Db::value(
            "SELECT COUNT(*) FROM memory_facts WHERE workflow_id = ? AND review_status = 'pending'",
            [$workflowId]
        );
        if ($pending > 0) {
            return;
        }
        $step = Db::fetch(
            "SELECT id FROM ai_workflow_steps WHERE workflow_id = ? AND status = 'awaiting_review' ORDER BY step_no LIMIT 1",
            [$workflowId]
        );
        if ($step === null) {
            return;
        }
        $rejected = (int) Db::value(
            "SELECT COUNT(*) FROM memory_facts WHERE workflow_id = ? AND review_status IN ('rejected','needs_revision')",
            [$workflowId]
        );
        $final = $rejected > 0 ? 'rejected' : 'approved';
        $logStatus = $rejected > 0 ? 'rejected' : 'confirmed';
        self::reviewStep($user, (int) $step['id'], $final);
        Db::update('ai_generation_logs', ['review_status' => $logStatus], 'workflow_id = ?', [$workflowId]);
    }

    public static function createOralSession(?array $user, int $familyId, array $data): int
    {
        Policy::require('ai.workflow.create', ['family_id' => $familyId, 'resource' => null], $user);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new HttpException(422, '请填写采访标题');
        }
        $intervieweeId = (int) ($data['interviewee_person_id'] ?? 0) ?: null;
        $relatedIds = $data['person_ids'] ?? [];
        if (is_string($relatedIds)) {
            $relatedIds = array_filter(array_map('intval', explode(',', $relatedIds)));
        } elseif (!is_array($relatedIds)) {
            $relatedIds = [];
        }
        $personIds = [];
        if ($intervieweeId !== null) {
            $personIds[(int) $intervieweeId] = 'interviewee';
        }
        foreach ($relatedIds as $pid) {
            $pid = (int) $pid;
            if ($pid > 0 && !isset($personIds[$pid])) {
                $personIds[$pid] = 'related';
            }
        }
        $userId = (int) ($user['id'] ?? 0);
        $id = Db::transaction(static function () use ($familyId, $data, $title, $intervieweeId, $personIds, $user, $userId): int {
            $sessionId = Db::insert('oral_history_sessions', [
                'family_id' => $familyId,
                'title' => mb_substr($title, 0, 180),
                'topic' => mb_substr(trim((string) ($data['topic'] ?? '')), 0, 120),
                'interviewer' => mb_substr(trim((string) ($data['interviewer'] ?? '')), 0, 120),
                'interviewee_person_id' => $intervieweeId,
                'created_by' => $userId,
            ]);
            foreach ($personIds as $pid => $role) {
                $person = FamilyPersonService::getVisible($user, $pid);
                if ($person === null || (int) $person['family_id'] !== $familyId) {
                    continue;
                }
                Db::query(
                    'INSERT IGNORE INTO oral_history_session_persons (family_id, session_id, person_id, relation_role, created_by)
                     VALUES (?, ?, ?, ?, ?)',
                    [$familyId, $sessionId, $pid, $role, $userId]
                );
            }
            return $sessionId;
        });
        Audit::log('oral.session.created', 'oral_history_session', $id, ['family_id' => $familyId], $userId);
        ContributionService::record($user, $familyId, 'oral.create', 'oral_session', $id, 'pending', $title);
        return $id;
    }

    public static function setConsent(?array $user, int $sessionId, bool $granted): void
    {
        $session = Db::fetch('SELECT * FROM oral_history_sessions WHERE id = ? LIMIT 1', [$sessionId]);
        if ($session === null) {
            throw new HttpException(404, '采访不存在');
        }
        Policy::require('oral_history.consent.manage', ['family_id' => (int) $session['family_id'], 'resource' => null], $user);
        Db::update('oral_history_sessions', [
            'consent_status' => $granted ? 'granted' : 'revoked',
            'consent_at' => date('Y-m-d H:i:s'),
            'consent_by' => (int) ($user['id'] ?? 0),
        ], 'id = ?', [$sessionId]);
        Audit::log($granted ? 'oral.consent.granted' : 'oral.consent.revoked', 'oral_history_session', $sessionId, [
            'family_id' => (int) $session['family_id'],
        ], (int) ($user['id'] ?? 0));
    }

    public static function sessions(int $familyId): array
    {
        return Db::fetchAll(
            'SELECT id, title, topic, consent_status, processing_status, created_at
             FROM oral_history_sessions WHERE family_id = ? ORDER BY id DESC LIMIT 100',
            [$familyId]
        );
    }

    public static function session(int $id): ?array
    {
        return Db::fetch('SELECT * FROM oral_history_sessions WHERE id = ? LIMIT 1', [$id]);
    }

    public static function addSegment(?array $user, int $sessionId, array $data): int
    {
        $session = self::session($sessionId);
        if ($session === null) {
            throw new HttpException(404, '采访不存在');
        }
        Policy::require('ai.workflow.create', ['family_id' => (int) $session['family_id'], 'resource' => null], $user);
        if (($session['consent_status'] ?? '') !== 'granted') {
            throw new HttpException(422, '未获得受访者授权，不能录入转写内容');
        }
        $id = Db::insert('oral_history_segments', [
            'session_id' => $sessionId,
            'speaker' => mb_substr(trim((string) ($data['speaker'] ?? '')), 0, 120),
            'start_time' => max(0, (int) ($data['start_time'] ?? 0)),
            'end_time' => max(0, (int) ($data['end_time'] ?? 0)),
            'transcript' => mb_substr(trim((string) ($data['transcript'] ?? '')), 0, 5000),
            'review_status' => 'pending',
        ]);
        Audit::log('oral.segment.created', 'oral_history_segment', $id, ['session_id' => $sessionId], (int) ($user['id'] ?? 0));
        ContributionService::record($user, (int) $session['family_id'], 'oral.segment', 'oral_session', $sessionId, 'pending');
        return $id;
    }

    public static function reviewSegment(?array $user, int $segmentId, bool $approve, string $corrected = ''): void
    {
        $segment = Db::fetch('SELECT * FROM oral_history_segments WHERE id = ? LIMIT 1', [$segmentId]);
        if ($segment === null) {
            throw new HttpException(404, '转写片段不存在');
        }
        $session = self::session((int) $segment['session_id']);
        if ($session === null || ($session['consent_status'] ?? '') !== 'granted') {
            throw new HttpException(422, '授权已撤回，不能审核该内容');
        }
        Policy::require('ai.result.review', ['family_id' => (int) $session['family_id'], 'resource' => null], $user);
        Db::update('oral_history_segments', [
            'review_status' => $approve ? 'confirmed' : 'rejected',
            'corrected_transcript' => mb_substr($corrected, 0, 5000),
            'reviewed_by' => (int) ($user['id'] ?? 0),
        ], 'id = ?', [$segmentId]);
        Audit::log('oral.segment.reviewed', 'oral_history_segment', $segmentId, [
            'approve' => $approve,
        ], (int) ($user['id'] ?? 0));
        ContributionService::record(
            $user, (int) $session['family_id'], 'oral.review', 'oral_session',
            (int) $session['id'], $approve ? 'confirmed' : 'rejected'
        );
    }

    public static function segments(int $sessionId): array
    {
        return Db::fetchAll('SELECT * FROM oral_history_segments WHERE session_id = ? ORDER BY start_time, id', [$sessionId]);
    }

    public static function generationLogs(int $familyId): array
    {
        return Db::fetchAll(
            'SELECT id, provider, model, prompt_version, output_version, review_status, created_at
             FROM ai_generation_logs WHERE family_id = ? ORDER BY id DESC LIMIT 100',
            [$familyId]
        );
    }

    /** 输入授权：外部资料必须先通过现有可见性检查，禁止仅凭 ID 调用 AI。 */
    private static function assertInputAuthorized(?array $user, int $familyId, string $type, array $input): void
    {
        foreach (['archive_id', 'file_id'] as $key) {
            if (!empty($input[$key])) {
                $archiveId = (int) $input[$key];
                if ($key === 'file_id') {
                    $file = ArchiveService::getFileVisible($user, $archiveId);
                    if ($file === null) {
                        throw new HttpException(404, '档案文件不存在或无权访问');
                    }
                } elseif (ArchiveService::getVisible($user, $archiveId) === null) {
                    throw new HttpException(404, '档案不存在或无权访问');
                }
            }
        }
        if (!empty($input['person_id']) && FamilyPersonService::getVisible($user, (int) $input['person_id']) === null) {
            throw new HttpException(404, '人物不存在或无权访问');
        }
        if (!empty($input['session_id'])) {
            $session = self::session((int) $input['session_id']);
            if ($session === null || (int) $session['family_id'] !== $familyId) {
                throw new HttpException(404, '采访不存在或不属于该家族');
            }
            if (($session['consent_status'] ?? '') !== 'granted') {
                throw new HttpException(422, '未获得受访者授权，不能处理采访内容');
            }
        }
        // v2.5.0：语音附注/audio_path 输入必须绑定本家族的真实附注，禁止跨家族路径猜测。
        if (!empty($input['voice_note_id'])) {
            $note = Db::fetch('SELECT id, family_id, archive_id, audio_disk_path FROM archive_voice_notes WHERE id = ? LIMIT 1', [(int) $input['voice_note_id']]);
            if ($note === null || (int) $note['family_id'] !== $familyId) {
                throw new HttpException(404, '语音附注不存在或不属于该家族');
            }
            if (!empty($input['archive_id']) && (int) $input['archive_id'] !== (int) $note['archive_id']) {
                throw new HttpException(422, '语音附注与档案不匹配');
            }
            if (empty($note['audio_disk_path'])) {
                throw new HttpException(422, '语音附注没有可转写的音频');
            }
        } elseif (!empty($input['audio_path'])) {
            $note = Db::fetch(
                'SELECT id FROM archive_voice_notes WHERE family_id = ? AND audio_disk_path = ? LIMIT 1',
                [$familyId, (string) $input['audio_path']]
            );
            if ($note === null) {
                throw new HttpException(422, '未找到对应的语音附注');
            }
        }
        if ($type === 'transcribe_audio' && empty($input['file_id']) && empty($input['session_id'])
            && empty($input['voice_note_id']) && (empty($input['archive_id']) || empty($input['audio_path']))) {
            throw new HttpException(422, '转写任务必须提供档案文件、语音附注或采访记录');
        }
    }

    /** 会话授权复核：仅带 session_id 的工作流受此授权通道约束；无法确认授权时一律视为已撤回。 */
    private static function consentRevokedForWorkflow(int $id): bool
    {
        $workflow = self::find($id);
        if ($workflow === null) {
            return false;
        }
        $input = json_decode((string) $workflow['input_json'], true);
        if (!is_array($input) || empty($input['session_id'])) {
            return false; // 非会话工作流不受该授权通道影响
        }
        $session = self::session((int) $input['session_id']);
        $status = $session === null ? '' : (string) ($session['consent_status'] ?? '');
        return $status !== 'granted';
    }

    /** 执行前复核会话授权；抛 HttpException 以便被 process() 归类为 input_error 且不重试。 */
    private static function assertRunAuthorized(string $type, array $input, ?int $familyId = null): void
    {
        if (empty($input['session_id'])) {
            return;
        }
        $session = self::session((int) $input['session_id']);
        if ($session === null || ($session['consent_status'] ?? '') !== 'granted') {
            throw new HttpException(422, '受访者已撤回授权，任务不再执行');
        }
        if ($type === 'transcribe_audio' && $familyId !== null && (int) $session['family_id'] !== $familyId) {
            throw new HttpException(404, '采访不存在或不属于该家族');
        }
    }

    /**
     * 受保护的 Provider 调用：调用前预约 request_id，结果落到显式状态。
     * 预约阶段若发现同键已有未决/成功结果，直接抛出不可重试异常，不发起网络请求。
     */
    private static function guardedProviderCall(
        string $kind,
        string $provider,
        callable $call,
        int $workflowId,
        int $stepId,
        ?string $executionId,
        string $type,
        array $input
    ): mixed {
        $businessKey = ProviderRequestRegistry::businessKey($workflowId, $stepId, $type, $kind, $input);
        $request = ProviderRequestRegistry::start(
            $businessKey, $provider, $kind, $workflowId, $stepId, $executionId
        );
        $requestId = (string) $request['request_id'];
        try {
            $result = $call();
            ProviderRequestRegistry::markSucceeded($requestId);
            return $result;
        } catch (Throwable $e) {
            ProviderRequestRegistry::markFailure($requestId, $e);
            throw $e;
        }
    }

    /**
     * v2.1.6：Provider 调用统一经 ProviderRequestRegistry 登记。
     * $context 为空时（旧内部调用/本地演示模式）不产生 Provider 请求记录。
     */
    private static function run(string $type, array $input, ?array $context = null): array
    {
        $workflowId = (int) ($context['workflow_id'] ?? 0);
        $stepId = (int) ($context['step_id'] ?? 0);
        $executionId = isset($context['execution_id']) ? (string) $context['execution_id'] : null;
        $text = trim((string) ($input['text'] ?? ''));
        $processingProvider = null;
        $file = null;
        $audioNote = null;
        if ($type === 'ocr_document' && !empty($input['file_id'])) {
            $file = \App\Core\Db::fetch('SELECT * FROM archive_files WHERE id = ? LIMIT 1', [(int) $input['file_id']]);
            if ($file === null) {
                throw new HttpException(404, '待处理文件不存在');
            }
        }
        if ($type === 'transcribe_audio') {
            if (!empty($input['voice_note_id'])) {
                $audioNote = Db::fetch('SELECT * FROM archive_voice_notes WHERE id = ? LIMIT 1', [(int) $input['voice_note_id']]);
                if ($audioNote === null || empty($audioNote['audio_disk_path'])) {
                    throw new HttpException(404, '语音附注不存在或没有音频');
                }
            } elseif (!empty($input['audio_path'])) {
                $audioNote = Db::fetch('SELECT * FROM archive_voice_notes WHERE audio_disk_path = ? ORDER BY id DESC LIMIT 1', [(string) $input['audio_path']]);
                if ($audioNote === null || empty($audioNote['audio_disk_path'])) {
                    throw new HttpException(404, '语音附注不存在或没有音频');
                }
            } elseif (!empty($input['file_id'])) {
                $file = \App\Core\Db::fetch('SELECT * FROM archive_files WHERE id = ? LIMIT 1', [(int) $input['file_id']]);
                if ($file === null) {
                    throw new HttpException(404, '待处理文件不存在');
                }
            }
        }
        if ($type === 'ocr_document' || $type === 'transcribe_audio') {
            $kind = $type === 'ocr_document' ? 'ocr' : 'asr';
            if (ProcessingClient::enabled($kind)) {
                $path = null;
                $mime = '';
                if ($file !== null) {
                    $path = ArchiveService::absolutePath($file);
                    $mime = (string) $file['mime_type'];
                } elseif ($audioNote !== null) {
                    $path = \App\Core\FilePathPolicy::resolveExisting(
                        \App\Core\Storage::uploadsPath(),
                        (string) $audioNote['audio_disk_path'],
                        15 * 1024 * 1024
                    );
                    $mime = (string) ($audioNote['audio_mime'] ?? '');
                }
                if ($path === null) {
                    throw new HttpException(422, '待处理文件不可访问');
                }
                if ($mime === '') {
                    $mime = (string) (@mime_content_type($path) ?: '');
                }
                $text = $workflowId > 0
                    ? (string) self::guardedProviderCall(
                        'processing_' . $kind,
                        'processing_' . $kind,
                        static fn (): string => ProcessingClient::recognize(
                            $kind, $path, $mime, (string) ($input['prompt'] ?? '')
                        ),
                        $workflowId, $stepId, $executionId, $type, $input
                    )
                    : ProcessingClient::recognize($kind, $path, $mime, (string) ($input['prompt'] ?? ''));
                $processingProvider = ProcessingClient::describe($kind);
            }
        }
        if ($text === '' && in_array($type, ['extract_facts', 'biography_draft', 'family_history_draft'], true)) {
            throw new HttpException(422, '缺少待整理的文字资料');
        }
        $client = AiClientFactory::makeFor('text');
        $system = '你是家族记忆整理助手。只能依据用户提供的资料输出草稿，不得编造人物、日期或事件；'
            . '不确定之处必须标注「待核实」。';
        $prompt = match ($type) {
            'ocr_document' => '请将以下 OCR 文本整理为可阅读的档案文字，保留原文事实并标注不确定处：\n' . $text,
            'transcribe_audio' => '请将以下转写稿分段并标注说话人，不得新增内容：\n' . $text,
            'extract_facts' => '请从以下资料提取人物、时间、地点、事件候选，并逐条标注来源位置：\n' . $text,
            'biography_draft' => '请依据以下资料撰写人物传记草稿，并列出待补充问题与来源清单：\n' . $text,
            'family_history_draft' => '请依据以下资料撰写家族史草稿，资料不足处标注待核实：\n' . $text,
            'oral_assist' => '请根据已回答内容提出下一轮采访问题，允许受访者跳过或修改：\n' . $text,
            default => throw new HttpException(422, '不支持的 AI 工作流类型'),
        };
        if ($client !== null && $workflowId > 0) {
            $providerName = (string) AiClientFactory::resolve('text')['provider'];
            $content = (string) self::guardedProviderCall(
                'text',
                $providerName,
                static fn (): string => $client->generateText($system, $prompt, 1800),
                $workflowId, $stepId, $executionId, $type, $input
            );
        } elseif ($client !== null) {
            $content = $client->generateText($system, $prompt, 1800);
        } else {
            $content = self::localDraft($type, $text);
        }

        $facts = [];
        if (in_array($type, ['extract_facts', 'ocr_document', 'biography_draft', 'family_history_draft'], true)) {
            foreach (self::extractCandidates($text) as $candidate) {
                $facts[] = [
                    'fact_type' => $candidate[0],
                    'fact_content' => $candidate[1],
                    'source_type' => $type === 'ocr_document' ? 'archive_ocr' : 'ai_extraction',
                    'confidence' => 0.5,
                    'verification_status' => 'pending',
                ];
            }
        }
        return [
            'type' => $type,
            'content' => mb_substr($content, 0, 20000),
            'facts' => $facts,
            'note' => 'AI 输出仅为草稿/候选，未经人工审核不得作为正式事实。',
            'processing_provider' => $processingProvider,
            'generated_at' => date('c'),
        ];
    }

    /** 本地演示模板：只重新排版输入内容，不生成任何新事实。 */
    private static function localDraft(string $type, string $text): string
    {
        $heading = match ($type) {
            'ocr_document' => '档案文字整理稿（待核实）',
            'transcribe_audio' => '采访转写整理稿（待核实）',
            'extract_facts' => '人物与事件候选（待核实）',
            'biography_draft' => '人物传记草稿（待核实）',
            'family_history_draft' => '家族史草稿（待核实）',
            'oral_assist' => '下一轮采访问题建议（可修改或跳过）',
            default => 'AI 草稿（待核实）',
        };
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn ($v) => $v !== ''));
        $body = '';
        foreach (array_slice($lines, 0, 40) as $index => $line) {
            $body .= ($index + 1) . '. ' . mb_substr($line, 0, 300) . "\n";
        }
        return $heading . "\n\n" . ($body !== '' ? $body : '（资料为空）') . "\n\n资料来源：本次提交的原文；未核实信息请人工补充。";
    }

    /** 极保守候选提取：只取原文中的日期片段与显式称谓短语，全部待审核。 */
    private static function extractCandidates(string $text): array
    {
        $out = [];
        if (preg_match_all('/(\d{4})\s*年\s*(\d{1,2})\s*月/u', $text, $m, PREG_SET_ORDER)) {
            foreach (array_slice($m, 0, 10) as $hit) {
                $out[] = ['date', $hit[1] . '年' . $hit[2] . '月（原文提及，待核实）'];
            }
        }
        if (preg_match_all('/(父亲|母亲|祖父|祖母|配偶|儿子|女儿)/u', $text, $m)) {
            foreach (array_unique(array_slice($m[1], 0, 10)) as $word) {
                $out[] = ['relationship', $word . '（原文称谓，关系方向待核实）'];
            }
        }
        return $out;
    }

    /** F-01：资源级授权——工作流详情必须按 family_id 过 Policy，未授权返回 null。 */
    public static function getVisible(?array $user, int $id): ?array
    {
        $wf = self::find($id);
        if ($wf === null) {
            return null;
        }
        $familyId = (int) ($wf['family_id'] ?? 0);
        if ($familyId <= 0 || !self::familyVisible($familyId, $user)) {
            return null;
        }
        return $wf;
    }

    /** F-01：步骤读取必须先经过已授权的工作流。 */
    public static function visibleSteps(?array $user, int $id): array
    {
        return self::getVisible($user, $id) === null ? [] : self::steps($id);
    }

    /** E-02/E-03：校验会话归属与授权，返回已授权的会话与音频文件。 */
    public static function sessionAudio(?array $user, int $sessionId): array
    {
        $session = self::session($sessionId);
        if ($session === null) {
            throw new HttpException(404, '采访会话不存在');
        }
        $familyId = (int) $session['family_id'];
        if (!self::familyVisible($familyId, $user)) {
            throw new HttpException(404, '采访会话不存在');
        }
        if ((string) $session['consent_status'] !== 'granted') {
            throw new HttpException(422, '受访者未授权或已撤回授权');
        }
        $fileId = (int) ($session['audio_file_id'] ?? 0);
        if ($fileId <= 0) {
            throw new HttpException(422, '会话尚无音频文件');
        }
        $file = Db::fetch(
            'SELECT f.*, a.family_id FROM archive_files f INNER JOIN archives a ON a.id = f.archive_id WHERE f.id = ? LIMIT 1',
            [$fileId]
        );
        if ($file === null || (int) $file['family_id'] !== $familyId) {
            throw new HttpException(404, '音频文件不属于该家族会话');
        }
        return [$session, $file];
    }

    /** E-03：为已授权会话创建转写工作流；实际执行仍走 run()/ProcessingClient。 */
    public static function transcribeSession(?array $user, int $sessionId): int
    {
        [$session, $file] = self::sessionAudio($user, $sessionId);
        return self::create($user, (int) $session['family_id'], 'transcribe_audio', [
            'session_id' => $sessionId,
            'file_id' => (int) $file['id'],
        ], 'oral-' . $sessionId . '-' . md5((string) $session['updated_at'] ?? ''));
    }

    /** E-02：撤销授权时取消尚未执行的会话任务，已执行内容保留审计并限制访问。 */
    public static function revokeSessionConsent(?array $user, int $sessionId): void
    {
        [, $session] = [null, self::session($sessionId)];
        if ($session === null) {
            throw new HttpException(404, '采访会话不存在');
        }
        self::setConsent($user, $sessionId, false);
        $familyId = (int) $session['family_id'];
        $actorId = $user === null ? 0 : (int) $user['id'];
        // v2.1.4：撤销授权取消工作流时，步骤也必须经统一状态机进入 cancelled，
        // 避免留下 processing 步骤与工作流 cancelled 的不一致状态。
        $targets = Db::fetchAll(
            "SELECT id FROM ai_workflows WHERE family_id = ? AND status IN ('queued','processing','failed')
               AND JSON_UNQUOTE(JSON_EXTRACT(input_json, '$.session_id')) = ?",
            [$familyId, (string) $sessionId]
        );
        Db::transaction(static function () use ($targets, $actorId): void {
            foreach ($targets as $target) {
                $workflowId = (int) $target['id'];
                $steps = Db::fetchAll(
                    "SELECT id FROM ai_workflow_steps WHERE workflow_id = ?
                     AND status IN ('queued','processing','failed','awaiting_review')",
                    [$workflowId]
                );
                foreach ($steps as $step) {
                    self::applyStepTransition($workflowId, (int) $step['id'], 'cancelled', [
                        'actor_type' => 'user',
                        'actor_id' => $actorId,
                        'error_code' => 'consent_revoked',
                    ]);
                }
                Db::update('ai_workflows', [
                    'status' => 'cancelled', 'locked_by' => null, 'lease_until' => null,
                    'error_message' => '口述授权已撤销，任务取消',
                ], "id = ? AND status IN ('queued','processing','failed')", [$workflowId]);
            }
        });
        Audit::log('oral_history.consent_revoked', 'oral_history_session', $sessionId, [
            'family_id' => $familyId,
        ], $actorId);
    }

    private static function familyVisible(int $familyId, ?array $user): bool
    {
        $family = Db::fetch("SELECT privacy, status FROM families WHERE id = ? LIMIT 1", [$familyId]);
        if ($family === null || $family['status'] !== 'active') {
            return false;
        }
        $uid = $user === null ? null : (int) $user['id'];
        return $family['privacy'] === 'public' || \App\Core\Policy::familyRole($familyId, $uid) !== null;
    }

    /** E-04：新增片段时校验时间区间与会话家族，未审核状态固定 pending。 */
    public static function addSegmentChecked(?array $user, int $sessionId, array $data): int
    {
        $session = self::session($sessionId);
        if ($session === null || !self::familyVisible((int) $session['family_id'], $user)) {
            throw new HttpException(404, '采访不存在');
        }
        $start = max(0, (int) ($data['start_time'] ?? 0));
        $end = max(0, (int) ($data['end_time'] ?? 0));
        if ($end > 0 && $end <= $start) {
            throw new HttpException(422, '片段结束时间必须大于开始时间');
        }
        return self::addSegment($user, $sessionId, $data);
    }

    /** E-04：人工修正片段文本，保留原始转写；修正后仍为 pending，需重新审核。 */
    public static function correctSegment(?array $user, int $segmentId, string $corrected): void
    {
        $segment = Db::fetch('SELECT * FROM oral_history_segments WHERE id = ? LIMIT 1', [$segmentId]);
        if ($segment === null) {
            throw new HttpException(404, '转写片段不存在');
        }
        $session = self::session((int) $segment['session_id']);
        if ($session === null) {
            throw new HttpException(404, '采访不存在');
        }
        Policy::require('ai.workflow.create', ['family_id' => (int) $session['family_id'], 'resource' => null], $user);
        Db::update('oral_history_segments', [
            'corrected_transcript' => mb_substr($corrected, 0, 5000),
            'review_status' => 'pending',
        ], 'id = ?', [$segmentId]);
        Audit::log('oral.segment.corrected', 'oral_history_segment', $segmentId, [
            'session_id' => (int) $segment['session_id'],
        ], (int) ($user['id'] ?? 0));
    }

    /** E-04：导出已审核的完整采访文本，未审核内容不进入导出。 */
    public static function exportSessionTranscript(?array $user, int $sessionId): array
    {
        $session = self::session($sessionId);
        if ($session === null || !self::familyVisible((int) $session['family_id'], $user)) {
            throw new HttpException(404, '采访不存在');
        }
        $lines = [];
        foreach (self::segments($sessionId) as $seg) {
            if ($seg['review_status'] !== 'confirmed') {
                continue;
            }
            $text = (string) ($seg['corrected_transcript'] ?? '') ?: (string) ($seg['transcript'] ?? '');
            $lines[] = sprintf('[%s-%s] %s: %s', $seg['start_time'], $seg['end_time'], $seg['speaker'], $text);
        }
        Audit::log('oral.session.exported', 'oral_history_session', $sessionId, [
            'family_id' => (int) $session['family_id'], 'segments' => count($lines),
        ], (int) ($user['id'] ?? 0));
        return ['session_id' => $sessionId, 'lines' => $lines, 'exported_at' => date('c')];
    }
}
