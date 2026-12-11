<?php
declare(strict_types=1);

namespace App\Release;

/**
 * v2.1.8 后续专项：变更审批与生产演练证据验证器。
 *
 * 只做只读校验：不写业务数据、不创建 Tag/Release、不把人工输入字符串当成审批结果。
 * 正式审批证据必须由受控 HMAC 密钥签名；没有密钥时一律 NOT_VERIFIED，不得降级为 PASS。
 */
final class ProductionDrillEvidence
{
    public const REQUIRED_FIELDS = [
        'repository', 'version', 'commit_sha', 'change_request_id', 'approval_status', 'approved_at',
        'window_start', 'window_end', 'drill_started_at', 'drill_finished_at', 'drill_result',
        'operator', 'environment', 'evidence_id', 'evidence_hash', 'signature',
    ];

    public const APPROVED = 'approved';
    public const SUCCESS = 'success';
    public const PRODUCTION = 'production';

    /** @return array{status:string,reasons:list<string>,checks:array<string,array{status:string,detail:string}>} */
    public static function validate(array $evidence, array $context): array
    {
        $now = (int) ($context['now'] ?? time());
        $maxApprovalAge = (int) ($context['max_approval_age_seconds'] ?? 86400);
        $maxEvidenceAge = (int) ($context['max_evidence_age_seconds'] ?? 86400);
        $expectedSha = (string) ($context['expected_sha'] ?? '');
        $expectedRepo = (string) ($context['expected_repository'] ?? '');
        $expectedVersion = (string) ($context['expected_version'] ?? APP_VERSION);
        $expectedEnv = (string) ($context['expected_environment'] ?? self::PRODUCTION);
        $key = (string) ($context['hmac_key'] ?? '');
        $registry = (string) ($context['registry_path'] ?? '');

        $changeReasons = [];
        $windowReasons = [];
        $drillReasons = [];
        $shaReasons = [];

        foreach (self::REQUIRED_FIELDS as $field) {
            if (!array_key_exists($field, $evidence)) {
                $drillReasons[] = '缺少字段：' . $field;
            }
        }

        $crid = (string) ($evidence['change_request_id'] ?? '');
        if (preg_match('/^CR-[A-Z0-9][A-Z0-9-]{1,19}-\d{3,8}$/', $crid) !== 1) {
            $changeReasons[] = '变更单号格式非法：' . var_export($crid, true);
        }
        if (strtolower((string) ($evidence['approval_status'] ?? '')) !== self::APPROVED) {
            $changeReasons[] = '审批状态不是已批准';
        }
        $approvedAt = self::timestamp($evidence['approved_at'] ?? null);
        if ($approvedAt === null) {
            $changeReasons[] = 'approved_at 不是带时区的 ISO8601 时间';
        } else {
            $age = $now - $approvedAt;
            if ($age > $maxApprovalAge) {
                $changeReasons[] = '审批已过期（超过 ' . $maxApprovalAge . ' 秒）';
            }
            if ($age < -60) {
                $changeReasons[] = '审批时间晚于当前时间';
            }
        }

        $windowStart = self::timestamp($evidence['window_start'] ?? null);
        $windowEnd = self::timestamp($evidence['window_end'] ?? null);
        $drillStart = self::timestamp($evidence['drill_started_at'] ?? null);
        $drillEnd = self::timestamp($evidence['drill_finished_at'] ?? null);
        if ($windowStart === null || $windowEnd === null || $drillStart === null || $drillEnd === null) {
            $windowReasons[] = '窗口/演练时间必须为带时区的 ISO8601 时间';
        } else {
            if ($windowEnd <= $windowStart) {
                $windowReasons[] = '演练窗口结束时间不晚于开始时间';
            }
            if ($approvedAt !== null && $windowStart < $approvedAt) {
                $windowReasons[] = '演练窗口早于审批时间';
            }
            if ($drillEnd <= $drillStart) {
                $windowReasons[] = '演练结束时间不晚于开始时间';
            }
            if ($drillStart < $windowStart || $drillStart > $windowEnd || $drillEnd > $windowEnd) {
                $windowReasons[] = '演练时间未落在批准窗口内';
            }
            if ($approvedAt !== null && $drillStart < $approvedAt) {
                $windowReasons[] = '演练开始时间早于审批时间';
            }
            if ($drillEnd > $now + 60) {
                $windowReasons[] = '演练结束时间晚于当前时间';
            }
            if ($now - $drillEnd > $maxEvidenceAge) {
                $drillReasons[] = '演练证据已过期（超过 ' . $maxEvidenceAge . ' 秒）';
            }
        }
        if (strtolower((string) ($evidence['drill_result'] ?? '')) !== self::SUCCESS) {
            $drillReasons[] = '演练结果不是明确成功';
        }
        if (trim((string) ($evidence['operator'] ?? '')) === '') {
            $drillReasons[] = 'operator 不可为空';
        }
        if (!EvidenceReport::isUuid((string) ($evidence['evidence_id'] ?? ''))) {
            $drillReasons[] = 'evidence_id 不是不可预测 UUID v4';
        }
        if ((string) ($evidence['environment'] ?? '') !== $expectedEnv) {
            $drillReasons[] = '环境与预期不符（禁止生产/预演混淆）';
        }
        if (((bool) ($context['tag_context'] ?? false)) && $expectedEnv === self::PRODUCTION) {
            $drillReasons[] = 'Tag 触发上下文不得进行生产放行';
        }

        $hashPayload = self::canonical($evidence, ['evidence_hash', 'signature']);
        $expectedHash = hash('sha256', $hashPayload);
        $actualHash = strtolower((string) ($evidence['evidence_hash'] ?? ''));
        if ($actualHash === '' || !hash_equals($expectedHash, $actualHash)) {
            $drillReasons[] = 'evidence_hash 重新计算不匹配';
        }

        if ($key === '') {
            $drillReasons[] = '缺少受控签名密钥，正式审批证据不可验证';
            $changeReasons[] = '审批签名不可验证';
        } else {
            $signature = strtolower((string) ($evidence['signature'] ?? ''));
            $expectedSignature = hash_hmac('sha256', self::canonical($evidence, ['signature']), $key);
            if ($signature === '' || !hash_equals($expectedSignature, $signature)) {
                $drillReasons[] = '签名缺失或验证失败';
                $changeReasons[] = '审批签名验证失败';
            }
        }

        if ($registry !== '') {
            $seen = self::seenIds($registry);
            $evidenceId = (string) ($evidence['evidence_id'] ?? '');
            if ($seen === null) {
                $drillReasons[] = '证据登记簿不可读，无法排除重复 evidence_id';
            } elseif (isset($seen[$evidenceId])) {
                $stages = $seen[$evidenceId];
                // 签发工具先校验、后登记，因此本次运行自己的那一条 stage=signed 记录
                // 是合法自引用；任何无 stage 的条目、重复 signed 或其他 stage 仍视为重复提交。
                $selfSigned = count($stages) === 1 && $stages[0] === 'signed';
                if (!$selfSigned) {
                    $drillReasons[] = 'evidence_id 重复提交';
                }
            }
        }

        if ($expectedRepo !== '' && (string) ($evidence['repository'] ?? '') !== $expectedRepo) {
            $shaReasons[] = 'repository 与当前发布仓库不一致';
        }
        $version = (string) ($evidence['version'] ?? '');
        if ($version !== $expectedVersion || preg_match(ReleaseIdentity::TARGET_VERSION_PATTERN, $version) !== 1) {
            $shaReasons[] = 'version 与发布版本不一致';
        }
        $sha = strtolower((string) ($evidence['commit_sha'] ?? ''));
        if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1 || ($expectedSha !== '' && $sha !== strtolower($expectedSha))) {
            $shaReasons[] = 'commit_sha 与发布候选 SHA 不一致';
        }

        $status = self::mergeStatus([$changeReasons, $windowReasons, $drillReasons, $shaReasons]);
        $checks = [
            'change_request' => self::check($changeReasons, '变更单格式/审批状态/审批时效' . ($status === 'NOT_VERIFIED' ? '（签名不可验证）' : '')),
            'production_window' => self::check($windowReasons, '窗口顺序与演练时间落窗校验'),
            'drill_evidence' => self::check($drillReasons, '证据结构/哈希/签名/环境/唯一性'),
            'release_sha_binding' => self::check($shaReasons, '演练证据与仓库/版本/SHA 绑定'),
        ];
        return [
            'status' => $status,
            'reasons' => array_values(array_unique(array_merge($changeReasons, $windowReasons, $drillReasons, $shaReasons))),
            'checks' => $checks,
        ];
    }

    /** @param list<string> $reasons */
    private static function check(array $reasons, string $okDetail): array
    {
        if ($reasons === []) {
            return ['status' => 'PASS', 'detail' => $okDetail];
        }
        $onlyUnverifiable = true;
        foreach ($reasons as $reason) {
            if (!str_contains($reason, '不可验证')) {
                $onlyUnverifiable = false;
                break;
            }
        }
        return [
            'status' => $onlyUnverifiable ? 'NOT_VERIFIED' : 'FAIL',
            'detail' => implode('；', $reasons),
        ];
    }

    /** @param list<list<string>> $groups */
    private static function mergeStatus(array $groups): string
    {
        $all = array_merge(...$groups);
        if ($all === []) {
            return 'PASS';
        }
        foreach ($groups as $reasons) {
            foreach ($reasons as $reason) {
                if (str_contains($reason, '不可验证')) {
                    return 'NOT_VERIFIED';
                }
            }
        }
        return 'FAIL';
    }

    private static function timestamp(mixed $value): ?int
    {
        if (!is_string($value)
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param list<string> $exclude */
    private static function canonical(array $payload, array $exclude): string
    {
        foreach ($exclude as $field) {
            unset($payload[$field]);
        }
        ksort($payload);
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string,list<string|null>>|null */
    private static function seenIds(string $registry): ?array
    {
        if (!is_file($registry)) {
            return [];
        }
        $raw = file_get_contents($registry);
        if (!is_string($raw)) {
            return null;
        }
        $ids = [];
        foreach (explode("\n", trim($raw)) as $line) {
            if ($line === '') {
                continue;
            }
            $data = json_decode($line, true);
            if (!is_array($data) || !isset($data['evidence_id'])) {
                return null;
            }
            $stage = $data['stage'] ?? null;
            $ids[(string) $data['evidence_id']][] = is_string($stage) ? $stage : null;
        }
        return $ids;
    }

    /** 生成签名与哈希用的规范化负载（供受控签发工具使用，不落日志）。 */
    public static function sign(array $evidence, string $key): array
    {
        $evidence['evidence_hash'] = hash('sha256', self::canonical($evidence, ['evidence_hash', 'signature']));
        $evidence['signature'] = hash_hmac('sha256', self::canonical($evidence, ['signature']), $key);
        return $evidence;
    }
}
