<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\AnniversaryReminderService;
use App\Services\WorkbenchService;

final class DashboardController
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $userId = (int) $user['id'];
        $workbench = WorkbenchService::overview($user);
        $upcomingAnniversaries = [];
        try {
            $upcomingAnniversaries = AnniversaryReminderService::upcomingForUser($userId, 45);
        } catch (\Throwable) {
            $upcomingAnniversaries = [];
        }

        return View::render('account/dashboard', [
            'title' => '个人数字记忆中心',
            'memorials' => $workbench['memorials'],
            'families' => $workbench['families'],
            'stats' => $workbench['stats'],
            'memoryItems' => $workbench['memory_items'],
            'workbenchArchives' => $workbench['archives'],
            'aiTasks' => $workbench['ai_tasks'],
            'todos' => $workbench['todos'],
            'recentNotifications' => $workbench['notifications'],
            'unreadNotifications' => (int) ($workbench['stats']['unread_notifications'] ?? 0),
            'upcomingAnniversaries' => $upcomingAnniversaries,
            'user' => $user,
        ]);
    }
}
