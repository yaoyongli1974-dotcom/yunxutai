<?php
declare(strict_types=1);

/**
 * v2.1.5 工作流终态与迁移安全测试。
 * 均以 jidian_test 隔离库执行；对 schema_migrations 的临时改动在 finally 中恢复。
 */

use App\Core\Db;
use App\Services\AiWorkflowService;

$version = '20261128_006';

test('v215：完整迁移环境下工作流结构闸门通过', static function (): void {
    AiWorkflowService::assertWorkflowSchemaReady();
    check(true, '结构闸门应通过');
});

test('v215：必需迁移缺失时创建闸门阻断且 reconcile 报告异常', static function () use ($version): void {
    $original = Db::fetch('SELECT status FROM schema_migrations WHERE version = ? LIMIT 1', [$version]);
    check($original !== null, '测试迁移记录必须存在');
    if ($original === null) {
        return;
    }
    $property = new ReflectionProperty(AiWorkflowService::class, 'schemaReadyCache');
    $property->setAccessible(true);
    try {
        Db::query("UPDATE schema_migrations SET status = 'failed' WHERE version = ?", [$version]);
        $property->setValue(null, null);
        try {
            AiWorkflowService::assertWorkflowSchemaReady();
            check(false, '迁移缺失时结构闸门应阻断');
        } catch (RuntimeException $e) {
            check(str_contains($e->getMessage(), $version), '异常应包含缺失版本');
        }
        $report = AiWorkflowService::reconcileWorkflowStatus();
        $found = false;
        foreach ($report['issues'] as $issue) {
            if ($issue['code'] === 'required_migration_missing' && str_contains($issue['detail'], $version)) {
                $found = true;
            }
        }
        check($found, 'reconcile 应报告 required_migration_missing');
    } finally {
        Db::query('UPDATE schema_migrations SET status = ? WHERE version = ?', [(string) $original['status'], $version]);
        $property->setValue(null, null);
    }
});

test('v215：reconcile 只读执行且不修改工作流数据', static function (): void {
    $before = (int) Db::value('SELECT COUNT(*) FROM ai_workflows');
    $report = AiWorkflowService::reconcileWorkflowStatus();
    $after = (int) Db::value('SELECT COUNT(*) FROM ai_workflows');
    check(is_array($report['issues'] ?? null), 'reconcile 应返回 issues 数组');
    check($before === $after, 'reconcile 不得修改工作流数量');
});
