<?php
declare(strict_types=1);

/**
 * v2.5.0 迁移：家族邀请邮箱改为可选。
 *
 * 留空表示公开链接邀请，任何已登录用户均可凭链接加入；
 * 填写邮箱时仍只允许该邮箱账号接受。MODIFY COLUMN 可重复执行。
 */
return [
    'version' => '20261210_002',
    'name' => 'family_invitation_optional_email',
    'sql' => [
        'ALTER TABLE family_invitations MODIFY COLUMN email VARCHAR(190) DEFAULT NULL',
    ],
];
