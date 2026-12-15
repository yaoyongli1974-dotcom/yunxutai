<?php
declare(strict_types=1);

use App\Core\Policy;
use App\Services\ArchiveService;
use App\Services\FamilyService;

/**
 * v3.1 修复回归：private 家族内的 public 档案，家族成员（含 owner）必须可见。
 *
 * 旧逻辑 `privacy=public && family.privacy=public` 会把 private 家族的 public 档案
 * 连同 owner 一起隐藏，导致小程序档案/展馆功能在默认（private）家族下不可用。
 */

test('v3.1 私密家族的公开档案对 owner 可见', function (): void {
    $owner = make_family_user('arch-owner');
    $familyId = FamilyService::create($owner, 'v3.1 档案家族', 'v31-arch-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '公开但归属私密家族的档案',
        'privacy' => 'public',
        'archive_type' => 'photo',
    ]);

    check(Policy::canViewResource('archive', $archiveId, (int) $owner['id']), 'owner 应能看到本家族的 public 档案');
});

test('v3.1 私密家族的公开档案对非成员不可见', function (): void {
    $owner = make_family_user('arch-owner2');
    $outsider = make_family_user('arch-out');
    $familyId = FamilyService::create($owner, 'v3.1 档案家族二', 'v31-arch2-' . bin2hex(random_bytes(3)), ['privacy' => 'private']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '私密家族里的公开档案',
        'privacy' => 'public',
        'archive_type' => 'photo',
    ]);

    check(!Policy::canViewResource('archive', $archiveId, (int) $outsider['id']), '非成员不应看到私密家族的档案');
});

test('v3.1 公开家族的公开档案对非成员可见', function (): void {
    $owner = make_family_user('arch-owner3');
    $outsider = make_family_user('arch-out3');
    $familyId = FamilyService::create($owner, 'v3.1 公开家族', 'v31-arch3-' . bin2hex(random_bytes(3)), ['privacy' => 'public']);
    $archiveId = ArchiveService::create($owner, $familyId, [
        'title' => '公开家族的公开档案',
        'privacy' => 'public',
        'archive_type' => 'photo',
    ]);

    check(Policy::canViewResource('archive', $archiveId, (int) $outsider['id']), '公开家族的 public 档案对访客可见');
});
