<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家族记忆统一全文检索服务（跨人物 / 数字档案 / 时间轴大事 / 口述历史 / 传家宝器物）。
 * 严格遵循家族与单条记录隐私边界，默认拒绝越权访问。
 */
final class FamilySearchService
{
    public const SCOPES = ['all', 'persons', 'archives', 'events', 'oral', 'heirlooms'];

    /**
     * @param array<string,mixed>|null $user
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    public static function search(?array $user, int $familyId, array $filters = []): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }

        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $isMember = $role !== null;
        $isEditor = in_array($role, ['owner', 'admin', 'genealogy_editor', 'archive_editor'], true);

        $q = trim((string) ($filters['q'] ?? ''));
        $scope = (string) ($filters['scope'] ?? 'all');
        if (!in_array($scope, self::SCOPES, true)) {
            $scope = 'all';
        }
        $location = trim((string) ($filters['location'] ?? ''));
        $yearFrom = (int) ($filters['year_from'] ?? 0);
        $yearTo = (int) ($filters['year_to'] ?? 0);
        $personId = (int) ($filters['person_id'] ?? 0);

        $likeQ = $q !== '' ? '%' . self::escapeLike($q) . '%' : '';
        $likeLoc = $location !== '' ? '%' . self::escapeLike($location) . '%' : '';

        $persons = [];
        $archives = [];
        $events = [];
        $oral = [];
        $heirlooms = [];

        // 1. 人物档案
        if ($scope === 'all' || $scope === 'persons') {
            $sql = 'SELECT id, name, gender, birth_date, death_date, birth_place, death_place, biography, privacy
                    FROM family_persons WHERE family_id = ? AND deleted_at IS NULL';
            $params = [$familyId];
            if (!$isMember) {
                $sql .= " AND privacy = 'public'";
            } elseif (!$isEditor) {
                $sql .= " AND (privacy IN ('public','family') OR created_by = ?)";
                $params[] = (int) ($user['id'] ?? 0);
            }
            if ($personId > 0) {
                $sql .= ' AND id = ?';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= ' AND (name LIKE ? OR biography LIKE ? OR birth_place LIKE ? OR death_place LIKE ?)';
                array_push($params, $likeQ, $likeQ, $likeQ, $likeQ);
            }
            if ($likeLoc !== '') {
                $sql .= ' AND (birth_place LIKE ? OR death_place LIKE ?)';
                array_push($params, $likeLoc, $likeLoc);
            }
            if ($yearFrom > 0) {
                $sql .= ' AND (birth_date >= ? OR death_date >= ?)';
                $d = sprintf('%04d-01-01', $yearFrom);
                array_push($params, $d, $d);
            }
            if ($yearTo > 0) {
                $sql .= ' AND (birth_date <= ? OR death_date <= ?)';
                $d = sprintf('%04d-12-31', $yearTo);
                array_push($params, $d, $d);
            }
            $sql .= ' ORDER BY id DESC LIMIT 40';
            $persons = Db::fetchAll($sql, $params);
        }

        // 2. 数字档案
        if ($scope === 'all' || $scope === 'archives') {
            $sql = "SELECT a.id, a.title, a.description, a.archive_type, a.event_date, a.location, a.privacy
                    FROM archives a WHERE a.family_id = ? AND a.status <> 'deleted'";
            $params = [$familyId];
            if (!$isMember) {
                $sql .= " AND a.privacy = 'public'";
            } elseif (!$isEditor) {
                $sql .= " AND (a.privacy IN ('public','family') OR a.created_by = ?)";
                $params[] = (int) ($user['id'] ?? 0);
            }
            if ($personId > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM archive_person_links apl WHERE apl.archive_id = a.id AND apl.person_id = ?)';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= ' AND (a.title LIKE ? OR a.description LIKE ? OR a.location LIKE ?)';
                array_push($params, $likeQ, $likeQ, $likeQ);
            }
            if ($likeLoc !== '') {
                $sql .= ' AND a.location LIKE ?';
                $params[] = $likeLoc;
            }
            if ($yearFrom > 0) {
                $sql .= ' AND a.event_date >= ?';
                $params[] = sprintf('%04d-01-01', $yearFrom);
            }
            if ($yearTo > 0) {
                $sql .= ' AND a.event_date <= ?';
                $params[] = sprintf('%04d-12-31', $yearTo);
            }
            $sql .= ' ORDER BY a.id DESC LIMIT 40';
            $archives = Db::fetchAll($sql, $params);
        }

        // 3. 家族时间轴大事
        if ($scope === 'all' || $scope === 'events') {
            $sql = "SELECT e.id, e.title, e.description, e.event_date, e.location, e.event_type, e.privacy
                    FROM family_events e WHERE e.family_id = ? AND e.status = 'active'";
            $params = [$familyId];
            if (!$isMember) {
                $sql .= " AND e.privacy = 'public'";
            } elseif (!$isEditor) {
                $sql .= " AND (e.privacy IN ('public','family') OR e.created_by = ?)";
                $params[] = (int) ($user['id'] ?? 0);
            }
            if ($personId > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM family_event_persons ep WHERE ep.event_id = e.id AND ep.person_id = ?)';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= ' AND (e.title LIKE ? OR e.description LIKE ? OR e.location LIKE ?)';
                array_push($params, $likeQ, $likeQ, $likeQ);
            }
            if ($likeLoc !== '') {
                $sql .= ' AND e.location LIKE ?';
                $params[] = $likeLoc;
            }
            if ($yearFrom > 0) {
                $sql .= ' AND e.event_date >= ?';
                $params[] = sprintf('%04d-01-01', $yearFrom);
            }
            if ($yearTo > 0) {
                $sql .= ' AND e.event_date <= ?';
                $params[] = sprintf('%04d-12-31', $yearTo);
            }
            $sql .= ' ORDER BY e.event_date DESC, e.id DESC LIMIT 40';
            $events = Db::fetchAll($sql, $params);
        }

        // 4. 口述历史转写片段（仅家族成员且授权有效）
        if ($isMember && ($scope === 'all' || $scope === 'oral')) {
            $sql = "SELECT s.id, s.session_id, s.speaker, s.transcript, s.corrected_transcript, s.review_status, hs.title AS session_title
                    FROM oral_history_segments s
                    JOIN oral_history_sessions hs ON hs.id = s.session_id
                    WHERE hs.family_id = ? AND hs.consent_status = 'granted'";
            $params = [$familyId];
            if ($personId > 0) {
                $sql .= ' AND hs.interviewee_person_id = ?';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= ' AND (hs.title LIKE ? OR s.speaker LIKE ? OR s.transcript LIKE ? OR s.corrected_transcript LIKE ?)';
                array_push($params, $likeQ, $likeQ, $likeQ, $likeQ);
            }
            $sql .= ' ORDER BY s.id DESC LIMIT 30';
            $oral = Db::fetchAll($sql, $params);
        }

        // 5. 传家宝器物
        if ($scope === 'all' || $scope === 'heirlooms') {
            try {
                $sql = "SELECT id, name, era_label, material, current_custodian, provenance, story, privacy
                        FROM family_heirlooms WHERE family_id = ? AND status = 'active'";
                $params = [$familyId];
                if (!$isMember) {
                    $sql .= " AND privacy = 'public'";
                } elseif (!$isEditor) {
                    $sql .= " AND (privacy IN ('public','family') OR created_by = ?)";
                    $params[] = (int) ($user['id'] ?? 0);
                }
                if ($likeQ !== '') {
                    $sql .= ' AND (name LIKE ? OR era_label LIKE ? OR material LIKE ? OR provenance LIKE ? OR story LIKE ?)';
                    array_push($params, $likeQ, $likeQ, $likeQ, $likeQ, $likeQ);
                }
                if ($likeLoc !== '') {
                    $sql .= ' AND (provenance LIKE ? OR story LIKE ?)';
                    array_push($params, $likeLoc, $likeLoc);
                }
                $sql .= ' ORDER BY id DESC LIMIT 30';
                $heirlooms = Db::fetchAll($sql, $params);
            } catch (\Throwable) {
                $heirlooms = [];
            }
        }

        $total = count($persons) + count($archives) + count($events) + count($oral) + count($heirlooms);
        return [
            'family' => $family,
            'filters' => [
                'q' => $q,
                'scope' => $scope,
                'location' => $location,
                'year_from' => $yearFrom > 0 ? $yearFrom : '',
                'year_to' => $yearTo > 0 ? $yearTo : '',
                'person_id' => $personId,
            ],
            'total' => $total,
            'persons' => $persons,
            'archives' => $archives,
            'events' => $events,
            'oral' => $oral,
            'heirlooms' => $heirlooms,
        ];
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
