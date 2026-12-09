<?php
declare(strict_types=1);

/**
 * v2.5.0 闭环修复 Batch 3（A4–A8）回归测试。
 * 覆盖：Provider 响应体读取与存储路径、语音附注转写链路、AI 候选事实落库、
 * AI 未启用时家族问答降级、CLI Worker 加载后台 AI 设置。
 */

$GLOBALS['v250_batch3_mock'] = null;

/** 启动一个仅供测试的 Provider Mock HTTP Server。 */
function v250_batch3_start_mock(): array
{
    if (is_array($GLOBALS['v250_batch3_mock'])) {
        return $GLOBALS['v250_batch3_mock'];
    }
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        throw new RuntimeException('无法分配 Mock 端口');
    }
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    fclose($probe);
    if ($port <= 0) {
        throw new RuntimeException('无法分配 Mock 端口');
    }
    $log = sys_get_temp_dir() . '/v250-batch3-mock-' . getmypid() . '.log';
    $proc = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/mock-provider-server.php'],
        [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes
    );
    if (!is_resource($proc)) {
        throw new RuntimeException('无法启动 Mock Provider');
    }
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(50000);
    }
    $GLOBALS['v250_batch3_mock'] = ['port' => $port, 'proc' => $proc];
    register_shutdown_function(static function () use ($proc): void {
        if (is_resource($proc)) {
            proc_terminate($proc);
        }
    });
    return $GLOBALS['v250_batch3_mock'];
}

/** 生成一个最小合法 WAV，供语音附注真实类型校验使用。 */
function v250_batch3_wav(string $path): void
{
    $data = str_repeat("\0", 1600);
    $header = 'RIFF' . pack('V', 36 + strlen($data)) . 'WAVE'
        . 'fmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1)
        . pack('V', 8000) . pack('V', 16000) . pack('v', 2) . pack('v', 16)
        . 'data' . pack('V', strlen($data));
    file_put_contents($path, $header . $data);
}

test('v2.5 A4 Provider 文件校验接受项目 storage 目录', function (): void {
    $png = BASE_PATH . '/storage/v250-ocr-' . bin2hex(random_bytes(4)) . '.png';
    if (!is_dir(dirname($png))) {
        mkdir(dirname($png), 0775, true);
    }
    file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', true));
    try {
        $method = new ReflectionMethod(\App\Services\Ai\ProcessingClient::class, 'validateFile');
        $method->setAccessible(true);
        $mime = $method->invoke(null, 'ocr', $png, 'image/png');
        check($mime === 'image/png', '项目 storage 内文件被错误拒绝或类型识别失败：' . (string) $mime);
    } finally {
        @unlink($png);
    }
});

test('v2.5 A5 语音附注可创建转写任务并回写转写稿', function (): void {
    \App\Core\Settings::set('ai.enabled', '1');
    \App\Core\Settings::set('ai.provider', 'demo');
    \App\Core\Settings::set('ai.asr.enabled', null);
    \App\Core\Settings::reset();

    $owner = make_family_user('v250-b3-voice');
    $familyId = \App\Services\FamilyService::create($owner, '语音闭环家族', 'v250-b3-voice-' . bin2hex(random_bytes(3)));
    $archiveId = \App\Services\ArchiveService::create($owner, $familyId, [
        'title' => '老照片', 'archive_type' => 'photo', 'privacy' => 'private',
    ]);
    $tmp = sys_get_temp_dir() . '/v250-voice-' . bin2hex(random_bytes(4)) . '.wav';
    v250_batch3_wav($tmp);
    try {
        $created = \App\Services\VoiceNoteService::create($owner, $archiveId, [
            'speaker_name' => '祖父', 'trigger_transcribe' => '1',
        ], [
            'name' => 'voice.wav', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($tmp), 'type' => 'audio/wav',
        ]);
        check($created['id'] > 0, '语音附注未创建');
        check((int) $created['workflow_id'] > 0, '语音附注未创建转写工作流');
        $workflowId = (int) $created['workflow_id'];
        check(db_count('archive_voice_notes', 'id = ? AND workflow_id = ?', [$created['id'], $workflowId]) === 1, '语音附注未关联工作流');
        $claim = \App\Services\AiWorkflowService::claimOneById($workflowId, 'v250-b3-voice-worker');
        check($claim !== null, '转写任务无法领取');
        \App\Services\AiWorkflowService::process($workflowId, 'v250-b3-voice-worker', (int) $claim['lock_version']);
        $wf = \App\Services\AiWorkflowService::find($workflowId);
        check(($wf['status'] ?? '') === 'completed', '转写任务未完成：' . ($wf['status'] ?? ''));
        $transcript = (string) \App\Core\Db::value('SELECT transcript FROM archive_voice_notes WHERE id = ?', [$created['id']]);
        check(str_contains($transcript, '讲述人 祖父'), '转写结果未回写语音附注：' . $transcript);
    } finally {
        \App\Core\Settings::set('ai.asr.enabled', null);
        \App\Core\Settings::reset();
        @unlink($tmp);
    }
});

test('v2.5 A6 AI 工作流完成后候选事实自动落库待审核', function (): void {
    \App\Core\Settings::set('ai.enabled', '1');
    \App\Core\Settings::set('ai.provider', 'demo');
    \App\Core\Settings::reset();
    $owner = make_family_user('v250-b3-fact');
    $familyId = \App\Services\FamilyService::create($owner, '事实落库家族', 'v250-b3-fact-' . bin2hex(random_bytes(3)));
    $archiveId = \App\Services\ArchiveService::create($owner, $familyId, ['title' => '家书', 'privacy' => 'private']);
    $workflowId = \App\Services\AiWorkflowService::create($owner, $familyId, 'extract_facts', [
        'archive_id' => $archiveId,
        'text' => "2020年5月，父亲与母亲回到老家。\n1978年3月，祖父迁居县城。",
    ]);
    $claim = \App\Services\AiWorkflowService::claimOneById($workflowId, 'v250-b3-fact-worker');
    check($claim !== null, '事实提取任务无法领取');
    \App\Services\AiWorkflowService::process($workflowId, 'v250-b3-fact-worker', (int) $claim['lock_version']);
    $wf = \App\Services\AiWorkflowService::find($workflowId);
    check(($wf['status'] ?? '') === 'completed', '事实提取任务未完成：' . ($wf['status'] ?? ''));
    $facts = \App\Core\Db::fetchAll('SELECT * FROM memory_facts WHERE workflow_id = ? ORDER BY id', [$workflowId]);
    check(count($facts) >= 3, '候选事实未落库，实际 ' . count($facts) . ' 条');
    foreach ($facts as $fact) {
        check((string) $fact['verification_status'] === 'pending', '候选事实不应直接确认');
        check((string) $fact['review_status'] === 'pending', '候选事实应等待审核');
        check((int) $fact['source_archive_id'] === $archiveId, '候选事实未关联来源档案');
        check((int) $fact['submitted_by'] === (int) $owner['id'], '候选事实提交人错误');
    }
    $panel = \App\Services\AiWorkflowService::facts($familyId);
    check(count(array_filter($panel, static fn (array $f): bool => (int) $f['workflow_id'] === $workflowId)) >= 3, '候选事实面板应可见');
});

test('v2.5 A7 AI 未启用时家族问答降级为本地检索而不报错', function (): void {
    \App\Core\Settings::set('ai.enabled', '0');
    \App\Core\Settings::reset();
    $owner = make_family_user('v250-b3-qa');
    $familyId = \App\Services\FamilyService::create($owner, '问答家族', 'v250-b3-qa-' . bin2hex(random_bytes(3)));
    \App\Services\FamilyPersonService::create($owner, $familyId, [
        'name' => 'QA人物', 'privacy' => 'family', 'death_date' => '2000-01-01', 'is_deceased' => 1,
    ]);
    try {
        $result = \App\Services\FamilyQaService::ask($owner, $familyId, 'QA人物 是谁');
        check(($result['mode'] ?? '') === 'local_rag', 'AI 关闭时应降级本地检索，实际：' . ($result['mode'] ?? ''));
        check(($result['ai_enabled'] ?? true) === false, 'AI 关闭状态未返回');
        check(($result['answer'] ?? '') !== '', '本地检索不应返回空答案');
    } finally {
        \App\Core\Settings::set('ai.enabled', '1');
        \App\Core\Settings::reset();
    }
});

test('v2.5 A8 CLI Worker 启动时加载后台 AI 设置', function (): void {
    \App\Core\Settings::set('ai.enabled', '1');
    \App\Core\Settings::set('ai.provider', 'demo');
    \App\Core\Settings::set('ai.text_model', 'v250-worker-model');
    \App\Core\Settings::reset();
    $logFile = BASE_PATH . '/storage/logs/ai-workflow-worker.log';
    $before = is_file($logFile) ? (int) filesize($logFile) : 0;
    $cmd = 'cd ' . escapeshellarg(BASE_PATH) . ' && timeout 30 php bin/ai-workflow-worker.php --once --limit=1 2>&1';
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);
    try {
        check($code === 0, 'Worker 运行失败：' . implode(' ', array_slice($output, -3)));
        $handle = @fopen($logFile, 'r');
        check($handle !== false, 'Worker 日志不存在');
        fseek($handle, $before);
        $started = null;
        while (($line = fgets($handle)) !== false) {
            $row = json_decode(trim($line), true);
            if (is_array($row) && ($row['event'] ?? '') === 'started') {
                $started = $row;
            }
        }
        fclose($handle);
        check(is_array($started), 'Worker 未记录 started 日志');
        check(($started['ai_enabled'] ?? false) === true, 'Worker 未加载 ai.enabled');
        check(($started['ai_provider'] ?? '') === 'demo', 'Worker 未加载 ai.provider');
        check(($started['ai_text_model'] ?? '') === 'v250-worker-model', 'Worker 未加载 ai.text_model');
    } finally {
        \App\Core\Settings::set('ai.provider', null);
        \App\Core\Settings::set('ai.text_model', null);
        \App\Core\Settings::reset();
    }
});
