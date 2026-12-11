#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * v2.1.8 后续专项：受控生产审批/演练证据签发工具。
 *
 * 仅在提供 PRODUCTION_EVIDENCE_HMAC_KEY（受控环境注入，禁止入库/入日志）时才签发。
 * 本工具不代替审批，只把已经获批的变更单与真实演练结果转成可验证的签名证据；
 * 任何字段非法、证据重复或密钥缺失都非 0 退出，不产生半截证据。
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Release\EvidenceReport;
use App\Release\ProductionDrillEvidence;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "仅限命令行运行\n");
    exit(1);
}

$options = getopt('', [
    'out::', 'registry::', 'change-request::', 'approval-status::', 'approved-at::',
    'window-start::', 'window-end::', 'drill-started-at::', 'drill-finished-at::',
    'drill-result::', 'operator::', 'environment::', 'commit-sha::', 'repository::',
    'version::', 'evidence-id::',
]);
$key = (string) (getenv('PRODUCTION_EVIDENCE_HMAC_KEY') ?: '');
if (strlen($key) < 32 || str_contains($key, 'example') || str_contains($key, 'change-me')) {
    fwrite(STDERR, "缺少受控签名密钥 PRODUCTION_EVIDENCE_HMAC_KEY（至少 32 字符，禁止占位符）\n");
    exit(1);
}
$out = (string) ($options['out'] ?? '');
if ($out === '') {
    fwrite(STDERR, "缺少 --out\n");
    exit(1);
}
$out = str_starts_with($out, '/') ? $out : BASE_PATH . '/' . $out;
$registry = (string) ($options['registry'] ?? (getenv('PRODUCTION_EVIDENCE_REGISTRY') ?: ''));
$registry = $registry !== ''
    ? (str_starts_with($registry, '/') ? $registry : BASE_PATH . '/' . $registry)
    : BASE_PATH . '/storage/logs/v218/production-evidence-registry.jsonl';
$headSha = (string) exec('git -C ' . escapeshellarg(BASE_PATH) . ' rev-parse HEAD');
$evidenceId = (string) ($options['evidence-id'] ?? EvidenceReport::newRoundId());
if (!EvidenceReport::isUuid($evidenceId)) {
    fwrite(STDERR, "evidence_id 必须是不可预测 UUID v4\n");
    exit(1);
}
// 一个 evidence_id 只允许签发一次：先检查登记簿，再签名，避免重复签发绕过唯一性。
if (is_file($registry)) {
    $existing = (string) file_get_contents($registry);
    foreach (explode("\n", trim($existing)) as $line) {
        if ($line === '') {
            continue;
        }
        $row = json_decode($line, true);
        if (!is_array($row) || !isset($row['evidence_id'])) {
            fwrite(STDERR, "证据登记簿损坏，拒绝签发：{$registry}\n");
            exit(1);
        }
        if ((string) $row['evidence_id'] === $evidenceId) {
            fwrite(STDERR, "evidence_id 已签发，拒绝重复：{$evidenceId}\n");
            exit(1);
        }
    }
}
$evidence = [
    'repository' => (string) ($options['repository'] ?? (getenv('GITHUB_REPOSITORY') ?: 'yaoyongli1974-dotcom/yunxutai')),
    'version' => (string) ($options['version'] ?? APP_VERSION),
    'commit_sha' => (string) ($options['commit-sha'] ?? $headSha),
    'change_request_id' => (string) ($options['change-request'] ?? ''),
    'approval_status' => (string) ($options['approval-status'] ?? 'approved'),
    'approved_at' => (string) ($options['approved-at'] ?? ''),
    'window_start' => (string) ($options['window-start'] ?? ''),
    'window_end' => (string) ($options['window-end'] ?? ''),
    'drill_started_at' => (string) ($options['drill-started-at'] ?? ''),
    'drill_finished_at' => (string) ($options['drill-finished-at'] ?? ''),
    'drill_result' => (string) ($options['drill-result'] ?? 'success'),
    'operator' => (string) ($options['operator'] ?? ''),
    'environment' => (string) ($options['environment'] ?? 'production'),
    'evidence_id' => $evidenceId,
    'evidence_hash' => str_repeat('0', 64),
    'signature' => str_repeat('0', 64),
];
$evidence = ProductionDrillEvidence::sign($evidence, $key);
$check = ProductionDrillEvidence::validate($evidence, [
    'expected_sha' => $headSha,
    'expected_repository' => $evidence['repository'],
    'expected_version' => APP_VERSION,
    'expected_environment' => (string) ($options['environment'] ?? 'production'),
    'now' => time(),
    'hmac_key' => $key,
    'registry_path' => $registry,
    'tag_context' => str_starts_with((string) (getenv('GITHUB_REF') ?: ''), 'refs/tags/'),
]);
if ($check['status'] !== 'PASS') {
    fwrite(STDERR, "审批/演练证据校验失败，拒绝签发：" . implode('；', $check['reasons']) . "\n");
    exit(1);
}

$dir = dirname($out);
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "无法创建输出目录：{$dir}\n");
    exit(1);
}
$json = (string) json_encode($evidence, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
$tmp = $dir . '/.evidence-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.tmp';
if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false || !@rename($tmp, $out)) {
    @unlink($tmp);
    fwrite(STDERR, "证据写入失败：{$out}\n");
    exit(1);
}
$entry = [
    'evidence_id' => $evidenceId,
    'change_request_id' => $evidence['change_request_id'],
    'commit_sha' => $evidence['commit_sha'],
    'operator' => $evidence['operator'],
    'signed_at' => date(DATE_ATOM),
    'stage' => 'signed',
];
if (@file_put_contents($registry, (string) json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX) === false) {
    @unlink($out);
    fwrite(STDERR, "证据登记簿写入失败，已撤销证据文件：{$registry}\n");
    exit(1);
}
printf("已签发证据 %s（变更单 %s，SHA %s）→ %s\n", $evidenceId, $evidence['change_request_id'], $evidence['commit_sha'], $out);
exit(0);
