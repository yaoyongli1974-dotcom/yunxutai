<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\ContributionService;

final class ContributionController
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        return View::render('account/contributions', [
            'title' => '我的贡献记录',
            'items' => ContributionService::forUser($user, 100),
            'noindex' => true,
        ]);
    }
}
