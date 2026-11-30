<?php
declare(strict_types=1);

/**
 * v2.1.8：容量轮次身份列。
 *
 * 只允许隔离测试库中的容量编排器写入不可预测 UUID v4，作为任务、Worker、租约与统计的
 * 唯一轮次关联键。精确等值查询替代 input_json LIKE，彻底杜绝相似标签/历史轮次混入。
 */
return [
    'version' => '20261130_005',
    'name' => 'workload_round_id',
    'sql' => [
        'ALTER TABLE ai_workflows ADD COLUMN round_id CHAR(36) DEFAULT NULL',
        'ALTER TABLE ai_workflows ADD KEY idx_ai_workflow_round (round_id, status)',
    ],
];
