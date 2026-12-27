<?php
declare(strict_types=1);

/**
 * v3.2.6：支付交易与业务履约状态解耦。
 *
 * 兼容性：仅新增列与索引，不修改既有字段语义，不删除历史交易、不改金额/币种/状态。
 * 历史已支付交易不会被自动重新履约，统一标记为 recovery_required 供管理员人工核验。
 * MySQL DDL 隐式提交，列/索引新增使用 information_schema 前置判断，失败重试可继续。
 *
 * 迁移前检查 SQL：
 *   SELECT status, COUNT(*) FROM payment_transactions GROUP BY status;
 *   SELECT COUNT(*) FROM payment_transactions WHERE status = 'paid';
 *   SELECT provider, provider_trade_no, COUNT(*) AS n FROM payment_transactions
 *    WHERE provider_trade_no IS NOT NULL AND provider_trade_no <> ''
 *    GROUP BY provider, provider_trade_no HAVING n > 1;
 *
 * 迁移后检查 SQL：
 *   SELECT fulfillment_status, COUNT(*) FROM payment_transactions GROUP BY fulfillment_status;
 *   SHOW COLUMNS FROM payment_transactions LIKE 'fulfillment_%';
 *   SHOW INDEX FROM payment_transactions WHERE Key_name IN ('idx_payment_fulfillment','idx_payment_provider_trade');
 *
 * 回滚（仅应用先回退到 v3.2.5 代码后执行，且确认无恢复流程依赖）：
 *   ALTER TABLE payment_transactions
 *     DROP INDEX idx_payment_fulfillment,
 *     DROP INDEX idx_payment_provider_trade,
 *     DROP COLUMN fulfillment_status,
 *     DROP COLUMN fulfillment_error_code,
 *     DROP COLUMN fulfillment_error,
 *     DROP COLUMN fulfillment_attempts,
 *     DROP COLUMN fulfilled_at;
 */
return [
    'version' => '20261227_001',
    'name' => 'payment_fulfillment_state',
    'sql' => [
        "SET @ddl_fulfillment_status = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND column_name = 'fulfillment_status') = 0, 'ALTER TABLE payment_transactions ADD COLUMN fulfillment_status ENUM(\\'not_required\\',\\'pending\\',\\'processing\\',\\'fulfilled\\',\\'failed\\',\\'recovery_required\\') NOT NULL DEFAULT \\'pending\\' AFTER status', 'DO 0')",
        'PREPARE stmt_fulfillment_status FROM @ddl_fulfillment_status',
        'EXECUTE stmt_fulfillment_status',
        'DEALLOCATE PREPARE stmt_fulfillment_status',

        "SET @ddl_fulfillment_error_code = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND column_name = 'fulfillment_error_code') = 0, 'ALTER TABLE payment_transactions ADD COLUMN fulfillment_error_code VARCHAR(64) DEFAULT NULL AFTER fulfillment_status', 'DO 0')",
        'PREPARE stmt_fulfillment_error_code FROM @ddl_fulfillment_error_code',
        'EXECUTE stmt_fulfillment_error_code',
        'DEALLOCATE PREPARE stmt_fulfillment_error_code',

        "SET @ddl_fulfillment_error = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND column_name = 'fulfillment_error') = 0, 'ALTER TABLE payment_transactions ADD COLUMN fulfillment_error VARCHAR(500) DEFAULT NULL AFTER fulfillment_error_code', 'DO 0')",
        'PREPARE stmt_fulfillment_error FROM @ddl_fulfillment_error',
        'EXECUTE stmt_fulfillment_error',
        'DEALLOCATE PREPARE stmt_fulfillment_error',

        "SET @ddl_fulfillment_attempts = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND column_name = 'fulfillment_attempts') = 0, 'ALTER TABLE payment_transactions ADD COLUMN fulfillment_attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER fulfillment_error', 'DO 0')",
        'PREPARE stmt_fulfillment_attempts FROM @ddl_fulfillment_attempts',
        'EXECUTE stmt_fulfillment_attempts',
        'DEALLOCATE PREPARE stmt_fulfillment_attempts',

        "SET @ddl_fulfilled_at = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND column_name = 'fulfilled_at') = 0, 'ALTER TABLE payment_transactions ADD COLUMN fulfilled_at DATETIME DEFAULT NULL AFTER fulfillment_attempts', 'DO 0')",
        'PREPARE stmt_fulfilled_at FROM @ddl_fulfilled_at',
        'EXECUTE stmt_fulfilled_at',
        'DEALLOCATE PREPARE stmt_fulfilled_at',

        "SET @ddl_idx_payment_fulfillment = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND index_name = 'idx_payment_fulfillment') = 0, 'ALTER TABLE payment_transactions ADD KEY idx_payment_fulfillment (fulfillment_status, status)', 'DO 0')",
        'PREPARE stmt_idx_payment_fulfillment FROM @ddl_idx_payment_fulfillment',
        'EXECUTE stmt_idx_payment_fulfillment',
        'DEALLOCATE PREPARE stmt_idx_payment_fulfillment',

        "SET @ddl_idx_payment_provider_trade = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'payment_transactions' AND index_name = 'idx_payment_provider_trade') = 0, 'ALTER TABLE payment_transactions ADD KEY idx_payment_provider_trade (provider, provider_trade_no)', 'DO 0')",
        'PREPARE stmt_idx_payment_provider_trade FROM @ddl_idx_payment_provider_trade',
        'EXECUTE stmt_idx_payment_provider_trade',
        'DEALLOCATE PREPARE stmt_idx_payment_provider_trade',

        // 历史已支付交易在 v3.2.6 之前没有独立履约状态，不自动重放履约，标记为待人工核验。
        "UPDATE payment_transactions
            SET fulfillment_status = 'recovery_required',
                fulfillment_error_code = 'LEGACY_UNVERIFIED',
                fulfillment_error = 'v3.2.6 迁移前已支付交易，履约状态未经核验，需管理员确认'
          WHERE status = 'paid' AND fulfillment_status = 'pending'",
    ],
];
