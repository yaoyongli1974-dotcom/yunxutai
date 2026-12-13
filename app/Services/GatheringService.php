<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;

/**
 * 追思会线上同步签到与《追思会纪念录》归档服务。
 */
final class GatheringService
{
    public const TRIBUTE_TYPES = ['flower', 'candle', 'incense', 'bow'];

    /**
     * @param array<string,mixed> $memorial
     * @param array<string,mixed> $input
     * @return array{id:int,token:string}
     */
    public static function create(array $memorial, int $userId, array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = (string) $memorial['full_name'] . '追思会';
        }
        $title = mb_substr($title, 0, 180);
        $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 2000);
        $startsAt = self::normalizeDateTime((string) ($input['starts_at'] ?? ''));
        $endsAt = self::normalizeDateTime((string) ($input['ends_at'] ?? ''));
        $token = bin2hex(random_bytes(32));

        $id = Db::insert('memorial_gatherings', [
            'memorial_id' => (int) $memorial['id'],
            'title' => $title,
            'description' => $description !== '' ? $description : null,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'bgm_enabled' => !empty($input['bgm_enabled']) ? 1 : 0,
            'slideshow_interval_sec' => max(3, min(60, (int) ($input['slideshow_interval_sec'] ?? 8))),
            'token_hash' => hash('sha256', $token),
            'status' => 'active',
            'created_by' => $userId,
        ]);

        Audit::log('gathering.create', 'memorial', (int) $memorial['id'], ['gathering_id' => $id], $userId);
        return ['id' => $id, 'token' => $token];
    }

    /** @return list<array<string,mixed>> */
    public static function photosForGathering(int $memorialId): array
    {
        return Db::fetchAll(
            "SELECT id, caption, original_name FROM media
             WHERE memorial_id = ? AND kind = 'photo' AND status = 'active' AND visibility = 'visitors'
             ORDER BY sort_order ASC, id DESC LIMIT 40",
            [$memorialId]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function forMemorial(int $memorialId): array
    {
        return Db::fetchAll(
            'SELECT g.*, (SELECT COUNT(*) FROM memorial_gathering_entries e WHERE e.gathering_id = g.id) AS entry_count
             FROM memorial_gatherings g
             WHERE g.memorial_id = ?
             ORDER BY g.id DESC LIMIT 50',
            [$memorialId]
        );
    }

    /** @return array<string,mixed>|null */
    public static function findByToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
            return null;
        }
        return Db::fetch(
            "SELECT g.*, m.title AS memorial_title, m.slug AS memorial_slug, m.status AS memorial_status,
                    d.full_name AS deceased_name
             FROM memorial_gatherings g
             JOIN memorials m ON m.id = g.memorial_id
             JOIN person_directory d ON d.deceased_id = m.deceased_id
             WHERE g.token_hash = ? AND m.status <> 'suspended'
             LIMIT 1",
            [hash('sha256', strtolower($token))]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function entries(int $gatheringId): array
    {
        return Db::fetchAll(
            'SELECT * FROM memorial_gathering_entries WHERE gathering_id = ? ORDER BY id DESC LIMIT 300',
            [$gatheringId]
        );
    }

    /**
     * 亲友线上签到并留下悼词。
     *
     * @param array<string,mixed> $input
     */
    public static function signIn(string $token, array $input, ?int $userId, string $ip): int
    {
        $gathering = self::findByToken($token);
        if ($gathering === null || (string) $gathering['status'] !== 'active') {
            throw new HttpException(410, '追思会链接无效或已结束');
        }
        if (!empty($gathering['ends_at']) && (string) $gathering['ends_at'] < date('Y-m-d H:i:s')) {
            throw new HttpException(410, '本次追思会签到时间已截止');
        }

        $name = trim((string) ($input['attendee_name'] ?? ''));
        $relation = trim((string) ($input['relation'] ?? ''));
        $tributeType = (string) ($input['tribute_type'] ?? 'flower');
        $eulogy = trim((string) ($input['eulogy'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw new HttpException(422, '请填写您的姓名或称呼（80 字以内）');
        }
        if (mb_strlen($relation) > 80) {
            throw new HttpException(422, '关系说明不能超过 80 字');
        }
        if (!in_array($tributeType, self::TRIBUTE_TYPES, true)) {
            $tributeType = 'flower';
        }
        if (mb_strlen($eulogy) > 2000) {
            throw new HttpException(422, '悼词不能超过 2000 字');
        }

        $ipHash = hash('sha256', $ip . '|' . (string) config('app.key', ''));
        $id = Db::insert('memorial_gathering_entries', [
            'gathering_id' => (int) $gathering['id'],
            'memorial_id' => (int) $gathering['memorial_id'],
            'user_id' => $userId,
            'attendee_name' => $name,
            'relation' => $relation !== '' ? $relation : null,
            'tribute_type' => $tributeType,
            'eulogy' => $eulogy !== '' ? $eulogy : null,
            'ip_hash' => $ipHash,
        ]);

        Audit::log('gathering.signin', 'memorial_gathering', (int) $gathering['id'], ['entry_id' => $id], $userId);
        return $id;
    }

    /**
     * 结束追思会并汇聚全部签到与悼词，生成《追思会纪念录》发布为纪念文章。
     */
    public static function archiveToArticle(array $memorial, int $gatheringId, int $actorId): int
    {
        $memorialId = (int) $memorial['id'];
        return Db::transaction(static function () use ($memorialId, $gatheringId, $actorId): int {
            $g = Db::fetch(
                'SELECT * FROM memorial_gatherings WHERE id = ? AND memorial_id = ? LIMIT 1 FOR UPDATE',
                [$gatheringId, $memorialId]
            );
            if ($g === null) {
                throw new HttpException(404, '追思会不存在');
            }
            if (!empty($g['archived_article_id'])) {
                return (int) $g['archived_article_id'];
            }

            $entries = self::entries($gatheringId);
            $lines = [];
            $lines[] = '本次追思会共收到 ' . count($entries) . ' 位亲友的线上签到与追思。';
            if (!empty($g['description'])) {
                $lines[] = '';
                $lines[] = (string) $g['description'];
            }
            $lines[] = '';
            $lines[] = '【亲友签到与悼词】';
            if ($entries === []) {
                $lines[] = '（暂无签到记录）';
            } else {
                foreach (array_reverse($entries) as $e) {
                    $who = (string) $e['attendee_name'] . (!empty($e['relation']) ? '（' . (string) $e['relation'] . '）' : '');
                    $act = tribute_label((string) $e['tribute_type']);
                    $line = '· ' . $who . ' · ' . $act . '（' . substr((string) $e['created_at'], 0, 16) . '）';
                    if (!empty($e['eulogy'])) {
                        $line .= "\n  " . (string) $e['eulogy'];
                    }
                    $lines[] = $line;
                }
            }

            $now = date('Y-m-d H:i:s');
            $articleId = Db::insert('articles', [
                'memorial_id' => $memorialId,
                'title' => mb_substr('《' . (string) $g['title'] . '》追思会纪念录', 0, 190),
                'content' => implode("\n", $lines),
                'author_name' => '亲友合录',
                'status' => 'published',
                'created_by' => $actorId,
                'published_at' => $now,
            ]);

            Db::update('memorial_gatherings', [
                'status' => 'ended',
                'archived_article_id' => $articleId,
            ], 'id = ?', [$gatheringId]);

            Audit::log('gathering.archived', 'memorial_gathering', $gatheringId, [
                'memorial_id' => $memorialId,
                'article_id' => $articleId,
                'entries' => count($entries),
            ], $actorId);

            return $articleId;
        });
    }

    private static function normalizeDateTime(string $value): ?string
    {
        $v = trim($value);
        if ($v === '') {
            return null;
        }
        $v = str_replace('T', ' ', $v);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $v) === 1) {
            return $v . ':00';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) === 1) {
            return $v;
        }
        return null;
    }
}
