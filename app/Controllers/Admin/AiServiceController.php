<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Core\View;
use App\Models\AiJob;
use App\Models\AiService;
use App\Services\Ai\ProcessingException;
use App\Services\Ai\ProviderNetworkPolicy;

final class AiServiceController
{
    public function index(Request $request): Response
    {
        $this->guard();

        return View::render('admin/ai-services', [
            'title' => 'AI 服务与价格',
            'noindex' => true,
            'active' => 'ai-services',
            'services' => AiService::all(),
            'jobsTotal' => AiJob::count(),
            'jobsFailed' => AiJob::count('failed'),
        ]);
    }

    /**
     * POST /admin/ai-settings/models — 用已存/生效的 Key 拉取 {base_url}/models。
     * Key 只在服务端使用，不回传浏览器。失败返回 JSON {message}。
     */
    public function models(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $post = $request->post;
        $domain = ($post['domain'] ?? '') === 'video' ? 'video' : '';
        $storedBase = $domain === 'video'
            ? (string) (config('ai.video.base_url', '') ?: config('ai.base_url', ''))
            : (string) config('ai.base_url', '');
        $rawBase = trim((string) ($post['base_url'] ?? ''));
        $baseUrl = $rawBase !== '' ? rtrim($rawBase, '/') : rtrim($storedBase, '/');
        if ($baseUrl === '') {
            $baseUrl = 'https://api.openai.com/v1';
        }
        if (filter_var($baseUrl, FILTER_VALIDATE_URL) === false || !preg_match('#^https?://#i', $baseUrl)) {
            return Response::json(['message' => 'API 基础地址无效，请先填写合法 URL'], 422);
        }

        $storedKey = $domain === 'video'
            ? (string) (config('ai.video.api_key', '') ?: config('ai.api_key', ''))
            : (string) config('ai.api_key', '');
        $key = trim((string) ($post['api_key'] ?? ''));
        if ($key === '') {
            $key = trim($storedKey);
        }
        if ($key === '') {
            return Response::json(['message' => '尚未配置 API Key（或本次表单中填写后未保存）。可先在下方填写 Key 并保存，或直接重试。'], 422);
        }

        // v2.1.6：管理员填写的 base_url 同样不可信。统一出站策略完成 DNS/IP 校验并固定目标 IP，
        // 避免通过管理端接口探测内网，同时防止 API Key 被发送到非预期地址。
        try {
            $response = ProviderNetworkPolicy::get(
                $baseUrl . '/models',
                ['Authorization: Bearer ' . $key]
            );
            $raw = $response['body'];
            if ($response['status'] < 200 || $response['status'] >= 300) {
                return Response::json(['message' => 'Provider 返回异常状态（' . $response['status'] . '）'], 502);
            }
        } catch (ProcessingException $e) {
            return Response::json(['message' => 'Provider 地址或响应不符合安全策略（' . $e->category . '）'], 422);
        }

        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return Response::json(['message' => '服务返回的数据不是 JSON，请确认这是 OpenAI 兼容 API'], 502);
        }
        if (isset($payload['error'])) {
            $message = (string) ($payload['error']['message'] ?? $payload['error']['code'] ?? '接口返回错误');
            return Response::json(['message' => '接口返回错误：' . $message], 502);
        }

        $models = [];
        $data = $payload['data'] ?? $payload['models'] ?? [];
        if (is_array($data)) {
            foreach ($data as $item) {
                if (is_array($item) && isset($item['id']) && is_string($item['id']) && $item['id'] !== '') {
                    $models[] = ['id' => $item['id'], 'owned_by' => $item['owned_by'] ?? null];
                } elseif (is_string($item) && $item !== '') {
                    $models[] = ['id' => $item, 'owned_by' => null];
                }
            }
        }
        usort($models, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']));
        if ($models === []) {
            return Response::json(['message' => '接口未返回任何模型 ID（列表为空）'], 502);
        }

        return Response::json(['models' => $models]);
    }

    /**
     * GET /admin/ai-settings — AI 大模型设置（provider/密钥/模型/执行方式）。
     * console 键值存 platform_settings，覆盖 .env 默认。
     */
    public function settings(Request $request): Response
    {
        $this->guard();

        return View::render('admin/ai-settings', array_merge($this->settingsViewData(), [
            'old' => [],
            'errors' => [],
        ]));
    }

    public function saveSettings(Request $request): Response
    {
        Csrf::verify($request);
        $this->guard();

        $post = $request->post;
        $apiKey = trim((string) ($post['api_key'] ?? ''));
        $hadKey = trim((string) Settings::get('ai.api_key', config('ai.api_key', ''))) !== '';
        $clearKey = (bool) ($post['clear_key'] ?? false);

        $errors = [];
        $provider = (string) ($post['provider'] ?? 'demo');
        if (!in_array($provider, ['demo', 'openai'], true)) {
            $errors['provider'] = '运行模式只能是 demo 或 openai';
        }
        $baseUrl = rtrim(trim((string) ($post['base_url'] ?? '')), '/');
        if ($baseUrl !== '' && filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
            $errors['base_url'] = '基础地址必须是合法 URL（如 https://api.openai.com/v1）';
        }
        if ($provider === 'openai' && $apiKey === '' && !$hadKey && !$clearKey) {
            $errors['api_key'] = 'openai 模式需要 API Key';
        }
        $textModel = trim((string) ($post['text_model'] ?? ''));
        $imageModel = trim((string) ($post['image_model'] ?? ''));
        if ($provider === 'openai') {
            if ($textModel === '') {
                $errors['text_model'] = 'openai 模式需要文本模型名（如 gpt-4.1-mini）';
            }
            if ($imageModel === '') {
                $errors['image_model'] = 'openai 模式需要图像模型名（如 gpt-image-1）';
            }
        }
        if (mb_strlen($textModel) > 80) {
            $errors['text_model'] = '文本模型名不能超过 80 字符';
        }
        if (mb_strlen($imageModel) > 80) {
            $errors['image_model'] = '图像模型名不能超过 80 字符';
        }
        $timeout = (int) ($post['timeout'] ?? 120);
        if ($timeout < 10 || $timeout > 600) {
            $errors['timeout'] = '接口超时需在 10–600 秒之间';
        }
        $dailyLimit = (int) ($post['daily_limit'] ?? 10);
        if ($dailyLimit < 1 || $dailyLimit > 100) {
            $errors['daily_limit'] = '每人每日任务上限需在 1–100 之间';
        }
        $enabled = (bool) ($post['enabled'] ?? false);
        $sync = (bool) ($post['sync'] ?? true);
        $charging = (bool) ($post['charging'] ?? false);

        // —— 视频独立组（双凭证：主组服务文本+图像，视频可单独一套，留空=回退主组）——
        $videoClear = (bool) ($post['clear_video'] ?? false);
        $videoProvider = trim((string) ($post['video_provider'] ?? ''));
        $videoModel = trim((string) ($post['video_model'] ?? ''));
        if ($videoProvider !== '' && !in_array($videoProvider, ['demo', 'openai'], true)) {
            $errors['video_provider'] = '视频组运行模式只能是「跟随主组」/ demo / openai';
        }
        $videoBaseUrl = rtrim(trim((string) ($post['video_base_url'] ?? '')), '/');
        if ($videoBaseUrl !== '' && filter_var($videoBaseUrl, FILTER_VALIDATE_URL) === false) {
            $errors['video_base_url'] = '视频独立地址必须是合法 URL';
        }
        $videoApiKey = trim((string) ($post['video_api_key'] ?? ''));
        if (mb_strlen($videoApiKey) > 191) {
            $errors['video_api_key'] = '视频 API Key 过长';
        }
        // 仅当用户显式配置了视频组字段时，才要求三件套齐备（否则继承主组，调用时再校验）。
        if (!$videoClear && $videoProvider === 'openai') {
            if ($videoModel === '' && (string) config('ai.video_model', '') === '') {
                $errors['video_model'] = '视频组 openai 模式需要一个模型名';
            }
            if ($videoBaseUrl === '' && ((string) config('ai.video.base_url', '') === '' && (string) config('ai.base_url', '') === '')) {
                $errors['video_base_url'] = '视频组 openai 模式需要一个基础地址';
            }
            if ($videoApiKey === '' && (trim((string) Settings::get('ai.video.api_key', config('ai.api_key', ''))) === '' && trim((string) config('ai.api_key', '')) === '')) {
                $errors['video_api_key'] = '视频组 openai 模式需要一个 API Key';
            }
        }
        if ($videoClear) {
            // 清空动作：四键全部回退主组/环境，后续非空值可重新写入。
            if ($videoProvider !== '' || $videoBaseUrl !== '' || $videoModel !== '') {
                $errors['video_provider'] = '已勾选「清空视频组」，请去掉其他新填值再提交';
            }
        }
        if (!$videoClear && mb_strlen($videoModel) > 80) {
            $errors['video_model'] = '视频模型名不能超过 80 字符';
        }

        if ($errors !== []) {
            return View::render('admin/ai-settings', array_merge($this->settingsViewData(), [
                'errors' => $errors,
                'old' => $post,
            ]), 'layout', 422);
        }

        Settings::set('ai.enabled', $enabled ? '1' : '0');
        Settings::set('ai.provider', $provider);
        if ($baseUrl !== '') {
            Settings::set('ai.base_url', $baseUrl);
        }
        Settings::set('ai.text_model', $textModel !== '' ? $textModel : (string) config('ai.text_model'));
        Settings::set('ai.image_model', $imageModel !== '' ? $imageModel : (string) config('ai.image_model'));
        Settings::set('ai.timeout', (string) $timeout);
        Settings::set('ai.daily_limit', (string) $dailyLimit);
        Settings::set('ai.sync', $sync ? '1' : '0');
        Settings::set('ai.charging', $charging ? '1' : '0');
        if ($clearKey) {
            Settings::set('ai.api_key', null);
        } elseif ($apiKey !== '') {
            Settings::set('ai.api_key', $apiKey);
        }

        if ($videoClear) {
            Settings::set('ai.video.provider', null);
            Settings::set('ai.video.base_url', null);
            Settings::set('ai.video.api_key', null);
            Settings::set('ai.video.model', null);
        } else {
            if ($videoProvider !== '') {
                Settings::set('ai.video.provider', $videoProvider);
            }
            if ($videoBaseUrl !== '') {
                Settings::set('ai.video.base_url', $videoBaseUrl);
            }
            if ($videoApiKey !== '') {
                Settings::set('ai.video.api_key', $videoApiKey);
            }
            if ($videoModel !== '') {
                Settings::set('ai.video.model', $videoModel);
            }
        }

        // —— OCR / 语音转写独立组：可配置为任意兼容 HTTP Provider ——
        $processingChanged = false;
        foreach (['ocr', 'asr'] as $kind) {
            $enabled = (bool) ($post[$kind . '_enabled'] ?? false);
            $baseUrl = rtrim(trim((string) ($post[$kind . '_base_url'] ?? '')), '/');
            $apiKey = trim((string) ($post[$kind . '_api_key'] ?? ''));
            $model = trim((string) ($post[$kind . '_model'] ?? ''));
            $provider = trim((string) ($post[$kind . '_provider'] ?? ''));
            $clear = (bool) ($post[$kind . '_clear_key'] ?? false);
            if ($enabled && $baseUrl !== '' && filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
                $errors[$kind . '_base_url'] = 'Provider 地址必须是合法 URL';
            }
            if (mb_strlen($model) > 80) {
                $errors[$kind . '_model'] = '模型名不能超过 80 字符';
            }
            if ($enabled && $clear) {
                $errors[$kind . '_base_url'] = '启用状态下不能同时清空密钥';
            }
        }
        if ($errors !== []) {
            return View::render('admin/ai-settings', array_merge($this->settingsViewData(), [
                'errors' => $errors,
                'old' => $post,
            ]), 'layout', 422);
        }
        foreach (['ocr', 'asr'] as $kind) {
            Settings::set('ai.' . $kind . '.enabled', (bool) ($post[$kind . '_enabled'] ?? false) ? '1' : '0');
            Settings::set('ai.' . $kind . '.provider', trim((string) ($post[$kind . '_provider'] ?? '')) ?: 'custom');
            $baseUrl = rtrim(trim((string) ($post[$kind . '_base_url'] ?? '')), '/');
            if ($baseUrl !== '') {
                Settings::set('ai.' . $kind . '.base_url', $baseUrl);
            }
            $model = trim((string) ($post[$kind . '_model'] ?? ''));
            if ($model !== '') {
                Settings::set('ai.' . $kind . '.model', $model);
            }
            if ((bool) ($post[$kind . '_clear_key'] ?? false)) {
                Settings::set('ai.' . $kind . '.api_key', null);
                $processingChanged = true;
            } elseif (trim((string) ($post[$kind . '_api_key'] ?? '')) !== '') {
                Settings::set('ai.' . $kind . '.api_key', trim((string) $post[$kind . '_api_key']));
                $processingChanged = true;
            }
        }

        Audit::log('admin.ai_settings_updated', 'platform_settings', null, [
            'provider' => $provider,
            'enabled' => $enabled,
            'sync' => $sync,
            'charging' => $charging,
            'daily_limit' => $dailyLimit,
            'api_key_changed' => $apiKey !== '' || $clearKey,
            'processing_group_changed' => $processingChanged,
            'video_group_changed' => $videoClear
                || $apiKey !== ''
                || $videoProvider !== ''
                || $videoBaseUrl !== ''
                || $videoModel !== '',
        ]);

        Flash::success('AI 设置已保存并即时生效。密钥仅服务端存储，不会出现在页面与审计日志。');
        return Response::redirect('/admin/ai-settings');
    }

    /**
     * @return array<string,mixed> 设置页视图数据
     */
    private function settingsViewData(): array
    {
        $videoKeyRaw = trim((string) (config('ai.video.api_key', '') ?: config('ai.api_key', '')));
        return [
            'title' => 'AI 大模型设置',
            'noindex' => true,
            'active' => 'ai-settings',
            'cfg' => [
                'enabled' => (bool) config('ai.enabled', false),
                'charging' => (bool) config('ai.charging', false),
                'provider' => (string) config('ai.provider', 'demo'),
                'base_url' => (string) config('ai.base_url', ''),
                'text_model' => (string) config('ai.text_model', ''),
                'image_model' => (string) config('ai.image_model', ''),
                'video_model' => (string) config('ai.video_model', ''),
                'timeout' => (int) config('ai.timeout', 120),
                'daily_limit' => (int) config('ai.daily_limit', 10),
                'sync' => (bool) config('ai.sync', true),
                'api_key_set' => trim((string) config('ai.api_key', '')) !== '',
                'api_key_tail' => mb_substr(trim((string) config('ai.api_key', '')), -4),
                'api_key_from' => Settings::get('ai.api_key') !== null ? '设置' : '环境变量',
                // 视频独立组（生效值），空=继承主组
                'video_provider' => (string) (config('ai.video.provider', '') ?: config('ai.provider', 'demo')),
                'video_provider_custom' => (string) config('ai.video.provider', ''),
                'video_base_url' => (string) config('ai.video.base_url', ''),
                'video_base_url_effective' => (string) (config('ai.video.base_url', '') ?: config('ai.base_url', '')),
                'video_model' => (string) config('ai.video.model', ''),
                'video_model_effective' => (string) (config('ai.video.model', '') ?: config('ai.video_model', '')),
                'video_key_set' => trim((string) config('ai.video.api_key', '')) !== '' || trim((string) config('ai.api_key', '')) !== '',
                'video_key_tail' => $videoKeyRaw !== '' ? mb_substr($videoKeyRaw, -4) : '',
                'video_key_from' => Settings::get('ai.video.api_key') !== null ? '设置·视频' : (Settings::get('ai.api_key') !== null ? '主组' : '环境变量'),
                'ocr_enabled' => (bool) config('ai.ocr.enabled', false),
                'ocr_provider' => (string) config('ai.ocr.provider', 'custom'),
                'ocr_base_url' => (string) config('ai.ocr.base_url', ''),
                'ocr_model' => (string) config('ai.ocr.model', ''),
                'ocr_key_set' => trim((string) config('ai.ocr.api_key', '')) !== '',
                'ocr_key_tail' => mb_substr(trim((string) config('ai.ocr.api_key', '')), -4),
                'asr_enabled' => (bool) config('ai.asr.enabled', false),
                'asr_provider' => (string) config('ai.asr.provider', 'custom'),
                'asr_base_url' => (string) config('ai.asr.base_url', ''),
                'asr_model' => (string) config('ai.asr.model', ''),
                'asr_key_set' => trim((string) config('ai.asr.api_key', '')) !== '',
                'asr_key_tail' => mb_substr(trim((string) config('ai.asr.api_key', '')), -4),
            ],
            'jobsTotal' => AiJob::count(),
            'jobsFailed' => AiJob::count('failed'),
        ];
    }

    public function update(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $this->guard();
        $service = AiService::find((int) $id);
        if ($service === null) {
            throw new HttpException(404, '服务不存在');
        }

        $yuan = trim((string) $request->input('price_yuan', ''));
        $note = trim((string) $request->input('price_note', ''));
        $errors = [];
        if ($yuan === '' || !preg_match('/^\d{1,6}(\.\d{1,2})?$/', $yuan)) {
            $errors['price_yuan'] = '请填写 0–999999 元之间的金额，最多两位小数';
        }
        if (mb_strlen($note) > 190) {
            $errors['price_note'] = '价格说明不能超过 190 字';
        }

        if ($errors !== []) {
            return View::render('admin/ai-services', [
                'title' => 'AI 服务与价格',
                'noindex' => true,
                'active' => 'ai-services',
                'services' => AiService::all(),
                'jobsTotal' => AiJob::count(),
                'jobsFailed' => AiJob::count('failed'),
                'errors' => $errors,
                'editing' => $service,
                'old' => $request->post,
            ], 'layout', 422);
        }

        $cents = (int) round(((float) $yuan) * 100);
        AiService::update((int) $service['id'], [
            'price_cents' => $cents,
            'price_note' => $note,
            'enabled' => $request->bool('enabled'),
        ]);
        Audit::log('admin.ai_service_updated', 'ai_service', (int) $service['id'], [
            'slug' => (string) $service['slug'],
            'price_cents' => $cents,
            'enabled' => $request->bool('enabled'),
        ]);
        Flash::success('已更新「' . $service['name'] . '」的展示价格与开放状态。当前不接入支付，价格仅用于展示与运营记录。');
        return Response::redirect('/admin/ai-services');
    }

    private function guard(): void
    {
        if (!Auth::isAdmin()) {
            throw new HttpException(403, '无权访问');
        }
    }
}
