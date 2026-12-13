<?php
declare(strict_types=1);

namespace App\Api\Controllers;

use App\Api\Api;
use App\Api\ApiException;
use App\Api\Input;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Models\Memorial;
use App\Models\Message;
use App\Services\AnniversaryReminderService;
use App\Services\FamilySearchService;
use App\Services\GenealogyService;
use App\Services\HeirloomService;
use App\Services\KinshipService;
use App\Services\MigrationMapService;
use App\Services\TimeCapsuleService;
use App\Services\VoiceNoteService;

/**
 * v2.2.0 / v2.3.0 增强能力统一 REST API（供微信小程序与移动端复用 Service + Policy）。
 */
final class EnhancementsV2Controller extends BaseController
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

    /** 未来 N 天农历/公历纪念日与传统祭扫节气提醒。 */
    public function upcomingAnniversaries(Request $request): Response
    {
        $user = Auth::user();
        if ($user === null) {
            throw ApiException::unauthorized('请先登录');
        }
        $days = max(1, min(90, (int) ($request->query['days'] ?? 30)));
        $items = AnniversaryReminderService::upcomingForUser((int) $user['id'], $days);
        return Api::ok(['days' => $days, 'items' => $items]);
    }

    /** 家族亲属称谓推算与世系层级。 */
    public function kinship(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $user = Auth::user();
        $data = $this->call(static function () use ($user, $familyId, $request): array {
            $tree = GenealogyService::tree($user, $familyId, $request->int('center'), $request->int('depth', 3));
            $focusId = $request->int('focus', $request->int('center'));
            if ($focusId <= 0 && !empty($tree['persons'])) {
                $focusId = (int) $tree['persons'][0]['id'];
            }
            return [
                'focus_id' => $focusId,
                'persons' => $tree['persons'],
                'kinship' => KinshipService::computeFromFocus($focusId, $tree['persons'], $tree['relations']),
            ];
        });
        return Api::ok($data);
    }

    /** 家族记忆统一全文检索。 */
    public function search(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $user = Auth::user();
        $res = $this->call(static fn (): array => FamilySearchService::search($user, $familyId, [
            'q' => (string) ($request->query['q'] ?? ''),
            'scope' => (string) ($request->query['scope'] ?? 'all'),
            'location' => (string) ($request->query['location'] ?? ''),
            'year_from' => (int) ($request->query['year_from'] ?? 0),
            'year_to' => (int) ($request->query['year_to'] ?? 0),
            'person_id' => (int) ($request->query['person_id'] ?? 0),
        ]));
        return Api::ok([
            'total' => $res['total'],
            'filters' => $res['filters'],
            'persons' => $res['persons'],
            'archives' => $res['archives'],
            'events' => $res['events'],
            'oral' => $res['oral'],
            'heirlooms' => $res['heirlooms'],
        ]);
    }

    /** 家族迁徙足迹节点与路线。 */
    public function migrationMap(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $map = $this->call(static fn (): array => MigrationMapService::build(Auth::user(), $familyId));
        return Api::ok([
            'nodes' => $map['nodes'],
            'routes' => $map['routes'],
        ]);
    }

    /** 传家宝器物馆列表与新增。 */
    public function heirlooms(Request $request, string $id): Response
    {
        $items = $this->call(static fn (): array => HeirloomService::listForFamily(Auth::user(), (int) $id));
        return Api::ok(['items' => $items]);
    }

    public function createHeirloom(Request $request, string $id): Response
    {
        $body = Input::all($request);
        $hid = $this->call(static fn (): int => HeirloomService::create(Auth::user(), (int) $id, $body));
        return Api::ok(['id' => $hid], 201);
    }

    /** 时间胶囊列表（未到期隐藏正文）与封存。 */
    public function capsules(Request $request, string $id): Response
    {
        $items = $this->call(static fn (): array => TimeCapsuleService::listForFamily(Auth::user(), (int) $id));
        return Api::ok(['items' => $items]);
    }

    public function createCapsule(Request $request, string $id): Response
    {
        $body = Input::all($request);
        $cid = $this->call(static fn (): int => TimeCapsuleService::create(Auth::user(), (int) $id, $body));
        return Api::ok(['id' => $cid], 201);
    }

    /** 档案语音附注列表与新增（兼容小程序 wx.uploadFile multipart 与纯 JSON）。 */
    public function voiceNotes(Request $request, string $id): Response
    {
        $items = $this->call(static fn (): array => VoiceNoteService::listForArchive(Auth::user(), (int) $id));
        return Api::ok(['items' => $items]);
    }

    public function createVoiceNote(Request $request, string $id): Response
    {
        $audioFile = $request->files['audio'] ?? null;
        if (is_array($audioFile) && (int) ($audioFile['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $payload = $request->post;
        } else {
            $payload = Input::all($request);
            $audioFile = null;
        }
        $created = $this->call(static fn (): array => VoiceNoteService::create(Auth::user(), (int) $id, $payload, $audioFile));
        return Api::ok($created, 201);
    }

    /** 纪念馆私密家书（仅当前作者可见自己写的，馆主/协作者可见全部收到的私密家书）。 */
    public function privateLetters(Request $request, string $slug): Response
    {
        $memorial = Memorial::findBySlug($slug);
        $user = Auth::user();
        if ($memorial === null || $user === null || !Policy::canView($memorial, $user)) {
            throw ApiException::notFound('纪念馆不存在');
        }
        $isMod = Policy::canModerate($memorial, $user);
        $letters = Message::privateForViewer((int) $memorial['id'], (int) $user['id'], $isMod);
        return Api::ok(['items' => $letters]);
    }

    public function createPrivateLetter(Request $request, string $slug): Response
    {
        $memorial = Memorial::findBySlug($slug);
        $user = Auth::user();
        if ($memorial === null || $user === null || !Policy::canView($memorial, $user)) {
            throw ApiException::notFound('纪念馆不存在');
        }
        $body = Input::all($request);
        $content = trim((string) ($body['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 2000) {
            throw ApiException::validation('请填写私密家书正文（2000 字以内）');
        }
        $authorName = mb_substr(trim((string) ($body['author_name'] ?? ($user['display_name'] ?? '家人'))), 0, 40) ?: '家人';

        $msgId = Message::create(
            (int) $memorial['id'],
            (int) $user['id'],
            $authorName,
            $content,
            hash('sha256', $request->ip()),
            'visible',
            'private'
        );
        Audit::log('api.message.private_create', 'memorial', (int) $memorial['id'], ['message_id' => $msgId], (int) $user['id']);
        return Api::ok(['id' => $msgId, 'visibility' => 'private'], 201);
    }

    /** 微信订阅消息授权额度登记。 */
    public function grantWechatSubscribe(Request $request): Response
    {
        $user = Auth::user();
        if ($user === null) {
            throw ApiException::unauthorized('请先登录');
        }
        $scene = Input::string($request, 'scene', 'anniversary');
        $tpl = Input::string($request, 'template_id', '');
        $delta = max(1, min(10, (int) Input::get($request, 'delta', 1)));
        $quota = \App\Services\WechatSubscribeService::grantQuota(
            (int) $user['id'],
            $scene,
            $tpl !== '' ? $tpl : null,
            $delta
        );
        return Api::ok(['remaining_quota' => $quota, 'scene' => $scene]);
    }

    /** 个人日历订阅列表与创建。 */
    public function calendarSubscriptions(Request $request): Response
    {
        $user = Auth::user();
        if ($user === null) {
            throw ApiException::unauthorized('请先登录');
        }
        return Api::ok([
            'items' => \App\Services\CalendarSubscriptionService::listForUser((int) $user['id']),
        ]);
    }

    public function createCalendarSubscription(Request $request): Response
    {
        $user = Auth::user();
        if ($user === null) {
            throw ApiException::unauthorized('请先登录');
        }
        $familyRaw = Input::get($request, 'family_id');
        $familyId = is_numeric($familyRaw) && (int) $familyRaw > 0 ? (int) $familyRaw : null;
        $label = Input::string($request, 'label', '');
        $created = $this->call(static fn (): array => \App\Services\CalendarSubscriptionService::create((int) $user['id'], $familyId, $label));
        return Api::ok($created + [
            'feed_url' => url('/calendar/feed/' . $created['token'] . '.ics'),
        ], 201);
    }

    public function revokeCalendarSubscription(Request $request, string $id): Response
    {
        $user = Auth::user();
        if ($user === null) {
            throw ApiException::unauthorized('请先登录');
        }
        $this->call(static function () use ($user, $id): void {
            \App\Services\CalendarSubscriptionService::revoke((int) $user['id'], (int) $id);
        });
        return Api::ok(['ok' => true]);
    }

    /** 基于已审核家族档案的 AI 家族问答（严格溯源 RAG）。 */
    public function qa(Request $request, string $id): Response
    {
        $user = Auth::user();
        $question = Input::string($request, 'question');
        $res = $this->call(static fn (): array => \App\Services\FamilyQaService::ask($user, (int) $id, $question));
        return Api::ok($res);
    }
}
