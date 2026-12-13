<?php
declare(strict_types=1);

/**
 * v3.1 U2：全局检索全文索引。
 *
 * 背景：FamilySearchService 全域使用 LIKE '%q%'，档案正文/OCR 文本增长后将退化为全表扫描。
 * 本迁移为可全文检索的文本列建立 InnoDB FULLTEXT 索引，查询层以 MATCH 优先、LIKE 兜底。
 *
 * 限制（如实记录，不夸大）：
 *  - 本机 MariaDB 11.x 不提供 MySQL 的 ngram 解析器（CREATE FULLTEXT ... WITH PARSER ngram 报 1128），
 *    因此使用默认 InnoDB 解析器。中文检索依赖 server 端 innodb_ft_min_token_size 与分词效果，
 *    对短中文词（尤其单字）不保证命中——这类查询由服务层回退 LIKE，行为与旧版一致。
 *  - 是否启用由 SEARCH_FULLTEXT_ENABLED 控制，默认 true；设为 false 立即回到纯 LIKE 路径。
 *
 * 回滚：
 *   ALTER TABLE family_persons DROP INDEX ft_persons_text;
 *   ALTER TABLE archives DROP INDEX ft_archives_text;
 *   ALTER TABLE family_events DROP INDEX ft_events_text;
 *   ALTER TABLE family_heirlooms DROP INDEX ft_heirlooms_text;
 */
$sql = [];
$targets = [
    ['family_persons', 'ft_persons_text', 'name, biography'],
    ['archives', 'ft_archives_text', 'title, description, location'],
    ['family_events', 'ft_events_text', 'title, description, location'],
    ['family_heirlooms', 'ft_heirlooms_text', 'name, provenance, story'],
];
foreach ($targets as [$table, $index, $cols]) {
    $sql[] = "SET @ddl_{$index} = IF((SELECT COUNT(*) FROM information_schema.statistics
          WHERE table_schema = DATABASE() AND table_name = '{$table}' AND index_name = '{$index}') = 0,
        'ALTER TABLE {$table} ADD FULLTEXT INDEX {$index} ({$cols})',
        'DO 0')";
    $sql[] = "PREPARE stmt_{$index} FROM @ddl_{$index}";
    $sql[] = "EXECUTE stmt_{$index}";
    $sql[] = "DEALLOCATE PREPARE stmt_{$index}";
}

return [
    'version' => '20261215_003',
    'name' => 'v310_search_fulltext',
    'sql' => $sql,
];
