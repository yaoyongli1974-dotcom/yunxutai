<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;

/**
 * 资源归属 / 共享 / 计费主体解析（YXT-280）。
 *
 * 统一回答：文件属于谁、占用谁的空间、谁付费、哪些成员可操作。
 * 不新增表，基于现有 archives / archive_files / families / family_members / media 关系。
 *
 * 业务规则：
 * - 档案文件归家族空间所有，容量计入 family:<family_id>，账单主体为家族 owner_user_id；
 * - 纪念馆媒体归上传者个人空间，容量计入 user:<uploader_id>；
 * - 查看/上传/删除由 Policy 在服务层校验，本服务只给出主体与范围；
 * - 家族解散/所有者退出不得级联删除档案，必须走显式转移或归档流程（本服务提供策略标识）。
 */
final class ResourceOwnershipService
{
    /** @return array<string,mixed>|null */
    public static function forArchive(int $archiveId): ?array
    {
        $row = Db::fetch(
            'SELECT a.id, a.family_id, f.owner_user_id, f.name AS family_name, f.status AS family_status
             FROM archives a LEFT JOIN families f ON f.id = a.family_id
             WHERE a.id = ? LIMIT 1',
            [$archiveId]
        );
        if ($row === null) {
            return null;
        }
        $familyId = (int) ($row['family_id'] ?? 0);
        $ownerUserId = (int) ($row['owner_user_id'] ?? 0);
        return [
            'resource_type' => 'archive',
            'resource_id' => $archiveId,
            'resource_owner_type' => 'family',
            'resource_owner_id' => $familyId,
            'storage_owner_type' => 'family',
            'storage_owner_id' => $familyId,
            'billing_owner_type' => 'user',
            'billing_owner_id' => $ownerUserId,
            'scope' => 'family',
            'shared' => true,
            'family_status' => $row['family_status'] ?? null,
            'orphan_risk' => $familyId <= 0 || $ownerUserId <= 0,
            'deletion_policy' => 'retain_on_family_end',
        ];
    }

    /** @return array<string,mixed>|null */
    public static function forArchiveFile(int $fileId): ?array
    {
        $archiveId = (int) (Db::value('SELECT archive_id FROM archive_files WHERE id = ? LIMIT 1', [$fileId]) ?? 0);
        return $archiveId > 0 ? self::forArchive($archiveId) : null;
    }

    /** @return array<string,mixed>|null */
    public static function forMedia(int $mediaId): ?array
    {
        $row = Db::fetch(
            'SELECT id, uploader_id, memorial_id FROM media WHERE id = ? LIMIT 1',
            [$mediaId]
        );
        if ($row === null) {
            return null;
        }
        return [
            'resource_type' => 'media',
            'resource_id' => $mediaId,
            'resource_owner_type' => 'user',
            'resource_owner_id' => (int) $row['uploader_id'],
            'storage_owner_type' => 'user',
            'storage_owner_id' => (int) $row['uploader_id'],
            'billing_owner_type' => 'user',
            'billing_owner_id' => (int) $row['uploader_id'],
            'scope' => 'personal',
            'memorial_id' => (int) ($row['memorial_id'] ?? 0),
            'shared' => false,
            'orphan_risk' => false,
            'deletion_policy' => 'retain_on_account_change',
        ];
    }

    /**
     * 家族内成员对档案的操作主体（用于审计与测试；实际授权仍由 Policy 执行）。
     *
     * @return array<string,list<string>> 角色 => 允许操作
     */
    public static function archiveRoleMatrix(): array
    {
        return [
            'owner' => ['view', 'upload', 'delete_request', 'delete_approve', 'download', 'export', 'manage_members'],
            'admin' => ['view', 'upload', 'delete_request', 'delete_approve', 'download', 'export'],
            'archive_editor' => ['view', 'upload', 'delete_request', 'download', 'export'],
            'member' => ['view', 'delete_request', 'download', 'export'],
            'viewer' => ['view', 'download'],
        ];
    }

    public static function can(string $role, string $action): bool
    {
        $matrix = self::archiveRoleMatrix();
        return in_array($action, $matrix[$role] ?? [], true);
    }
}
