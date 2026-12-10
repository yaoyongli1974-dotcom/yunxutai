<?php
declare(strict_types=1);

use App\Core\Db;
use App\Models\Memorial;

/**
 * 首页/纪念馆列表的封面可见性回归：
 * 封面媒体为「仅成员可见」时，不得出现在公开列表与公开页面源码中，
 * 避免游客看到 404 破图或间接暴露成员内容的存在。
 */
test('首页与公开列表不展示非访客可见的封面', function (): void {
    $memorial = Memorial::findBySlug('zhang-mingyuan');
    check($memorial !== null, '演示纪念馆应存在');

    $memorialId = (int) $memorial['id'];
    $coverId = (int) ($memorial['cover_media_id'] ?? 0);
    check($coverId > 0, '演示纪念馆应配置封面');

    Db::query('UPDATE media SET visibility = ? WHERE id = ?', ['members', $coverId]);

    try {
        $row = null;
        foreach (Memorial::recentPublic(50) as $item) {
            if ((int) $item['id'] === $memorialId) {
                $row = $item;
                break;
            }
        }
        check($row !== null, '纪念馆应出现在公开列表');
        check($row['cover_media_id'] === null, '成员可见封面不应从公开列表输出');

        $home = http('GET', '/');
        check($home['status'] === 200, '首页应可访问');
        check(!str_contains($home['body'], '/media/' . $coverId), '首页不应引用成员可见封面');
    } finally {
        Db::query('UPDATE media SET visibility = ? WHERE id = ?', ['visitors', $coverId]);
    }

    $restored = Memorial::findBySlug('zhang-mingyuan');
    check((int) ($restored['cover_media_id'] ?? 0) === $coverId, '恢复为访客可见后封面应重新输出');
});
