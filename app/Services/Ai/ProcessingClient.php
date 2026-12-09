<?php
declare(strict_types=1);

namespace App\Services\Ai;

use RuntimeException;
use Throwable;

// v2.1.6：ProcessingException 已拆分为独立文件 app/Services/Ai/ProcessingException.php，
// 由自动加载器按需载入，避免多文件重复声明。

/**
 * OCR / 语音转写 Provider 适配层（Round 2 D-01~D-04）。
 *
 * 安全约束：只连接显式配置的 HTTPS Provider；DNS 解析后校验全部 A/AAAA 记录并固定连接 IP
 * （防 DNS rebinding）；禁止重定向；限制文件、请求与响应体积；API Key 不写日志。
 */
final class ProcessingClient
{
    private const ALLOWED = [
        'ocr' => [
            'image/jpeg' => ['jpg', 'jpeg'],
            'image/png' => ['png'],
            'image/tiff' => ['tif', 'tiff'],
            'application/pdf' => ['pdf'],
        ],
        'asr' => [
            'audio/mpeg' => ['mp3'],
            'audio/wav' => ['wav'],
            'audio/x-wav' => ['wav'],
            'audio/mp4' => ['m4a', 'mp4'],
            'audio/x-m4a' => ['m4a'],
            'audio/ogg' => ['ogg'],
            'audio/webm' => ['webm'],
        ],
    ];

    public static function enabled(string $kind): bool
    {
        self::assertKind($kind);
        return (bool) config('ai.' . $kind . '.enabled', false)
            && (string) config('ai.' . $kind . '.base_url', '') !== ''
            && (string) config('ai.' . $kind . '.api_key', '') !== '';
    }

    public static function label(string $kind): string
    {
        return self::enabled($kind) ? (string) config('ai.' . $kind . '.provider', 'custom') : '本地演示';
    }

    /** @return array{provider:string,model:string,protocol:string} */
    public static function describe(string $kind): array
    {
        return [
            'provider' => (string) config('ai.' . $kind . '.provider', 'custom'),
            'model' => (string) config('ai.' . $kind . '.model', ''),
            'protocol' => (string) config('ai.' . $kind . '.protocol', 'custom_json'),
        ];
    }

    /**
     * SSRF 防护（v2.1.6 统一入口）：解析 URL、校验 scheme/userinfo/端口，
     * DNS A/AAAA 全量校验后固定目标 IP。返回的 ip 供 recognize() 用 CURLOPT_RESOLVE 固定连接。
     *
     * @return array{url:string,scheme:string,host:string,port:int,ip:string}
     */
    public static function validateEndpoint(string $url): array
    {
        // 仅在隔离测试环境允许 loopback HTTP；生产永不开启。
        $isProduction = (string) config('app.env', 'local') === 'production';
        $parts = parse_url($url);
        $host = is_array($parts) && isset($parts['host']) ? strtolower(trim((string) $parts['host'], '[]')) : '';
        // 仅放宽显式声明的测试域名；localhost/私网地址仍由统一策略拒绝。
        $allowTest = !$isProduction && self::trustedTestHost($host);
        return ProviderNetworkPolicy::validateEndpoint($url, $allowTest);
    }

    public static function recognize(string $kind, string $absolutePath, string $mimeType, string $prompt = ''): string
    {
        self::assertKind($kind);
        if (!self::enabled($kind)) {
            throw new ProcessingException('validation_error', 'OCR/转写服务尚未在管理后台配置');
        }

        $mime = self::validateFile($kind, $absolutePath, $mimeType);
        $maxBytes = (int) config('ai.processing.max_bytes', $kind === 'asr' ? 52428800 : 20971520);
        if ($maxBytes <= 0) {
            $maxBytes = $kind === 'asr' ? 52428800 : 20971520;
        }
        // v2.1.5：响应体上限与请求文件大小上限分离，全链路统一为 8 MiB。
        $responseMaxBytes = 8388608;
        $tooLarge = [0, false];
        $body = '';
        $size = (int) (@filesize($absolutePath) ?: 0);
        if ($size <= 0 || $size > $maxBytes) {
            throw new ProcessingException('file_too_large', '待处理文件超过大小限制或为空');
        }

        $base = rtrim((string) config('ai.' . $kind . '.base_url'), '/');
        $suffix = (string) config('ai.' . $kind . '.endpoint_path', $kind === 'ocr' ? '/ocr' : '/transcriptions');
        if (!str_starts_with($suffix, '/') || str_contains($suffix, '..')) {
            throw new ProcessingException('validation_error', 'Provider 路径无效');
        }
        $target = self::validateEndpoint($base . $suffix);

        $bytes = file_get_contents($absolutePath, false, null, 0, $maxBytes + 1);
        if ($bytes === false || strlen($bytes) > $maxBytes) {
            throw new ProcessingException('file_too_large', '待处理文件读取失败或超过大小限制');
        }
        $encoded = base64_encode($bytes);
        $protocol = (string) config('ai.' . $kind . '.protocol', 'custom_json');
        $payload = self::buildPayload($protocol, $kind, $mime, $encoded, $prompt);
        if ($payload === false) {
            throw new ProcessingException('invalid_response', '请求内容编码失败');
        }

        $ch = curl_init($target['url']);
        if ($ch === false) {
            throw new ProcessingException('network_error', '无法初始化 Provider 请求', true);
        }
        // v2.1.4：与文本链路共用统一超时配置；LOW_SPEED 用于近似"读取阶段无数据"超时。
        $connectTimeout = max(1, min(60, (int) config('ai.provider_connect_timeout_seconds', 10)));
        $totalTimeout = max(5, min(600, (int) config('ai.provider_total_timeout_seconds', (int) config('ai.timeout', 120))));
        $readTimeout = max(1, min(600, (int) config('ai.provider_read_timeout_seconds', 60)));
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . (string) config('ai.' . $kind . '.api_key'),
        ];
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $totalTimeout,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => $readTimeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $target['ip']],
            CURLOPT_NOSIGNAL => true,
            // v2.5.0：WRITEFUNCTION 会接管响应体，必须自行缓存，否则 curl_exec 只返回 true。
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($responseMaxBytes, &$tooLarge, &$body): int {
                $len = strlen($chunk);
                $tooLarge[0] += $len;
                if ($tooLarge[0] > $responseMaxBytes) {
                    $tooLarge[1] = true;
                    return 0;
                }
                $body .= $chunk;
                return $len;
            },
        ];
        if (defined('CURLOPT_PROTOCOLS')) {
            // 仅隔离测试允许 loopback HTTP（由 validateEndpoint 统一裁决）；生产仍只允许 HTTPS。
            $options[CURLOPT_PROTOCOLS] = $target['scheme'] === 'http'
                ? CURLPROTO_HTTP
                : CURLPROTO_HTTPS;
        }
        if (defined('CURLOPT_REDIR_PROTOCOLS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = 0;
        }
        curl_setopt_array($ch, $options);
        $executed = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($tooLarge[1] === true) {
            // 超限是确定性失败，不重试；错误摘要不含响应正文或凭证。
            throw new ProcessingException('response_too_large', 'Provider 响应体超过最大限制');
        }
        if ($executed === false || $errno !== 0) {
            // libcurl 28 = 操作超时：区分连接阶段与读取阶段；错误原文不含凭证，仅截断记录。
            if ($errno === 28) {
                $category = str_contains(strtolower($error), 'connect') ? 'connect_timeout' : 'read_timeout';
            } else {
                $category = self::networkCategory($error);
            }
            // 请求发出后的读取超时与 TLS 握手失败按结果不确定处理，禁止盲目重试。
            // 仅 DNS 失败与 TCP 建连失败可确认请求未送达；其余类别结果不确定，不重试。
            $retryable = in_array($category, ['dns_error', 'connect_timeout'], true);
            throw new ProcessingException($category, 'Provider 请求失败：' . mb_substr($error, 0, 120), $retryable);
        }
        if (in_array($status, [401, 403, 422], true)) {
            throw new ProcessingException('auth_error', 'Provider 拒绝请求（' . $status . '）');
        }
        if ($status === 429) {
            throw new ProcessingException('rate_limited', 'Provider 限流（429）', true);
        }
        if ($status === 408) {
            // 请求可能已被处理，按结果不确定处理。
            throw new ProcessingException('unknown_result', 'Provider 请求超时（408），结果待核实');
        }
        if ($status < 200 || $status >= 300) {
            // retryable 标志保留给既有调用方与测试（兼容语义）；
            // v2.1.6 实际重试决策由 ProviderRequestRegistry::classify() 覆盖，
            // 5xx 一律登记为 RECONCILIATION_REQUIRED，绝不盲目重发。
            throw new ProcessingException('server_error', 'Provider 返回异常状态（' . $status . '）', $status >= 500);
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new ProcessingException('invalid_response', 'Provider 返回内容不是合法 JSON');
        }
        $text = $decoded['text'] ?? $decoded['result'] ?? $decoded['data']['text'] ?? null;
        if (!is_string($text) && isset($decoded['choices'][0]['message']['content'])) {
            $text = $decoded['choices'][0]['message']['content'];
        }
        if (!is_string($text) || trim($text) === '') {
            throw new ProcessingException('empty_content', 'Provider 未返回可识别文本');
        }
        return mb_substr(trim($text), 0, 50000);
    }

    public static function isRetryable(Throwable $e): bool
    {
        return $e instanceof ProcessingException && $e->retryable;
    }

    private static function buildPayload(string $protocol, string $kind, string $mime, string $encoded, string $prompt): string|false
    {
        $model = (string) config('ai.' . $kind . '.model', '');
        if ($protocol === 'openai_compatible') {
            return json_encode([
                'model' => $model,
                'mime_type' => $mime,
                'file' => $encoded,
                'prompt' => $prompt,
            ], JSON_UNESCAPED_UNICODE);
        }
        if ($protocol === 'provider_specific') {
            $template = (string) config('ai.' . $kind . '.payload_template', '');
            if ($template === '') {
                return false;
            }
            $rendered = strtr($template, [
                '{model}' => $model,
                '{mime_type}' => $mime,
                '{file_base64}' => $encoded,
                '{prompt}' => $prompt,
            ]);
            return json_encode(['model' => $model, 'payload' => $rendered], JSON_UNESCAPED_UNICODE);
        }
        return json_encode([
            'model' => $model,
            'mime_type' => $mime,
            'file_base64' => $encoded,
            'prompt' => $prompt,
        ], JSON_UNESCAPED_UNICODE);
    }

    private static function validateFile(string $kind, string $absolutePath, string $declaredMime): string
    {
        if (!is_file($absolutePath) || !is_readable($absolutePath)) {
            throw new ProcessingException('unsupported_file', '待处理文件不存在或不可读');
        }
        $real = realpath($absolutePath);
        // v2.5.0：原 dirname(__DIR__, 2) 从 app/Services/Ai 得到 app/storage，真实目录在项目根 storage。
        $root = rtrim((string) config('storage.path', (defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 3)) . '/storage'), '/');
        $tmp = rtrim((string) sys_get_temp_dir(), '/');
        $inRoot = $real !== false && ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR));
        $inTmp = $real !== false && ($real === $tmp || str_starts_with($real, $tmp . DIRECTORY_SEPARATOR));
        if ($real === false || !($inRoot || $inTmp)) {
            throw new ProcessingException('unsupported_file', '待处理文件不在允许的存储目录');
        }
        $detected = function_exists('finfo_file')
            ? (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), $real)
            : (string) mime_content_type($real);
        if (!isset(self::ALLOWED[$kind][$detected])) {
            throw new ProcessingException('unsupported_file', '文件类型不支持 OCR/转写');
        }
        $extension = strtolower((string) pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED[$kind][$detected], true)) {
            throw new ProcessingException('unsupported_file', '文件扩展名与真实类型不匹配');
        }
        // 声明 MIME 仅作提示；真实 MIME 以 finfo 为准。
        if ($declaredMime !== '' && $declaredMime !== $detected && !isset(self::ALLOWED[$kind][$declaredMime])) {
            throw new ProcessingException('unsupported_file', '声明的文件类型不受支持');
        }
        return $detected;
    }

    private static function networkCategory(string $error): string
    {
        $lower = strtolower($error);
        if (str_contains($lower, 'could not resolve') || str_contains($lower, 'name resolution')) {
            return 'dns_error';
        }
        if (str_contains($lower, 'ssl') || str_contains($lower, 'certificate') || str_contains($lower, 'tls')) {
            return 'tls_error';
        }
        return 'network_error';
    }

    private static function trustedTestHost(string $host): bool
    {
        // 非生产环境仅放行显式声明的测试域名（仍须通过 DNS/IP 安全检查）。
        return in_array($host, ['provider.test', 'localhost.test'], true);
    }

    // v2.1.6：isBlockedHost()/isBlockedIp() 已上移到 ProviderNetworkPolicy，
    // 所有出站客户端共用同一套 IPv4/IPv6/IPv4-mapped 判定，不再各自维护副本。

    private static function assertKind(string $kind): void
    {
        if (!in_array($kind, ['ocr', 'asr'], true)) {
            throw new RuntimeException('未知的处理类型：' . $kind);
        }
    }
}
