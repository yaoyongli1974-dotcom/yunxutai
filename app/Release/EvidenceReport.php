<?php
declare(strict_types=1);

namespace App\Release;

/**
 * v2.1.8：真实测试报告的统一身份与落盘校验。
 *
 * 只负责"报告写入前后身份可确认、内容完整"，不修改任何业务数据、不创建 Tag/Release。
 * 任何身份缺失、写入不完整或状态/原因自相矛盾都抛异常，由调用方以非 0 退出码结束。
 */
final class EvidenceReport
{
    /** @var list<string> */
    public const REQUIRED_FIELDS = [
        'version', 'git_commit', 'branch', 'run_id',
        'generated_at', 'test_duration', 'status', 'failure_reasons',
    ];

    /** 生成不可预测的 UUID v4，用作容量轮次 round_id。 */
    public static function newRoundId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }

    public static function isUuid(string $value): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) === 1;
    }

    /**
     * @param array<string,mixed> $report
     * @return array{status:string,reasons:list<string>}
     */
    public static function assertShape(array $report, bool $requireRoundId = false): array
    {
        $reasons = [];
        foreach (self::REQUIRED_FIELDS as $field) {
            if (!array_key_exists($field, $report)) {
                $reasons[] = '缺少报告字段：' . $field;
            }
        }
        $version = (string) ($report['version'] ?? '');
        if (preg_match(ReleaseIdentity::TARGET_VERSION_PATTERN, $version) !== 1 || $version !== APP_VERSION) {
            $reasons[] = 'version 缺失或与源码 APP_VERSION 不一致：' . var_export($version, true);
        }
        $sha = (string) ($report['git_commit'] ?? '');
        if (preg_match('/^[0-9a-f]{40}$/i', $sha) !== 1) {
            $reasons[] = 'git_commit 不是完整 40 位 SHA';
        }
        if (trim((string) ($report['branch'] ?? '')) === '') {
            $reasons[] = 'branch 不可为空';
        }
        if (!is_string($report['run_id'] ?? null)) {
            $reasons[] = 'run_id 字段类型非法';
        }
        if (strtotime((string) ($report['generated_at'] ?? '')) === false) {
            $reasons[] = 'generated_at 不可解析';
        }
        if (!is_numeric($report['test_duration'] ?? null) || (float) $report['test_duration'] < 0) {
            $reasons[] = 'test_duration 非法';
        }
        $status = (string) ($report['status'] ?? '');
        if (!in_array($status, ['PASS', 'FAIL', 'NOT_VERIFIED', 'NOT_APPLICABLE'], true)) {
            $reasons[] = 'status 非法：' . var_export($status, true);
        }
        $failureReasons = $report['failure_reasons'] ?? null;
        if (!is_array($failureReasons)) {
            $reasons[] = 'failure_reasons 必须是数组';
        } elseif (in_array($status, ['PASS', 'NOT_APPLICABLE'], true) && $failureReasons !== []) {
            $reasons[] = 'PASS/NOT_APPLICABLE 报告不得携带 failure_reasons';
        } elseif (!in_array($status, ['PASS', 'NOT_APPLICABLE'], true) && $failureReasons === []) {
            $reasons[] = 'FAIL/NOT_VERIFIED 报告必须给出 failure_reasons';
        }
        if ($requireRoundId && !self::isUuid((string) ($report['round_id'] ?? ''))) {
            $reasons[] = 'round_id 缺失或不是不可预测 UUID v4';
        }
        return ['status' => $reasons === [] ? 'PASS' : 'FAIL', 'reasons' => $reasons];
    }

    /**
     * 原子写入 + 回读校验。失败抛异常，调用方必须非 0 退出，禁止产生半截报告。
     *
     * @param array<string,mixed> $report
     */
    public static function write(string $path, array $report, bool $requireRoundId = false): void
    {
        $shape = self::assertShape($report, $requireRoundId);
        if ($shape['status'] !== 'PASS') {
            throw new \RuntimeException('报告身份/完整性校验失败：' . implode('；', $shape['reasons']));
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建报告目录：' . $dir);
        }
        $json = (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === '' || json_decode($json, true) === null) {
            throw new \RuntimeException('报告 JSON 编码失败：' . $path);
        }
        $tmp = $dir . '/.' . basename($path) . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
            @unlink($tmp);
            throw new \RuntimeException('无法写入临时报告：' . $tmp);
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('无法提交报告文件：' . $path);
        }
        $readBack = @file_get_contents($path);
        $decoded = is_string($readBack) ? json_decode($readBack, true) : null;
        if (!is_array($decoded) || ($decoded['version'] ?? null) !== $report['version']
            || ($decoded['git_commit'] ?? null) !== $report['git_commit']
            || ($decoded['status'] ?? null) !== $report['status']) {
            throw new \RuntimeException('报告回读校验失败：' . $path);
        }
    }
}
