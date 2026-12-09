<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\FilePathPolicy;
use App\Core\Storage;

/**
 * 基于 FFmpeg / FFprobe 的本地音视频处理服务：
 * - 探测音视频时长
 * - 视频自动抽帧生成 JPEG 缩略图
 * - 视频移动端 H.264/AAC 优化转码
 * - 为纪念短片合成柔和五声调式氛围背景配乐
 * 所有失败均安全降级返回 null，绝不阻塞主上传流程。
 */
final class MediaProcessingService
{
    public static function ffmpegPath(): ?string
    {
        $bin = trim((string) config('ai.ffmpeg', '/usr/bin/ffmpeg'));
        return ($bin !== '' && is_file($bin) && is_executable($bin)) ? $bin : null;
    }

    public static function ffprobePath(): ?string
    {
        $ffmpeg = self::ffmpegPath();
        if ($ffmpeg !== null) {
            $candidate = dirname($ffmpeg) . '/ffprobe';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return is_file('/usr/bin/ffprobe') && is_executable('/usr/bin/ffprobe') ? '/usr/bin/ffprobe' : null;
    }

    public static function probeDuration(string $absPath): ?int
    {
        $ffprobe = self::ffprobePath();
        if ($ffprobe === null || !is_file($absPath)) {
            return null;
        }
        [$code, $out] = self::execProcess([
            $ffprobe, '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $absPath,
        ]);
        if ($code !== 0) {
            return null;
        }
        $val = (float) trim($out);
        return $val > 0 ? max(1, (int) round($val)) : null;
    }

    /**
     * 为视频截取封面图，返回相对于 storage/uploads 的路径。
     */
    public static function extractVideoThumbnail(string $videoAbsPath): ?string
    {
        $ffmpeg = self::ffmpegPath();
        if ($ffmpeg === null || !is_file($videoAbsPath)) {
            return null;
        }
        $subdir = 'thumbs/' . date('Y/m');
        $dir = Storage::uploadsPath($subdir);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $filename = bin2hex(random_bytes(16)) . '.jpg';
        $target = $dir . '/' . $filename;

        [$code] = self::execProcess([
            $ffmpeg, '-y',
            '-ss', '0.5',
            '-i', $videoAbsPath,
            '-frames:v', '1',
            '-vf', 'scale=640:-2:force_original_aspect_ratio=decrease',
            '-q:v', '4',
            $target,
        ]);
        if ($code !== 0 || !is_file($target) || (int) filesize($target) === 0) {
            @unlink($target);
            // 若视频短于 0.5s，回退从 0 秒截取首帧
            [$code2] = self::execProcess([
                $ffmpeg, '-y',
                '-i', $videoAbsPath,
                '-frames:v', '1',
                '-vf', 'scale=640:-2:force_original_aspect_ratio=decrease',
                '-q:v', '4',
                $target,
            ]);
            if ($code2 !== 0 || !is_file($target) || (int) filesize($target) === 0) {
                @unlink($target);
                return null;
            }
        }
        @chmod($target, 0640);
        return $subdir . '/' . $filename;
    }

    /**
     * 将上传视频转码为适合移动端播放的 H.264/AAC +faststart MP4（失败时安全返回 null）。
     */
    public static function transcodeVideoForMobile(string $videoAbsPath): ?string
    {
        $ffmpeg = self::ffmpegPath();
        if ($ffmpeg === null || !is_file($videoAbsPath)) {
            return null;
        }
        $subdir = 'transcoded/' . date('Y/m');
        $dir = Storage::uploadsPath($subdir);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $filename = bin2hex(random_bytes(16)) . '.mp4';
        $target = $dir . '/' . $filename;

        [$code] = self::execProcess([
            $ffmpeg, '-y',
            '-i', $videoAbsPath,
            '-vf', 'scale=min(1280\\,iw):-2',
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', '26',
            '-pix_fmt', 'yuv420p',
            '-c:a', 'aac',
            '-b:a', '96k',
            '-movflags', '+faststart',
            $target,
        ]);
        if ($code !== 0 || !is_file($target) || (int) filesize($target) === 0) {
            @unlink($target);
            return null;
        }
        @chmod($target, 0640);
        return $subdir . '/' . $filename;
    }

    /**
     * 用 ffmpeg 合成柔和舒缓的五声调式氛围配乐（WAV 临时文件，调用方用后清理）。
     */
    public static function generateAmbientAudio(int $durationSeconds): ?string
    {
        $ffmpeg = self::ffmpegPath();
        if ($ffmpeg === null) {
            return null;
        }
        $dur = max(3, min(180, $durationSeconds));
        $tmp = sys_get_temp_dir() . '/yxt-ambient-' . bin2hex(random_bytes(8)) . '.wav';
        $fadeOutStart = max(1, $dur - 2);
        $expr = '0.12*sin(2*PI*220*t)+0.08*sin(2*PI*261.63*t)+0.06*sin(2*PI*329.63*t)';

        [$code] = self::execProcess([
            $ffmpeg, '-y',
            '-f', 'lavfi',
            '-i', "aevalsrc={$expr}:d={$dur}:s=44100",
            '-af', "afade=t=in:st=0:d=1.2,afade=t=out:st={$fadeOutStart}:d=1.8",
            $tmp,
        ]);
        if ($code !== 0 || !is_file($tmp) || (int) filesize($tmp) === 0) {
            @unlink($tmp);
            return null;
        }
        return $tmp;
    }

    public static function deleteRelative(?string $relativePath): void
    {
        if ($relativePath !== null && $relativePath !== '') {
            FilePathPolicy::deleteExisting(Storage::uploadsPath(), $relativePath);
        }
    }

    /**
     * @param list<string> $args
     * @return array{0:int,1:string,2:string}
     */
    private static function execProcess(array $args): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($args, $descriptors, $pipes);
        if (!is_resource($process)) {
            return [1, '', 'unable to start process'];
        }
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        return [$code, $stdout, $stderr];
    }
}
