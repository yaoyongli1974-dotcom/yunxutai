<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Str;
use App\Models\Memorial;

/**
 * 机构租户能力预留（阶段 G 补齐）。
 *
 * 仅平台管理员可创建机构、任命机构管理员、把家族挂到机构下。
 * 机构数据与普通家族数据通过 family_institutions 显式关联，不做隐式归属，
 * 也不改变现有家族权限判断；后续机构后台必须基于本服务的角色校验扩展。
 */
final class InstitutionService
{
    public static function create(array $user, string $name, string $slug, array $config = []): int
    {
        self::requirePlatformAdmin($user);
        $name = trim($name);
        $slug = strtolower(trim($slug));
        if ($name === '' || mb_strlen($name) > 190 || !Str::validSlug($slug)) {
            throw new HttpException(422, '机构名称或标识不合法');
        }
        if ((int) Db::value('SELECT COUNT(*) FROM institutions WHERE slug = ?', [$slug]) > 0) {
            throw new HttpException(409, '机构标识已被使用');
        }
        $id = Db::transaction(function () use ($user, $name, $slug, $config): int {
        $id = Db::insert('institutions', [
            'name' => $name,
            'slug' => $slug,
            'config_json' => $config === [] ? null : json_encode($config, JSON_UNESCAPED_UNICODE),
            'status' => 'active',
            'created_by' => (int) $user['id'],
        ]);
        Db::insert('institution_members', [
            'institution_id' => $id,
            'user_id' => (int) $user['id'],
            'role' => 'owner',
            'status' => 'active',
        ]);
        Audit::log('institution.created', 'institution', $id, ['slug' => $slug], (int) $user['id']);
        return $id;
        });
        return $id;
    }

    public static function find(int $id): ?array
    {
        return Db::fetch('SELECT * FROM institutions WHERE id = ? AND status = ? LIMIT 1', [$id, 'active']);
    }

    public static function members(int $institutionId): array
    {
        return Db::fetchAll(
            'SELECT m.id, m.role, m.status, u.id AS user_id, u.email, u.display_name
             FROM institution_members m INNER JOIN users u ON u.id = m.user_id
             WHERE m.institution_id = ? AND m.status = ? ORDER BY m.id',
            [$institutionId, 'active']
        );
    }

    public static function setRole(array $user, int $institutionId, int $targetUserId, string $role): void
    {
        self::requirePlatformAdmin($user);
        if (!in_array($role, ['owner', 'admin', 'member'], true)) {
            throw new HttpException(422, '无效的机构角色');
        }
        if (self::find($institutionId) === null) {
            throw new HttpException(404, '机构不存在');
        }
        if ((int) Db::value('SELECT COUNT(*) FROM institution_members WHERE institution_id = ? AND user_id = ? AND status = ?', [$institutionId, $targetUserId, 'active']) === 0) {
            throw new HttpException(422, '该用户不是机构成员');
        }
        if ($role !== 'owner') {
            $owners = (int) Db::value("SELECT COUNT(*) FROM institution_members WHERE institution_id = ? AND role = 'owner' AND status = 'active'", [$institutionId]);
            $isOwner = (int) Db::value("SELECT COUNT(*) FROM institution_members WHERE institution_id = ? AND user_id = ? AND role = 'owner' AND status = 'active'", [$institutionId, $targetUserId]);
            if ($owners <= 1 && $isOwner >= 1) {
                throw new HttpException(422, '不能降级最后一个机构所有者');
            }
        }
        Db::update('institution_members', ['role' => $role], 'institution_id = ? AND user_id = ?', [$institutionId, $targetUserId]);
        Audit::log('institution.role_changed', 'institution', $institutionId, [
            'user_id' => $targetUserId, 'role' => $role,
        ], (int) $user['id']);
    }

    /** 家族与机构显式关联；一个家族只归属一个机构，不修改 families 原表。 */
    public static function attachFamily(array $user, int $institutionId, int $familyId): void
    {
        self::requirePlatformAdmin($user);
        if (self::find($institutionId) === null) {
            throw new HttpException(404, '机构不存在');
        }
        if ((int) Db::value('SELECT COUNT(*) FROM families WHERE id = ?', [$familyId]) === 0) {
            throw new HttpException(404, '家族不存在');
        }
        Db::transaction(function () use ($institutionId, $familyId, $user): void {
            $current = (int) Db::value('SELECT COUNT(*) FROM family_institutions WHERE family_id = ?', [$familyId]);
            if ($current >= 1) {
                throw new HttpException(409, '家族已归属其他机构');
            }
            Db::query(
                'INSERT INTO family_institutions (family_id, institution_id, created_at) VALUES (?, ?, NOW())',
                [$familyId, $institutionId]
            );
            Audit::log('institution.family_attached', 'family', $familyId, ['institution_id' => $institutionId], (int) $user['id']);
        });
        return;
    }

    public static function institutionOfFamily(int $familyId): ?array
    {
        $row = Db::fetch(
            'SELECT i.* FROM family_institutions fi INNER JOIN institutions i ON i.id = fi.institution_id
             WHERE fi.family_id = ? AND i.status = ? LIMIT 1',
            [$familyId, 'active']
        );
        return $row;
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return Db::fetchAll(
            "SELECT i.*,
                    (SELECT COUNT(*) FROM institution_members m WHERE m.institution_id = i.id AND m.status = 'active') AS member_count,
                    (SELECT COUNT(*) FROM family_institutions fi WHERE fi.institution_id = i.id) AS family_count
             FROM institutions i
             ORDER BY i.id DESC LIMIT 200"
        );
    }

    /** @return list<array<string,mixed>> */
    public static function attachedFamilies(int $institutionId): array
    {
        return Db::fetchAll(
            'SELECT f.id, f.name, f.slug, fi.created_at AS attached_at
             FROM family_institutions fi
             INNER JOIN families f ON f.id = fi.family_id
             WHERE fi.institution_id = ? ORDER BY fi.created_at DESC',
            [$institutionId]
        );
    }

    public static function updateStatus(array $user, int $institutionId, string $status): void
    {
        self::requirePlatformAdmin($user);
        if (!in_array($status, ['active', 'disabled', 'suspended'], true)) {
            throw new HttpException(422, '无效的机构状态');
        }
        $existing = Db::fetch('SELECT status FROM institutions WHERE id = ? LIMIT 1', [$institutionId]);
        if ($existing === null) {
            throw new HttpException(404, '机构不存在');
        }
        Db::update('institutions', ['status' => $status], 'id = ?', [$institutionId]);
        Audit::log('institution.status_changed', 'institution', $institutionId, [
            'from' => (string) $existing['status'],
            'to' => $status,
        ], (int) $user['id']);
    }

    public static function addMember(array $user, int $institutionId, int $targetUserId, string $role = 'member'): void
    {
        self::requirePlatformAdmin($user);
        if (!in_array($role, ['owner', 'admin', 'member'], true)) {
            throw new HttpException(422, '无效的机构角色');
        }
        if (self::find($institutionId) === null) {
            throw new HttpException(404, '机构不存在');
        }
        if ((int) Db::value('SELECT COUNT(*) FROM users WHERE id = ?', [$targetUserId]) === 0) {
            throw new HttpException(404, '目标用户不存在');
        }
        $existing = Db::fetch(
            'SELECT id FROM institution_members WHERE institution_id = ? AND user_id = ? LIMIT 1',
            [$institutionId, $targetUserId]
        );
        if ($existing !== null) {
            Db::update('institution_members', ['role' => $role, 'status' => 'active'], 'id = ?', [(int) $existing['id']]);
        } else {
            Db::insert('institution_members', [
                'institution_id' => $institutionId,
                'user_id' => $targetUserId,
                'role' => $role,
                'status' => 'active',
            ]);
        }
        Audit::log('institution.member_added', 'institution', $institutionId, [
            'user_id' => $targetUserId, 'role' => $role,
        ], (int) $user['id']);
    }

    public static function detachFamily(array $user, int $institutionId, int $familyId): void
    {
        self::requirePlatformAdmin($user);
        Db::query(
            'DELETE FROM family_institutions WHERE institution_id = ? AND family_id = ?',
            [$institutionId, $familyId]
        );
        Audit::log('institution.family_detached', 'family', $familyId, ['institution_id' => $institutionId], (int) $user['id']);
    }

    private static function requirePlatformAdmin(array $user): void
    {
        $current = $user['id'] ?? (Auth::user()['id'] ?? 0);
        if ((int) $current <= 0) {
            throw new HttpException(401, '请先登录');
        }
        $row = Db::fetch('SELECT role FROM users WHERE id = ? LIMIT 1', [(int) $current]);
        if ($row === null || (string) $row['role'] !== 'admin') {
            throw new HttpException(403, '仅平台管理员可管理机构');
        }
    }

    /** @return list<array<string,mixed>> */
    public static function forUser(int $userId): array
    {
        return Db::fetchAll(
            "SELECT i.*, im.role AS member_role
             FROM institution_members im
             INNER JOIN institutions i ON i.id = im.institution_id
             WHERE im.user_id = ? AND im.status = 'active' AND i.status = 'active'
             ORDER BY i.id DESC",
            [$userId]
        );
    }

    public static function userRole(int $institutionId, int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        $role = Db::value(
            "SELECT role FROM institution_members WHERE institution_id = ? AND user_id = ? AND status = 'active' LIMIT 1",
            [$institutionId, $userId]
        );
        return $role !== null ? (string) $role : null;
    }

    public static function canAccess(int $institutionId, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }
        return self::userRole($institutionId, (int) ($user['id'] ?? 0)) !== null;
    }

    public static function canManage(int $institutionId, ?array $user): bool
    {
        if ($user === null) {
            return false;
        }
        if (($user['role'] ?? '') === 'admin') {
            return true;
        }
        return in_array(self::userRole($institutionId, (int) ($user['id'] ?? 0)), ['owner', 'admin'], true);
    }

    /** @return array<string,mixed>|null */
    public static function findPublicBySlug(string $slug): ?array
    {
        $slug = strtolower(trim($slug));
        if ($slug === '') {
            return null;
        }
        return Db::fetch(
            "SELECT * FROM institutions WHERE slug = ? AND status = 'active' AND public_enabled = 1 LIMIT 1",
            [$slug]
        );
    }

    /** @param array<string,mixed> $input */
    public static function updateBrand(array $user, int $institutionId, array $input): void
    {
        if (!self::canManage($institutionId, $user)) {
            throw new HttpException(403, '仅机构管理员可编辑品牌信息');
        }
        $inst = self::find($institutionId);
        if ($inst === null) {
            throw new HttpException(404, '机构不存在');
        }
        $brandTitle = mb_substr(trim((string) ($input['brand_title'] ?? '')), 0, 190);
        $brandIntro = mb_substr(trim((string) ($input['brand_intro'] ?? '')), 0, 4000);
        $contactPhone = mb_substr(trim((string) ($input['contact_phone'] ?? '')), 0, 40);
        $contactEmail = mb_substr(trim((string) ($input['contact_email'] ?? '')), 0, 190);
        if ($contactEmail !== '' && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
            throw new HttpException(422, '联系邮箱格式不正确');
        }
        $publicEnabled = !empty($input['public_enabled']) ? 1 : 0;

        Db::update('institutions', [
            'brand_title' => $brandTitle !== '' ? $brandTitle : null,
            'brand_intro' => $brandIntro !== '' ? $brandIntro : null,
            'contact_phone' => $contactPhone !== '' ? $contactPhone : null,
            'contact_email' => $contactEmail !== '' ? $contactEmail : null,
            'public_enabled' => $publicEnabled,
        ], 'id = ?', [$institutionId]);
        Audit::log('institution.brand_updated', 'institution', $institutionId, [
            'public_enabled' => $publicEnabled,
        ], (int) $user['id']);
    }

    /** @return list<array<string,mixed>> */
    public static function listMemorials(int $institutionId): array
    {
        return Db::fetchAll(
            'SELECT im.*, m.slug, m.title, m.visibility, m.status AS memorial_status, m.verification_status,
                    d.full_name, d.birth_date, d.death_date
             FROM institution_memorials im
             INNER JOIN memorials m ON m.id = im.memorial_id
             INNER JOIN person_directory d ON d.deceased_id = m.deceased_id
             WHERE im.institution_id = ?
             ORDER BY im.id DESC LIMIT 200',
            [$institutionId]
        );
    }

    /** @return list<array<string,mixed>> */
    public static function listPublicMemorials(int $institutionId): array
    {
        return Db::fetchAll(
            "SELECT m.id, m.slug, m.title, m.summary, d.full_name, d.birth_date, d.death_date
             FROM institution_memorials im
             INNER JOIN memorials m ON m.id = im.memorial_id
             INNER JOIN person_directory d ON d.deceased_id = m.deceased_id
             WHERE im.institution_id = ?
               AND m.status = 'active'
               AND m.visibility = 'public'
               AND m.verification_status = 'verified'
             ORDER BY m.id DESC LIMIT 60",
            [$institutionId]
        );
    }

    /** @param array<string,mixed> $memorialData */
    public static function createMemorialForInstitution(array $user, int $institutionId, array $memorialData): int
    {
        if (!self::canAccess($institutionId, $user)) {
            throw new HttpException(403, '无权在该机构下创建纪念馆');
        }
        if (self::find($institutionId) === null) {
            throw new HttpException(404, '机构不存在');
        }
        $payload = array_merge([
            'gender' => 'unknown',
            'visibility' => 'private',
            'declaration' => !empty($memorialData['confirm_deceased']) || !empty($memorialData['declaration']) ? '1' : '',
        ], $memorialData);
        if (empty($payload['visibility'])) {
            $payload['visibility'] = 'private';
        }
        $validated = MemorialService::validate($payload);
        if ($validated['errors'] !== []) {
            $msgs = array_values($validated['errors']);
            throw new HttpException(422, $msgs[0]);
        }
        $userId = (int) $user['id'];
        $memorialId = MemorialService::create($validated['data'], $userId);
        Db::insert('institution_memorials', [
            'institution_id' => $institutionId,
            'memorial_id' => $memorialId,
            'managed_by_user_id' => $userId,
            'handover_status' => 'managed',
        ]);
        Audit::log('institution.memorial_created', 'institution', $institutionId, [
            'memorial_id' => $memorialId,
        ], $userId);
        return $memorialId;
    }

    /**
     * 机构将代建纪念馆正式移交家属：自动将受让家属加入馆成员（若尚未加入）并发起馆主移交。
     *
     * @return array{id:int,token:string,expires_at:string,to_email:string,to_name:string}
     */
    public static function initiateHandover(array $user, int $institutionId, int $memorialId, string $recipientEmail): array
    {
        if (!self::canManage($institutionId, $user)) {
            throw new HttpException(403, '仅机构管理员可发起纪念馆移交');
        }
        $record = Db::fetch(
            'SELECT * FROM institution_memorials WHERE institution_id = ? AND memorial_id = ? LIMIT 1',
            [$institutionId, $memorialId]
        );
        if ($record === null) {
            throw new HttpException(404, '该纪念馆不属于当前机构');
        }
        $memorial = Memorial::find($memorialId);
        if ($memorial === null) {
            throw new HttpException(404, '纪念馆不存在');
        }
        $recipientEmail = mb_strtolower(trim($recipientEmail));
        $target = Db::fetch("SELECT * FROM users WHERE email = ? AND status = 'active' LIMIT 1", [$recipientEmail]);
        if ($target === null) {
            throw new HttpException(422, '受让家属账号不存在（请先让家属注册账号）');
        }
        $targetId = (int) $target['id'];
        $existingRole = Policy::memberRole($memorialId, $targetId);
        if ($existingRole === null) {
            Db::insert('memorial_members', [
                'memorial_id' => $memorialId,
                'user_id' => $targetId,
                'role' => 'editor',
                'status' => 'active',
                'invited_by' => (int) $user['id'],
            ]);
            Policy::clearCache();
        }
        $transfer = StewardshipService::initiateTransfer($memorial, (int) $user['id'], $targetId);
        Db::update(
            'institution_memorials',
            ['handover_status' => 'transfer_pending'],
            'id = ?',
            [(int) $record['id']]
        );
        Audit::log('institution.handover_initiated', 'institution', $institutionId, [
            'memorial_id' => $memorialId,
            'to_user_id' => $targetId,
        ], (int) $user['id']);
        return $transfer;
    }
}
