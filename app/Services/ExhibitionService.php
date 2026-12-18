<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/** 数字展馆：草稿→发布→下线；发布时必须复核每个内容的可见性。 */
final class ExhibitionService
{
    public const ITEM_TYPES = ['archive', 'person', 'event', 'life_event'];

    public static function create(?array $user, int $familyId, array $data): int
    {
        Policy::require('exhibition.edit', ['family_id' => $familyId, 'resource' => null], $user);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new HttpException(422, '请填写展馆标题');
        }
        $privacy = (string) ($data['privacy'] ?? 'family');
        if (!in_array($privacy, ['private', 'family', 'public'], true)) {
            throw new HttpException(422, '无效的隐私设置');
        }
        $id = Db::insert('exhibitions', [
            'family_id' => $familyId,
            'title' => mb_substr($title, 0, 180),
            'description' => mb_substr(trim((string) ($data['description'] ?? '')), 0, 4000),
            'theme' => \App\Core\Theme::normalize((string) ($data['theme'] ?? 'ink')),
            'bgm_enabled' => !empty($data['bgm_enabled']) ? 1 : 0,
            'privacy' => $privacy,
            'status' => 'draft',
            'owner_type' => 'family',
            'created_by' => (int) ($user['id'] ?? 0),
        ]);
        Audit::log('exhibition.created', 'exhibition', $id, ['family_id' => $familyId], (int) ($user['id'] ?? 0));
        ContributionService::record($user, $familyId, 'exhibition.create', 'exhibition', $id);
        return $id;
    }

    /** 编辑展览基本信息：标题/简介/隐私/封面档案。 */
    public static function update(?array $user, int $id, array $data): void
    {
        $exhibition = self::find($id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $familyId = (int) $exhibition['family_id'];
        Policy::require('exhibition.edit', ['family_id' => $familyId, 'resource' => null], $user);

        $fields = [];
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '') {
                throw new HttpException(422, '请填写展馆标题');
            }
            $fields['title'] = mb_substr($title, 0, 180);
        }
        if (array_key_exists('description', $data)) {
            $fields['description'] = mb_substr(trim((string) $data['description']), 0, 4000);
        }
        if (array_key_exists('privacy', $data)) {
            $privacy = (string) $data['privacy'];
            if (!in_array($privacy, ['private', 'family', 'public'], true)) {
                throw new HttpException(422, '无效的隐私设置');
            }
            $fields['privacy'] = $privacy;
        }
        if (array_key_exists('cover_archive_id', $data)) {
            $coverId = (int) $data['cover_archive_id'];
            if ($coverId > 0) {
                if (!self::itemAccessible($user, $familyId, 'archive', $coverId)) {
                    throw new HttpException(404, '封面档案不存在或不属于该家族');
                }
                $fields['cover_archive_id'] = $coverId;
            } else {
                $fields['cover_archive_id'] = null;
            }
        }
        if ($fields === []) {
            throw new HttpException(422, '没有需要保存的展览信息');
        }
        Db::update('exhibitions', $fields, 'id = ?', [$id]);
        Audit::log('exhibition.updated', 'exhibition', $id, [
            'family_id' => $familyId, 'fields' => array_keys($fields),
        ], (int) ($user['id'] ?? 0));
    }

    public static function find(int $id): ?array
    {
        return Db::fetch('SELECT * FROM exhibitions WHERE id = ? LIMIT 1', [$id]);
    }

    public static function visible(?array $user, int $id): ?array
    {
        $exhibition = self::find($id);
        if ($exhibition === null) {
            return null;
        }
        $familyId = (int) $exhibition['family_id'];
        $member = Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) !== null;
        if (!$member) {
            $family = FamilyService::find($familyId);
            if ($family === null || ($family['privacy'] ?? '') !== 'public'
                || ($exhibition['privacy'] ?? '') !== 'public' || ($exhibition['status'] ?? '') !== 'published') {
                return null;
            }
        }
        return $exhibition;
    }

    public static function listForFamily(?array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        $member = Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) !== null;
        $sql = 'SELECT * FROM exhibitions WHERE family_id = ?';
        if (!$member) {
            if (($family['privacy'] ?? '') !== 'public') {
                return [];
            }
            $sql .= " AND privacy = 'public' AND status = 'published'";
        }
        $sql .= ' ORDER BY id DESC LIMIT 100';
        return Db::fetchAll($sql, [$familyId]);
    }

    public static function addItem(?array $user, int $exhibitionId, string $type, int $itemId, array $data = []): int
    {
        $exhibition = self::find($exhibitionId);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $familyId = (int) $exhibition['family_id'];
        Policy::require('exhibition.edit', ['family_id' => $familyId, 'resource' => null], $user);
        if (!in_array($type, self::ITEM_TYPES, true)) {
            throw new HttpException(422, '不支持的展馆内容类型');
        }
        if (!self::itemAccessible($user, $familyId, $type, $itemId)) {
            throw new HttpException(404, '内容不存在、跨家族或无权访问');
        }
        $id = Db::insert('exhibition_items', [
            'exhibition_id' => $exhibitionId,
            'item_type' => $type,
            'item_id' => $itemId,
            'section' => mb_substr(trim((string) ($data['section'] ?? 'default')) ?: 'default', 0, 80),
            'sort_order' => max(0, (int) ($data['sort_order'] ?? 0)),
            'caption' => mb_substr(trim((string) ($data['caption'] ?? '')), 0, 255),
            'created_by' => (int) ($user['id'] ?? 0),
        ]);
        Audit::log('exhibition.item.added', 'exhibition_item', $id, [
            'exhibition_id' => $exhibitionId, 'item_type' => $type, 'item_id' => $itemId,
        ], (int) ($user['id'] ?? 0));
        return $id;
    }

    public static function hideItem(?array $user, int $itemId): void
    {
        $item = Db::fetch('SELECT * FROM exhibition_items WHERE id = ? LIMIT 1', [$itemId]);
        if ($item === null) {
            throw new HttpException(404, '展馆内容不存在');
        }
        $exhibition = self::find((int) $item['exhibition_id']);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.edit', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        Db::update('exhibition_items', ['status' => 'hidden'], 'id = ?', [$itemId]);
        Audit::log('exhibition.item.hidden', 'exhibition_item', $itemId, [], (int) ($user['id'] ?? 0));
    }

    /** 编辑展品：说明(caption)/排序(sort_order)/栏目(section)。 */
    public static function updateItem(?array $user, int $itemId, array $data): void
    {
        $item = Db::fetch('SELECT * FROM exhibition_items WHERE id = ? LIMIT 1', [$itemId]);
        if ($item === null) {
            throw new HttpException(404, '展馆内容不存在');
        }
        $exhibition = self::find((int) $item['exhibition_id']);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.edit', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);

        $fields = [];
        if (array_key_exists('caption', $data)) {
            $fields['caption'] = mb_substr(trim((string) $data['caption']), 0, 255);
        }
        if (array_key_exists('section', $data)) {
            $fields['section'] = mb_substr(trim((string) $data['section']) ?: 'default', 0, 80);
        }
        if (array_key_exists('sort_order', $data)) {
            $fields['sort_order'] = max(0, (int) $data['sort_order']);
        }
        if ($fields === []) {
            throw new HttpException(422, '没有需要保存的展品修改');
        }
        Db::update('exhibition_items', $fields, 'id = ?', [$itemId]);
        Audit::log('exhibition.item.updated', 'exhibition_item', $itemId, [
            'exhibition_id' => (int) $item['exhibition_id'], 'fields' => array_keys($fields),
        ], (int) ($user['id'] ?? 0));
    }

    /** 从展馆移除展品（软删除，置为 hidden，不影响原始档案/人物数据）。 */
    public static function removeItem(?array $user, int $itemId): void
    {
        $item = Db::fetch('SELECT * FROM exhibition_items WHERE id = ? LIMIT 1', [$itemId]);
        if ($item === null) {
            throw new HttpException(404, '展馆内容不存在');
        }
        $exhibition = self::find((int) $item['exhibition_id']);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.edit', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        Db::update('exhibition_items', ['status' => 'hidden'], 'id = ?', [$itemId]);
        Audit::log('exhibition.item.removed', 'exhibition_item', $itemId, [
            'exhibition_id' => (int) $item['exhibition_id'],
        ], (int) ($user['id'] ?? 0));
    }

    public static function items(int $exhibitionId): array
    {
        $rows = Db::fetchAll(
            'SELECT * FROM exhibition_items WHERE exhibition_id = ? AND status = ? ORDER BY section, sort_order, id',
            [$exhibitionId, 'active']
        );
        foreach ($rows as &$row) {
            $row['label'] = self::itemLabel((string) $row['item_type'], (int) $row['item_id']);
        }
        return $rows;
    }

    public static function publish(?array $user, int $id): void
    {
        $exhibition = self::find($id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        $familyId = (int) $exhibition['family_id'];
        Policy::require('exhibition.publish', ['family_id' => $familyId, 'resource' => null], $user);
        foreach (self::items($id) as $item) {
            if (!self::itemVisible(null, $familyId, (string) $item['item_type'], (int) $item['item_id'])) {
                throw new HttpException(422, '展馆含有访客不可见的内容，请先移除或调整隐私');
            }
        }
        Db::update('exhibitions', [
            'status' => 'published',
            'published_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
        Audit::log('exhibition.published', 'exhibition', $id, ['family_id' => $familyId], (int) ($user['id'] ?? 0));
        NotificationService::emit($familyId, (int) $exhibition['created_by'], 'exhibition_review',
            '展馆已发布', '展馆《' . (string) $exhibition['title'] . '》已发布。', '/exhibitions/' . $id);
    }

    public static function offline(?array $user, int $id): void
    {
        $exhibition = self::find($id);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.publish', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        Db::update('exhibitions', ['status' => 'offline'], 'id = ?', [$id]);
        Audit::log('exhibition.offline', 'exhibition', $id, [], (int) ($user['id'] ?? 0));
    }

    /** @return list<array{id:string, title:string, subtitle:string, body:string, narration:string}> */
    public static function chapters(array $exhibition): array
    {
        $raw = (string) ($exhibition['chapters_json'] ?? '');
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    /** 为数字展馆新增一个沉浸式策展章节（支持导览旁白）。 */
    public static function addChapter(?array $user, int $exhibitionId, array $data): array
    {
        $exhibition = self::find($exhibitionId);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.edit', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 160) {
            throw new HttpException(422, '请填写章节标题（160 字以内）');
        }
        $chapters = self::chapters($exhibition);
        if (count($chapters) >= 20) {
            throw new HttpException(422, '单个展馆最多添加 20 个章节');
        }
        $chapter = [
            'id' => bin2hex(random_bytes(6)),
            'title' => $title,
            'subtitle' => mb_substr(trim((string) ($data['subtitle'] ?? '')), 0, 200),
            'body' => mb_substr(trim((string) ($data['body'] ?? '')), 0, 5000),
            'narration' => mb_substr(trim((string) ($data['narration'] ?? '')), 0, 2000),
        ];
        $chapters[] = $chapter;
        Db::update('exhibitions', [
            'chapters_json' => json_encode($chapters, JSON_UNESCAPED_UNICODE),
        ], 'id = ?', [$exhibitionId]);
        Audit::log('exhibition.chapter.added', 'exhibition', $exhibitionId, ['chapter_title' => $title], (int) ($user['id'] ?? 0));
        return $chapter;
    }

    /** 生成一次性展示的分享令牌链接（支持可选访问口令），仅存 SHA-256 哈希。 */
    public static function createShareLink(?array $user, int $exhibitionId, ?string $passcode = null): array
    {
        $exhibition = self::find($exhibitionId);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.publish', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        if ((string) $exhibition['status'] !== 'published') {
            throw new HttpException(422, '请先发布展馆后再生成分享链接');
        }

        $token = bin2hex(random_bytes(24));
        $passcode = trim((string) ($passcode ?? ''));
        $passHash = $passcode !== '' ? password_hash($passcode, PASSWORD_DEFAULT) : null;
        Db::update('exhibitions', [
            'share_token_hash' => hash('sha256', $token),
            'access_passcode_hash' => $passHash,
        ], 'id = ?', [$exhibitionId]);
        Audit::log('exhibition.share.created', 'exhibition', $exhibitionId, ['has_passcode' => $passHash !== null], (int) ($user['id'] ?? 0));
        return ['token' => $token, 'has_passcode' => $passHash !== null];
    }

    public static function revokeShareLink(?array $user, int $exhibitionId): void
    {
        $exhibition = self::find($exhibitionId);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.publish', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        Db::update('exhibitions', [
            'share_token_hash' => null,
            'access_passcode_hash' => null,
        ], 'id = ?', [$exhibitionId]);
        Audit::log('exhibition.share.revoked', 'exhibition', $exhibitionId, [], (int) ($user['id'] ?? 0));
    }

    public static function findByShareToken(string $token): ?array
    {
        $token = trim($token);
        if (!preg_match('/^[0-9a-f]{48}$/', $token)) {
            return null;
        }
        return Db::fetch(
            "SELECT * FROM exhibitions WHERE share_token_hash = ? AND status = 'published' LIMIT 1",
            [hash('sha256', $token)]
        );
    }

    public static function verifyPasscode(array $exhibition, string $passcode): bool
    {
        $hash = (string) ($exhibition['access_passcode_hash'] ?? '');
        if ($hash === '') {
            return true;
        }
        return password_verify(trim($passcode), $hash);
    }

    public static function updateTheme(?array $user, int $exhibitionId, string $theme, bool $bgmEnabled): void
    {
        $exhibition = self::find($exhibitionId);
        if ($exhibition === null) {
            throw new HttpException(404, '展馆不存在');
        }
        Policy::require('exhibition.edit', ['family_id' => (int) $exhibition['family_id'], 'resource' => null], $user);
        $normalized = \App\Core\Theme::normalize($theme);
        Db::update('exhibitions', [
            'theme' => $normalized,
            'bgm_enabled' => $bgmEnabled ? 1 : 0,
        ], 'id = ?', [$exhibitionId]);
        Audit::log('exhibition.theme_updated', 'exhibition', $exhibitionId, [
            'theme' => $normalized,
            'bgm_enabled' => $bgmEnabled,
        ], (int) ($user['id'] ?? 0));
    }

    /** 编辑期按编辑者视角校验内容归属与可见性。 */
    private static function itemAccessible(?array $user, int $familyId, string $type, int $itemId): bool
    {
        return match ($type) {
            'archive' => ($archive = ArchiveService::getVisible($user, $itemId)) !== null
                && (int) $archive['family_id'] === $familyId,
            'person' => ($person = FamilyPersonService::getVisible($user, $itemId)) !== null
                && (int) $person['family_id'] === $familyId,
            'event' => ($event = FamilyTimelineService::event($user, $itemId)) !== null
                && (int) $event['family_id'] === $familyId,
            'life_event' => Db::value(
                'SELECT le.id FROM life_events le JOIN memorials m ON m.id = le.memorial_id
                 WHERE le.id = ? AND m.verification_status = ? LIMIT 1',
                [$itemId, 'verified']
            ) !== null,
            default => false,
        };
    }

    /** 发布校验采用访客视角：私密档案/活人资料绝不能被公开展馆带出。 */
    private static function itemVisible(?array $user, int $familyId, string $type, int $itemId): bool
    {
        $user = null; // 发布校验始终以访客视角进行
        return match ($type) {
            'archive' => self::archivePublic($familyId, $itemId),
            'person' => self::personPublic($familyId, $itemId),
            'event' => Db::value(
                'SELECT id FROM family_events WHERE id = ? AND family_id = ? AND status = ? AND privacy = ?',
                [$itemId, $familyId, 'active', 'public']
            ) !== null,
            'life_event' => Db::value(
                "SELECT le.id FROM life_events le JOIN memorials m ON m.id = le.memorial_id
                 WHERE le.id = ? AND m.status = 'active' AND m.visibility = 'public' AND m.verification_status = 'verified'",
                [$itemId]
            ) !== null,
            default => false,
        };
    }

    private static function archivePublic(int $familyId, int $archiveId): bool
    {
        $archive = Db::fetch(
            "SELECT id FROM archives WHERE id = ? AND family_id = ? AND privacy = 'public' AND status = 'active' AND deleted_at IS NULL",
            [$archiveId, $familyId]
        );
        return $archive !== null;
    }

    private static function personPublic(int $familyId, int $personId): bool
    {
        $person = Db::fetch(
            "SELECT id, death_date FROM family_persons WHERE id = ? AND family_id = ? AND privacy = 'public'
             AND verification_status = 'verified' AND deleted_at IS NULL",
            [$personId, $familyId]
        );
        if ($person === null || empty($person['death_date'])) {
            return false; // 活人资料不得公开展示
        }
        return true;
    }

    private static function itemLabel(string $type, int $id): string
    {
        $table = match ($type) {
            'archive' => 'archives', 'person' => 'family_persons',
            'event' => 'family_events', 'life_event' => 'life_events', default => '',
        };
        if ($table === '') {
            return $type . ' #' . $id;
        }
        $title = Db::value('SELECT title FROM ' . $table . ' WHERE id = ? LIMIT 1', [$id]);
        if ($title === null && $table === 'family_persons') {
            $title = Db::value('SELECT name FROM family_persons WHERE id = ? LIMIT 1', [$id]);
        }
        return $type . ' #' . $id . ' · ' . (string) ($title ?? '');
    }
}
