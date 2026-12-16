<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\Storage;
use App\Core\View;
use App\Services\ArchiveService;
use App\Services\FamilyPersonService;
use App\Services\FamilyService;
use App\Services\FamilyTimelineService;
use App\Services\VoiceNoteService;

/** 数字档案馆 Web 入口；与 API 共用 ArchiveService。 */
final class ArchiveController
{
    private function family(int $familyId, string $capability): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require($capability, ['family_id' => $familyId, 'family' => $family], Auth::user());
        return $family;
    }

    private function archive(int $archiveId): array
    {
        $archive = ArchiveService::getVisible(Auth::user(), $archiveId);
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        return $archive;
    }

    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = $this->family($familyId, 'family.view');
        $filters = [
            'q' => trim((string) ($request->query['q'] ?? '')),
            'archive_type' => trim((string) ($request->query['type'] ?? '')),
            'privacy' => trim((string) ($request->query['privacy'] ?? '')),
            'status' => trim((string) ($request->query['status'] ?? '')),
            'tag' => (int) ($request->query['tag'] ?? 0),
            'page' => (int) ($request->query['page'] ?? 1),
            'per_page' => (int) ($request->query['per_page'] ?? 20),
        ];
        $result = ArchiveService::listArchives(Auth::user(), $familyId, $filters);
        return View::render('archive/index', [
            'title' => '数字档案',
            'family' => $family,
            'archives' => $result['rows'],
            'total' => $result['total'],
            'page' => $result['page'],
            'pages' => $result['pages'],
            'perPage' => $result['per_page'],
            'search' => $filters['q'],
            'filters' => $filters,
            'types' => ArchiveService::TYPES,
            'canUpload' => Policy::can('archive.upload', ['family_id' => $familyId], Auth::user()),
            'canBulk' => Policy::can('archive.edit', ['family_id' => $familyId], Auth::user()),
            'canApprove' => Policy::can('archive.delete.approve', ['family_id' => $familyId], Auth::user()),
            'noindex' => true,
        ]);
    }

    public function create(Request $request, string $id): Response
    {
        $family = $this->family((int) $id, 'archive.upload');
        return View::render('archive/create', [
            'title' => '新建档案', 'family' => $family, 'errors' => [], 'old' => [], 'noindex' => true,
        ]);
    }

    public function store(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = $this->family($familyId, 'archive.upload');
        try {
            $archiveId = ArchiveService::create(Auth::user(), $familyId, $request->post);
        } catch (HttpException $e) {
            return View::render('archive/create', [
                'title' => '新建档案', 'family' => $family,
                'errors' => [$e->getMessage()], 'old' => $request->post, 'noindex' => true,
            ], 'layout', $e->getStatusCode());
        }
        Flash::success('档案已创建。原始文件会独立保存，修改会保留历史版本。');
        return Response::redirect('/archives/' . $archiveId);
    }

    public function show(Request $request, string $id): Response
    {
        $archive = $this->archive((int) $id);
        $familyId = (int) $archive['family_id'];
        $family = $this->family($familyId, 'family.view');
        $canEdit = Policy::can('archive.edit', ['family_id' => $familyId], Auth::user());
        $allPersons = [];
        if ($canEdit) {
            foreach (Db::fetchAll('SELECT id FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 200', [$familyId]) as $row) {
                $person = FamilyPersonService::getVisible(Auth::user(), (int) $row['id']);
                if ($person !== null) {
                    $allPersons[] = $person;
                }
            }
        }
        $files = ArchiveService::files((int) $archive['id']);
        $user = Auth::user();
        $allMemorials = [];
        $allEvents = [];
        if ($canEdit) {
            $memorialRows = Db::fetchAll(
                "SELECT * FROM memorials WHERE status = 'active' AND (family_id = ? OR family_id IS NULL) ORDER BY id DESC LIMIT 200",
                [$familyId]
            );
            foreach ($memorialRows as $memorialRow) {
                if (Policy::canView($memorialRow, $user)) {
                    $allMemorials[] = ['id' => (int) $memorialRow['id'], 'title' => (string) $memorialRow['title']];
                }
            }
            $allEvents = FamilyTimelineService::events($user, $familyId, '', 200);
        }
        $archiveCreator = Db::fetch('SELECT display_name FROM users WHERE id = ? LIMIT 1', [(int) $archive['created_by']]);
        return View::render('archive/show', [
            'title' => (string) $archive['title'],
            'family' => $family,
            'archive' => $archive,
            'files' => $files,
            'tags' => ArchiveService::tags((int) $archive['id']),
            'persons' => ArchiveService::linkedPersons((int) $archive['id']),
            'allPersons' => $allPersons,
            'versions' => $canEdit ? ArchiveService::versions(Auth::user(), (int) $archive['id']) : [],
            'linkedMemorials' => ArchiveService::memorialLinks($user, (int) $archive['id']),
            'linkedEvents' => ArchiveService::eventLinks($user, (int) $archive['id']),
            'aiRecords' => ArchiveService::aiRecords($user, (int) $archive['id']),
            'allMemorials' => $allMemorials,
            'allEvents' => $allEvents,
            'archiveCreator' => (string) ($archiveCreator['display_name'] ?? ('用户 #' . (int) $archive['created_by'])),
            'photoTags' => (static function () use ($files): array {
                $map = [];
                foreach ($files as $file) {
                    $map[(int) $file['id']] = ArchiveService::photoTags((int) $file['id']);
                }
                return $map;
            })(),
            'canExport' => Policy::can('data.export', ['family_id' => $familyId], Auth::user()),
            'canEdit' => $canEdit,
            'canUpload' => Policy::can('archive.upload', ['family_id' => $familyId], Auth::user()),
            'canApprove' => Policy::can('archive.delete.approve', ['family_id' => $familyId], Auth::user()),
            'canDelete' => Policy::can('archive.delete.request', ['family_id' => $familyId], Auth::user()),
            'voiceNotes' => VoiceNoteService::listForArchive(Auth::user(), (int) $archive['id']),
            'noindex' => true,
        ]);
    }

    public function update(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            $proposalId = ArchiveService::update(Auth::user(), (int) $archive['id'], $request->post);
            if ($proposalId !== null) {
                Flash::success('档案内容已保存；归档隐藏已提交双人共审，需另一位家族管理员批准。');
            }
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function linkMemorial(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::linkMemorial(Auth::user(), (int) $archive['id'], (int) $request->input('memorial_id', 0));
            Flash::success('纪念馆已关联到该档案。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function unlinkMemorial(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::unlinkMemorial(Auth::user(), (int) $archive['id'], (int) $request->input('memorial_id', 0));
            Flash::success('已解除纪念馆关联。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function linkEvent(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::linkEvent(Auth::user(), (int) $archive['id'], (int) $request->input('event_id', 0));
            Flash::success('历史事件已关联到该档案。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function unlinkEvent(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::unlinkEvent(Auth::user(), (int) $archive['id'], (int) $request->input('event_id', 0));
            Flash::success('已解除历史事件关联。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function upload(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        if (!\App\Core\RateLimiter::hit(\App\Core\RateLimitKeys::make('upload', (string) (Auth::user()['id'] ?? ''), (string) $archive['family_id']), 30, 3600)) {
            Flash::error('上传次数过多，请稍后再试。');
            return Response::redirect('/archives/' . (int) $archive['id']);
        }
        $file = $request->file('file');
        try {
            if ($file === null) {
                throw new HttpException(422, '请选择要上传的文件');
            }
            $stored = ArchiveService::addFile(Auth::user(), (int) $archive['id'], $file);
            Flash::success('文件已归档，SHA-256 校验值已记录。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        } catch (\RuntimeException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function download(Request $request, string $id): Response
    {
        $found = ArchiveService::getFileVisible(Auth::user(), (int) $id);
        if ($found === null) {
            throw new HttpException(404, '文件不存在或无权下载');
        }
        $file = $found['file'];
        $storageDriver = (string) ($file['storage_driver'] ?? 'local');
        Audit::log('archive.file.download', 'archive_file', (int) $file['id'], [
            'archive_id' => (int) $found['archive']['id'],
        ]);
        return Storage::serveMediaResponse(
            (string) $file['storage_key'],
            $storageDriver,
            (string) $file['mime_type'],
            (string) $file['original_filename'],
            'attachment',
            !empty($file['storage_backend_id'])
                ? \App\Services\StorageBackendService::find((int) $file['storage_backend_id'])
                : null
        );
    }

    public function addTag(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::addTag(Auth::user(), (int) $archive['id'], (string) ($request->post['name'] ?? ''));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function linkPerson(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::linkPerson(
                Auth::user(),
                (int) $archive['id'],
                (int) ($request->post['person_id'] ?? 0),
                (string) ($request->post['relation_type'] ?? 'subject')
            );
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function addPhotoTag(Request $request, string $id, string $fileId): Response
    {
        Csrf::verify($request);
        try {
            ArchiveService::addPhotoTag(
                Auth::user(), (int) $fileId, (int) ($request->post['person_id'] ?? 0),
                (float) ($request->post['x'] ?? 0), (float) ($request->post['y'] ?? 0),
                (float) ($request->post['width'] ?? 0), (float) ($request->post['height'] ?? 0)
            );
            Flash::success('标注已提交，待管理者确认。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $id);
    }

    public function reviewPhotoTag(Request $request, string $tagId): Response
    {
        Csrf::verify($request);
        try {
            ArchiveService::reviewPhotoTag(Auth::user(), (int) $tagId, (string) ($request->post['status'] ?? ''));
            Flash::success('标注审核已保存。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) ($request->post['archive_id'] ?? 0));
    }

    /** v2.9 E2-1：家族档案批量操作入口。 */
    public function bulk(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        try {
            $result = ArchiveService::bulk(Auth::user(), $familyId, $request->post);
            $msg = '批量操作完成：成功 ' . $result['done'] . ' 条';
            if ($result['skipped'] > 0) {
                $msg .= '，跳过 ' . $result['skipped'] . ' 条';
            }
            Flash::success($msg . '。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . $familyId . '/archives');
    }

    /** v2.9 E2-3：恢复已归档／待删除档案。 */
    public function restore(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            $changed = ArchiveService::restore(Auth::user(), (int) $archive['id']);
            Flash::success($changed ? '档案已恢复为在用状态。' : '档案已是在用状态，无需恢复。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    /** v2.9 E2-2：回滚到指定历史版本。 */
    public function rollback(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        $version = (int) ($request->post['version'] ?? 0);
        try {
            $proposalId = ArchiveService::rollback(Auth::user(), (int) $archive['id'], $version);
            if ($proposalId !== null) {
                Flash::success('回滚已保存；归档隐藏变更已提交双人共审。');
            } else {
                Flash::success('档案已回滚到版本 v' . $version . '，并生成新版本记录。');
            }
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function export(Request $request, string $id): Response
    {
        try {
            $bundle = ArchiveService::exportBundle(Auth::user(), (int) $id);
        } catch (HttpException $e) {
            throw new HttpException($e->getStatusCode(), $e->getMessage());
        }
        return Response::json(['data' => $bundle]);
    }

    public function requestDelete(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            ArchiveService::requestDelete(Auth::user(), (int) $archive['id']);
            Flash::success('删除申请已提交，需家族管理员确认。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id']);
    }

    public function decideDelete(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = Db::fetch('SELECT id FROM archives WHERE id = ? LIMIT 1', [(int) $id]);
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        try {
            ArchiveService::approveDelete(Auth::user(), (int) $id, $request->bool('approve'));
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/families/' . (int) ($request->post['family_id'] ?? 0) . '/archives');
    }

    public function addVoiceNote(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $archive = $this->archive((int) $id);
        try {
            $res = VoiceNoteService::create(Auth::user(), (int) $archive['id'], $request->post, $request->file('audio'));
            $msg = '语音附注已保存。' . ($res['workflow_id'] !== null ? '已自动创建 AI 转写工作流 #' . $res['workflow_id'] . '。' : '');
            Flash::success($msg);
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect('/archives/' . (int) $archive['id'] . '#voice-notes');
    }

    public function playVoiceNote(Request $request, string $noteId): Response
    {
        $audio = VoiceNoteService::resolveAudioForPlayback(Auth::user(), (int) $noteId);
        return Response::file($audio['path'], $audio['mime']);
    }
}
