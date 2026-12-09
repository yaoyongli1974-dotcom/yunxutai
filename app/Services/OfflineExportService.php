<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\FilePathPolicy;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Storage;
use App\Models\Article;
use App\Models\LifeEvent;
use App\Models\Media;
use App\Models\Message;
use App\Models\Tribute;
use RuntimeException;
use ZipArchive;

/**
 * 纪念馆与家族全量离线包自助导出服务（ZIP）：
 * - 包含离线可浏览的 index.html、完整结构化 data.json 与经 FilePathPolicy 校验的原图/附件；
 * - 产物存放在 Web 根目录之外的 storage/exports，带 SHA-256 校验与操作审计；
 * - 严格按权限校验（馆主可导出纪念馆，家族 owner/admin 可导出家族）。
 */
final class OfflineExportService
{
    private const MAX_TOTAL_BYTES = 209715200; // 单包 200 MiB 上限

    public static function exportsDir(): string
    {
        $dir = dirname(__DIR__, 2) . '/storage/exports';
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建导出目录');
        }
        return $dir;
    }

    /**
     * 生成纪念馆全量离线包（仅馆主或平台管理员可操作）。
     *
     * @param array<string,mixed> $memorial
     * @param array<string,mixed> $user
     * @return array{id:int,path:string,file_name:string,sha256:string,size_bytes:int,media_count:int}
     */
    public static function exportMemorialZip(array $memorial, array $user): array
    {
        if (!Policy::canManage($memorial, $user)) {
            throw new HttpException(403, '仅馆主可导出纪念馆全量离线包');
        }
        self::assertZipAvailable();

        $memorialId = (int) $memorial['id'];
        $userId = (int) $user['id'];
        $lifeEvents = LifeEvent::forMemorial($memorialId);
        $articles = Article::forMemorial($memorialId);
        $messages = Message::recentVisible($memorialId, 500);
        $tributes = Tribute::recentVisible($memorialId, 500);
        $mediaRows = Media::visible($memorialId, true);

        $safeSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $memorial['slug']) ?: ('memorial-' . $memorialId);
        $stamp = date('Ymd-His');
        $fileName = "yunxutai-memorial-{$safeSlug}-{$stamp}.zip";
        $relative = 'memorial-' . $memorialId . '-' . bin2hex(random_bytes(8)) . '.zip';
        $zipPath = self::exportsDir() . '/' . $relative;

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建离线包压缩文件');
        }

        $attachedMedia = [];
        $totalMediaBytes = 0;
        $uploadsBase = Storage::uploadsPath();
        foreach ($mediaRows as $m) {
            $diskPath = (string) ($m['disk_path'] ?? '');
            if ($diskPath === '') {
                continue;
            }
            try {
                $real = FilePathPolicy::resolveExisting($uploadsBase, $diskPath);
            } catch (HttpException) {
                continue;
            }
            $size = (int) filesize($real);
            if ($totalMediaBytes + $size > self::MAX_TOTAL_BYTES) {
                continue;
            }
            $ext = pathinfo($real, PATHINFO_EXTENSION);
            $entryName = 'media/' . (int) $m['id'] . ($ext !== '' ? '.' . strtolower($ext) : '');
            $zip->addFile($real, $entryName);
            $totalMediaBytes += $size;
            $attachedMedia[] = [
                'id' => (int) $m['id'],
                'kind' => (string) $m['kind'],
                'file' => $entryName,
                'original_name' => (string) ($m['original_name'] ?? ''),
                'caption' => (string) ($m['caption'] ?? ''),
                'visibility' => (string) ($m['visibility'] ?? 'visitors'),
            ];
        }

        $payload = [
            'exported_at' => date('c'),
            'app_version' => APP_VERSION,
            'scope' => 'memorial',
            'memorial' => [
                'id' => $memorialId,
                'slug' => (string) $memorial['slug'],
                'title' => (string) $memorial['title'],
                'full_name' => (string) $memorial['full_name'],
                'birth_date' => $memorial['birth_date'] ?? null,
                'death_date' => $memorial['death_date'] ?? null,
                'birth_place' => $memorial['birth_place'] ?? null,
                'death_place' => $memorial['death_place'] ?? null,
                'summary' => $memorial['summary'] ?? null,
                'bio' => $memorial['bio'] ?? null,
            ],
            'life_events' => $lifeEvents,
            'articles' => $articles,
            'messages' => $messages,
            'tributes' => $tributes,
            'media' => $attachedMedia,
        ];

        $zip->addFromString('data.json', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $zip->addFromString('index.html', self::renderMemorialHtml($payload));
        $zip->close();

        return self::recordPackage('memorial', $memorialId, $userId, $fileName, $relative, $zipPath, count($attachedMedia));
    }

    /**
     * 生成家族全量离线包（需具备家族 data.export 能力，即 owner/admin）。
     *
     * @param array<string,mixed> $user
     * @return array{id:int,path:string,file_name:string,sha256:string,size_bytes:int,media_count:int}
     */
    public static function exportFamilyZip(int $familyId, array $user): array
    {
        $family = FamilyService::find($familyId);
        if ($family === null) {
            throw new HttpException(404, '家族不存在');
        }
        Policy::require('data.export', ['family_id' => $familyId, 'family' => $family, 'resource' => null], $user);
        self::assertZipAvailable();

        $userId = (int) $user['id'];
        $members = Db::fetchAll(
            "SELECT fm.role, fm.joined_at, u.display_name
             FROM family_members fm
             JOIN users u ON u.id = fm.user_id
             WHERE fm.family_id = ? AND fm.status = 'active'",
            [$familyId]
        );
        $persons = Db::fetchAll(
            'SELECT id, name, gender, birth_date, death_date, birth_place, death_place, biography, is_deceased, privacy
             FROM family_persons WHERE family_id = ? AND deleted_at IS NULL ORDER BY id ASC',
            [$familyId]
        );
        $relationships = Db::fetchAll(
            "SELECT id, person_a_id, person_b_id, relationship_type, direction, note
             FROM person_relationships WHERE family_id = ? AND status = 'confirmed' ORDER BY id ASC",
            [$familyId]
        );
        $events = Db::fetchAll(
            "SELECT id, title, description, event_date, end_date, location, event_type, source_type, privacy
             FROM family_events WHERE family_id = ? AND status = 'active' ORDER BY event_date ASC, id ASC",
            [$familyId]
        );
        $archives = Db::fetchAll(
            "SELECT id, title, archive_type, description, event_date, location, privacy, status
             FROM archives WHERE family_id = ? AND status <> 'deleted' ORDER BY id ASC",
            [$familyId]
        );
        $archiveFiles = Db::fetchAll(
            "SELECT af.id, af.archive_id, af.storage_key, af.original_filename, af.mime_type, af.file_size, af.sha256
             FROM archive_files af
             JOIN archives a ON a.id = af.archive_id
             WHERE a.family_id = ? AND a.status <> 'deleted' AND af.processing_status = 'ready'
             ORDER BY af.id ASC",
            [$familyId]
        );

        $safeSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $family['slug']) ?: ('family-' . $familyId);
        $stamp = date('Ymd-His');
        $fileName = "yunxutai-family-{$safeSlug}-{$stamp}.zip";
        $relative = 'family-' . $familyId . '-' . bin2hex(random_bytes(8)) . '.zip';
        $zipPath = self::exportsDir() . '/' . $relative;

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('无法创建家族离线包压缩文件');
        }

        $attachedFiles = [];
        $totalBytes = 0;
        $uploadsBase = Storage::uploadsPath();
        foreach ($archiveFiles as $f) {
            $diskPath = (string) ($f['storage_key'] ?? '');
            if ($diskPath === '') {
                continue;
            }
            try {
                $real = FilePathPolicy::resolveExisting($uploadsBase, $diskPath);
            } catch (HttpException) {
                continue;
            }
            $size = (int) filesize($real);
            if ($totalBytes + $size > self::MAX_TOTAL_BYTES) {
                continue;
            }
            $ext = pathinfo($real, PATHINFO_EXTENSION);
            $entryName = 'files/archive-' . (int) $f['archive_id'] . '-file-' . (int) $f['id'] . ($ext !== '' ? '.' . strtolower($ext) : '');
            $zip->addFile($real, $entryName);
            $totalBytes += $size;
            $attachedFiles[] = [
                'id' => (int) $f['id'],
                'archive_id' => (int) $f['archive_id'],
                'file' => $entryName,
                'original_name' => (string) $f['original_filename'],
                'mime' => (string) $f['mime_type'],
                'sha256' => $f['sha256'] ?? null,
            ];
        }

        $payload = [
            'exported_at' => date('c'),
            'app_version' => APP_VERSION,
            'scope' => 'family',
            'family' => [
                'id' => $familyId,
                'name' => (string) $family['name'],
                'slug' => (string) $family['slug'],
                'surname' => $family['surname'] ?? null,
                'origin_place' => $family['origin_place'] ?? null,
                'description' => $family['description'] ?? null,
            ],
            'members' => $members,
            'persons' => $persons,
            'relationships' => $relationships,
            'events' => $events,
            'archives' => $archives,
            'files' => $attachedFiles,
        ];

        $zip->addFromString('data.json', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $zip->addFromString('index.html', self::renderFamilyHtml($payload));
        $zip->close();

        return self::recordPackage('family', $familyId, $userId, $fileName, $relative, $zipPath, count($attachedFiles));
    }

    private static function assertZipAvailable(): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('服务器未启用 PHP zip 扩展，无法打包离线档案');
        }
    }

    /**
     * @return array{id:int,path:string,file_name:string,sha256:string,size_bytes:int,media_count:int}
     */
    private static function recordPackage(
        string $scope,
        int $targetId,
        int $userId,
        string $fileName,
        string $relative,
        string $zipPath,
        int $mediaCount
    ): array {
        $sha256 = (string) hash_file('sha256', $zipPath);
        $sizeBytes = (int) filesize($zipPath);
        $expiresAt = date('Y-m-d H:i:s', time() + 7 * 86400);

        $id = Db::insert('export_packages', [
            'scope' => $scope,
            'target_id' => $targetId,
            'requested_by' => $userId,
            'file_name' => $fileName,
            'relative_path' => $relative,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'expires_at' => $expiresAt,
        ]);

        Audit::log('offline_export.' . $scope, $scope, $targetId, [
            'export_id' => $id,
            'size_bytes' => $sizeBytes,
            'media_count' => $mediaCount,
            'sha256' => $sha256,
        ], $userId);

        return [
            'id' => $id,
            'path' => $zipPath,
            'file_name' => $fileName,
            'sha256' => $sha256,
            'size_bytes' => $sizeBytes,
            'media_count' => $mediaCount,
        ];
    }

    /** @param array<string,mixed> $data */
    private static function renderMemorialHtml(array $data): string
    {
        $esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $m = $data['memorial'];
        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>' . $esc($m['title']) . ' · 离线档案</title>'
            . '<style>body{font-family:"Songti SC","Noto Serif SC",serif;background:#f7f3ea;color:#272119;max-width:860px;margin:2rem auto;padding:0 1.2rem;line-height:1.8;}'
            . 'header,section{background:#fbf8f1;border:1px solid #decfba;padding:1.6rem 2rem;margin-bottom:1.4rem;}'
            . 'h1,h2{margin-top:0;} .muted{color:#877d6d;font-size:.9rem;} .photos{display:grid;grid-template-columns:repeat(2,1fr);gap:1rem;}'
            . '.photos img{max-width:100%;height:auto;border:1px solid #decfba;}</style></head><body>';

        $html .= '<header><p class="muted">云叙台 · 纪念馆全量离线档案（导出于 ' . $esc($data['exported_at']) . '）</p>'
            . '<h1>' . $esc($m['title']) . '</h1>'
            . '<p>逝者：' . $esc($m['full_name'])
            . (!empty($m['birth_date']) || !empty($m['death_date']) ? '（' . $esc($m['birth_date']) . ' — ' . $esc($m['death_date']) . '）' : '')
            . '</p>'
            . (!empty($m['summary']) ? '<p>' . nl2br($esc($m['summary'])) . '</p>' : '')
            . '</header>';

        if (!empty($m['bio'])) {
            $html .= '<section><h2>生平简介</h2><p>' . nl2br($esc($m['bio'])) . '</p></section>';
        }
        if ($data['life_events'] !== []) {
            $html .= '<section><h2>生平年表</h2><ul>';
            foreach ($data['life_events'] as $ev) {
                $html .= '<li><strong>' . $esc($ev['event_date'] ?: ($ev['year_label'] ?? '')) . ' ' . $esc($ev['title']) . '</strong>'
                    . (!empty($ev['description']) ? ' — ' . $esc($ev['description']) : '') . '</li>';
            }
            $html .= '</ul></section>';
        }
        if ($data['media'] !== []) {
            $html .= '<section><h2>影像资料</h2><div class="photos">';
            foreach ($data['media'] as $item) {
                if ($item['kind'] === 'photo') {
                    $html .= '<figure><img src="' . $esc($item['file']) . '" alt="' . $esc($item['caption'] ?: $item['original_name']) . '"><figcaption class="muted">' . $esc($item['caption'] ?: $item['original_name']) . '</figcaption></figure>';
                } else {
                    $html .= '<p><a href="' . $esc($item['file']) . '">' . $esc($item['original_name']) . '</a></p>';
                }
            }
            $html .= '</div></section>';
        }
        if ($data['articles'] !== []) {
            $html .= '<section><h2>纪念文章</h2>';
            foreach ($data['articles'] as $art) {
                $html .= '<h3>' . $esc($art['title']) . '</h3><p class="muted">' . $esc($art['author_name'] ?: '亲友') . '</p><p>' . nl2br($esc($art['content'])) . '</p><hr>';
            }
            $html .= '</section>';
        }
        if ($data['messages'] !== []) {
            $html .= '<section><h2>亲友留言</h2>';
            foreach ($data['messages'] as $msg) {
                $html .= '<p><strong>' . $esc($msg['author_name']) . '</strong> <span class="muted">' . $esc($msg['created_at']) . '</span><br>' . nl2br($esc($msg['content'])) . '</p>';
            }
            $html .= '</section>';
        }
        return $html . '</body></html>';
    }

    /** @param array<string,mixed> $data */
    private static function renderFamilyHtml(array $data): string
    {
        $esc = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $f = $data['family'];
        $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>' . $esc($f['name']) . ' · 家族离线档案</title>'
            . '<style>body{font-family:"Songti SC","Noto Serif SC",serif;background:#f7f3ea;color:#272119;max-width:900px;margin:2rem auto;padding:0 1.2rem;line-height:1.8;}'
            . 'header,section{background:#fbf8f1;border:1px solid #decfba;padding:1.6rem 2rem;margin-bottom:1.4rem;}'
            . 'h1,h2{margin-top:0;} .muted{color:#877d6d;font-size:.9rem;}</style></head><body>';

        $html .= '<header><p class="muted">云叙台 · 家族全量离线档案（导出于 ' . $esc($data['exported_at']) . '）</p>'
            . '<h1>' . $esc($f['name']) . '</h1>'
            . (!empty($f['description']) ? '<p>' . nl2br($esc($f['description'])) . '</p>' : '')
            . '</header>';

        if ($data['persons'] !== []) {
            $html .= '<section><h2>人物名录（' . count($data['persons']) . '）</h2><ul>';
            foreach ($data['persons'] as $p) {
                $html .= '<li><strong>' . $esc($p['name']) . '</strong>'
                    . (!empty($p['birth_date']) || !empty($p['death_date']) ? '（' . $esc($p['birth_date']) . ' — ' . $esc($p['death_date']) . '）' : '')
                    . (!empty($p['biography']) ? '：' . $esc(mb_substr((string) $p['biography'], 0, 200)) : '')
                    . '</li>';
            }
            $html .= '</ul></section>';
        }
        if ($data['events'] !== []) {
            $html .= '<section><h2>家族时间轴（' . count($data['events']) . '）</h2><ul>';
            foreach ($data['events'] as $ev) {
                $html .= '<li><strong>' . $esc($ev['event_date']) . ' · ' . $esc($ev['title']) . '</strong>'
                    . (!empty($ev['location']) ? '（' . $esc($ev['location']) . '）' : '')
                    . (!empty($ev['description']) ? ' — ' . $esc($ev['description']) : '') . '</li>';
            }
            $html .= '</ul></section>';
        }
        if ($data['archives'] !== []) {
            $html .= '<section><h2>数字档案馆（' . count($data['archives']) . '）</h2><ul>';
            foreach ($data['archives'] as $a) {
                $html .= '<li><strong>' . $esc($a['title']) . '</strong>（' . $esc($a['archive_type']) . '）'
                    . (!empty($a['description']) ? ' — ' . $esc($a['description']) : '') . '</li>';
            }
            $html .= '</ul></section>';
        }
        if ($data['files'] !== []) {
            $html .= '<section><h2>随包导出文件（' . count($data['files']) . '）</h2><ul>';
            foreach ($data['files'] as $file) {
                $html .= '<li><a href="' . $esc($file['file']) . '">' . $esc($file['original_name']) . '</a></li>';
            }
            $html .= '</ul></section>';
        }
        return $html . '</body></html>';
    }
}
