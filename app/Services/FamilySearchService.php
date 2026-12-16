<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家族记忆统一全文检索服务（跨人物 / 数字档案 / 时间轴大事 / 口述历史 / 传家宝器物）。
 * 严格遵循家族与单条记录隐私边界，默认拒绝越权访问。
 */
final class FamilySearchService
{
    public const SCOPES = ['all', 'persons', 'archives', 'events', 'oral', 'heirlooms', 'memorials', 'exhibitions'];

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
        $fulltext = self::fulltextTerm($q);

        $baseResponse = [
            'family' => $family,
            'filters' => [
                'q' => $q,
                'scope' => $scope,
                'location' => $location,
                'year_from' => $yearFrom > 0 ? $yearFrom : '',
                'year_to' => $yearTo > 0 ? $yearTo : '',
                'person_id' => $personId,
            ],
            'total' => 0,
            'persons' => [],
            'archives' => [],
            'events' => [],
            'oral' => [],
            'heirlooms' => [],
            'memorials' => [],
            'exhibitions' => [],
        ];
        $invalidYear = ($yearFrom > 0 && ($yearFrom < 1000 || $yearFrom > 9999))
            || ($yearTo > 0 && ($yearTo < 1000 || $yearTo > 9999))
            || ($yearFrom > 0 && $yearTo > 0 && $yearFrom > $yearTo);
        if ($invalidYear) {
            return $baseResponse;
        }

        $persons = [];
        $archives = [];
        $events = [];
        $oral = [];
        $heirlooms = [];
        $memorials = [];
        $exhibitions = [];

        // 1. 人物档案
        if ($scope === 'all' || $scope === 'persons') {
            $sql = 'SELECT id, name, gender, birth_date, death_date, birth_place, death_place, biography,
                           privacy, verification_status, is_deceased
                    FROM family_persons WHERE family_id = ? AND deleted_at IS NULL';
            $sql .= ' AND (' . Policy::personVisibilitySql($role) . ')';
            $params = [$familyId];
            if ($personId > 0) {
                $sql .= ' AND id = ?';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= self::textFilter('persons', $fulltext);
                array_push($params, ...self::textParams('persons', $fulltext, $likeQ, 4));
            }
            if ($likeLoc !== '') {
                $sql .= ' AND (birth_place LIKE ? OR death_place LIKE ?)';
                array_push($params, $likeLoc, $likeLoc);
            }
            if ($yearFrom > 0 && $yearTo > 0) {
                $from = sprintf('%04d-01-01', $yearFrom);
                $to = sprintf('%04d-12-31', $yearTo);
                $sql .= ' AND ((birth_date BETWEEN ? AND ?) OR (death_date BETWEEN ? AND ?))';
                array_push($params, $from, $to, $from, $to);
            } elseif ($yearFrom > 0) {
                $sql .= ' AND (birth_date >= ? OR death_date >= ?)';
                $d = sprintf('%04d-01-01', $yearFrom);
                array_push($params, $d, $d);
            } elseif ($yearTo > 0) {
                $sql .= ' AND (birth_date <= ? OR death_date <= ?)';
                $d = sprintf('%04d-12-31', $yearTo);
                array_push($params, $d, $d);
            }
            $sql .= ' ORDER BY id DESC LIMIT 40';
            $persons = Db::fetchAll($sql, $params);
        }

        // 2. 数字档案
        if ($scope === 'all' || $scope === 'archives') {
            $sql = "SELECT a.id, a.title, a.description, a.archive_type, a.event_date, a.location, a.privacy, a.status
                    FROM archives a WHERE a.family_id = ? AND a.deleted_at IS NULL";
            $sql .= ' AND (' . Policy::archiveVisibilitySql($role, 'a') . ')';
            $params = [$familyId];
            if ($personId > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM archive_person_links apl WHERE apl.archive_id = a.id AND apl.person_id = ?)';
                $params[] = $personId;
            }
            if ($personId > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM archive_person_links apl WHERE apl.archive_id = a.id AND apl.person_id = ?)';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= self::textFilter('archives', $fulltext);
                array_push($params, ...self::textParams('archives', $fulltext, $likeQ, 3));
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
                    FROM family_events e WHERE e.family_id = ?";
            $sql .= ' AND (' . Policy::eventVisibilitySql($role, 'e') . ')';
            $params = [$familyId];
            if ($personId > 0) {
                $sql .= ' AND EXISTS (SELECT 1 FROM family_event_persons ep WHERE ep.event_id = e.id AND ep.person_id = ?)';
                $params[] = $personId;
            }
            if ($likeQ !== '') {
                $sql .= self::textFilter('events', $fulltext);
                array_push($params, ...self::textParams('events', $fulltext, $likeQ, 3));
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

        // 4. 口述历史转写片段（仅家族成员或平台管理员；授权有效；返回审核状态供展示）
        if (($isMember || Auth::isAdmin()) && ($scope === 'all' || $scope === 'oral')) {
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
                $sql .= self::textFilter('oral', $fulltext);
                array_push($params, ...self::textParams('oral', $fulltext, $likeQ, 4));
            }
            $sql .= ' ORDER BY s.id DESC LIMIT 30';
            $oral = Db::fetchAll($sql, $params);
        }

        // 5. 传家宝器物
        if ($scope === 'all' || $scope === 'heirlooms') {
            $sql = "SELECT id, name, era_label, material, current_custodian, provenance, story, privacy
                    FROM family_heirlooms WHERE family_id = ?";
            $sql .= ' AND (' . Policy::heirloomVisibilitySql($role) . ')';
            $params = [$familyId];
            if ($likeQ !== '') {
                $sql .= self::textFilter('heirlooms', $fulltext);
                array_push($params, ...self::textParams('heirlooms', $fulltext, $likeQ, 5));
            }
            if ($likeLoc !== '') {
                $sql .= ' AND (provenance LIKE ? OR story LIKE ?)';
                array_push($params, $likeLoc, $likeLoc);
            }
            $sql .= ' ORDER BY id DESC LIMIT 30';
            $heirlooms = Db::fetchAll($sql, $params);
        }

        // 6. 关联纪念馆（按纪念馆自身权限逐一过滤）
        if ($scope === 'all' || $scope === 'memorials') {
            $sql = 'SELECT * FROM memorials WHERE family_id = ?';
            $params = [$familyId];
            if ($likeQ !== '') {
                $sql .= self::textFilter('memorials', $fulltext);
                array_push($params, ...self::textParams('memorials', $fulltext, $likeQ, 3));
            }
            $sql .= ' ORDER BY id DESC LIMIT 40';
            foreach (Db::fetchAll($sql, $params) as $row) {
                if (Policy::canView($row, $user)) {
                    $memorials[] = [
                        'id' => (int) $row['id'],
                        'title' => (string) $row['title'],
                        'summary' => (string) ($row['summary'] ?? ''),
                        'slug' => (string) $row['slug'],
                        'visibility' => (string) $row['visibility'],
                        'status' => (string) $row['status'],
                    ];
                }
            }
        }

        // 7. 数字展馆（复用 ExhibitionService::visible 权限判断）
        if ($scope === 'all' || $scope === 'exhibitions') {
            $sql = 'SELECT * FROM exhibitions WHERE family_id = ?';
            $params = [$familyId];
            if ($likeQ !== '') {
                $sql .= self::textFilter('exhibitions', $fulltext);
                array_push($params, ...self::textParams('exhibitions', $fulltext, $likeQ, 2));
            }
            $sql .= ' ORDER BY id DESC LIMIT 40';
            foreach (Db::fetchAll($sql, $params) as $row) {
                if (ExhibitionService::visible($user, (int) $row['id']) !== null) {
                    $exhibitions[] = [
                        'id' => (int) $row['id'],
                        'title' => (string) $row['title'],
                        'description' => (string) ($row['description'] ?? ''),
                        'privacy' => (string) $row['privacy'],
                        'status' => (string) $row['status'],
                    ];
                }
            }
        }

        $total = count($persons) + count($archives) + count($events) + count($oral)
            + count($heirlooms) + count($memorials) + count($exhibitions);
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
            'memorials' => $memorials,
            'exhibitions' => $exhibitions,
        ];
    }

    /**
     * 哪些域建立了全文索引。未列入的域（口述、传家宝）始终走 LIKE，参数数量也随之对齐。
     */
    private const FULLTEXT_SCOPES = ['persons', 'archives', 'events'];

    /**
     * v3.1 U2：生成文本过滤片段。有全文词时用 MATCH ... AGAINST 与 LIKE 的 OR 组合，
     * 既利用全文索引，又保留 LIKE 对短词/分词不命中的兜底；无全文词时行为等同旧版 LIKE。
     */
    private static function textFilter(string $scope, string $fulltext): string
    {
        $like = [
            'persons' => '(name LIKE ? OR biography LIKE ? OR birth_place LIKE ? OR death_place LIKE ?)',
            'archives' => '(a.title LIKE ? OR a.description LIKE ? OR a.location LIKE ?)',
            'events' => '(e.title LIKE ? OR e.description LIKE ? OR e.location LIKE ?)',
            'oral' => '(hs.title LIKE ? OR s.speaker LIKE ? OR s.transcript LIKE ? OR s.corrected_transcript LIKE ?)',
            'heirlooms' => '(name LIKE ? OR era_label LIKE ? OR material LIKE ? OR provenance LIKE ? OR story LIKE ?)',
            'memorials' => '(title LIKE ? OR summary LIKE ? OR slug LIKE ?)',
            'exhibitions' => '(title LIKE ? OR description LIKE ?)',
        ][$scope] ?? '1=1';
        if ($fulltext === '' || !in_array($scope, self::FULLTEXT_SCOPES, true)) {
            return ' AND ' . $like;
        }
        $match = [
            'persons' => 'MATCH(name, biography) AGAINST (? IN BOOLEAN MODE)',
            'archives' => 'MATCH(a.title, a.description, a.location) AGAINST (? IN BOOLEAN MODE)',
            'events' => 'MATCH(e.title, e.description, e.location) AGAINST (? IN BOOLEAN MODE)',
        ][$scope];
        return ' AND (' . $match . ' OR ' . $like . ')';
    }

    /**
     * @return list<string> 与 textFilter 占位符顺序与数量严格一致
     */
    private static function textParams(string $scope, string $fulltext, string $likeQ, int $likeCount): array
    {
        $params = ($fulltext !== '' && in_array($scope, self::FULLTEXT_SCOPES, true)) ? [$fulltext] : [];
        for ($i = 0; $i < $likeCount; $i++) {
            $params[] = $likeQ;
        }
        return $params;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * v3.1 U2：把用户输入转换为 BOOLEAN MODE 全文检索词。
     * 关闭开关或输入过短时返回空串，调用方直接走 LIKE 兜底（行为等同旧版）。
     * 每个词加 '*' 前缀通配以贴近 LIKE '%q%' 的部分匹配语义。
     */
    private static function fulltextTerm(string $q): string
    {
        if (!(bool) config('search.fulltext_enabled', true)) {
            return '';
        }
        $q = trim($q);
        if ($q === '') {
            return '';
        }
        // BOOLEAN MODE 语法字符需剥离，避免用户输入被解释为运算符。
        $clean = preg_replace('/[+\-><()~*"@]+/u', ' ', $q) ?? '';
        $terms = preg_split('/\s+/u', trim($clean), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = [];
        foreach ($terms as $t) {
            if (mb_strlen($t) < 2) {
                continue; // 单字交给 LIKE 兜底，全文索引对单字不可靠。
            }
            $out[] = $t . '*';
        }
        return implode(' ', $out);
    }
}
