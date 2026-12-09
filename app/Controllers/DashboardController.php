<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\Memorial;
use App\Services\AnniversaryReminderService;
use App\Services\FamilyService;
use App\Services\NotificationService;

final class DashboardController
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $userId = (int) $user['id'];
        $memorials = Memorial::forUser($userId);
        $families = [];
        $unreadNotifications = 0;
        $upcomingAnniversaries = [];
        try {
            $families = FamilyService::forUser($user);
            $unreadNotifications = NotificationService::unreadCount($userId);
            $upcomingAnniversaries = AnniversaryReminderService::upcomingForUser($userId, 45);
        } catch (\Throwable) {
            // 2.0 表尚未初始化时不阻断纪念馆主流程。
        }

        return View::render('account/dashboard', [
            'title' => '我的空间',
            'memorials' => $memorials,
            'families' => $families,
            'unreadNotifications' => $unreadNotifications,
            'upcomingAnniversaries' => $upcomingAnniversaries,
            'user' => $user,
        ]);
    }
}
