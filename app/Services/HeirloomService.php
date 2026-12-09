<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 传家宝 / 老物件数字器物馆服务：
 * 为勋章、怀表、家训牌匾、手稿等实物建档，记录年代、材质、当前保管人与流传脉络。
 */
final class HeirloomService
{
    /**
     * @param array<string,mixed>|null $user
     * @return list<array<string,mixed>>
     */
    public static function listForFamily(?array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }
        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $isMember = $role !== null;
        $isEditor = in_array($role, ['owner', 'admin', 'archive_editor', 'genealogy_editor'], true);

        $sql = "SELECT h.*, a.title AS archive_title
                FROM family_heirlooms h
                LEFT JOIN archives a ON a.id = h.archive_id
                WHERE h.family_id = ? AND h.status = 'active'";
        $params = [$familyId];
        if (!$isMember) {
            $sql .= " AND h.privacy = 'public'";
        } elseif (!$isEditor) {
            $sql .= " AND (h.privacy IN ('public','family') OR h.created_by = ?)";
            $params[] = (int) ($user['id'] ?? 0);
        }
        $sql .= ' ORDER BY h.id DESC LIMIT 100';
        return Db::fetchAll($sql, $params);
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $data
     */
    public static function create(array $user, int $familyId, array $data): int
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('archive.upload', ['family_id' => $familyId, 'family' => $family], $user);

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 180) {
            throw new HttpException(422, '请填写老物件名称（180 字以内）');
        }
        $privacy = (string) ($data['privacy'] ?? 'family');
        if (!in_array($privacy, ['private', 'family', 'public'], true)) {
            $privacy = 'family';
        }
        $archiveId = (int) ($data['archive_id'] ?? 0);
        if ($archiveId > 0) {
            $arch = ArchiveService::getVisible($user, $archiveId);
            if ($arch === null || (int) $arch['family_id'] !== $familyId) {
                throw new HttpException(404, '关联的数字档案不存在或不属于本家族');
            }
        } else {
            $archiveId = null;
        }

        $id = Db::insert('family_heirlooms', [
            'family_id' => $familyId,
            'archive_id' => $archiveId,
            'name' => $name,
            'era_label' => mb_substr(trim((string) ($data['era_label'] ?? '')), 0, 80) ?: null,
            'material' => mb_substr(trim((string) ($data['material'] ?? '')), 0, 100) ?: null,
            'dimensions' => mb_substr(trim((string) ($data['dimensions'] ?? '')), 0, 100) ?: null,
            'current_custodian' => mb_substr(trim((string) ($data['current_custodian'] ?? '')), 0, 120) ?: null,
            'provenance' => mb_substr(trim((string) ($data['provenance'] ?? '')), 0, 2000) ?: null,
            'story' => mb_substr(trim((string) ($data['story'] ?? '')), 0, 4000) ?: null,
            'privacy' => $privacy,
            'status' => 'active',
            'created_by' => (int) ($user['id'] ?? 0),
        ]);

        Audit::log('heirloom.create', 'family_heirloom', $id, ['family_id' => $familyId], (int) ($user['id'] ?? 0));
        return $id;
    }

    /** @param array<string,mixed> $user */
    public static function archive(array $user, int $familyId, int $heirloomId): void
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('archive.edit', ['family_id' => $familyId, 'family' => $family], $user);
        $updated = Db::update(
            'family_heirlooms',
            ['status' => 'archived'],
            'id = ? AND family_id = ?',
            [$heirloomId, $familyId]
        );
        if ($updated === 0) {
            throw new HttpException(404, '传家宝记录不存在');
        }
        Audit::log('heirloom.archive', 'family_heirloom', $heirloomId, ['family_id' => $familyId], (int) ($user['id'] ?? 0));
    }
}
