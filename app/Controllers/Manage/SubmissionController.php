<?php
declare(strict_types=1);

namespace App\Controllers\Manage;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Memorial;
use App\Services\MemoryCollectionService;

/**
 * 纪念馆管理端：记忆征集链接与亲友投稿审核。
 */
final class SubmissionController
{
    public function index(Request $request, string $id): Response
    {
        $memorial = $this->loadModerable((int) $id);
        $memorialId = (int) $memorial['id'];
        $status = trim((string) ($request->query['status'] ?? ''));

        return View::render('manage/submissions', [
            'title' => '记忆征集 · ' . $memorial['title'],
            'memorial' => $memorial,
            'canManage' => Policy::canManage($memorial, Auth::user()),
            'links' => MemoryCollectionService::linksForMemorial($memorialId),
            'submissions' => MemoryCollectionService::submissionsForMemorial($memorialId, $status !== '' ? $status : null),
            'statusFilter' => $status,
            'noindex' => true,
        ]);
    }

    public function createLink(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadManageable((int) $id);
        $created = MemoryCollectionService::createLink($memorial, (int) Auth::user()['id'], $request->post);
        $shareUrl = url('/collect/' . $created['token']);
        Flash::success('征集链接已生成（仅展示这一次，请立即复制发给亲友）：' . $shareUrl);
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/submissions');
    }

    public function revokeLink(Request $request, string $id, string $linkId): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadManageable((int) $id);
        MemoryCollectionService::revokeLink((int) $memorial['id'], (int) $linkId, (int) Auth::user()['id']);
        Flash::info('征集链接已撤销，外部将无法继续通过该链接投稿。');
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/submissions');
    }

    public function review(Request $request, string $id, string $submissionId): Response
    {
        Csrf::verify($request);
        $memorial = $this->loadModerable((int) $id);
        $decision = (string) $request->input('decision', '');
        $note = (string) $request->input('review_note', '');
        $publishAs = (string) $request->input('publish_as', 'article');

        $result = MemoryCollectionService::review(
            $memorial,
            (int) $submissionId,
            (int) Auth::user()['id'],
            $decision,
            $note,
            $publishAs
        );

        if ($result['status'] === 'approved') {
            Flash::success('投稿已审核通过并收录入纪念馆。');
        } else {
            Flash::info('投稿已驳回。');
        }
        return Response::redirect('/manage/memorials/' . (int) $memorial['id'] . '/submissions');
    }

    public function audio(Request $request, string $id, string $submissionId): Response
    {
        $memorial = $this->loadModerable((int) $id);
        $audio = MemoryCollectionService::audioForSubmission((int) $memorial['id'], (int) $submissionId);
        if ($audio === null) {
            throw new HttpException(404, '语音附件不存在');
        }
        return Response::file($audio['path'], $audio['mime'], 200, [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string,mixed> */
    private function loadModerable(int $id): array
    {
        $memorial = Memorial::find($id);
        if ($memorial === null || !Policy::canView($memorial, Auth::user())) {
            throw new HttpException(404, '纪念馆不存在');
        }
        if (!Policy::canModerate($memorial, Auth::user())) {
            throw new HttpException(403, '仅馆主或协作者可审核亲友投稿');
        }
        return $memorial;
    }

    /** @return array<string,mixed> */
    private function loadManageable(int $id): array
    {
        $memorial = Memorial::find($id);
        if ($memorial === null || !Policy::canView($memorial, Auth::user())) {
            throw new HttpException(404, '纪念馆不存在');
        }
        if (!Policy::canManage($memorial, Auth::user())) {
            throw new HttpException(403, '仅馆主可管理记忆征集链接');
        }
        return $memorial;
    }
}
