<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Core\HttpException;
use App\Core\Policy;

/**
 * 家族迁徙足迹与祖籍地脉图服务（零外部地图 API，全离线省市坐标 + 纯 SVG 绘制）。
 */
final class MigrationMapService
{
    /**
     * 离线内置中国主要省市经纬度表：[名称 => [纬度 lat, 经度 lng, 所属省/直辖市]]
     * @var array<string, array{0:float, 1:float, 2:string}>
     */
    private const PLACES = [
        '北京' => [39.90, 116.40, '北京'], '天津' => [39.13, 117.20, '天津'],
        '上海' => [31.23, 121.47, '上海'], '重庆' => [29.56, 106.55, '重庆'],
        '河北' => [38.04, 114.51, '河北'], '石家庄' => [38.04, 114.51, '河北'], '保定' => [38.87, 115.46, '河北'], '唐山' => [39.63, 118.18, '河北'],
        '山西' => [37.87, 112.55, '山西'], '太原' => [37.87, 112.55, '山西'], '大同' => [40.08, 113.30, '山西'], '洪洞' => [36.25, 111.67, '山西'],
        '内蒙古' => [40.84, 111.75, '内蒙古'], '呼和浩特' => [40.84, 111.75, '内蒙古'], '包头' => [40.66, 109.84, '内蒙古'],
        '辽宁' => [41.80, 123.43, '辽宁'], '沈阳' => [41.80, 123.43, '辽宁'], '大连' => [38.91, 121.61, '辽宁'],
        '吉林' => [43.82, 125.32, '吉林'], '长春' => [43.82, 125.32, '吉林'],
        '黑龙江' => [45.80, 126.53, '黑龙江'], '哈尔滨' => [45.80, 126.53, '黑龙江'], '齐齐哈尔' => [47.35, 123.92, '黑龙江'],
        '江苏' => [32.06, 118.80, '江苏'], '南京' => [32.06, 118.80, '江苏'], '苏州' => [31.30, 120.58, '江苏'], '无锡' => [31.49, 120.31, '江苏'], '扬州' => [32.39, 119.41, '江苏'], '徐州' => [34.20, 117.28, '江苏'], '南通' => [32.01, 120.89, '江苏'],
        '浙江' => [30.27, 120.15, '浙江'], '杭州' => [30.27, 120.15, '浙江'], '宁波' => [29.87, 121.55, '浙江'], '温州' => [28.00, 120.70, '浙江'], '绍兴' => [30.00, 120.58, '浙江'], '嘉兴' => [30.75, 120.76, '浙江'],
        '安徽' => [31.82, 117.23, '安徽'], '合肥' => [31.82, 117.23, '安徽'], '芜湖' => [31.35, 118.43, '安徽'], '安庆' => [30.54, 117.06, '安徽'], '黄山' => [29.71, 118.34, '安徽'], '徽州' => [29.87, 118.33, '安徽'],
        '福建' => [26.07, 119.30, '福建'], '福州' => [26.07, 119.30, '福建'], '厦门' => [24.48, 118.09, '福建'], '泉州' => [24.87, 118.68, '福建'], '漳州' => [24.51, 117.65, '福建'],
        '江西' => [28.68, 115.86, '江西'], '南昌' => [28.68, 115.86, '江西'], '九江' => [29.70, 116.00, '江西'], '赣州' => [25.83, 114.93, '江西'], '吉安' => [27.11, 114.99, '江西'],
        '山东' => [36.65, 117.12, '山东'], '济南' => [36.65, 117.12, '山东'], '青岛' => [36.07, 120.38, '山东'], '烟台' => [37.46, 121.45, '山东'], '曲阜' => [35.58, 116.99, '山东'], '潍坊' => [36.71, 119.16, '山东'],
        '河南' => [34.75, 113.62, '河南'], '郑州' => [34.75, 113.62, '河南'], '洛阳' => [34.62, 112.45, '河南'], '开封' => [34.80, 114.31, '河南'], '南阳' => [32.99, 112.53, '河南'],
        '湖北' => [30.59, 114.30, '湖北'], '武汉' => [30.59, 114.30, '湖北'], '宜昌' => [30.69, 111.29, '湖北'], '襄阳' => [32.01, 112.12, '湖北'], '荆州' => [30.33, 112.24, '湖北'],
        '湖南' => [28.23, 112.94, '湖南'], '长沙' => [28.23, 112.94, '湖南'], '岳阳' => [29.36, 113.13, '湖南'], '衡阳' => [26.89, 112.57, '湖南'], '常德' => [29.03, 111.70, '湖南'],
        '广东' => [23.13, 113.26, '广东'], '广州' => [23.13, 113.26, '广东'], '深圳' => [22.54, 114.06, '广东'], '梅州' => [24.29, 116.12, '广东'], '潮州' => [23.66, 116.62, '广东'], '汕头' => [23.35, 116.68, '广东'], '佛山' => [23.02, 113.12, '广东'],
        '广西' => [22.82, 108.37, '广西'], '南宁' => [22.82, 108.37, '广西'], '桂林' => [25.27, 110.29, '广西'], '柳州' => [24.33, 109.43, '广西'],
        '海南' => [20.04, 110.20, '海南'], '海口' => [20.04, 110.20, '海南'], '三亚' => [18.25, 109.51, '海南'],
        '四川' => [30.57, 104.07, '四川'], '成都' => [30.57, 104.07, '四川'], '绵阳' => [31.47, 104.68, '四川'], '乐山' => [29.55, 103.77, '四川'], '宜宾' => [28.75, 104.64, '四川'],
        '贵州' => [26.65, 106.63, '贵州'], '贵阳' => [26.65, 106.63, '贵州'], '遵义' => [27.73, 106.93, '贵州'],
        '云南' => [25.04, 102.71, '云南'], '昆明' => [25.04, 102.71, '云南'], '大理' => [25.60, 100.27, '云南'], '丽江' => [26.87, 100.23, '云南'],
        '西藏' => [29.65, 91.13, '西藏'], '拉萨' => [29.65, 91.13, '西藏'],
        '陕西' => [34.34, 108.94, '陕西'], '西安' => [34.34, 108.94, '陕西'], '延安' => [36.59, 109.49, '陕西'], '宝鸡' => [34.36, 107.24, '陕西'], '汉中' => [33.07, 107.02, '陕西'],
        '甘肃' => [36.06, 103.83, '甘肃'], '兰州' => [36.06, 103.83, '甘肃'], '天水' => [34.58, 105.72, '甘肃'], '敦煌' => [40.14, 94.66, '甘肃'],
        '青海' => [36.62, 101.78, '青海'], '西宁' => [36.62, 101.78, '青海'],
        '宁夏' => [38.49, 106.23, '宁夏'], '银川' => [38.49, 106.23, '宁夏'],
        '新疆' => [43.83, 87.62, '新疆'], '乌鲁木齐' => [43.83, 87.62, '新疆'], '喀什' => [39.47, 75.99, '新疆'],
        '香港' => [22.32, 114.17, '香港'], '澳门' => [22.20, 113.54, '澳门'], '台湾' => [25.03, 121.56, '台湾'], '台北' => [25.03, 121.56, '台湾'],
    ];

    /**
     * @return array{name:string, lat:float, lng:float, province:string}|null
     */
    public static function resolvePlace(string $raw): ?array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        // 优先匹配更具体的城市名（长词优先，避免先命中省名）
        $bestName = null;
        $bestLen = -1;
        foreach (self::PLACES as $name => $_coords) {
            if (mb_strpos($raw, $name) !== false) {
                $len = mb_strlen($name);
                // 若同时命中省名和城市名，城市名通常在省名之后且不在省名位置，优先具体城市
                $isProvinceOnly = $name === $_coords[2];
                $score = $len * 10 + ($isProvinceOnly ? 0 : 5);
                if ($score > $bestLen) {
                    $bestLen = $score;
                    $bestName = $name;
                }
            }
        }
        if ($bestName === null) {
            return null;
        }
        [$lat, $lng, $prov] = self::PLACES[$bestName];
        return ['name' => $bestName, 'lat' => $lat, 'lng' => $lng, 'province' => $prov];
    }

    /**
     * @param array<string,mixed>|null $user
     * @return array<string,mixed>
     */
    public static function build(?array $user, int $familyId): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null || !Policy::can('family.view', ['family_id' => $familyId, 'family' => $family], $user)) {
            throw new HttpException(404, '家族不存在');
        }

        $role = Policy::familyRole($familyId, (int) ($user['id'] ?? 0));
        $isMember = $role !== null;
        $familyPublic = ($family['privacy'] ?? '') === 'public';

        /** @var list<array{place:string, raw:string, lat:float, lng:float, province:string, date:string, label:string, kind:string}> $points */
        $points = [];
        $unmatched = [];

        $push = static function (string $raw, string $date, string $label, string $kind) use (&$points, &$unmatched): void {
            $raw = trim($raw);
            if ($raw === '') {
                return;
            }
            $geo = self::resolvePlace($raw);
            if ($geo === null) {
                $unmatched[] = ['raw' => $raw, 'date' => $date, 'label' => $label];
                return;
            }
            $points[] = [
                'place' => $geo['name'],
                'raw' => $raw,
                'lat' => $geo['lat'],
                'lng' => $geo['lng'],
                'province' => $geo['province'],
                'date' => $date,
                'label' => $label,
                'kind' => $kind,
            ];
        };

        if (!empty($family['origin_place'])) {
            $push((string) $family['origin_place'], '0000-00-00', '家族祖籍：' . (string) $family['origin_place'], 'origin');
        }

        $personSql = 'SELECT name, birth_date, death_date, birth_place, death_place FROM family_persons WHERE family_id = ? AND deleted_at IS NULL';
        if (!$isMember && !$familyPublic) {
            $personSql .= ' AND 1 = 0';
        } else {
            $personSql .= ' AND (' . Policy::personVisibilitySql($role) . ')';
        }
        foreach (Db::fetchAll($personSql . ' LIMIT 300', [$familyId]) as $p) {
            if (!empty($p['birth_place'])) {
                $push((string) $p['birth_place'], (string) ($p['birth_date'] ?: '1900-01-01'), (string) $p['name'] . ' 出生', 'birth');
            }
            if (!empty($p['death_place'])) {
                $push((string) $p['death_place'], (string) ($p['death_date'] ?: '2000-01-01'), (string) $p['name'] . ' 辞世', 'death');
            }
        }

        $eventSql = "SELECT title, event_date, location FROM family_events WHERE family_id = ? AND status = 'active' AND location <> ''";
        if (!$isMember && !$familyPublic) {
            $eventSql .= ' AND 1 = 0';
        } else {
            $eventSql .= ' AND (' . Policy::eventVisibilitySql($role) . ')';
        }
        foreach (Db::fetchAll($eventSql . ' ORDER BY event_date ASC LIMIT 200', [$familyId]) as $ev) {
            $push((string) $ev['location'], (string) $ev['event_date'], (string) $ev['title'], 'event');
        }

        $archSql = "SELECT title, event_date, location FROM archives WHERE family_id = ? AND deleted_at IS NULL AND location IS NOT NULL AND location <> ''";
        if (!$isMember && !$familyPublic) {
            $archSql .= ' AND 1 = 0';
        } else {
            $archSql .= ' AND (' . Policy::archiveVisibilitySql($role) . ')';
        }
        foreach (Db::fetchAll($archSql . ' ORDER BY event_date ASC LIMIT 200', [$familyId]) as $ar) {
            $push((string) $ar['location'], (string) ($ar['event_date'] ?: '1950-01-01'), '档案：' . (string) $ar['title'], 'archive');
        }

        usort($points, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        // 按匹配城市聚合节点与按时序提取迁徙弧线
        /** @var array<string, array{place:string, province:string, lat:float, lng:float, count:int, is_origin:bool, items:list<array{date:string,label:string,kind:string}>}> $nodes */
        $nodes = [];
        /** @var list<array{from:string, to:string, date:string, label:string}> $routes */
        $routes = [];
        $prevPlace = null;

        foreach ($points as $pt) {
            $key = $pt['place'];
            if (!isset($nodes[$key])) {
                $nodes[$key] = [
                    'place' => $key,
                    'province' => $pt['province'],
                    'lat' => $pt['lat'],
                    'lng' => $pt['lng'],
                    'count' => 0,
                    'is_origin' => false,
                    'items' => [],
                ];
            }
            $nodes[$key]['count']++;
            if ($pt['kind'] === 'origin') {
                $nodes[$key]['is_origin'] = true;
            }
            $nodes[$key]['items'][] = [
                'date' => $pt['date'] === '0000-00-00' ? '祖籍' : $pt['date'],
                'label' => $pt['label'],
                'kind' => $pt['kind'],
            ];
            if ($prevPlace !== null && $prevPlace !== $key) {
                $routes[] = [
                    'from' => $prevPlace,
                    'to' => $key,
                    'date' => $pt['date'] === '0000-00-00' ? '' : substr($pt['date'], 0, 4),
                    'label' => $pt['label'],
                ];
            }
            $prevPlace = $key;
        }

        return [
            'family' => $family,
            'nodes' => array_values($nodes),
            'routes' => $routes,
            'unmatched' => $unmatched,
            'svg' => self::renderSvg(array_values($nodes), $routes),
        ];
    }

    /**
     * 生成离线纯 SVG 中国经纬投影迁徙地图。
     * @param list<array<string,mixed>> $nodes
     * @param list<array<string,mixed>> $routes
     */
    private static function renderSvg(array $nodes, array $routes): string
    {
        $w = 780;
        $h = 520;
        $project = static function (float $lat, float $lng) use ($w, $h): array {
            $x = (($lng - 73.0) / (136.0 - 73.0)) * ($w - 80) + 40;
            $y = ((54.0 - $lat) / (54.0 - 18.0)) * ($h - 70) + 35;
            return [round($x, 1), round($y, 1)];
        };

        $byPlace = [];
        foreach ($nodes as $n) {
            $byPlace[(string) $n['place']] = $project((float) $n['lat'], (float) $n['lng']);
        }

        $svg = [];
        $svg[] = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $w . ' ' . $h . '" width="100%" style="background:#fbf8f1;border:1px solid #decfba;border-radius:4px;" role="img" aria-label="家族迁徙足迹示意图">';
        // 经纬参考线与简化轮廓背景
        for ($lng = 80; $lng <= 130; $lng += 10) {
            [$gx, ] = $project(35.0, (float) $lng);
            $svg[] = '<line x1="' . $gx . '" y1="20" x2="' . $gx . '" y2="' . ($h - 20) . '" stroke="#efe6d5" stroke-width="1"/>';
            $svg[] = '<text x="' . $gx . '" y="' . ($h - 6) . '" text-anchor="middle" font-size="10" fill="#a89984">' . $lng . '°E</text>';
        }
        for ($lat = 20; $lat <= 50; $lat += 10) {
            [, $gy] = $project((float) $lat, 105.0);
            $svg[] = '<line x1="28" y1="' . $gy . '" x2="' . ($w - 20) . '" y2="' . $gy . '" stroke="#efe6d5" stroke-width="1"/>';
            $svg[] = '<text x="18" y="' . ($gy + 3) . '" text-anchor="middle" font-size="10" fill="#a89984">' . $lat . '°N</text>';
        }
        // 简化中国疆域示意多边形（装饰性底图，纯本地坐标）
        $outlinePts = [
            [53.0, 123.0], [48.0, 134.5], [43.0, 131.0], [39.5, 124.0], [38.8, 121.5], [37.5, 122.5],
            [35.0, 119.5], [31.2, 121.8], [28.0, 121.2], [24.5, 118.5], [22.2, 114.2], [20.2, 110.5],
            [21.5, 108.0], [22.5, 102.0], [25.0, 98.5], [28.0, 96.5], [28.0, 86.0], [32.0, 78.5],
            [39.5, 74.0], [45.0, 80.0], [49.0, 87.5], [44.0, 96.0], [43.0, 106.0], [49.0, 117.0],
        ];
        $polyStr = implode(' ', array_map(static function (array $p) use ($project): string {
            [$px, $py] = $project($p[0], $p[1]);
            return $px . ',' . $py;
        }, $outlinePts));
        $svg[] = '<polygon points="' . $polyStr . '" fill="#f3ead9" stroke="#d9c9ae" stroke-width="1.4"/>';

        // 迁徙曲线弧
        foreach ($routes as $idx => $rt) {
            $a = $byPlace[(string) $rt['from']] ?? null;
            $b = $byPlace[(string) $rt['to']] ?? null;
            if ($a === null || $b === null) {
                continue;
            }
            $mx = round(($a[0] + $b[0]) / 2, 1);
            $my = round(($a[1] + $b[1]) / 2 - 22 - ($idx % 3) * 8, 1);
            $svg[] = '<path d="M ' . $a[0] . ' ' . $a[1] . ' Q ' . $mx . ' ' . $my . ' ' . $b[0] . ' ' . $b[1] . '" fill="none" stroke="#9c3d33" stroke-width="1.8" stroke-dasharray="5 3" opacity="0.85"/>';
        }

        // 地点节点
        foreach ($nodes as $n) {
            $place = (string) $n['place'];
            [$px, $py] = $byPlace[$place];
            $isOrigin = !empty($n['is_origin']);
            $r = min(14, 6 + (int) $n['count']);
            $fill = $isOrigin ? '#9c3d33' : '#5d6f55';
            $svg[] = '<circle cx="' . $px . '" cy="' . $py . '" r="' . $r . '" fill="' . $fill . '" stroke="#fff" stroke-width="1.5"/>';
            $label = htmlspecialchars($place . ($isOrigin ? '（祖籍）' : ''), ENT_QUOTES, 'UTF-8');
            $svg[] = '<text x="' . $px . '" y="' . ($py - $r - 5) . '" text-anchor="middle" font-size="12" fill="#272119" font-weight="' . ($isOrigin ? '600' : '400') . '">' . $label . '</text>';
        }

        if ($nodes === []) {
            $svg[] = '<text x="' . ($w / 2) . '" y="' . ($h / 2) . '" text-anchor="middle" font-size="14" fill="#6c6257">暂未匹配到地点信息，请在家族资料、人物出生地或时间轴中补充省市地点。</text>';
        }
        $svg[] = '</svg>';
        return implode("\n", $svg);
    }
}
