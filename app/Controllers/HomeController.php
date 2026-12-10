<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Models\LifeEvent;
use App\Models\Memorial;
use App\Models\Stats;

final class HomeController
{
    public function index(Request $request): Response
    {
        $memorials = Memorial::recentPublic(4);
        $heroTimeline = null;
        if ((string) config('site.home_layout', 'classic') === 'timeline') {
            foreach ($memorials as $candidate) {
                $events = $this->timelineEvents((int) $candidate['id']);
                if ($events !== []) {
                    $heroTimeline = ['memorial' => $candidate, 'events' => $events];
                    break;
                }
            }
        }

        return View::render('home', [
            'title' => '',
            'fullTitle' => '云叙台 · 网上纪念馆｜为逝去的亲人建一座纪念馆',
            'metaDescription' => '云叙台是安静的网络纪念馆：为逝去的亲人建立纪念馆，记录生平、照片与亲友留言，经身份核验后公开供亲友追思。',
            'memorials' => $memorials,
            'heroTimeline' => $heroTimeline,
            'summary' => Stats::publicSummary(),
        ])->publicCache(30, 120);
    }

    /**
     * 「时间轴」版式首屏：不只取最近的记录，而是从最早到最近均匀挑几件大事，
     * 让首屏一眼看到一生的跨度。
     *
     * @return list<array<string,mixed>>
     */
    private function timelineEvents(int $memorialId): array
    {
        $events = array_values(array_filter(
            LifeEvent::forMemorial($memorialId),
            static fn (array $event): bool => trim((string) ($event['title'] ?? '')) !== ''
        ));

        $total = count($events);
        $limit = 5;
        if ($total === 0) {
            return [];
        }
        if ($total <= $limit) {
            return $events;
        }

        $picked = [];
        for ($i = 0; $i < $limit; $i++) {
            $picked[] = $events[(int) round($i * ($total - 1) / ($limit - 1))];
        }

        return $picked;
    }

    public function memorials(Request $request): Response
    {
        $query = trim((string) ($request->query['q'] ?? ''));
        if (mb_strlen($query) > 60) {
            $query = mb_substr($query, 0, 60);
        }

        $paginator = Paginator::fromRequest($request, Memorial::publicCount($query), 12);
        $items = Memorial::publicPaginate($query, $paginator->perPage, $paginator->offset);

        $response = View::render('memorial/index', [
            'title' => $query !== '' ? '搜索：' . $query : '纪念馆',
            'metaDescription' => '浏览云叙台经身份材料核验并由馆主选择公开的网上纪念馆，查阅生平、老照片与亲友追思。',
            'memorials' => $items,
            'query' => $query,
            'paginator' => $paginator,
            'noindex' => $query !== '',
        ]);
        return $query === '' ? $response->publicCache(30, 120) : $response;
    }

    public function sitemap(Request $request): Response
    {
        $base = $this->baseUrl();
        $esc = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        // 静态公开页始终存在，保证 sitemap 不会因为尚无公开纪念馆而为空。
        $urls = '';
        foreach (['/', '/memorials', '/about', '/services', '/privacy', '/terms'] as $path) {
            $urls .= '<url><loc>' . $esc($base . $path) . '</loc></url>';
        }

        foreach (Memorial::indexable() as $memorial) {
            $urls .= '<url><loc>' . $esc($base . '/m/' . $memorial['slug']) . '</loc>'
                . '<lastmod>' . date('Y-m-d', strtotime((string) $memorial['updated_at'])) . '</lastmod>'
                . '</url>';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . $urls . '</urlset>';

        return Response::text($xml)
            ->withHeader('Content-Type', 'application/xml; charset=UTF-8')
            ->publicCache(600);
    }

    public function robots(Request $request): Response
    {
        $base = $this->baseUrl();

        $lines = [
            'User-agent: *',
            'Allow: /',
            'Disallow: /admin',
            'Disallow: /manage',
            'Disallow: /account',
            'Disallow: /dashboard',
            'Disallow: /login',
            'Disallow: /register',
            'Disallow: /forgot-password',
            'Disallow: /reset-password',
            'Disallow: /verify-email',
            'Disallow: /2fa',
            'Disallow: /invitations',
            'Disallow: /collect',
            'Disallow: /gathering',
            'Disallow: /stewardship',
            'Disallow: /report',
            'Disallow: /families',
            'Disallow: /family-events',
            'Disallow: /archives',
            'Disallow: /ai',
            'Disallow: /exhibitions',
            'Disallow: /notifications',
            'Disallow: /api/',
            'Disallow: /media/',
            '',
            'Sitemap: ' . $base . '/sitemap.xml',
            '',
        ];

        return Response::text(implode("\n", $lines))->publicCache(3600);
    }

    private function baseUrl(): string
    {
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base !== '') {
            return $base;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
}
