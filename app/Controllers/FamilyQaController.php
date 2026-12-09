<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\FamilyQaService;
use App\Services\FamilyService;

final class FamilyQaController
{
    public function index(Request $request, string $id): Response
    {
        $familyId = (int) $id;
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], Auth::user())) {
            throw new HttpException(404, '家族不存在');
        }
        $question = trim((string) ($request->query['q'] ?? ''));
        $result = $question !== '' ? FamilyQaService::ask(Auth::user(), $familyId, $question) : null;

        return View::render('family/qa', [
            'title' => 'AI 家族史问答 · ' . $family['name'],
            'noindex' => true,
            'family' => $family,
            'question' => $question,
            'result' => $result,
            'error' => null,
        ]);
    }

    public function ask(Request $request, string $id): Response
    {
        Csrf::verify($request);
        $familyId = (int) $id;
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], Auth::user())) {
            throw new HttpException(404, '家族不存在');
        }
        $question = trim((string) $request->input('question', ''));
        try {
            $result = FamilyQaService::ask(Auth::user(), $familyId, $question);
            return View::render('family/qa', [
                'title' => 'AI 家族史问答 · ' . $family['name'],
                'noindex' => true,
                'family' => $family,
                'question' => $question,
                'result' => $result,
                'error' => null,
            ]);
        } catch (HttpException $e) {
            return View::render('family/qa', [
                'title' => 'AI 家族史问答 · ' . $family['name'],
                'noindex' => true,
                'family' => $family,
                'question' => $question,
                'result' => null,
                'error' => $e->getMessage(),
            ], 'layout', $e->getStatusCode());
        }
    }
}
