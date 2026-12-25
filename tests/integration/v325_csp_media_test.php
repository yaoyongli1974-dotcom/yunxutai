<?php
declare(strict_types=1);

use App\Core\SecurityHeaders;

test('v3.2.5 CSP 白名单包含启用对象存储的 COS 域与 bucket 虚拟主机域', static function (): void {
    $oldConfig = $GLOBALS['config'] ?? [];
    try {
        $GLOBALS['config']['storage']['driver'] = 's3';
        $GLOBALS['config']['storage']['s3'] = [
            'endpoint' => 'https://cos.ap-guangzhou.myqcloud.com',
            'bucket' => 'yunxutai-cn-1257719815',
            'region' => 'ap-guangzhou',
            'access_key' => 'test-ak',
            'secret_key' => 'test-sk',
            'prefix' => 'media',
            'public_cdn_base' => '',
        ];
        $origins = SecurityHeaders::objectStorageOrigins();
        check(in_array('https://cos.ap-guangzhou.myqcloud.com', $origins, true), '应包含 COS endpoint origin');
        check(in_array('https://yunxutai-cn-1257719815.cos.ap-guangzhou.myqcloud.com', $origins, true), '应包含 virtual-hosted bucket origin');
    } finally {
        $GLOBALS['config'] = $oldConfig;
    }
});

test('v3.2.5 本地存储时不额外放开外域', static function (): void {
    $oldConfig = $GLOBALS['config'] ?? [];
    try {
        $GLOBALS['config']['storage']['driver'] = 'local';
        $origins = SecurityHeaders::objectStorageOrigins();
        check($origins === [], '本地存储不应放开外域 CSP');
    } finally {
        $GLOBALS['config'] = $oldConfig;
    }
});
