<?php
declare(strict_types=1);

/**
 * v3.2.0 工作台性能基准 CLI（只读/写入合成基准数据，请仅在测试库运行）。
 *
 * 用法：
 *   DB_DATABASE=jidian_test_bench php tests/performance/v320_workbench_benchmark.php
 */

define('BASE_PATH', dirname(__DIR__, 2));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Db;
use App\Services\FamilySearchService;
use App\Services\FamilyService;
use App\Services\WorkbenchService;
use App\Models\User;

$dbName = (string) config('db.database');
if (!str_starts_with($dbName, 'jidian_test')) {
    fwrite(STDERR, "拒绝在非测试库运行基准：{$dbName}\n");
    exit(1);
}

$email = 'bench-' . bin2hex(random_bytes(4)) . '@example.test';
$userId = User::create($email, 'BenchPass@123', '性能基准用户');
$owner = User::find($userId);
if (!is_array($owner)) {
    fwrite(STDERR, "无法创建基准用户\n");
    exit(1);
}

$scales = [
    'small' => 10,
    'medium' => 200,
    'large' => 1000,
];

$results = [];
foreach ($scales as $label => $n) {
    $familyId = FamilyService::create(
        $owner,
        '性能基准家族-' . $label,
        'bench-' . $label . '-' . bin2hex(random_bytes(4)),
        ['privacy' => 'private']
    );
    Db::transaction(static function () use ($familyId, $n, $userId): void {
        for ($i = 1; $i <= $n; $i++) {
            $personId = Db::insert('persons', [
                'full_name' => '基准人物' . $i,
                'gender' => 'male',
                'birth_date' => '1940-01-01',
                'death_date' => '2020-01-01',
                'bio' => '性能基准检索关键词 条目' . $i,
                'created_by' => $userId,
            ]);
            Db::insert('family_persons', [
                'family_id' => $familyId,
                'person_id' => $personId,
                'name' => '基准人物' . $i,
                'gender' => 'male',
                'birth_date' => '1940-01-01',
                'death_date' => '2020-01-01',
                'biography' => '性能基准检索关键词 条目' . $i,
                'privacy' => 'family',
                'verification_status' => 'none',
                'is_deceased' => 1,
                'created_by' => $userId,
            ]);
            Db::insert('archives', [
                'family_id' => $familyId,
                'title' => '基准档案' . $i,
                'description' => '性能基准检索关键词 档案' . $i,
                'archive_type' => 'document',
                'privacy' => 'family',
                'status' => 'active',
                'created_by' => $userId,
            ]);
            Db::insert('family_events', [
                'family_id' => $familyId,
                'title' => '基准事件' . $i,
                'description' => '性能基准检索关键词 事件' . $i,
                'event_date' => '2000-01-01',
                'event_type' => 'other',
                'privacy' => 'family',
                'source_type' => 'user_input',
                'status' => 'active',
                'created_by' => $userId,
            ]);
        }
    });

    $measure = static function (callable $fn) use ($owner, $familyId): array {
        Db::resetQueryCount();
        $start = hrtime(true);
        $result = $fn();
        $elapsedMs = (hrtime(true) - $start) / 1e6;
        return [
            'ms' => round($elapsedMs, 2),
            'queries' => Db::queryCount(),
            'result' => $result,
        ];
    };

    $overview = $measure(static fn () => WorkbenchService::overview($owner));
    $memory = $measure(static fn () => WorkbenchService::myMemory($owner, 50));
    $todos = $measure(static fn () => WorkbenchService::todos($owner));
    $search = $measure(static fn () => FamilySearchService::search($owner, $familyId, ['q' => '性能基准', 'scope' => 'all']));

    $results[] = [
        'scale' => $label,
        'per_family_nodes' => $n,
        'overview' => [
            'ms' => $overview['ms'],
            'queries' => $overview['queries'],
            'stats' => $overview['result']['stats'] ?? [],
            'memory_items' => count($overview['result']['memory_items'] ?? []),
        ],
        'my_memory' => [
            'ms' => $memory['ms'],
            'queries' => $memory['queries'],
            'items' => count($memory['result'] ?? []),
        ],
        'todos' => [
            'ms' => $todos['ms'],
            'queries' => $todos['queries'],
        ],
        'search' => [
            'ms' => $search['ms'],
            'queries' => $search['queries'],
            'total' => $search['result']['total'] ?? 0,
        ],
    ];
}

echo json_encode(['generated_at' => date('c'), 'database' => $dbName, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
