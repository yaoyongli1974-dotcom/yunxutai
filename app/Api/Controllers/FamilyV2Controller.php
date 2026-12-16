<?php
declare(strict_types=1);

namespace App\Api\Controllers;

use App\Api\Api;
use App\Api\ApiException;
use App\Api\Input;
use App\Core\Auth;
use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Models\Memorial;
use App\Services\AiWorkflowService;
use App\Services\ArchiveService;
use App\Services\ArchiveStorageService;
use App\Services\ExhibitionService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\GenealogyService;
use App\Services\MemoryCollectionService;
use App\Services\NotificationService;

/**
 * 云叙台 2.0 家族业务 API。
 *
 * 与 Web 端共用同一批 Service 和 Policy，不在此文件内重写任何权限判断；
 * HttpException 统一翻译成 API 错误格式，未授权资源一律 404，不暴露存在性。
 */
final class FamilyV2Controller extends BaseController
{
    /** @param callable():mixed $fn */
    private function call(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (HttpException $e) {
            throw match ($e->getStatusCode()) {
                401 => ApiException::unauthorized($e->getMessage()),
                403 => ApiException::forbidden($e->getMessage()),
                404 => ApiException::notFound($e->getMessage()),
                422 => ApiException::validation($e->getMessage()),
                default => new ApiException('request_failed', $e->getMessage(), $e->getStatusCode()),
            };
        }
    }

    private function id(string $value): int
    {
        $id = (int) $value;
        if ($id <= 0) {
            throw ApiException::validation('编号无效');
        }
        return $id;
    }

    /**
     * 口述会话读取必须限制在该家族有效成员（或平台管理员）。
     * public 家族不自动授予会话/转写读取权限，避免知道 family_id 即可越权。
     */
    private function assertOralMember(?array $user, int $familyId): void
    {
        if (Policy::familyRole($familyId, (int) ($user['id'] ?? 0)) === null && !Auth::isAdmin()) {
            throw ApiException::notFound('会话不存在');
        }
    }

    /** 会话转录导出属于数据导出能力，仅限家族 owner/admin。 */
    private function assertOralExport(?array $user, int $familyId): void
    {
        if (!Policy::can('data.export', ['family_id' => $familyId, 'resource' => null], $user)) {
            throw ApiException::notFound('会话不存在');
        }
    }

    /** 按会话 ID 读取并复核家族成员权限，统一 404 不泄漏存在性。 */
    private function oralSessionForMember(?array $user, int $sessionId): array
    {
        $session = AiWorkflowService::session($sessionId);
        if ($session === null) {
            throw ApiException::notFound('会话不存在');
        }
        $this->assertOralMember($user, (int) $session['family_id']);
        return $session;
    }

    // ---- 家族 ----

    public function families(Request $request): Response
    {
        return Api::ok(['items' => FamilyService::forUser($this->user())]);
    }

    public function createFamily(Request $request): Response
    {
        $user = $this->user();
        $name = Input::string($request, 'name');
        $slug = Input::string($request, 'slug');
        if ($name === '' || strlen($slug) < 2 || strlen($slug) > 60) {
            throw ApiException::validation('家族名称或标识无效', [
                'name' => $name === '' ? '请填写家族名称' : '',
                'slug' => '标识需为 2-60 字符',
            ]);
        }
        $data = [];
        foreach (['surname', 'description', 'origin_place', 'privacy'] as $key) {
            $value = Input::string($request, $key);
            if ($value !== '') {
                $data[$key] = $value;
            }
        }
        $id = $this->call(fn () => FamilyService::create($user, $name, $slug, $data));
        return Api::ok(['id' => $id], 201);
    }

    public function family(Request $request, string $id): Response
    {
        $user = $this->user();
        $familyId = $this->id($id);
        // 公开家族可读，私密/unlisted 家族必须经 Policy 校验；未授权统一 404。
        if (!Policy::canViewResource('family', $familyId, (int) $user['id'])) {
            throw ApiException::notFound('家族不存在');
        }
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw ApiException::notFound('家族不存在');
        }
        return Api::ok(['family' => $family]);
    }

    public function members(Request $request, string $id): Response
    {
        return Api::ok([
            'items' => $this->call(fn () => FamilyService::members($this->user(), $this->id($id))),
        ]);
    }

    public function invite(Request $request, string $id): Response
    {
        $email = Input::string($request, 'email');
        $role = Input::string($request, 'role', 'member');
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ApiException::validation('邮箱格式不正确', ['email' => '请输入有效邮箱']);
        }
        $result = $this->call(fn () => FamilyService::invite($this->user(), $this->id($id), $email, $role));
        return Api::ok($result, 201);
    }

    public function acceptInvitation(Request $request): Response
    {
        if (!\App\Core\RateLimiter::hit(\App\Core\RateLimitKeys::make('invitation_accept', (string) $this->user()['id']), 10, 300)) {
            throw ApiException::rateLimited('邀请接受尝试过于频繁');
        }
        $token = Input::string($request, 'token');
        if ($token === '') {
            throw ApiException::validation('邀请令牌不能为空');
        }
        $familyId = $this->call(fn () => FamilyService::acceptInvitation($this->user(), $token));
        return Api::ok(['family_id' => $familyId]);
    }

    // ---- 人物与谱系 ----

    public function persons(Request $request, string $id): Response
    {
        $user = $this->user();
        $familyId = $this->id($id);
        if (!Policy::canViewResource('family', $familyId, (int) $user['id'])) {
            throw ApiException::notFound('家族不存在');
        }
        $rows = \App\Core\Db::fetchAll(
            'SELECT id, family_id, name, gender, birth_date, death_date, birth_place, privacy,
                    verification_status, is_deceased
             FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 200',
            [$familyId]
        );
        $items = [];
        foreach (FamilyPersonService::visibleRows($user, $rows) as $row) {
            unset($row['is_deceased']); // 仅用于过滤，不改动 API 字段契约
            $items[] = $row;
        }
        return Api::ok(['items' => $items]);
    }

    public function deletedPersons(Request $request, string $id): Response
    {
        $user = $this->user();
        $familyId = $this->id($id);
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('person.edit', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw ApiException::notFound('家族不存在');
        }
        $rows = \App\Core\Db::fetchAll(
            'SELECT id, name, deleted_at FROM family_persons
             WHERE family_id = ? AND deleted_at IS NOT NULL ORDER BY deleted_at DESC LIMIT 50',
            [$familyId]
        );
        return Api::ok(['items' => $rows]);
    }

    public function createPerson(Request $request, string $id): Response
    {
        $data = $this->personData($request);
        $id = $this->call(fn () => FamilyPersonService::create($this->user(), $this->id($id), $data));
        return Api::ok(['id' => $id], 201);
    }

    public function person(Request $request, string $personId): Response
    {
        $user = $this->user();
        $person = $this->call(fn () => FamilyPersonService::getVisible($user, $this->id($personId)));
        if ($person === null) {
            throw ApiException::notFound('人物不存在');
        }
        return Api::ok(['person' => $person]);
    }

    /** @return array<string,int|string> */
    private function personData(Request $request): array
    {
        $data = [];
        foreach (['name', 'gender', 'birth_date', 'death_date', 'birth_place', 'death_place', 'biography', 'privacy'] as $key) {
            $data[$key] = Input::string($request, $key);
        }
        if (Input::get($request, 'is_deceased', null) !== null) {
            $data['is_deceased'] = Input::bool($request, 'is_deceased') ? 1 : 0;
        }
        return $data;
    }

    public function genealogy(Request $request, string $id): Response
    {
        $tree = $this->call(fn () => GenealogyService::tree(
            $this->user(),
            $this->id($id),
            Input::int($request, 'center_id'),
            max(1, min(5, Input::int($request, 'depth', 2)))
        ));
        return Api::ok($tree);
    }

    public function submitRelationship(Request $request, string $id): Response
    {
        $newId = $this->call(fn () => GenealogyService::submit(
            $this->user(),
            $this->id($id),
            Input::int($request, 'person_a'),
            Input::int($request, 'person_b'),
            Input::string($request, 'relationship_type'),
            Input::string($request, 'note') ?: null
        ));
        return Api::ok(['id' => $newId, 'status' => 'pending'], 201);
    }

    public function reviewRelationship(Request $request, string $id, string $relationId): Response
    {
        $this->call(fn () => GenealogyService::review(
            $this->user(),
            $this->id($id),
            $this->id($relationId),
            Input::string($request, 'status')
        ));
        return Api::ok(['ok' => true]);
    }

    // ---- 人物 / 支系 移动维护（v3.0 Batch C）----

    /**
     * 编辑人物资料。需要 familyId（服务端按 family_id 定位人物并鉴权）。
     * 客户端通常持有 person 的 family_id；这里允许从 personId 反查其家族。
     */
    public function updatePerson(Request $request, string $personId): Response
    {
        $user = $this->user();
        $personId = $this->id($personId);
        $person = $this->call(fn () => FamilyPersonService::getVisible($user, $personId));
        if ($person === null) {
            throw ApiException::notFound('人物不存在');
        }
        $familyId = $this->id((string) ($person['family_id'] ?? 0));
        $this->call(fn () => FamilyPersonService::update($user, $familyId, $personId, $this->personData($request)));
        return Api::ok(['ok' => true]);
    }

    public function deletePerson(Request $request, string $personId): Response
    {
        $user = $this->user();
        $personId = $this->id($personId);
        $person = $this->call(fn () => FamilyPersonService::getVisible($user, $personId));
        if ($person === null) {
            throw ApiException::notFound('人物不存在');
        }
        $familyId = $this->id((string) ($person['family_id'] ?? 0));
        $changed = $this->call(fn () => FamilyPersonService::delete($user, $familyId, $personId));
        return Api::ok(['ok' => true, 'changed' => $changed]);
    }

    public function restorePerson(Request $request, string $personId): Response
    {
        $user = $this->user();
        $personId = $this->id($personId);
        // 已删除人物 getVisible 不可见，需直接查库定位家族。
        $familyId = (int) \App\Core\Db::value(
            'SELECT family_id FROM family_persons WHERE id = ? LIMIT 1',
            [$personId]
        );
        if ($familyId <= 0) {
            throw ApiException::notFound('人物不存在');
        }
        $changed = $this->call(fn () => FamilyPersonService::restore($user, $familyId, $personId));
        return Api::ok(['ok' => true, 'changed' => $changed]);
    }

    public function transferPerson(Request $request, string $personId): Response
    {
        $user = $this->user();
        $personId = $this->id($personId);
        $person = $this->call(fn () => FamilyPersonService::getVisible($user, $personId));
        if ($person === null) {
            throw ApiException::notFound('人物不存在');
        }
        $familyId = $this->id((string) ($person['family_id'] ?? 0));
        $targetFamilyId = $this->id(Input::string($request, 'target_family_id'));
        $to = $this->call(fn () => FamilyPersonService::transfer($user, $familyId, $personId, $targetFamilyId));
        return Api::ok(['ok' => true, 'family_id' => $to]);
    }

    public function mergePersons(Request $request, string $id, string $pid, string $dupId): Response
    {
        $familyId = $this->id($id);
        $primaryId = $this->id($pid);
        $duplicateId = $this->id($dupId);
        $this->call(fn () => GenealogyService::mergePersons($this->user(), $familyId, $primaryId, $duplicateId));
        return Api::ok(['ok' => true]);
    }

    public function mergeCandidates(Request $request, string $id): Response
    {
        $familyId = $this->id($id);
        $user = $this->user();
        return Api::ok([
            'items' => $this->call(fn () => GenealogyService::mergeCandidates($user, $familyId)),
        ]);
    }

    public function reviewMergeCandidate(Request $request, string $id, string $candidateId): Response
    {
        $familyId = $this->id($id);
        $candidate = $this->id($candidateId);
        $decision = Input::string($request, 'decision');
        $this->call(fn () => GenealogyService::reviewMergeCandidate($this->user(), $familyId, $candidate, $decision));
        return Api::ok(['ok' => true]);
    }

    public function mergeLogs(Request $request, string $id): Response
    {
        $familyId = $this->id($id);
        $user = $this->user();
        return Api::ok([
            'items' => $this->call(fn () => GenealogyService::mergeLogs($user, $familyId)),
        ]);
    }

    public function restoreMerge(Request $request, string $id, string $mergeId): Response
    {
        $familyId = $this->id($id);
        $mergeLogId = $this->id($mergeId);
        $this->call(fn () => GenealogyService::restoreMerge($this->user(), $familyId, $mergeLogId));
        return Api::ok(['ok' => true]);
    }

    public function createBranch(Request $request, string $id): Response
    {
        $familyId = $this->id($id);
        $name = Input::string($request, 'name');
        $parentRaw = Input::string($request, 'parent_id');
        $parentId = $parentRaw !== '' ? $this->id($parentRaw) : null;
        $branchId = $this->call(fn () => GenealogyService::createBranch($this->user(), $familyId, $name, $parentId));
        return Api::ok(['id' => $branchId], 201);
    }

    public function branches(Request $request, string $id): Response
    {
        $familyId = $this->id($id);
        $user = $this->user();
        return Api::ok([
            'items' => $this->call(fn () => GenealogyService::branches($user, $familyId)),
            'can_edit' => Policy::can('person.edit', ['family_id' => $familyId], $user),
        ]);
    }

    public function updateBranch(Request $request, string $id, string $branchId): Response
    {
        $name = Input::string($request, 'name');
        $parentRaw = Input::string($request, 'parent_id');
        $parentId = $parentRaw !== '' ? $this->id($parentRaw) : null;
        $this->call(fn () => GenealogyService::updateBranch($this->user(), $this->id($id), $this->id($branchId), $name, $parentId));
        return Api::ok(['ok' => true]);
    }

    public function deleteBranch(Request $request, string $id, string $branchId): Response
    {
        $this->call(fn () => GenealogyService::deleteBranch($this->user(), $this->id($id), $this->id($branchId)));
        return Api::ok(['ok' => true]);
    }

    public function assignBranch(Request $request, string $id, string $pid): Response
    {
        $branchId = $this->id(Input::string($request, 'branch_id'));
        $this->call(fn () => GenealogyService::assignBranch($this->user(), $this->id($id), $this->id($pid), $branchId));
        return Api::ok(['ok' => true]);
    }

    // ---- 数字档案馆 ----

    public function archives(Request $request, string $id): Response
    {
        return Api::ok(['items' => $this->call(fn () => ArchiveService::listArchives(
            $this->user(),
            $this->id($id),
            [
                'q' => Input::string($request, 'q'),
                'archive_type' => Input::string($request, 'type'),
                'privacy' => Input::string($request, 'privacy'),
                'status' => Input::string($request, 'status'),
                'per_page' => max(1, min(100, Input::int($request, 'limit', 100))),
                'page' => max(1, Input::int($request, 'page', 1)),
            ]
        )['rows'])]);
    }

    public function createArchive(Request $request, string $id): Response
    {
        $data = [];
        foreach (['title', 'description', 'archive_type', 'event_date', 'location', 'source_type', 'source_description', 'privacy'] as $key) {
            $value = Input::string($request, $key);
            if ($value !== '') {
                $data[$key] = $value;
            }
        }
        $newId = $this->call(fn () => ArchiveService::create($this->user(), $this->id($id), $data));
        return Api::ok(['id' => $newId], 201);
    }

    public function archive(Request $request, string $archiveId): Response
    {
        $archive = $this->call(fn () => ArchiveService::getVisible($this->user(), $this->id($archiveId)));
        if ($archive === null) {
            throw ApiException::notFound('档案不存在');
        }
        return Api::ok(['archive' => $archive, 'files' => ArchiveService::files((int) $archive['id'])]);
    }

    /** v2.9 E6-2：移动端编辑档案（名称/说明/类型/日期/地点/隐私等，沿用 Web 端修剪与权限）。 */
    public function updateArchive(Request $request, string $archiveId): Response
    {
        $data = [];
        foreach (['title', 'description', 'archive_type', 'event_date', 'location', 'source_type', 'source_description', 'privacy', 'change_note'] as $key) {
            $value = Input::string($request, $key);
            if ($value !== '') {
                $data[$key] = $value;
            }
        }
        $this->call(fn () => ArchiveService::update($this->user(), $this->id($archiveId), $data));
        return Api::ok(['id' => $this->id($archiveId)]);
    }

    /** v2.9 E6-2：移动端撤回删除申请 / 恢复归档档案为在用状态。 */
    public function restoreArchive(Request $request, string $archiveId): Response
    {
        $changed = $this->call(fn () => ArchiveService::restore($this->user(), $this->id($archiveId)));
        return Api::ok(['ok' => true, 'changed' => $changed]);
    }

    /* ------------------------------ v3.0 Batch B：档案移动维护 ------------------------------ */

    /** 移动端提交档案删除申请（需 archive.delete.request 权限）。 */
    public function deleteArchive(Request $request, string $archiveId): Response
    {
        $this->call(fn () => ArchiveService::requestDelete($this->user(), $this->id($archiveId)));
        return Api::ok(['ok' => true, 'status' => 'delete_requested']);
    }

    /** 移动端拉取档案版本历史（供回滚选择）。 */
    public function archiveVersions(Request $request, string $archiveId): Response
    {
        $versions = $this->call(fn () => ArchiveService::versions($this->user(), $this->id($archiveId)));
        return Api::ok(['versions' => $versions]);
    }

    /** 移动端回滚档案到指定版本（生成新版本并写审计）。 */
    public function rollbackArchive(Request $request, string $archiveId): Response
    {
        $version = $this->id(Input::string($request, 'version'));
        $created = $this->call(fn () => ArchiveService::rollback($this->user(), $this->id($archiveId), $version));
        return Api::ok(['ok' => true, 'version' => $created]);
    }

    /** 移动端为档案添加标签（archive.edit）。 */
    public function addArchiveTag(Request $request, string $archiveId): Response
    {
        $name = trim(Input::string($request, 'name'));
        if ($name === '') {
            throw ApiException::validation('请填写标签名', ['name' => '请填写标签名']);
        }
        $this->call(fn () => ArchiveService::addTag($this->user(), $this->id($archiveId), $name));
        return Api::ok(['ok' => true]);
    }

    /** 移动端为档案关联人物（archive.edit，人物须同家族）。 */
    public function linkArchivePerson(Request $request, string $archiveId): Response
    {
        $personId = $this->id(Input::string($request, 'person_id'));
        $relationType = Input::string($request, 'relation_type') ?: 'subject';
        $this->call(fn () => ArchiveService::linkPerson($this->user(), $this->id($archiveId), $personId, $relationType));
        return Api::ok(['ok' => true]);
    }

    /** 移动端批量操作档案（archive/restore/tag/request_delete，逐条计数并跳过无权项）。 */
    public function bulkArchives(Request $request, string $familyId): Response
    {
        $action = Input::string($request, 'action');
        $idsRaw = Input::all($request);
        $ids = [];
        foreach (['ids', 'archive_ids'] as $key) {
            if (isset($idsRaw[$key]) && is_array($idsRaw[$key])) {
                $ids = array_values(array_filter($idsRaw[$key], static fn ($v): bool => is_numeric($v)));
                break;
            }
        }
        if (!in_array($action, ['archive', 'restore', 'request_delete', 'tag'], true)) {
            throw ApiException::validation('不支持的批量操作', ['action' => '不支持的批量操作']);
        }
        if ($ids === []) {
            throw ApiException::validation('未选择档案', ['ids' => '未选择档案']);
        }
        $payload = ['action' => $action, 'ids' => $ids];
        if ($action === 'tag') {
            $tag = trim(Input::string($request, 'tag'));
            if ($tag === '') {
                throw ApiException::validation('批量打标签需填写标签名', ['tag' => '批量打标签需填写标签名']);
            }
            $payload['tag'] = $tag;
        }
        $result = $this->call(fn () => ArchiveService::bulk($this->user(), $this->id($familyId), $payload));
        return Api::ok($result);
    }

    /* ------------------------- v3.0 Batch B：签名直传端点 ------------------------- */

    /**
     * 签发一次上传令牌（授权 + 容量/存储池预留，返回限时 upload_key）。
     * 客户端以该 key 调用 uploadArchiveFile 完成落盘；预留到期自动回收。
     */
    public function archiveUploadToken(Request $request, string $archiveId): Response
    {
        $declared = Input::int($request, 'size', 0);
        $token = $this->call(fn (): array => ArchiveStorageService::prepareUpload(
            $this->user(),
            $this->id($archiveId),
            ['size' => $declared]
        ));
        return Api::ok([
            'upload_key' => $token['upload_key'],
            'expires_in' => $token['expires_in'],
            'max_bytes' => $token['max_bytes'],
            'allowed' => $token['allowed'],
        ]);
    }

    /**
     * 携带 upload_key 完成档案文件上传（multipart，字段名 file；兼容 wx.uploadFile）。
     * 复用已预留的配额键，保证容量记账一次且幂等。
     */
    public function uploadArchiveFile(Request $request, string $archiveId): Response
    {
        $file = $request->files['file'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw ApiException::validation('请选择要上传的文件', ['file' => '请选择要上传的文件']);
        }
        $uploadKey = trim((string) (($request->post['upload_key'] ?? '') ?: Input::string($request, 'upload_key')));
        $result = $this->call(fn (): array => ArchiveStorageService::storeUploaded(
            $this->user(),
            $this->id($archiveId),
            $file,
            $uploadKey !== '' ? $uploadKey : null
        ));
        return Api::ok(['file' => $result], 201);
    }

    // ---- AI 工坊 ----

    public function createWorkflow(Request $request, string $id): Response
    {
        if (!\App\Core\RateLimiter::hit(\App\Core\RateLimitKeys::make('ai_workflow_create', (string) $this->user()['id'], $id), 20, 3600)) {
            throw ApiException::rateLimited('AI 任务创建过于频繁，请稍后再试');
        }
        $input = Input::all($request);
        unset($input['type'], $input['idempotency_key']);
        $id = $this->call(fn () => AiWorkflowService::create(
            $this->user(),
            $this->id($id),
            Input::string($request, 'type'),
            $input,
            Input::string($request, 'idempotency_key') ?: null
        ));
        return Api::ok(['id' => $id, 'status' => 'queued'], 201);
    }

    public function workflow(Request $request, string $workflowId): Response
    {
        $wf = $this->call(fn () => AiWorkflowService::getVisible($this->user(), $this->id($workflowId)));
        if ($wf === null) {
            throw ApiException::notFound('AI 任务不存在');
        }
        // F-03：只返回必要字段，不暴露 input_json / provider / 存储路径 / 内部错误。
        $steps = AiWorkflowService::visibleSteps($this->user(), (int) $wf['id']);
        $done = 0;
        foreach ($steps as $step) {
            if (in_array((string) ($step['status'] ?? ''), ['completed', 'approved', 'rejected', 'skipped'], true)) {
                $done++;
            }
        }
        $status = (string) ($wf['status'] ?? '');
        // v2.1.4：步骤响应只暴露前端所需字段，execution_id 等内部 fencing 信息不得出网。
        $publicSteps = array_map(static function (array $step): array {
            return [
                'id' => (int) $step['id'],
                'step_no' => (int) $step['step_no'],
                'name' => $step['name'] ?? null,
                'status' => $step['status'] ?? null,
                'step_attempt' => (int) ($step['step_attempt'] ?? 0),
                'error_message' => $step['error_message'] ?? null,
                'started_at' => $step['started_at'] ?? null,
                'finished_at' => $step['finished_at'] ?? null,
                'has_output' => !empty($step['output_ref']),
            ];
        }, $steps);
        return Api::ok([
            'workflow' => [
                'id' => (int) $wf['id'],
                'workflow_type' => $wf['workflow_type'] ?? null,
                'status' => $wf['status'] ?? null,
                'current_step' => $wf['current_step'] ?? null,
                'created_at' => $wf['created_at'] ?? null,
                'finished_at' => $wf['finished_at'] ?? null,
                'failure_class' => $wf['failure_class'] ?? null,
                // Phase 1：真实状态与可执行动作，前端不再自行推断。
                'progress' => $steps === [] ? 0 : (int) round($done * 100 / count($steps)),
                'step_total' => count($steps),
                'step_done' => $done,
                // v2.1.4：与 AiWorkflowService::cancel() 的授权规则保持一致，避免对无权限成员显示可取消。
                'can_cancel' => in_array($status, ['queued', 'processing', 'failed'], true)
                    && (in_array(\App\Core\Policy::familyRole((int) $wf['family_id'], (int) ($this->user()['id'] ?? 0)), ['owner', 'admin'], true)
                        || (int) ($wf['created_by'] ?? 0) === (int) ($this->user()['id'] ?? 0)),
                'can_retry' => $status === 'failed',
                'deadline_at' => $wf['deadline_at'] ?? null,
                'last_updated_at' => $wf['updated_at'] ?? null,
                'error_message' => $wf['error_message'] ?? null,
            ],
            'steps' => $publicSteps,
        ]);
    }

    public function cancelWorkflow(Request $request, string $workflowId): Response
    {
        $this->call(fn () => AiWorkflowService::cancel($this->user(), $this->id($workflowId)));
        return Api::ok(['ok' => true]);
    }

    public function reviewFact(Request $request, string $factId): Response
    {
        $this->call(fn () => AiWorkflowService::reviewFact(
            $this->user(),
            $this->id($factId),
            Input::string($request, 'status')
        ));
        return Api::ok(['ok' => true]);
    }

    public function oralSessions(Request $request, string $id): Response
    {
        $user = $this->user();
        $familyId = $this->id($id);
        $this->assertOralMember($user, $familyId);
        return Api::ok(['items' => $this->call(fn () => AiWorkflowService::sessions($familyId))]);
    }

    // ---- 时间轴与展馆 ----

    public function events(Request $request, string $id): Response
    {
        return Api::ok(['items' => $this->call(fn () => FamilyTimelineService::events(
            $this->user(),
            $this->id($id),
            Input::string($request, 'type'),
            max(1, min(500, Input::int($request, 'limit', 200)))
        ))]);
    }

    public function createEvent(Request $request, string $id): Response
    {
        $data = [];
        foreach (['title', 'description', 'event_date', 'end_date', 'location', 'event_type', 'privacy', 'source_type'] as $key) {
            $data[$key] = Input::string($request, $key);
        }
        $ids = Input::all($request)['person_ids'] ?? [];
        if (is_array($ids)) {
            $data['person_ids'] = array_values(array_map('intval', $ids));
        }
        $newId = $this->call(fn () => FamilyTimelineService::create($this->user(), $this->id($id), $data));
        return Api::ok(['id' => $newId], 201);
    }

    /** v2.9 E6-1：移动端编辑家族事件（含 person_ids 重关联，沿用 timeline.edit 权限）。 */
    public function updateEvent(Request $request, string $eventId): Response
    {
        $data = [];
        foreach (['title', 'description', 'event_date', 'end_date', 'location', 'event_type', 'privacy', 'source_type'] as $key) {
            $data[$key] = Input::string($request, $key);
        }
        $ids = Input::all($request)['person_ids'] ?? [];
        if (is_array($ids)) {
            $data['person_ids'] = array_values(array_map('intval', $ids));
        }
        $this->call(fn () => FamilyTimelineService::update($this->user(), $this->id($eventId), $data));
        return Api::ok(['id' => $this->id($eventId)]);
    }

    /** v2.9 E6-1：移动端归档（软删除）家族事件，可经 Web 端恢复。 */
    public function archiveEvent(Request $request, string $eventId): Response
    {
        $this->call(fn () => FamilyTimelineService::archive($this->user(), $this->id($eventId)));
        return Api::ok(['ok' => true]);
    }

    public function exhibitions(Request $request, string $id): Response
    {
        return Api::ok(['items' => $this->call(fn () => ExhibitionService::listForFamily($this->user(), $this->id($id)))]);
    }

    public function createExhibition(Request $request, string $id): Response
    {
        $data = [];
        foreach (['title', 'description', 'theme', 'cover', 'privacy'] as $key) {
            $data[$key] = Input::string($request, $key);
        }
        $newId = $this->call(fn () => ExhibitionService::create($this->user(), $this->id($id), $data));
        return Api::ok(['id' => $newId, 'status' => 'draft'], 201);
    }

    public function publishExhibition(Request $request, string $exhibitionId): Response
    {
        $this->call(fn () => ExhibitionService::publish($this->user(), $this->id($exhibitionId)));
        return Api::ok(['ok' => true]);
    }

    /** v3.0 D-1：展馆详情（含展品与章节），成员可见草稿；访客仅见公开已发布。 */
    public function exhibition(Request $request, string $exhibitionId): Response
    {
        $exhibition = $this->call(fn () => ExhibitionService::visible($this->user(), $this->id($exhibitionId)));
        if ($exhibition === null) {
            throw ApiException::notFound('展馆不存在');
        }
        return Api::ok([
            'exhibition' => $exhibition,
            'chapters' => ExhibitionService::chapters($exhibition),
            'items' => ExhibitionService::items((int) $exhibition['id']),
        ]);
    }

    /** v3.0 D-1：编辑展馆基本信息（标题/简介/隐私/封面档案）。 */
    public function updateExhibition(Request $request, string $exhibitionId): Response
    {
        $data = $this->exhibitionData($request, true);
        $this->call(fn () => ExhibitionService::update($this->user(), $this->id($exhibitionId), $data));
        return Api::ok(['ok' => true]);
    }

    /** v3.0 D-1：为展馆添加展品（archive/person/event/life_event）。 */
    public function addExhibitionItem(Request $request, string $exhibitionId): Response
    {
        $type = (string) Input::string($request, 'item_type');
        $itemId = $this->id(Input::string($request, 'item_id'));
        $data = [
            'caption' => Input::string($request, 'caption'),
            'section' => Input::string($request, 'section'),
            'sort_order' => Input::int($request, 'sort_order', 0),
        ];
        $newId = $this->call(fn () => ExhibitionService::addItem($this->user(), $this->id($exhibitionId), $type, $itemId, $data));
        return Api::ok(['id' => $newId], 201);
    }

    /** v3.0 D-1：编辑展品（说明/栏目/排序）。 */
    public function updateExhibitionItem(Request $request, string $itemId): Response
    {
        $data = [];
        if (Input::string($request, 'caption') !== '' || array_key_exists('caption', Input::all($request))) {
            $data['caption'] = Input::string($request, 'caption');
        }
        if (Input::string($request, 'section') !== '') {
            $data['section'] = Input::string($request, 'section');
        }
        $data['sort_order'] = Input::int($request, 'sort_order', 0);
        $this->call(fn () => ExhibitionService::updateItem($this->user(), $this->id($itemId), $data));
        return Api::ok(['ok' => true]);
    }

    /** v3.0 D-1：从展馆移除展品（软删除，不影响原始数据）。 */
    public function removeExhibitionItem(Request $request, string $itemId): Response
    {
        $this->call(fn () => ExhibitionService::removeItem($this->user(), $this->id($itemId)));
        return Api::ok(['ok' => true]);
    }

    /** v3.0 D-1：为展馆新增策展章节（含导览旁白）。 */
    public function addExhibitionChapter(Request $request, string $exhibitionId): Response
    {
        $data = [
            'title' => Input::string($request, 'title'),
            'subtitle' => Input::string($request, 'subtitle'),
            'body' => Input::string($request, 'body'),
            'narration' => Input::string($request, 'narration'),
        ];
        $chapter = $this->call(fn () => ExhibitionService::addChapter($this->user(), $this->id($exhibitionId), $data));
        return Api::ok(['chapter' => $chapter], 201);
    }

    /** v3.0 D-1：下线展馆（published → offline）。 */
    public function offlineExhibition(Request $request, string $exhibitionId): Response
    {
        $this->call(fn () => ExhibitionService::offline($this->user(), $this->id($exhibitionId)));
        return Api::ok(['ok' => true]);
    }

    /** @return array<string,mixed> */
    private function exhibitionData(Request $request, bool $withCover): array
    {
        $data = [];
        foreach (['title', 'description', 'theme', 'privacy'] as $key) {
            $value = Input::string($request, $key);
            if ($value !== '') {
                $data[$key] = $value;
            }
        }
        if ($withCover) {
            $cover = Input::string($request, 'cover_archive_id');
            if ($cover !== '') {
                $data['cover_archive_id'] = $cover;
            }
        }
        return $data;
    }

    // ---- 家族管理（v3.0 D-2）----

    /** v3.0 D-2：编辑家族基本信息（名称/姓氏/简介/发源地/隐私）。 */
    public function updateFamily(Request $request, string $id): Response
    {
        $data = [];
        foreach (['name', 'surname', 'description', 'origin_place', 'privacy'] as $key) {
            if (array_key_exists($key, Input::all($request))) {
                $data[$key] = Input::string($request, $key);
            }
        }
        $proposal = $this->call(fn () => FamilyService::update($this->user(), $this->id($id), $data));
        return Api::ok(['ok' => true, 'privacy_proposal' => $proposal]);
    }

    /** v3.0 D-2：家族状态管理（archive/suspend/restore）。 */
    public function familyStatus(Request $request, string $id, string $action): Response
    {
        $familyId = $this->id($id);
        $user = $this->user();
        $this->call(function () use ($user, $familyId, $action): void {
            match ($action) {
                'archive' => FamilyService::archive($user, $familyId),
                'suspend' => FamilyService::suspend($user, $familyId),
                'restore' => FamilyService::restore($user, $familyId),
                default => throw new HttpException(422, '不支持的状态操作'),
            };
        });
        return Api::ok(['ok' => true, 'action' => $action]);
    }

    // ---- 通知 ----

    public function notifications(Request $request): Response
    {
        $user = $this->user();
        $id = (int) $user['id'];
        return Api::ok([
            'items' => NotificationService::forUser($id, Input::bool($request, 'unread_only'), 100),
            'unread_count' => NotificationService::unreadCount($id),
        ]);
    }

    public function readNotification(Request $request, string $notificationId): Response
    {
        NotificationService::markRead((int) $this->user()['id'], $this->id($notificationId));
        return Api::ok(['ok' => true]);
    }

    public function readAllNotifications(Request $request): Response
    {
        return Api::ok(['updated' => NotificationService::markAllRead((int) $this->user()['id'])]);
    }

    /**
     * GET /api/v1/me/todos —— 事务中心聚合：待审核关系、待审记忆投稿、待接受家族邀请、可恢复草稿纪念馆。
     * 只读聚合，不修改任何业务数据；各项均按当前用户权限过滤。
     */
    public function todos(Request $request): Response
    {
        $user = $this->user();
        $userId = (int) $user['id'];

        // 我作为 owner/admin 的 active 家族：待审关系与待审记忆投稿（限我为馆主/管理员的纪念馆）。
        $managedFamilies = [];
        foreach (FamilyService::forUser($user) as $family) {
            $role = (string) ($family['member_role'] ?? '');
            if (in_array($role, ['owner', 'admin'], true)) {
                $managedFamilies[(int) $family['id']] = (string) $family['name'];
            }
        }

        $pendingRelationships = [];
        $pendingSubmissions = [];
        if ($managedFamilies !== []) {
            $familyIds = array_keys($managedFamilies);
            $placeholders = implode(',', array_fill(0, count($familyIds), '?'));
            $relRows = Db::fetchAll(
                "SELECT r.id, r.family_id, r.relationship_type, r.status, a.name AS person_a_name, b.name AS person_b_name
                 FROM person_relationships r
                 LEFT JOIN family_persons a ON a.id = r.person_a_id
                 LEFT JOIN family_persons b ON b.id = r.person_b_id
                 WHERE r.family_id IN ($placeholders) AND r.status = 'pending'
                 ORDER BY r.id DESC LIMIT 50",
                $familyIds
            );
            foreach ($relRows as $row) {
                $pendingRelationships[] = [
                    'id' => (int) $row['id'],
                    'family_id' => (int) $row['family_id'],
                    'family_name' => $managedFamilies[(int) $row['family_id']] ?? '',
                    'relationship_type' => (string) $row['relationship_type'],
                    'person_a_name' => (string) ($row['person_a_name'] ?? ''),
                    'person_b_name' => (string) ($row['person_b_name'] ?? ''),
                ];
            }

            $memorialRows = Db::fetchAll(
                "SELECT m.id, m.title, m.family_id FROM memorials m
                 WHERE m.family_id IN ($placeholders) AND m.status = 'active' ORDER BY m.id DESC LIMIT 50",
                $familyIds
            );
            foreach ($memorialRows as $memorial) {
                foreach (MemoryCollectionService::submissionsForMemorial((int) $memorial['id'], 'pending') as $sub) {
                    $pendingSubmissions[] = [
                        'id' => (int) $sub['id'],
                        'memorial_id' => (int) $memorial['id'],
                        'memorial_title' => (string) $memorial['title'],
                        'family_name' => $managedFamilies[(int) $memorial['family_id']] ?? '',
                        'title' => (string) ($sub['title'] ?? ''),
                        'contributor_name' => (string) ($sub['contributor_name'] ?? ''),
                    ];
                }
            }
        }

        // 待我接受的家族邀请（按登录邮箱匹配；family_invitations 仅有 email 一列）。
        $email = strtolower(trim((string) ($user['email'] ?? '')));
        $invites = $email === '' ? [] : Db::fetchAll(
            "SELECT i.id, i.family_id, i.role, f.name AS family_name
             FROM family_invitations i JOIN families f ON f.id = i.family_id
             WHERE i.status = 'pending' AND i.email <> '' AND LOWER(i.email) = ?
             ORDER BY i.id DESC LIMIT 50",
            [$email]
        );
        $pendingInvitations = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'family_id' => (int) $row['family_id'],
            'family_name' => (string) $row['family_name'],
            'role' => (string) $row['role'],
        ], $invites);

        // 我可恢复的草稿/停用纪念馆（我作为 owner 的 draft 馆）。
        $draftMemorials = [];
        foreach (Memorial::forUser($userId) as $memorial) {
            if ((string) ($memorial['status'] ?? '') === 'draft') {
                $draftMemorials[] = [
                    'id' => (int) $memorial['id'],
                    'slug' => (string) ($memorial['slug'] ?? ''),
                    'title' => (string) ($memorial['title'] ?? ''),
                ];
            }
        }

        return Api::ok([
            'pending_relationships' => $pendingRelationships,
            'pending_submissions' => $pendingSubmissions,
            'pending_invitations' => $pendingInvitations,
            'draft_memorials' => $draftMemorials,
            'counts' => [
                'pending_relationships' => count($pendingRelationships),
                'pending_submissions' => count($pendingSubmissions),
                'pending_invitations' => count($pendingInvitations),
                'draft_memorials' => count($draftMemorials),
                'total' => count($pendingRelationships) + count($pendingSubmissions) + count($pendingInvitations) + count($draftMemorials),
            ],
        ]);
    }

    public function createOralSession(Request $request, string $id): Response
    {
        $data = [];
        foreach (['title', 'topic', 'interviewer', 'interviewee_person_id', 'audio_file_id'] as $key) {
            $data[$key] = Input::string($request, $key);
        }
        $sessionId = $this->call(fn () => AiWorkflowService::createOralSession($this->user(), $this->id($id), $data));
        return Api::ok(['id' => $sessionId], 201);
    }

    public function oralSession(Request $request, string $sessionId): Response
    {
        $session = $this->oralSessionForMember($this->user(), $this->id($sessionId));
        return Api::ok(['session' => $session]);
    }

    public function sessionConsent(Request $request, string $sessionId): Response
    {
        $granted = Input::bool($request, 'granted');
        if ($granted) {
            $this->call(fn () => AiWorkflowService::setConsent($this->user(), $this->id($sessionId), true));
        } else {
            $this->call(fn () => AiWorkflowService::revokeSessionConsent($this->user(), $this->id($sessionId)));
        }
        return Api::ok(['ok' => true]);
    }

    public function sessionSegments(Request $request, string $sessionId): Response
    {
        $sessionId = $this->id($sessionId);
        $this->oralSessionForMember($this->user(), $sessionId);
        return Api::ok(['items' => $this->call(fn () => AiWorkflowService::segments($sessionId))]);
    }

    public function transcribeSession(Request $request, string $sessionId): Response
    {
        $id = $this->call(fn () => AiWorkflowService::transcribeSession($this->user(), $this->id($sessionId)));
        return Api::ok(['id' => $id, 'status' => 'queued'], 201);
    }

    public function addSegment(Request $request, string $sessionId): Response
    {
        $data = [];
        foreach (['speaker', 'start_time', 'end_time', 'transcript'] as $key) {
            $data[$key] = Input::string($request, $key);
        }
        $id = $this->call(fn () => AiWorkflowService::addSegmentChecked($this->user(), $this->id($sessionId), $data));
        return Api::ok(['id' => $id], 201);
    }

    public function correctSegment(Request $request, string $segmentId): Response
    {
        $this->call(fn () => AiWorkflowService::correctSegment(
            $this->user(), $this->id($segmentId), Input::string($request, 'corrected_transcript')
        ));
        return Api::ok(['ok' => true]);
    }

    public function reviewSegment(Request $request, string $segmentId): Response
    {
        $this->call(fn () => AiWorkflowService::reviewSegment(
            $this->user(), $this->id($segmentId), Input::bool($request, 'approve'), Input::string($request, 'corrected_transcript')
        ));
        return Api::ok(['ok' => true]);
    }

    public function exportSession(Request $request, string $sessionId): Response
    {
        $user = $this->user();
        $sessionId = $this->id($sessionId);
        $session = AiWorkflowService::session($sessionId);
        if ($session === null) {
            throw ApiException::notFound('会话不存在');
        }
        $this->assertOralExport($user, (int) $session['family_id']);
        return Api::ok($this->call(fn () => AiWorkflowService::exportSessionTranscript($user, $sessionId)));
    }
}
