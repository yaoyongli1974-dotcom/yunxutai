<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\FilePathPolicy;
use App\Core\HttpException;
use App\Core\Storage;

/**
 * 亲友免注册记忆征集与审核入库服务。
 * - 征集链接令牌仅存 SHA-256 摘要，明文仅创建时返回一次；
 * - 亲友投稿进入 pending 池，经馆主/协作者人工审核后才转为纪念馆文章、留言或照片；
 * - 驳回时自动安全清理未入库的暂存图片文件。
 */
final class MemoryCollectionService
{
    /**
     * @param array<string,mixed> $memorial
     * @param array<string,mixed> $input
     * @return array{id:int,token:string,expires_at:string}
     */
    public static function createLink(array $memorial, int $userId, array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = '向亲友征集关于' . (string) $memorial['full_name'] . '的回忆';
        }
        $title = mb_substr($title, 0, 160);
        $prompt = mb_substr(trim((string) ($input['prompt'] ?? '')), 0, 500);
        $days = max(1, min(30, (int) ($input['expires_days'] ?? 14)));
        $maxSubmissions = max(1, min(100, (int) ($input['max_submissions'] ?? 30)));
        $allowPhoto = !empty($input['allow_photo']) ? 1 : 0;

        $token = bin2hex(random_bytes(32));
        $expiresAt = date('Y-m-d H:i:s', time() + $days * 86400);

        $id = Db::insert('memory_collect_links', [
            'memorial_id' => (int) $memorial['id'],
            'token_hash' => hash('sha256', $token),
            'title' => $title,
            'prompt' => $prompt !== '' ? $prompt : null,
            'max_submissions' => $maxSubmissions,
            'submission_count' => 0,
            'allow_photo' => $allowPhoto,
            'status' => 'active',
            'expires_at' => $expiresAt,
            'created_by' => $userId,
        ]);

        Audit::log('collect_link.create', 'memorial', (int) $memorial['id'], [
            'link_id' => $id,
            'max_submissions' => $maxSubmissions,
            'expires_at' => $expiresAt,
        ], $userId);

        return ['id' => $id, 'token' => $token, 'expires_at' => $expiresAt];
    }

    public static function revokeLink(int $memorialId, int $linkId, int $userId): void
    {
        $updated = Db::update(
            'memory_collect_links',
            ['status' => 'revoked'],
            'id = ? AND memorial_id = ? AND status = ?',
            [$linkId, $memorialId, 'active']
        );
        if ($updated === 0) {
            throw new HttpException(404, '征集链接不存在或已撤销');
        }
        Audit::log('collect_link.revoke', 'memorial', $memorialId, ['link_id' => $linkId], $userId);
    }

    /** @return list<array<string,mixed>> */
    public static function linksForMemorial(int $memorialId): array
    {
        return Db::fetchAll(
            'SELECT * FROM memory_collect_links WHERE memorial_id = ? ORDER BY id DESC LIMIT 50',
            [$memorialId]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function submissionsForMemorial(int $memorialId, ?string $status = null): array
    {
        if ($status !== null && in_array($status, ['pending', 'approved', 'rejected'], true)) {
            return Db::fetchAll(
                'SELECT s.*, l.title AS link_title
                 FROM memory_submissions s
                 LEFT JOIN memory_collect_links l ON l.id = s.link_id
                 WHERE s.memorial_id = ? AND s.status = ?
                 ORDER BY s.id DESC LIMIT 200',
                [$memorialId, $status]
            );
        }
        return Db::fetchAll(
            'SELECT s.*, l.title AS link_title
             FROM memory_submissions s
             LEFT JOIN memory_collect_links l ON l.id = s.link_id
             WHERE s.memorial_id = ?
             ORDER BY FIELD(s.status, \'pending\', \'approved\', \'rejected\'), s.id DESC LIMIT 200',
            [$memorialId]
        );
    }

    /** @return array<string,mixed>|null */
    public static function findActiveLink(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
            return null;
        }
        $now = date('Y-m-d H:i:s');
        return Db::fetch(
            "SELECT l.*, m.title AS memorial_title, m.slug AS memorial_slug, m.status AS memorial_status,
                    m.created_by AS memorial_owner_id, d.full_name AS deceased_name
             FROM memory_collect_links l
             JOIN memorials m ON m.id = l.memorial_id
             JOIN deceased d ON d.id = m.deceased_id
             WHERE l.token_hash = ?
               AND l.status = 'active'
               AND l.expires_at > ?
               AND l.submission_count < l.max_submissions
               AND m.status <> 'suspended'
             LIMIT 1",
            [hash('sha256', strtolower($token)), $now]
        );
    }

    /**
     * 亲友提交一段回忆或老照片，一律进入 pending 审核队列。
     *
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $photoFile
     */
    public static function submitByToken(string $token, array $input, ?array $photoFile, string $ip): int
    {
        $link = self::findActiveLink($token);
        if ($link === null) {
            throw new HttpException(410, '征集链接无效、已过期或已达到征集上限');
        }

        $name = trim((string) ($input['contributor_name'] ?? ''));
        $relation = trim((string) ($input['relation'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $content = trim((string) ($input['content'] ?? ''));

        if ($name === '' || mb_strlen($name) > 80) {
            throw new HttpException(422, '请填写你的称呼（80 字以内）');
        }
        if (mb_strlen($relation) > 80) {
            throw new HttpException(422, '与逝者关系不能超过 80 字');
        }
        if (mb_strlen($title) > 180) {
            throw new HttpException(422, '回忆标题不能超过 180 字');
        }
        if (mb_strlen($content) > 5000) {
            throw new HttpException(422, '回忆内容不能超过 5000 字');
        }

        $uploaded = null;
        $hasFile = is_array($photoFile) && (($photoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);
        if ($hasFile) {
            if (empty($link['allow_photo'])) {
                throw new HttpException(422, '当前征集链接暂未开启图片上传');
            }
            $uploaded = Storage::storeUpload($photoFile, 'photo');
        }

        if ($content === '' && $uploaded === null) {
            throw new HttpException(422, '请至少填写一段回忆文字或上传一张照片');
        }

        $ipHash = hash('sha256', $ip . '|' . (string) config('app.key', ''));
        $linkId = (int) $link['id'];
        $memorialId = (int) $link['memorial_id'];

        try {
            $submissionId = Db::transaction(static function () use (
                $linkId,
                $memorialId,
                $name,
                $relation,
                $title,
                $content,
                $uploaded,
                $ipHash
            ): int {
                $affected = Db::query(
                    "UPDATE memory_collect_links
                     SET submission_count = submission_count + 1
                     WHERE id = ? AND status = 'active' AND expires_at > NOW() AND submission_count < max_submissions",
                    [$linkId]
                )->rowCount();
                if ($affected !== 1) {
                    throw new HttpException(410, '征集链接已失效或达到上限');
                }

                return Db::insert('memory_submissions', [
                    'memorial_id' => $memorialId,
                    'link_id' => $linkId,
                    'contributor_name' => $name,
                    'relation' => $relation !== '' ? $relation : null,
                    'title' => $title !== '' ? $title : null,
                    'content' => $content !== '' ? $content : null,
                    'media_disk_path' => $uploaded['disk_path'] ?? null,
                    'media_original_name' => $uploaded['original_name'] ?? null,
                    'media_mime' => $uploaded['mime'] ?? null,
                    'media_size_bytes' => $uploaded['size_bytes'] ?? null,
                    'status' => 'pending',
                    'ip_hash' => $ipHash,
                ]);
            });
        } catch (\Throwable $e) {
            if ($uploaded !== null && !empty($uploaded['disk_path'])) {
                FilePathPolicy::deleteExisting(Storage::uploadsPath(), (string) $uploaded['disk_path']);
            }
            throw $e;
        }

        Audit::log('collect.submit', 'memory_submission', $submissionId, [
            'memorial_id' => $memorialId,
            'link_id' => $linkId,
            'has_photo' => $uploaded !== null,
        ]);

        // 通知馆主有新投稿待审
        $ownerId = (int) ($link['memorial_owner_id'] ?? 0);
        if ($ownerId > 0) {
            try {
                NotificationService::emit(
                    null,
                    $ownerId,
                    'memory_submission',
                    '收到亲友记忆投稿：' . $name,
                    sprintf('亲友「%s」通过记忆征集链接为「%s」提交了新回忆，请前往纪念馆管理审核入库。', $name, (string) $link['memorial_title']),
                    '/manage/memorials/' . $memorialId . '/submissions',
                    true,
                    'collect_submission:' . $submissionId
                );
            } catch (\Throwable) {
                // 通知旁路失败不影响投稿
            }
        }

        return $submissionId;
    }

    /**
     * 审核亲友投稿：approve 入库为文章/留言与照片；reject 驳回并清理未入库图片。
     *
     * @param array<string,mixed> $memorial
     * @return array{status:string,published_type:?string,published_id:?int}
     */
    public static function review(
        array $memorial,
        int $submissionId,
        int $reviewerId,
        string $decision,
        string $note = '',
        string $publishAs = 'article'
    ): array {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new HttpException(422, '不支持的审核动作');
        }
        $memorialId = (int) $memorial['id'];
        $note = mb_substr(trim($note), 0, 255);
        $now = date('Y-m-d H:i:s');
        $cleanupDiskPath = null;

        $result = Db::transaction(static function () use (
            $memorialId,
            $submissionId,
            $reviewerId,
            $decision,
            $note,
            $publishAs,
            $now,
            &$cleanupDiskPath
        ): array {
            $row = Db::fetch(
                'SELECT * FROM memory_submissions WHERE id = ? AND memorial_id = ? LIMIT 1 FOR UPDATE',
                [$submissionId, $memorialId]
            );
            if ($row === null) {
                throw new HttpException(404, '投稿记录不存在');
            }
            if ((string) $row['status'] !== 'pending') {
                throw new HttpException(409, '该投稿已处理，请勿重复审核');
            }

            if ($decision === 'reject') {
                Db::update('memory_submissions', [
                    'status' => 'rejected',
                    'reviewed_by' => $reviewerId,
                    'reviewed_at' => $now,
                    'review_note' => $note !== '' ? $note : null,
                ], 'id = ?', [$submissionId]);
                if (!empty($row['media_disk_path'])) {
                    $cleanupDiskPath = (string) $row['media_disk_path'];
                }
                return ['status' => 'rejected', 'published_type' => null, 'published_id' => null];
            }

            $publishedType = null;
            $publishedId = null;
            $authorLine = (string) $row['contributor_name']
                . (!empty($row['relation']) ? '（' . (string) $row['relation'] . '）' : '');

            // 1. 如有附带照片，入库为纪念馆影像
            if (!empty($row['media_disk_path'])) {
                $caption = trim((string) ($row['title'] ?: $row['content'] ?: '亲友征集老照片'));
                $mediaId = Db::insert('media', [
                    'memorial_id' => $memorialId,
                    'kind' => 'photo',
                    'disk_path' => (string) $row['media_disk_path'],
                    'original_name' => (string) ($row['media_original_name'] ?: 'photo.jpg'),
                    'mime' => (string) ($row['media_mime'] ?: 'image/jpeg'),
                    'size_bytes' => (int) ($row['media_size_bytes'] ?: 0),
                    'caption' => mb_substr($authorLine . ' 提供：' . $caption, 0, 255),
                    'visibility' => 'visitors',
                    'status' => 'active',
                    'uploaded_by' => $reviewerId,
                ]);
                $publishedType = 'media';
                $publishedId = $mediaId;
            }

            // 2. 如有文字内容，按选择发布为纪念文章或公开留言
            $content = trim((string) ($row['content'] ?? ''));
            if ($content !== '') {
                if ($publishAs === 'message') {
                    $msgId = Db::insert('messages', [
                        'memorial_id' => $memorialId,
                        'user_id' => null,
                        'author_name' => mb_substr($authorLine, 0, 80),
                        'content' => $content,
                        'status' => 'visible',
                        'moderated_by' => $reviewerId,
                        'moderated_at' => $now,
                    ]);
                    $publishedType = 'message';
                    $publishedId = $msgId;
                } else {
                    $articleTitle = trim((string) ($row['title'] ?? ''));
                    if ($articleTitle === '') {
                        $articleTitle = $authorLine . '的回忆';
                    }
                    $articleBody = $content . "\n\n——由 " . $authorLine . ' 通过亲友记忆征集提供';
                    $artId = Db::insert('articles', [
                        'memorial_id' => $memorialId,
                        'title' => mb_substr($articleTitle, 0, 190),
                        'content' => $articleBody,
                        'author_name' => mb_substr($authorLine, 0, 80),
                        'status' => 'published',
                        'created_by' => $reviewerId,
                        'published_at' => $now,
                    ]);
                    $publishedType = 'article';
                    $publishedId = $artId;
                }
            }

            Db::update('memory_submissions', [
                'status' => 'approved',
                'reviewed_by' => $reviewerId,
                'reviewed_at' => $now,
                'review_note' => $note !== '' ? $note : null,
                'published_target_type' => $publishedType,
                'published_target_id' => $publishedId,
            ], 'id = ?', [$submissionId]);

            return ['status' => 'approved', 'published_type' => $publishedType, 'published_id' => $publishedId];
        });

        if ($cleanupDiskPath !== null) {
            FilePathPolicy::deleteExisting(Storage::uploadsPath(), $cleanupDiskPath);
        }

        Audit::log('collect.review.' . $result['status'], 'memory_submission', $submissionId, [
            'memorial_id' => $memorialId,
            'published_type' => $result['published_type'],
            'published_id' => $result['published_id'],
        ], $reviewerId);

        return $result;
    }
}
