<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\Storage;

/**
 * 逝者身份核验证件防挪用水印与核验后定时脱敏清理服务：
 * 1. 上传图片类核验材料时自动叠加“仅供云叙台逝者身份核验使用”斜纹防挪用水印；
 * 2. 核验结案满留存期（默认 30 天）后自动清理证件原图，仅保留 SHA-256 摘要与核验结论；
 * 3. 严格只作用于 storage/verifications/ 下的敏感证件，绝不触碰用户纪念馆照片或家族档案。
 */
final class VerificationSecurityService
{
    /**
     * 对图片类核验材料施加半透明防挪用斜纹水印。
     */
    public static function applyWatermark(string $absPath, string $mime): bool
    {
        if (!is_file($absPath) || !function_exists('imagecreatetruecolor')) {
            return false;
        }
        $img = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($absPath),
            'image/png' => @imagecreatefrompng($absPath),
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($absPath) : false,
            default => false,
        };
        if (!$img) {
            return false;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 16 || $h < 16) {
            imagedestroy($img);
            return false;
        }

        imagealphablending($img, true);
        imagesavealpha($img, true);
        $tint = imagecolorallocatealpha($img, 156, 61, 51, 78);
        $lineColor = imagecolorallocatealpha($img, 156, 61, 51, 96);

        if ($tint !== false && $lineColor !== false) {
            // 叠加细密斜纹网格防裁剪挪用
            $step = max(60, (int) round(min($w, $h) / 5));
            for ($x = -$h; $x < $w + $h; $x += $step) {
                imageline($img, $x, 0, $x + $h, $h, $lineColor);
            }
            $stamp = 'YUNXUTAI VERIFICATION ONLY ' . date('Y-m-d');
            for ($y = 20; $y < $h; $y += max(48, (int) round($h / 5))) {
                for ($x = 12; $x < $w; $x += max(260, (int) round($w / 2))) {
                    imagestring($img, 4, $x, $y, $stamp, $tint);
                }
            }
        }

        $saved = match ($mime) {
            'image/jpeg' => imagejpeg($img, $absPath, 88),
            'image/png' => imagepng($img, $absPath, 6),
            default => function_exists('imagewebp') ? imagewebp($img, $absPath, 86) : false,
        };
        imagedestroy($img);
        return $saved;
    }

    /**
     * 清理已结案超过指定天数的核验证件原件（保留哈希与审核记录）。
     * @return array{checked:int, purged:int, dry_run:bool}
     */
    public static function purgeExpiredProofs(int $retentionDays = 30, bool $dryRun = false): array
    {
        $retentionDays = max(1, min(3650, $retentionDays));
        $cutoff = date('Y-m-d H:i:s', time() - $retentionDays * 86400);

        $rows = Db::fetchAll(
            "SELECT id, memorial_id, document_path, proof_sha256, status, reviewed_at
             FROM memorial_verifications
             WHERE status IN ('approved', 'rejected')
               AND reviewed_at IS NOT NULL
               AND reviewed_at <= ?
               AND document_path IS NOT NULL
               AND proof_purged_at IS NULL
             ORDER BY id ASC LIMIT 200",
            [$cutoff]
        );

        $purged = 0;
        foreach ($rows as $row) {
            $vid = (int) $row['id'];
            $rel = (string) $row['document_path'];
            $abs = Storage::verificationAbsolute($rel);
            $sha = (string) ($row['proof_sha256'] ?? '');
            if ($sha === '' && $abs !== null && is_file($abs)) {
                $sha = (string) hash_file('sha256', $abs);
            }

            if ($dryRun) {
                $purged++;
                continue;
            }

            if ($abs !== null && is_file($abs)) {
                Storage::deleteVerification($rel);
            }
            Db::update('memorial_verifications', [
                'document_path' => null,
                'proof_sha256' => $sha !== '' ? $sha : null,
                'proof_purged_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$vid]);

            Audit::log('verification.proof_purged', 'verification', $vid, [
                'memorial_id' => (int) $row['memorial_id'],
                'proof_sha256' => $sha,
                'retention_days' => $retentionDays,
            ]);
            $purged++;
        }

        return ['checked' => count($rows), 'purged' => $purged, 'dry_run' => $dryRun];
    }
}
