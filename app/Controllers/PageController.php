<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Storage;
use App\Core\View;
use App\Models\ServiceRequest;
use App\Models\AiService;

final class PageController
{
    public function about(Request $request): Response
    {
        return View::render('pages/about', [
            'title' => '关于我们',
            'metaDescription' => '了解云叙台的克制原则、逝者身份核验流程、免费基础纪念与投诉举报处理机制。',
        ])->publicCache(300, 600);
    }

    public function logo(Request $request): Response
    {
        $relative = trim((string) config('site.logo_path', ''));
        if ($relative === '') {
            return new Response('', 404);
        }
        $absolute = Storage::absolute($relative);
        if ($absolute === null) {
            return new Response('', 404);
        }
        $mime = trim((string) config('site.logo_mime', ''));
        if ($mime === '' || !str_starts_with($mime, 'image/')) {
            $mime = 'image/png';
        }

        return Response::file($absolute, $mime, 200, [
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'public, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function privacy(Request $request): Response
    {
        return View::render('pages/privacy', [
            'title' => '隐私与数据保护',
            'metaDescription' => '云叙台隐私与数据保护说明：信息收集边界、私密馆服务端鉴权、逝者与在世亲友权益及数据导出删除机制。',
        ])->publicCache(300, 600);
    }

    public function terms(Request $request): Response
    {
        return View::render('pages/terms', [
            'title' => '服务条款',
            'metaDescription' => '云叙台服务条款：账号规范、逝者身份声明、禁止为在世者建馆祭奠、收费透明原则及停止运营时的数据导出承诺。',
        ])->publicCache(300, 600);
    }

    public function services(Request $request): Response
    {
        $user = Auth::user();
        return View::render('pages/services', [
            'title' => '长期纪念服务',
            'metaDescription' => '云叙台长期纪念与数字整理服务：老照片修复、纪念视频、生平文章整理、家族数字档案与 AI 自助工作室，明码标价、不卖虚拟祭品。',
            'old' => [],
            'errors' => [],
            'aiServices' => AiService::all(true),
            'myRequests' => $user !== null ? ServiceRequest::forUser((int) $user['id']) : [],
            'deliveryStages' => ServiceRequest::DELIVERY_STAGES,
        ]);
    }

    public function confirmServiceRequest(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        if ($user === null) {
            return Response::redirect('/login');
        }
        $reqId = (int) $id;
        if (ServiceRequest::confirmByUser($reqId, (int) $user['id'])) {
            Audit::log('service_request.customer_confirm', 'service_request', $reqId, [], (int) $user['id']);
            Flash::success('已确认当前报价/样稿进度，我们将按约定继续为您跟进交付。');
        } else {
            Flash::error('当前服务预约暂无待确认的报价或样稿。');
        }
        return Response::redirect('/services#my-service-requests');
    }

    public function submitService(Request $request): Response
    {
        Csrf::verify($request);

        $data = [
            'name' => trim((string) $request->input('name', '')),
            'contact' => trim((string) $request->input('contact', '')),
            'service_type' => (string) $request->input('service_type', ''),
            'message' => trim((string) $request->input('message', '')),
        ];

        $errors = [];
        if ($data['name'] === '' || mb_strlen($data['name']) > 80) {
            $errors['name'] = '请填写称呼（80 字以内）';
        }
        if (mb_strlen($data['contact']) < 5 || mb_strlen($data['contact']) > 190) {
            $errors['contact'] = '请填写有效的联系方式';
        }
        if (!in_array($data['service_type'], ['photo_restore', 'memorial_video', 'life_archive', 'family_archive', 'institution', 'other'], true)) {
            $errors['service_type'] = '请选择服务类型';
        }
        if (mb_strlen($data['message']) > 2000) {
            $errors['message'] = '说明不能超过 2000 字';
        }
        if (trim((string) $request->input('website', '')) !== '') {
            $errors['form'] = '提交失败，请重试';
        }
        if (!RateLimiter::hit(\App\Core\RateLimitKeys::make('service', $request->ip()), 5, 3600)) {
            $errors['form'] = '提交过于频繁，请稍后再试';
        }

        if ($errors !== []) {
            $user = Auth::user();
            return View::render('pages/services', [
                'title' => '长期纪念服务',
                'old' => $data,
                'errors' => $errors,
                'aiServices' => AiService::all(true),
                'myRequests' => $user !== null ? ServiceRequest::forUser((int) $user['id']) : [],
                'deliveryStages' => ServiceRequest::DELIVERY_STAGES,
            ], 'layout', 422);
        }

        $user = Auth::user();
        $id = ServiceRequest::create(
            $user['id'] ?? null,
            null,
            $data['name'],
            $data['contact'],
            $data['service_type'],
            $data['message']
        );
        Audit::log('service_request.create', 'service_request', $id, ['type' => $data['service_type']]);
        Flash::success('咨询已提交。我们会在工作日与你联系，不会自动扣费。');
        return Response::redirect('/services');
    }
}
