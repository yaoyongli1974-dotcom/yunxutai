<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Db;
use App\Core\FilePathPolicy;
use App\Core\HttpException;
use App\Core\Policy;
use App\Core\Storage;
use RuntimeException;

/**
 * 老照片与数字档案语音附注服务。
 * 支持浏览器一键录音上传（WebM/OGG/MP3/M4A/WAV）或附带口述说明，并可一键触发 AI 转写工作流。
 */
final class VoiceNoteService
{
    private const MAX_AUDIO_BYTES = 15728640; // 15 MiB

    /** @var array<string,string> */
    private const ALLOWED_AUDIO = [
        'audio/webm' => 'webm',
        'video/webm' => 'webm',
        'audio/ogg' => 'ogg',
        'application/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
    ];

    /**
     * @param array<string,mixed>|null $user
     * @return list<array<string,mixed>>
     */
    public static function listForArchive(?array $user, int $archiveId): array
    {
        $archive = ArchiveService::getVisible($user, $archiveId);
        if ($archive === null) {
            return [];
        }
        try {
            return Db::fetchAll(
                'SELECT * FROM archive_voice_notes WHERE archive_id = ? ORDER BY id DESC LIMIT 100',
                [$archiveId]
            );
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string,mixed> $user
     * @param array<string,mixed> $input
     * @param array<string,mixed>|null $audioFile
     * @return array{id:int,workflow_id:?int}
     */
    public static function create(array $user, int $archiveId, array $input, ?array $audioFile): array
    {
        $archive = ArchiveService::getVisible($user, $archiveId);
        if ($archive === null) {
            throw new HttpException(404, '档案不存在');
        }
        $familyId = (int) $archive['family_id'];
        Policy::require('archive.edit', ['family_id' => $familyId, 'resource' => ['type' => 'archive', 'id' => $archiveId]], $user);

        $speaker = trim((string) ($input['speaker_name'] ?? ($user['display_name'] ?? '')));
        if ($speaker === '' || mb_strlen($speaker) > 80) {
            throw new HttpException(422, '请填写讲述人称呼（80 字以内）');
        }
        $transcript = trim((string) ($input['transcript'] ?? ''));
        if (mb_strlen($transcript) > 4000) {
            throw new HttpException(422, '附注文字不能超过 4000 字');
        }
        $fileId = isset($input['file_id']) && (int) $input['file_id'] > 0 ? (int) $input['file_id'] : null;
        $durationSec = isset($input['duration_sec']) && (int) $input['duration_sec'] > 0
            ? min(3600, (int) $input['duration_sec'])
            : null;

        $audioPath = null;
        $audioMime = null;
        $audioSize = 0;

        $hasAudio = is_array($audioFile) && (($audioFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);
        if ($hasAudio) {
            if (($audioFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                throw new HttpException(422, '录音文件上传失败，请重试');
            }
            $tmp = (string) ($audioFile['tmp_name'] ?? '');
            if ($tmp === '' || !is_file($tmp)) {
                throw new HttpException(422, '无效的录音文件');
            }
            $audioSize = (int) ($audioFile['size'] ?? filesize($tmp));
            if ($audioSize <= 0 || $audioSize > self::MAX_AUDIO_BYTES) {
                throw new HttpException(422, '录音文件大小需在 15 MB 以内');
            }
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = (string) $finfo->file($tmp);
            if (!isset(self::ALLOWED_AUDIO[$detected])) {
                throw new HttpException(422, '不支持的音频格式（仅支持 WebM / OGG / MP3 / M4A / WAV）');
            }
            $ext = self::ALLOWED_AUDIO[$detected];
            $subdir = 'voice/' . date('Y/m');
            $dir = Storage::uploadsPath($subdir);
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new RuntimeException('无法创建语音存储目录');
            }
            $filename = bin2hex(random_bytes(16)) . '.' . $ext;
            $target = $dir . '/' . $filename;
            $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $target) : copy($tmp, $target);
            if (!$moved) {
                throw new RuntimeException('保存录音文件失败');
            }
            @chmod($target, 0640);
            $audioPath = $subdir . '/' . $filename;
            $audioMime = $detected === 'video/webm' ? 'audio/webm' : $detected;
        }

        if ($audioPath === null && $transcript === '') {
            throw new HttpException(422, '请先录制/上传一段语音，或填写语音附注文字');
        }

        // v2.5.0：先落库语音附注，工作流才能携带 voice_note_id，转写结果可确定回写。
        $id = Db::insert('archive_voice_notes', [
            'family_id' => $familyId,
            'archive_id' => $archiveId,
            'file_id' => $fileId,
            'speaker_name' => $speaker,
            'audio_disk_path' => $audioPath,
            'audio_mime' => $audioMime,
            'audio_size_bytes' => $audioSize,
            'duration_sec' => $durationSec,
            'transcript' => $transcript !== '' ? $transcript : null,
            'workflow_id' => null,
            'created_by' => (int) $user['id'],
        ]);

        $workflowId = null;
        if (!empty($input['trigger_transcribe'])
            && Policy::can('ai.workflow.create', ['family_id' => $familyId, 'resource' => null], $user)) {
            try {
                $wfType = $audioPath !== null ? 'transcribe_audio' : 'extract_facts';
                $workflowId = AiWorkflowService::create($user, $familyId, $wfType, [
                    'archive_id' => $archiveId,
                    'voice_note_id' => $id,
                    'speaker_name' => $speaker,
                    'audio_path' => $audioPath,
                    'text' => $transcript !== '' ? $transcript : ('讲述人 ' . $speaker . ' 的照片语音附注'),
                ]);
                Db::update('archive_voice_notes', ['workflow_id' => $workflowId], 'id = ?', [$id]);
            } catch (\Throwable) {
                $workflowId = null;
            }
        }

        Audit::log('archive.voice_note.create', 'archive', $archiveId, [
            'voice_note_id' => $id,
            'has_audio' => $audioPath !== null,
            'workflow_id' => $workflowId,
        ], (int) $user['id']);

        return ['id' => $id, 'workflow_id' => $workflowId];
    }

    /**
     * 授权播放校验：未授权统一 404，路径强制经过 FilePathPolicy。
     *
     * @param array<string,mixed>|null $user
     * @return array{path:string,mime:string}
     */
    public static function resolveAudioForPlayback(?array $user, int $noteId): array
    {
        $row = Db::fetch('SELECT * FROM archive_voice_notes WHERE id = ? LIMIT 1', [$noteId]);
        if ($row === null || empty($row['audio_disk_path'])) {
            throw new HttpException(404, '语音附注不存在');
        }
        $archive = ArchiveService::getVisible($user, (int) $row['archive_id']);
        if ($archive === null) {
            throw new HttpException(404, '语音附注不存在');
        }
        Policy::require('file.download', ['family_id' => (int) $row['family_id'], 'resource' => ['type' => 'archive', 'id' => (int) $row['archive_id']]], $user);
        $real = FilePathPolicy::resolveExisting(Storage::uploadsPath(), (string) $row['audio_disk_path'], self::MAX_AUDIO_BYTES);
        return [
            'path' => $real,
            'mime' => (string) ($row['audio_mime'] ?: 'audio/webm'),
        ];
    }
}
