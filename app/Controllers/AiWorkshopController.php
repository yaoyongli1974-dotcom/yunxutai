<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\AiWorkflowService;
use App\Services\FamilyService;

/** 2.0 AI 家族记忆工坊 Web 入口；与 API 共用 AiWorkflowService。 */
final class AiWorkshopController
{
    /** Web 工作流状态标签（与工作流状态枚举一致，不引入步骤专用状态）。 */
    private const STATUS_LABELS = [
        'queued' => '排队中', 'processing' => '执行中', 'completed' => '已完成',
        'failed' => '失败', 'cancelled' => '已取消',
    ];

    private function family(int $familyId, string $capability): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require($capability, ['family_id' => $familyId, 'family' => $family], Auth::user());
        return $family;
    }

    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = $this->family($familyId, 'family.view');
        if (Policy::familyRole($familyId, (int) (Auth::user()['id'] ?? 0)) === null) {
            throw new HttpException(404, '家族不存在');
        }
        $archives = \App\Services\ArchiveService::listForFamily(Auth::user(), $familyId, '', 30);
        return View::render('ai/index', [
            'title' => 'AI 家族记忆工坊 · 云叙台',
            'noindex' => true,
            'family' => $family,
            'workflows' => AiWorkflowService::forFamily($familyId),
            'facts' => AiWorkflowService::facts($familyId),
            'sessions' => AiWorkflowService::sessions($familyId),
            'logs' => AiWorkflowService::generationLogs($familyId),
            'archives' => $archives,
            'types' => AiWorkflowService::TYPES,
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    public function createWorkflow(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        $type = (string) $request->input('type', '');
        $input = ['text' => (string) $request->input('text', '')];
        $fileId = (int) $request->input('file_id', 0);
        if ($fileId > 0) {
            $input['file_id'] = $fileId;
        }
        $archiveId = (int) $request->input('archive_id', 0);
        if ($archiveId > 0) {
            $input['archive_id'] = $archiveId;
        }
        if ($archiveId > 0 && $fileId <= 0 && in_array($type, ['ocr_document', 'transcribe_audio'], true)) {
            $firstFile = Db::fetch(
                'SELECT id FROM archive_files WHERE archive_id = ? ORDER BY id ASC LIMIT 1',
                [$archiveId]
            );
            if ($firstFile === null) {
                Flash::error('所选档案尚无可处理的已上传文件，请先上传文件或改用文字资料。');
                return Response::redirect(url('/families/' . $familyId . '/ai'));
            }
            $input['file_id'] = (int) $firstFile['id'];
        }
        $id = AiWorkflowService::create(
            Auth::user(),
            $familyId,
            $type,
            $input,
            $request->input('idempotency_key') !== null ? (string) $request->input('idempotency_key') : null
        );
        Flash::success('AI 任务已创建，输出将作为草稿等待人工审核。');
        return Response::redirect(url('/families/' . $familyId . '/ai/workflows/' . $id));
    }

    /** 批量扫描/多封老家书一键建立多个整理任务（最多单批 10 条）。 */
    public function batchCreateWorkflows(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        $type = (string) $request->input('type', 'extract_facts');
        if (!in_array($type, ['ocr_document', 'extract_facts', 'biography_draft'], true)) {
            $type = 'extract_facts';
        }

        $created = 0;
        $rawArchiveIds = $request->post['archive_ids'] ?? [];
        if (is_array($rawArchiveIds)) {
            $archiveIds = array_slice(array_values(array_unique(array_filter(array_map('intval', $rawArchiveIds)))), 0, 10);
            foreach ($archiveIds as $aid) {
                $arch = Db::fetch(
                    "SELECT id, title, description FROM archives WHERE id = ? AND family_id = ? AND status <> 'deleted' LIMIT 1",
                    [$aid, $familyId]
                );
                if ($arch === null) {
                    continue;
                }
                $text = trim((string) $arch['title'] . "\n" . (string) ($arch['description'] ?? ''));
                AiWorkflowService::create(
                    Auth::user(),
                    $familyId,
                    $type,
                    ['archive_id' => $aid, 'text' => $text],
                    'batch-archive-' . $aid . '-' . $type . '-' . date('YmdH')
                );
                $created++;
            }
        }

        $bulkText = trim((string) $request->input('bulk_text', ''));
        if ($bulkText !== '' && $created < 10) {
            $segments = preg_split('/\R\s*---+\s*\R/u', $bulkText) ?: [];
            foreach ($segments as $idx => $seg) {
                if ($created >= 10) {
                    break;
                }
                $seg = trim($seg);
                if ($seg === '') {
                    continue;
                }
                AiWorkflowService::create(
                    Auth::user(),
                    $familyId,
                    $type,
                    ['text' => $seg],
                    'batch-text-' . hash('sha256', $seg) . '-' . $idx
                );
                $created++;
            }
        }

        if ($created === 0) {
            Flash::error('请至少勾选一份档案，或输入以 --- 分隔的多段资料文本。');
        } else {
            Flash::success('已批量创建 ' . $created . ' 个 AI 整理任务，所有输出均需人工审核。');
        }
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    /** 将已人工确认的记忆事实一键写入家族时间轴。 */
    public function promoteFact(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $factId = (int) $id;
        $fact = Db::fetch('SELECT family_id FROM memory_facts WHERE id = ? LIMIT 1', [$factId]);
        if ($fact === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $familyId = (int) $fact['family_id'];
        $this->family($familyId, 'timeline.edit');
        try {
            $eventId = AiWorkflowService::promoteFactToTimeline(
                Auth::user(),
                $factId,
                (string) $request->input('event_date', ''),
                (string) $request->input('title', '')
            );
            Flash::success('已写入家族时间轴（事件 #' . $eventId . '）。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function showWorkflow(Request $request, string $id, string $jobId): Response
    {
        $familyId = (int) $id;
        $this->family($familyId, 'family.view');
        if (Policy::familyRole($familyId, (int) (Auth::user()['id'] ?? 0)) === null) {
            throw new HttpException(404, '家族不存在');
        }
        $workflow = AiWorkflowService::find((int) $jobId);
        if ($workflow === null || (int) $workflow['family_id'] !== $familyId) {
            throw new HttpException(404, '任务不存在');
        }
        return View::render('ai/show', [
            'title' => 'AI 任务详情 · 云叙台',
            'noindex' => true,
            'family' => FamilyService::find($familyId),
            'workflow' => $workflow,
            'steps' => AiWorkflowService::steps((int) $workflow['id']),
            'statusLabels' => self::STATUS_LABELS,
        ]);
    }

    /** 手动重跑/执行：与 Worker 共用 process()，便于无 Worker 环境验证。 */
    public function runWorkflow(Request $request, string $id, string $jobId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        $id = (int) $jobId;
        $workflow = AiWorkflowService::find($id);
        if ($workflow === null || (int) $workflow['family_id'] !== $familyId) {
            throw new HttpException(404, '任务不存在');
        }
        try {
            // v2.1.3：Web 手动执行只领取当前任务，绝不通过批量接口锁定其他任务。
            $workerId = 'web-' . (int) (Auth::user()['id'] ?? 0);
            $claim = AiWorkflowService::claimOneById($id, $workerId);
            if ($claim === null) {
                throw new \RuntimeException('任务已被其他 Worker 领取或当前不可领取');
            }
            AiWorkflowService::process($id, $workerId, (int) $claim['lock_version']);
            Flash::success('任务已完成，请审核草稿后再使用。');
        } catch (\Throwable $e) {
            // 面向用户只展示通用提示；内部细节仅以摘要哈希写入服务端错误日志。
            error_log('ai.workflow.web_run_failed ' . get_class($e) . ' ' . hash('sha256', $e->getMessage()));
            Flash::error('任务执行失败，请稍后重试；若持续失败请联系管理员。');
        }
        return Response::redirect(url('/families/' . $familyId . '/ai/workflows/' . $id));
    }

    public function retryWorkflow(Request $request, string $id, string $jobId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        $workflow = AiWorkflowService::find((int) $jobId);
        if ($workflow === null || (int) $workflow['family_id'] !== $familyId) {
            throw new HttpException(404, '任务不存在');
        }
        try {
            AiWorkflowService::retry(Auth::user(), (int) $jobId);
            Flash::success('任务已重新排队，可再次执行。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/families/' . $familyId . '/ai/workflows/' . (int) $jobId));
    }

    public function cancelWorkflow(Request $request, string $id, string $jobId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        AiWorkflowService::cancel(Auth::user(), (int) $jobId);
        Flash::success('任务已取消。');
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function reviewFact(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $factId = (int) $id;
        $fact = Db::fetch('SELECT family_id FROM memory_facts WHERE id = ? LIMIT 1', [$factId]);
        if ($fact === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $familyId = (int) $fact['family_id'];
        $this->family($familyId, 'ai.result.review');
        AiWorkflowService::reviewFact(Auth::user(), $factId, (string) $request->input('status', ''));
        Flash::success('审核结果已保存。');
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function disputeFact(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $factId = (int) $id;
        $fact = Db::fetch('SELECT family_id FROM memory_facts WHERE id = ? LIMIT 1', [$factId]);
        if ($fact === null) {
            throw new HttpException(404, '事实记录不存在');
        }
        $familyId = (int) $fact['family_id'];
        $this->family($familyId, 'family.view');
        try {
            AiWorkflowService::disputeFact(Auth::user(), $factId, (string) $request->input('reason', ''));
            Flash::success('异议已提交，等待家族管理员复核。');
        } catch (HttpException $e) {
            Flash::error($e->getMessage());
        }
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function createSession(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        AiWorkflowService::createOralSession(Auth::user(), $familyId, [
            'title' => (string) $request->input('title', ''),
            'topic' => (string) $request->input('topic', ''),
            'interviewer' => (string) $request->input('interviewer', ''),
            'interviewee_person_id' => (int) $request->input('person_id', 0),
            'person_ids' => $request->post['person_ids'] ?? [],
        ]);
        Flash::success('采访记录已创建，录入内容前需先取得受访者授权。');
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function consent(Request $request, string $id, string $sessionId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'oral_history.consent.manage');
        $session = AiWorkflowService::session((int) $sessionId);
        if ($session === null || (int) $session['family_id'] !== $familyId) {
            throw new HttpException(404, '采访不存在');
        }
        AiWorkflowService::setConsent(Auth::user(), (int) $session['id'], (string) $request->input('action') === 'grant');
        Flash::success('授权状态已更新。');
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function addSegment(Request $request, string $id, string $sessionId): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $this->family($familyId, 'ai.workflow.create');
        $session = AiWorkflowService::session((int) $sessionId);
        if ($session === null || (int) $session['family_id'] !== $familyId) {
            throw new HttpException(404, '采访不存在');
        }
        AiWorkflowService::addSegment(Auth::user(), (int) $session['id'], [
            'speaker' => (string) $request->input('speaker', ''),
            'start_time' => (int) $request->input('start_time', 0),
            'end_time' => (int) $request->input('end_time', 0),
            'transcript' => (string) $request->input('transcript', ''),
        ]);
        Flash::success('转写片段已保存，等待审核。');
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }

    public function reviewSegment(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $segment = Db::fetch('SELECT session_id FROM oral_history_segments WHERE id = ? LIMIT 1', [(int) $id]);
        if ($segment === null) {
            throw new HttpException(404, '转写片段不存在');
        }
        $session = AiWorkflowService::session((int) $segment['session_id']);
        if ($session === null) {
            throw new HttpException(404, '采访不存在');
        }
        $familyId = (int) $session['family_id'];
        $this->family($familyId, 'ai.result.review');
        AiWorkflowService::reviewSegment(
            Auth::user(),
            (int) $id,
            (string) $request->input('status') === 'confirmed',
            (string) $request->input('corrected_transcript', '')
        );
        Flash::success('审核结果已保存。');
        return Response::redirect(url('/families/' . $familyId . '/ai'));
    }
}
