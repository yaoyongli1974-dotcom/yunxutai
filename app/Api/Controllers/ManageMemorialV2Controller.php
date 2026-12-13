<?php
declare(strict_types=1);

namespace App\Api\Controllers;

use App\Api\Api;
use App\Api\ApiException;
use App\Api\Input;
use App\Api\Presenter;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Models\Article;
use App\Models\LifeEvent;
use App\Models\Memorial;
use App\Services\MemorialService;

/**
 * v3.0 Batch A：纪念馆全生命周期移动编辑。
 *
 * 与 Web 端共用同一批 Service / Model / Policy，不在本文件重写权限判断；
 * 未授权资源统一 404，422 带逐字段 errors。
 */
final class ManageMemorialV2Controller extends BaseController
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

    /** 通过 id 加载馆，并校验可编辑权限。 */
    private function loadEditable(int $memorialId): array
    {
        $memorial = Memorial::find($memorialId);
        if ($memorial === null || !Policy::canEdit($memorial, $this->currentUser())) {
            throw ApiException::notFound('纪念馆不存在');
        }
        return $memorial;
    }

    private function loadLifeEvent(int $eventId, int $memorialId): array
    {
        $event = LifeEvent::find($eventId);
        if ($event === null || (int) $event['memorial_id'] !== $memorialId) {
            throw ApiException::notFound('生平事件不存在');
        }
        return $event;
    }

    private function loadArticle(int $articleId, int $memorialId): array
    {
        $article = Article::find($articleId);
        if ($article === null || (int) $article['memorial_id'] !== $memorialId) {
            throw ApiException::notFound('文章不存在');
        }
        return $article;
    }

    // ---- 资料编辑（复用 MemorialService::validate + updateProfile）----

    /** POST /api/v1/manage/memorials/{id}/edit */
    public function updateProfile(Request $request, string $id): Response
    {
        $user = $this->user();
        $memorial = $this->loadEditable($this->id($id));

        $result = MemorialService::validate(Input::all($request), $memorial);
        if ($result['errors'] !== []) {
            throw ApiException::validation('纪念馆信息不完整', $result['errors']);
        }

        $this->call(fn () => MemorialService::updateProfile($memorial, $result['data']));

        return Api::ok(['ok' => true]);
    }

    // ---- 生平事件（复用 LifeEvent model）----

    /** GET /api/v1/manage/memorials/{id}/life */
    public function life(Request $request, string $id): Response
    {
        $memorial = $this->loadEditable($this->id($id));
        $items = array_map(static fn (array $e): array => Presenter::life($e), LifeEvent::forMemorial((int) $memorial['id']));
        return Api::ok(['items' => $items]);
    }

    /** POST /api/v1/manage/memorials/{id}/life-events */
    public function createLifeEvent(Request $request, string $id): Response
    {
        $user = $this->user();
        $memorial = $this->loadEditable($this->id($id));
        $data = $this->validateLifeEvent($request);

        $eventId = $this->call(fn () => LifeEvent::create((int) $memorial['id'], $data, (int) $user['id']));
        Audit::log('life.create', 'life_event', $eventId, ['memorial_id' => (int) $memorial['id']]);

        return Api::ok(['id' => $eventId], 201);
    }

    /** POST /api/v1/manage/memorials/{id}/life-events/{eventId}/edit */
    public function updateLifeEvent(Request $request, string $id, string $eventId): Response
    {
        $memorial = $this->loadEditable($this->id($id));
        $event = $this->loadLifeEvent($this->id($eventId), (int) $memorial['id']);
        $data = $this->validateLifeEvent($request);

        $this->call(fn () => LifeEvent::update((int) $event['id'], $data));
        Audit::log('life.update', 'life_event', (int) $event['id'], ['memorial_id' => (int) $memorial['id']]);

        return Api::ok(['ok' => true]);
    }

    /** POST /api/v1/manage/memorials/{id}/life-events/{eventId}/delete */
    public function deleteLifeEvent(Request $request, string $id, string $eventId): Response
    {
        $memorial = $this->loadEditable($this->id($id));
        $event = $this->loadLifeEvent($this->id($eventId), (int) $memorial['id']);

        $this->call(fn () => LifeEvent::delete((int) $event['id']));
        Audit::log('life.delete', 'life_event', (int) $event['id'], [
            'memorial_id' => (int) $memorial['id'],
            'title' => $event['title'],
        ]);

        return Api::ok(['ok' => true]);
    }

    // ---- 纪念文章（复用 Article model）----

    /** GET /api/v1/manage/memorials/{id}/articles */
    public function articles(Request $request, string $id): Response
    {
        $memorial = $this->loadEditable($this->id($id));
        $items = array_map(static fn (array $a): array => Presenter::articleListItem($a), Article::forMemorial((int) $memorial['id']));
        return Api::ok(['items' => $items]);
    }

    /** POST /api/v1/manage/memorials/{id}/articles */
    public function createArticle(Request $request, string $id): Response
    {
        $user = $this->user();
        $memorial = $this->loadEditable($this->id($id));
        [$data, $action] = $this->validateArticle($request);
        $status = $action === 'publish' ? $this->publishStatus() : 'draft';
        $data['status'] = $status;

        $articleId = $this->call(fn () => Article::create((int) $memorial['id'], $data, (int) $user['id']));
        Audit::log('article.create', 'article', $articleId, [
            'memorial_id' => (int) $memorial['id'],
            'status' => $status,
        ]);

        return Api::ok(['id' => $articleId, 'status' => $status], 201);
    }

    /** POST /api/v1/manage/memorials/{id}/articles/{articleId}/edit */
    public function updateArticle(Request $request, string $id, string $articleId): Response
    {
        $memorial = $this->loadEditable($this->id($id));
        $article = $this->loadArticle($this->id($articleId), (int) $memorial['id']);
        [$data, $action] = $this->validateArticle($request);
        $status = $action === 'publish' ? $this->publishStatus() : 'draft';
        $data['status'] = $status;

        $this->call(fn () => Article::update((int) $article['id'], $data));
        Audit::log('article.update', 'article', (int) $article['id'], [
            'memorial_id' => (int) $memorial['id'],
            'from' => $article['status'],
            'to' => $status,
        ]);

        return Api::ok(['ok' => true, 'status' => $status]);
    }

    /** POST /api/v1/manage/memorials/{id}/articles/{articleId}/delete */
    public function deleteArticle(Request $request, string $id, string $articleId): Response
    {
        $memorial = $this->loadEditable($this->id($id));
        $article = $this->loadArticle($this->id($articleId), (int) $memorial['id']);

        $this->call(fn () => Article::delete((int) $article['id']));
        Audit::log('article.delete', 'article', (int) $article['id'], [
            'memorial_id' => (int) $memorial['id'],
            'title' => $article['title'],
        ]);

        return Api::ok(['ok' => true]);
    }

    // ---- 校验（与 Web 端 ContentController 同口径）----

    /** @return array<string,string> */
    private function validateLifeEvent(Request $request): array
    {
        $data = [
            'event_date' => Input::string($request, 'event_date'),
            'year_label' => Input::string($request, 'year_label'),
            'title' => Input::string($request, 'title'),
            'description' => Input::string($request, 'description'),
            'location' => Input::string($request, 'location'),
            'sort_order' => Input::string($request, 'sort_order', '0'),
        ];

        $errors = [];
        if ($data['event_date'] !== '') {
            $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $data['event_date']);
            if (!$dt || $dt->format('Y-m-d') !== $data['event_date']) {
                $errors['event_date'] = '日期格式应为 YYYY-MM-DD';
            }
        }
        if (mb_strlen($data['year_label']) > 40) {
            $errors['year_label'] = '年份说明过长（40 字以内）';
        }
        if ($data['title'] === '') {
            $errors['title'] = '请填写事件标题';
        } elseif (mb_strlen($data['title']) > 190) {
            $errors['title'] = '标题过长（190 字以内）';
        }
        if (mb_strlen($data['description']) > 5000) {
            $errors['description'] = '事件叙述过长（5000 字以内）';
        }
        if (mb_strlen($data['location']) > 190) {
            $errors['location'] = '地点过长（190 字以内）';
        }

        if ($errors !== []) {
            throw ApiException::validation('生平事件不完整', $errors);
        }
        return $data;
    }

    /**
     * @return array{0: array<string,string>, 1: string}
     */
    private function validateArticle(Request $request): array
    {
        $action = Input::string($request, 'action', 'draft');
        if (!in_array($action, ['draft', 'publish'], true)) {
            $action = 'draft';
        }

        $data = [
            'title' => Input::string($request, 'title'),
            'author_name' => Input::string($request, 'author_name'),
            'content' => Input::string($request, 'content'),
        ];

        $errors = [];
        if ($data['title'] === '') {
            $errors['title'] = '请填写文章标题';
        } elseif (mb_strlen($data['title']) > 190) {
            $errors['title'] = '标题过长（190 字以内）';
        }
        if (mb_strlen($data['author_name']) > 80) {
            $errors['author_name'] = '作者署名过长（80 字以内）';
        }
        if (mb_strlen($data['content']) < 20) {
            $errors['content'] = '正文至少 20 字';
        } elseif (mb_strlen($data['content']) > 50000) {
            $errors['content'] = '正文过长（50000 字以内）';
        }

        if ($errors !== []) {
            throw ApiException::validation('文章不完整', $errors);
        }
        return [$data, $action];
    }

    private function publishStatus(): string
    {
        return ((bool) \config('moderation.article_review', false) && !Auth::isAdmin()) ? 'pending' : 'published';
    }

    private function id(string $value): int
    {
        $id = (int) $value;
        if ($id <= 0) {
            throw ApiException::validation('编号无效');
        }
        return $id;
    }
}
