<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家族年度记忆年记（非游戏化）：
 * 按自然年汇总该家族新增的档案、人物、世系关系、大事记、口述史与关联纪念馆的追思献花，
 * 支持排版打印与一键永久归档到数字档案馆。
 */
final class FamilyAnnualChronicleService
{
    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public static function build(?array $user, int $familyId, int $year): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }

        $maxYear = (int) date('Y') + 1;
        if ($year < 1900 || $year > $maxYear) {
            $year = (int) date('Y');
        }

        $start = sprintf('%04d-01-01 00:00:00', $year);
        $end = sprintf('%04d-12-31 23:59:59', $year);
        $dateStart = sprintf('%04d-01-01', $year);
        $dateEnd = sprintf('%04d-12-31', $year);

        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $isAdmin = in_array($role, ['owner', 'admin'], true);
        $archivePrivacies = $isAdmin ? [] : ($role !== null ? ['family', 'public'] : ['public']);
        $eventPrivacies = FamilyTimelineService::allowedPrivacies($user, $family);

        $archiveWhere = "family_id = ? AND status IN ('active','archived') AND created_at BETWEEN ? AND ?";
        $archiveParams = [$familyId, $start, $end];
        if ($archivePrivacies !== []) {
            $archiveWhere .= ' AND privacy IN (' . implode(',', array_fill(0, count($archivePrivacies), '?')) . ')';
            $archiveParams = array_merge($archiveParams, $archivePrivacies);
        }
        $newArchivesCount = (int) Db::value(
            "SELECT COUNT(*) FROM archives WHERE {$archiveWhere}",
            $archiveParams
        );
        $archives = Db::fetchAll(
            "SELECT id, title, archive_type, event_date, created_at FROM archives
             WHERE {$archiveWhere}
             ORDER BY created_at DESC LIMIT 12",
            $archiveParams
        );

        $fileWhere = "a.family_id = ? AND a.status IN ('active','archived') AND af.created_at BETWEEN ? AND ?";
        $fileParams = [$familyId, $start, $end];
        if ($archivePrivacies !== []) {
            $fileWhere .= ' AND a.privacy IN (' . implode(',', array_fill(0, count($archivePrivacies), '?')) . ')';
            $fileParams = array_merge($fileParams, $archivePrivacies);
        }
        $newFilesCount = (int) Db::value(
            "SELECT COUNT(*) FROM archive_files af
             JOIN archives a ON a.id = af.archive_id
             WHERE {$fileWhere}",
            $fileParams
        );

        $personRows = Db::fetchAll(
            'SELECT * FROM family_persons
             WHERE family_id = ? AND deleted_at IS NULL AND created_at BETWEEN ? AND ?
             ORDER BY created_at DESC',
            [$familyId, $start, $end]
        );
        $personRows = FamilyPersonService::visibleRows($user, $personRows);
        $newPersonsCount = count($personRows);
        $persons = array_slice($personRows, 0, 12);

        $confirmedRelationsCount = (int) Db::value(
            "SELECT COUNT(*) FROM person_relationships
             WHERE family_id = ? AND status = 'confirmed' AND updated_at BETWEEN ? AND ?",
            [$familyId, $start, $end]
        );

        if ($eventPrivacies === []) {
            $events = [];
            $newEventsCount = 0;
        } else {
            $eventPlaceholders = implode(',', array_fill(0, count($eventPrivacies), '?'));
            $eventWhere = "family_id = ? AND status = 'active' AND privacy IN ({$eventPlaceholders})
               AND ((created_at BETWEEN ? AND ?) OR (event_date BETWEEN ? AND ?))";
            $eventParams = array_merge([$familyId], $eventPrivacies, [$start, $end, $dateStart, $dateEnd]);
            $newEventsCount = (int) Db::value("SELECT COUNT(*) FROM family_events WHERE {$eventWhere}", $eventParams);
            $events = Db::fetchAll(
                "SELECT id, title, description, event_date, location FROM family_events
                 WHERE {$eventWhere}
                 ORDER BY event_date ASC, id ASC LIMIT 20",
                $eventParams
            );
        }

        $oralSegmentsCount = (int) Db::value(
            "SELECT COUNT(*) FROM oral_history_segments s
             JOIN oral_history_sessions hs ON hs.id = s.session_id
             WHERE hs.family_id = ? AND s.created_at BETWEEN ? AND ?",
            [$familyId, $start, $end]
        );

        // 统计与本家族人物已关联的纪念馆在本年度收到的献花与留言
        $linkedMemorialIds = array_map(
            static fn (array $r): int => (int) $r['memorial_id'],
            Db::fetchAll('SELECT DISTINCT memorial_id FROM person_memorial_links WHERE family_id = ?', [$familyId])
        );
        $memorialTributes = 0;
        $memorialMessages = 0;
        if ($linkedMemorialIds !== []) {
            $placeholders = implode(',', array_fill(0, count($linkedMemorialIds), '?'));
            $memorialTributes = (int) Db::value(
                "SELECT COUNT(*) FROM tributes WHERE memorial_id IN ({$placeholders}) AND created_at BETWEEN ? AND ?",
                array_merge($linkedMemorialIds, [$start, $end])
            );
            $memorialMessages = (int) Db::value(
                "SELECT COUNT(*) FROM messages WHERE memorial_id IN ({$placeholders}) AND status = 'visible' AND visibility = 'public' AND created_at BETWEEN ? AND ?",
                array_merge($linkedMemorialIds, [$start, $end])
            );
        }

        $stats = [
            'new_archives' => $newArchivesCount,
            'new_files' => $newFilesCount,
            'new_persons' => $newPersonsCount,
            'confirmed_relations' => $confirmedRelationsCount,
            'new_events' => $newEventsCount,
            'oral_segments' => $oralSegmentsCount,
            'memorial_tributes' => $memorialTributes,
            'memorial_messages' => $memorialMessages,
        ];

        $summaryLines = [
            sprintf('%s · %d 年度家族记忆年记', (string) $family['name'], $year),
            '',
            sprintf(
                '这一年，家族共留存数字档案 %d 份（含原始影像/音频/文献文件 %d 个），新增人物档案 %d 位，确认亲属世系关系 %d 条，记入家族大事 %d 件，整理口述历史片段 %d 段。',
                $newArchivesCount,
                $newFilesCount,
                $newPersonsCount,
                $confirmedRelationsCount,
                $newEventsCount,
                $oralSegmentsCount
            ),
        ];
        if ($linkedMemorialIds !== []) {
            $summaryLines[] = sprintf(
                '与家族关联的 %d 座纪念馆共收到亲友敬献心意 %d 次、追思留言 %d 条。',
                count($linkedMemorialIds),
                $memorialTributes,
                $memorialMessages
            );
        }
        if ($events !== []) {
            $summaryLines[] = '';
            $summaryLines[] = '【年度大事记】';
            foreach ($events as $ev) {
                $summaryLines[] = sprintf('- %s：%s', (string) $ev['event_date'], (string) $ev['title']);
            }
        }
        if ($archives !== []) {
            $summaryLines[] = '';
            $summaryLines[] = '【年度新入藏档案】';
            foreach ($archives as $ar) {
                $summaryLines[] = sprintf('- %s（%s）', (string) $ar['title'], (string) $ar['archive_type']);
            }
        }

        return [
            'family' => $family,
            'year' => $year,
            'stats' => $stats,
            'archives' => $archives,
            'persons' => $persons,
            'events' => $events,
            'linked_memorial_count' => count($linkedMemorialIds),
            'summary_text' => implode("\n", $summaryLines),
        ];
    }

    /** 将年度记忆年记作为一份正式文献档案永久归档至数字档案馆。 */
    public static function archiveChronicle(?array $user, int $familyId, int $year): int
    {
        $report = self::build($user, $familyId, $year);
        $familyName = (string) $report['family']['name'];
        $archiveId = ArchiveService::create($user, $familyId, [
            'title' => sprintf('%s · %d 年度家族记忆年记', $familyName, (int) $report['year']),
            'description' => (string) $report['summary_text'],
            'archive_type' => 'document',
            'event_date' => sprintf('%04d-12-31', (int) $report['year']),
            'source_type' => 'user_input',
            'source_description' => '云叙台家族年度记忆年记自动汇总',
            'privacy' => 'family',
        ]);
        Audit::log('family.chronicle.archived', 'family', $familyId, [
            'year' => (int) $report['year'],
            'archive_id' => $archiveId,
        ], (int) ($user['id'] ?? 0));
        return $archiveId;
    }
}
