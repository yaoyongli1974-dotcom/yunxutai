<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\CalendarSubscriptionService;

final class CalendarController
{
    public function feed(Request $request, string $token): Response
    {
        $ics = CalendarSubscriptionService::renderIcsByToken($token);
        if ($ics === null) {
            throw new HttpException(404, '日历订阅链接无效或已撤销');
        }
        return new Response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="yunxutai-anniversaries.ics"',
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(Request $request): Response
    {
        Csrf::verify($request);
        $user = Auth::user();
        $userId = (int) ($user['id'] ?? 0);
        $familyRaw = trim((string) $request->input('family_id', ''));
        $familyId = ($familyRaw !== '' && ctype_digit($familyRaw) && (int) $familyRaw > 0) ? (int) $familyRaw : null;
        $label = trim((string) $request->input('label', ''));

        $created = CalendarSubscriptionService::create($userId, $familyId, $label);
        $feedUrl = url('/calendar/feed/' . $created['token'] . '.ics');
        $webcalUrl = preg_replace('#^https?://#i', 'webcal://', $feedUrl) ?: $feedUrl;
        Flash::success('日历订阅已生成（仅本次完整显示地址，请立即复制订阅）：' . $feedUrl . ' （WebCal：' . $webcalUrl . '）');
        return Response::redirect('/account?tab=profile#calendar-subscriptions');
    }

    public function revoke(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $userId = (int) (Auth::user()['id'] ?? 0);
        CalendarSubscriptionService::revoke($userId, (int) $id);
        Flash::success('日历订阅已撤销，旧链接即刻失效。');
        return Response::redirect('/account?tab=profile#calendar-subscriptions');
    }
}
