<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * v3.2.0 阶段 3：人物记忆详情聚合（关系、所属家族、口述历史、AI 事实及来源、争议）。
 * 仅做只读聚合，权限沿用 FamilyPersonService / Policy 与各域既有服务。
 */
final class PersonDetailService
{
    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public static function extras(?array $user, int $familyId, int $personId): array
    {
        $person = FamilyPersonService::getVisible($user, $personId);
        if ($person === null || (int) $person['family_id'] !== $familyId) {
            throw new HttpException(404, '人物不存在');
        }
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        $userId = isset($user['id']) ? (int) $user['id'] : null;
        $role = Policy::familyRole($familyId, $userId);

        $relations = [];
        foreach (GenealogyService::relations($user, $familyId) as $relation) {
            if ((int) $relation['person_a_id'] === $personId || (int) $relation['person_b_id'] === $personId) {
                $relations[] = $relation;
            }
        }

        $linkedFamilies = [];
        if (!empty($person['person_id'])) {
            $rows = Db::fetchAll(
                "SELECT fp.id AS family_person_id, fp.family_id, fp.privacy, fp.verification_status,
                        f.name AS family_name
                 FROM family_persons fp
                 JOIN families f ON f.id = fp.family_id
                 WHERE fp.person_id = ? AND fp.deleted_at IS NULL AND f.status = 'active'
                 ORDER BY fp.family_id",
                [(int) $person['person_id']]
            );
            foreach ($rows as $row) {
                $fid = (int) $row['family_id'];
                $linkedFamily = $fid === $familyId
                    ? $family
                    : Db::fetch("SELECT id, privacy, status FROM families WHERE id = ? AND status = 'active' LIMIT 1", [$fid]);
                if ($linkedFamily === null || !Policy::can('family.view', ['family_id' => $fid, 'family' => $linkedFamily], $user)) {
                    continue;
                }
                if ($fid !== $familyId && !Policy::canViewResource('person', (int) $row['family_person_id'], $userId)) {
                    continue;
                }
                $linkedFamilies[] = [
                    'family_id' => $fid,
                    'family_name' => (string) $row['family_name'],
                    'family_person_id' => (int) $row['family_person_id'],
                    'role' => Policy::familyRole($fid, $userId),
                    'privacy' => (string) $row['privacy'],
                    'verification_status' => (string) $row['verification_status'],
                    'is_current' => $fid === $familyId,
                ];
            }
        }

        $oralSessions = [];
        if ($role !== null || Auth::isAdmin()) {
            $oralSessions = Db::fetchAll(
                "SELECT os.id, os.title, os.topic, os.consent_status, os.processing_status, os.created_at,
                        (SELECT COUNT(*) FROM oral_history_segments s WHERE s.session_id = os.id) AS segment_count
                 FROM oral_history_sessions os
                 WHERE os.family_id = ? AND os.consent_status = 'granted'
                   AND (os.interviewee_person_id = ? OR EXISTS (
                       SELECT 1 FROM oral_history_session_persons osp
                       WHERE osp.session_id = os.id AND osp.person_id = ?
                   ))
                 ORDER BY os.id DESC LIMIT 50",
                [$familyId, $personId, $personId]
            );
        }

        $facts = [];
        $aiLogs = [];
        if ($role !== null) {
            $facts = Db::fetchAll(
                "SELECT id, fact_type, fact_content, source_type, fact_kind, source_id, source_archive_id,
                        source_version_id, source_location, source_excerpt, confidence, verification_status,
                        review_status, review_note, workflow_id, subject_type, subject_id, created_at, updated_at
                 FROM memory_facts
                 WHERE family_id = ? AND (person_id = ? OR (subject_type = 'person' AND subject_id = ?))
                 ORDER BY id DESC LIMIT 100",
                [$familyId, $personId, $personId]
            );
            $archiveIds = [];
            $workflowIds = [];
            foreach ($facts as $fact) {
                if (!empty($fact['source_archive_id'])) {
                    $archiveIds[] = (int) $fact['source_archive_id'];
                }
                if (!empty($fact['workflow_id'])) {
                    $workflowIds[] = (int) $fact['workflow_id'];
                }
            }
            $visibleArchives = [];
            foreach (array_values(array_unique($archiveIds)) as $aid) {
                $arch = ArchiveService::getVisible($user, $aid);
                if ($arch !== null) {
                    $visibleArchives[$aid] = (string) $arch['title'];
                }
            }
            foreach ($facts as &$fact) {
                $aid = (int) ($fact['source_archive_id'] ?? 0);
                $fact['source_archive_title'] = $visibleArchives[$aid] ?? null;
                if (!isset($visibleArchives[$aid])) {
                    $fact['source_archive_id'] = null;
                }
            }
            unset($fact);

            $workflowIds = array_values(array_unique($workflowIds));
            if ($workflowIds !== []) {
                $placeholders = implode(',', array_fill(0, count($workflowIds), '?'));
                $aiLogs = Db::fetchAll(
                    "SELECT id, workflow_id, provider, model, prompt_version, output_version, review_status, created_at
                     FROM ai_generation_logs
                     WHERE family_id = ? AND workflow_id IN ($placeholders)
                     ORDER BY id DESC LIMIT 50",
                    array_merge([$familyId], $workflowIds)
                );
            }
        }

        $disputes = [];
        if ((string) ($person['verification_status'] ?? 'none') === 'disputed') {
            $disputes[] = [
                'kind' => 'person',
                'title' => '人物资料被标记为存在争议',
                'status' => 'disputed',
            ];
        }
        foreach ($relations as $relation) {
            if ((string) ($relation['status'] ?? '') === 'disputed') {
                $disputes[] = [
                    'kind' => 'relationship',
                    'title' => '人物关系存在争议：' . (string) $relation['person_a_name'] . ' ↔ ' . (string) $relation['person_b_name'],
                    'status' => 'disputed',
                ];
            }
        }
        foreach ($facts as $fact) {
            if (in_array((string) ($fact['verification_status'] ?? ''), ['disputed', 'rejected'], true)
                || in_array((string) ($fact['review_status'] ?? ''), ['needs_revision', 'rejected'], true)) {
                $disputes[] = [
                    'kind' => 'fact',
                    'title' => '记忆事实待复核：' . mb_substr((string) $fact['fact_content'], 0, 80),
                    'status' => (string) (($fact['verification_status'] ?? '') ?: ($fact['review_status'] ?? '')),
                ];
            }
        }

        return [
            'relations' => $relations,
            'linked_families' => $linkedFamilies,
            'oral_sessions' => $oralSessions,
            'facts' => $facts,
            'ai_logs' => $aiLogs,
            'disputes' => $disputes,
        ];
    }
}
