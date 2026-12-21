<?php
declare(strict_types=1);

use App\Api\Api;
use App\Api\Controllers\AuthController;
use App\Api\Controllers\ClaimController;
use App\Api\Controllers\CosMultipartUploadController;
use App\Api\Controllers\EnhancementsV2Controller;
use App\Api\Controllers\FamilyV2Controller;
use App\Api\Controllers\ManageController;
use App\Api\Controllers\ManageMemorialV2Controller;
use App\Api\Controllers\MediaController;
use App\Api\Controllers\MemberController;
use App\Api\Controllers\MemorialController;
use App\Api\Controllers\ReportController;
use App\Api\Controllers\TributeController;
use App\Core\Router;

/**
 * 小程序 JSON API（v1）。
 * public/index.php 以 is_file + require 取回闭包，并注入主 Router。
 * 每个端点经 Api::route() 包装，异常统一转 JSON（ApiException / internal_error）。
 */
return static function (Router $router): void {
    // 认证（无需 token）
    $router->post('/api/v1/auth/token', Api::route([AuthController::class, 'token']));
    $router->post('/api/v1/auth/wechat', Api::route([AuthController::class, 'wechat']));
    $router->get('/api/v1/wechat/config', Api::route([AuthController::class, 'wechatConfig']));
    $router->post('/api/v1/auth/phone/send', Api::route([AuthController::class, 'phoneSend']));
    $router->post('/api/v1/auth/phone/login', Api::route([AuthController::class, 'phoneLogin']));

    // 认证（需 Bearer token）
    $router->post('/api/v1/auth/logout', Api::route([AuthController::class, 'logout']), ['api-auth']);
    $router->get('/api/v1/me', Api::route([AuthController::class, 'me']), ['api-auth']);
    $router->post('/api/v1/auth/wechat/qr/scan', Api::route([AuthController::class, 'wechatQrScan']), ['api-auth']);
    $router->post('/api/v1/auth/wechat/qr/confirm', Api::route([AuthController::class, 'wechatQrConfirm']), ['api-auth']);

    // 签名媒体（小程序 image/video 标签无法带 Authorization 头，走短时签名 URL）
    $router->get('/api/v1/media/{id}', Api::route([MediaController::class, 'show']));

    // 内容读取
    $router->get('/api/v1/memorials', Api::route([MemorialController::class, 'index']));
    $router->get('/api/v1/memorials/{slug}', Api::route([MemorialController::class, 'show']), ['api-optional-auth']);
    $router->get('/api/v1/memorials/{slug}/articles/{id}', Api::route([MemorialController::class, 'article']), ['api-optional-auth']);

    // 互动
    $router->post('/api/v1/memorials/{slug}/tribute', Api::route([TributeController::class, 'tribute']), ['api-auth']);
    $router->get('/api/v1/memorials/{slug}/messages', Api::route([TributeController::class, 'messages']), ['api-optional-auth']);
    $router->post('/api/v1/memorials/{slug}/message', Api::route([TributeController::class, 'message']), ['api-auth']);

    // 投诉与举报（活人被祭拜等紧急场景；无需验证码，按 IP 限流）
    $router->post('/api/v1/reports', Api::route([ReportController::class, 'store']), ['api-auth']);

    // 申领与管理
    $router->post('/api/v1/memorials/{slug}/claim', Api::route([ClaimController::class, 'store']), ['api-auth']);
    $router->get('/api/v1/manage/memorials', Api::route([ManageController::class, 'index']), ['api-auth']);
    $router->post('/api/v1/manage/memorials', Api::route([ManageController::class, 'store']), ['api-auth']);

    // v3.0 Batch A：纪念馆移动编辑（资料 / 生平事件 / 纪念文章）
    $router->post('/api/v1/manage/memorials/{id}/edit', Api::route([ManageMemorialV2Controller::class, 'updateProfile']), ['api-auth']);
    $router->get('/api/v1/manage/memorials/{id}/life', Api::route([ManageMemorialV2Controller::class, 'life']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/life-events', Api::route([ManageMemorialV2Controller::class, 'createLifeEvent']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/life-events/{eventId}/edit', Api::route([ManageMemorialV2Controller::class, 'updateLifeEvent']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/life-events/{eventId}/delete', Api::route([ManageMemorialV2Controller::class, 'deleteLifeEvent']), ['api-auth']);
    $router->get('/api/v1/manage/memorials/{id}/articles', Api::route([ManageMemorialV2Controller::class, 'articles']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/articles', Api::route([ManageMemorialV2Controller::class, 'createArticle']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/articles/{articleId}/edit', Api::route([ManageMemorialV2Controller::class, 'updateArticle']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/articles/{articleId}/delete', Api::route([ManageMemorialV2Controller::class, 'deleteArticle']), ['api-auth']);

    // 馆主成员管理
    $router->get('/api/v1/manage/memorials/{id}/members', Api::route([MemberController::class, 'index']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/members/invite', Api::route([MemberController::class, 'invite']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/members/{memberId}/role', Api::route([MemberController::class, 'updateRole']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/members/{memberId}/remove', Api::route([MemberController::class, 'remove']), ['api-auth']);
    $router->post('/api/v1/manage/memorials/{id}/invitations/{invitationId}/revoke', Api::route([MemberController::class, 'revokeInvitation']), ['api-auth']);

    // 2.0 家族业务：与 Web 端共用 Service + Policy，全部要求 Bearer token。

    $router->get('/api/v1/families', Api::route([FamilyV2Controller::class, 'families']), ['api-auth']);
    $router->post('/api/v1/families', Api::route([FamilyV2Controller::class, 'createFamily']), ['api-auth']);
    $router->post('/api/v1/invitations/accept', Api::route([FamilyV2Controller::class, 'acceptInvitation']), ['api-auth']);
    $router->get('/api/v1/persons/{id}', Api::route([FamilyV2Controller::class, 'person']), ['api-auth']);
    // v3.0 Batch C：人物/支系移动维护
    $router->post('/api/v1/persons/{id}/edit', Api::route([FamilyV2Controller::class, 'updatePerson']), ['api-auth']);
    $router->post('/api/v1/persons/{id}/delete', Api::route([FamilyV2Controller::class, 'deletePerson']), ['api-auth']);
    $router->post('/api/v1/persons/{id}/restore', Api::route([FamilyV2Controller::class, 'restorePerson']), ['api-auth']);
    $router->post('/api/v1/persons/{id}/transfer', Api::route([FamilyV2Controller::class, 'transferPerson']), ['api-auth']);
    $router->get('/api/v1/archives/{id}', Api::route([FamilyV2Controller::class, 'archive']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/edit', Api::route([FamilyV2Controller::class, 'updateArchive']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/restore', Api::route([FamilyV2Controller::class, 'restoreArchive']), ['api-auth']);
    // v3.0 Batch B：档案移动维护
    $router->post('/api/v1/archives/{id}/delete-request', Api::route([FamilyV2Controller::class, 'deleteArchive']), ['api-auth']);
    $router->get('/api/v1/archives/{id}/versions', Api::route([FamilyV2Controller::class, 'archiveVersions']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/rollback', Api::route([FamilyV2Controller::class, 'rollbackArchive']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/tags', Api::route([FamilyV2Controller::class, 'addArchiveTag']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/persons', Api::route([FamilyV2Controller::class, 'linkArchivePerson']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/upload-token', Api::route([FamilyV2Controller::class, 'archiveUploadToken']), ['api-auth']);
    // v3.2.0 Phase 2.1.2：COS Multipart 业务上传（Bearer token；服务端转发分片）
    $router->post('/api/v1/uploads/multipart', Api::route([CosMultipartUploadController::class, 'create']), ['api-auth']);
    $router->get('/api/v1/uploads/multipart/{uploadKey}', Api::route([CosMultipartUploadController::class, 'status']), ['api-auth']);
    $router->get('/api/v1/uploads/multipart/{uploadKey}/status', Api::route([CosMultipartUploadController::class, 'status']), ['api-auth']);
    $router->get('/api/v1/uploads/multipart/{uploadKey}/parts', Api::route([CosMultipartUploadController::class, 'parts']), ['api-auth']);
    $router->post('/api/v1/uploads/multipart/{uploadKey}/part/{partNumber}', Api::route([CosMultipartUploadController::class, 'part']), ['api-auth']);
    $router->post('/api/v1/uploads/multipart/{uploadKey}/complete', Api::route([CosMultipartUploadController::class, 'complete']), ['api-auth']);
    $router->post('/api/v1/uploads/multipart/{uploadKey}/abort', Api::route([CosMultipartUploadController::class, 'abort']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/files', Api::route([FamilyV2Controller::class, 'uploadArchiveFile']), ['api-auth']);
    $router->post('/api/v1/families/{familyId}/archives/bulk', Api::route([FamilyV2Controller::class, 'bulkArchives']), ['api-auth']);
    $router->get('/api/v1/ai/workflows/{id}', Api::route([FamilyV2Controller::class, 'workflow']), ['api-auth']);
    $router->post('/api/v1/ai/workflows/{id}/cancel', Api::route([FamilyV2Controller::class, 'cancelWorkflow']), ['api-auth']);
    $router->post('/api/v1/ai/facts/{id}/review', Api::route([FamilyV2Controller::class, 'reviewFact']), ['api-auth']);
    $router->post('/api/v1/ai/facts/{id}/dispute', Api::route([FamilyV2Controller::class, 'disputeFact']), ['api-auth']);
    $router->get('/api/v1/notifications', Api::route([FamilyV2Controller::class, 'notifications']), ['api-auth']);
    $router->get('/api/v1/me/todos', Api::route([FamilyV2Controller::class, 'todos']), ['api-auth']);
    $router->get('/api/v1/me/overview', Api::route([FamilyV2Controller::class, 'overview']), ['api-auth']);
    $router->get('/api/v1/me/memory', Api::route([FamilyV2Controller::class, 'memory']), ['api-auth']);
    $router->get('/api/v1/me/archives', Api::route([FamilyV2Controller::class, 'myArchives']), ['api-auth']);
    $router->get('/api/v1/me/ai-tasks', Api::route([FamilyV2Controller::class, 'myAiTasks']), ['api-auth']);
    $router->get('/api/v1/me/contributions', Api::route([FamilyV2Controller::class, 'contributions']), ['api-auth']);
    $router->post('/api/v1/notifications/read-all', Api::route([FamilyV2Controller::class, 'readAllNotifications']), ['api-auth']);
    $router->post('/api/v1/notifications/{id}/read', Api::route([FamilyV2Controller::class, 'readNotification']), ['api-auth']);

    $router->get('/api/v1/families/{id}', Api::route([FamilyV2Controller::class, 'family']), ['api-auth']);
    $router->get('/api/v1/families/{id}/members', Api::route([FamilyV2Controller::class, 'members']), ['api-auth']);
    $router->post('/api/v1/families/{id}/invitations', Api::route([FamilyV2Controller::class, 'invite']), ['api-auth']);
    $router->get('/api/v1/families/{id}/persons', Api::route([FamilyV2Controller::class, 'persons']), ['api-auth']);
    $router->get('/api/v1/families/{id}/persons/deleted', Api::route([FamilyV2Controller::class, 'deletedPersons']), ['api-auth']);
    $router->post('/api/v1/families/{id}/persons', Api::route([FamilyV2Controller::class, 'createPerson']), ['api-auth']);
    // v3.0 Batch C：人物合并 / 支系移动维护（v3.2 增加候选审核与撤销）
    $router->get('/api/v1/families/{id}/person-merge/candidates', Api::route([FamilyV2Controller::class, 'mergeCandidates']), ['api-auth']);
    $router->post('/api/v1/families/{id}/person-merge/candidates/{candidateId}/review', Api::route([FamilyV2Controller::class, 'reviewMergeCandidate']), ['api-auth']);
    $router->get('/api/v1/families/{id}/person-merges', Api::route([FamilyV2Controller::class, 'mergeLogs']), ['api-auth']);
    $router->post('/api/v1/families/{id}/person-merges/{mergeId}/restore', Api::route([FamilyV2Controller::class, 'restoreMerge']), ['api-auth']);
    $router->post('/api/v1/families/{id}/persons/{pid}/merge/{dupId}', Api::route([FamilyV2Controller::class, 'mergePersons']), ['api-auth']);
    $router->post('/api/v1/families/{id}/persons/{pid}/branch', Api::route([FamilyV2Controller::class, 'assignBranch']), ['api-auth']);
    $router->post('/api/v1/families/{id}/branches', Api::route([FamilyV2Controller::class, 'createBranch']), ['api-auth']);
    $router->get('/api/v1/families/{id}/branches', Api::route([FamilyV2Controller::class, 'branches']), ['api-auth']);
    $router->post('/api/v1/families/{id}/branches/{branchId}/edit', Api::route([FamilyV2Controller::class, 'updateBranch']), ['api-auth']);
    $router->post('/api/v1/families/{id}/branches/{branchId}/delete', Api::route([FamilyV2Controller::class, 'deleteBranch']), ['api-auth']);
    $router->post('/api/v1/families/{id}/persons/{pid}/branch', Api::route([FamilyV2Controller::class, 'assignBranch']), ['api-auth']);
    $router->get('/api/v1/families/{id}/genealogy', Api::route([FamilyV2Controller::class, 'genealogy']), ['api-auth']);
    $router->post('/api/v1/families/{id}/relationships', Api::route([FamilyV2Controller::class, 'submitRelationship']), ['api-auth']);
    $router->post('/api/v1/families/{id}/relationships/{relationId}/review', Api::route([FamilyV2Controller::class, 'reviewRelationship']), ['api-auth']);
    $router->get('/api/v1/families/{id}/archives', Api::route([FamilyV2Controller::class, 'archives']), ['api-auth']);
    $router->post('/api/v1/families/{id}/archives', Api::route([FamilyV2Controller::class, 'createArchive']), ['api-auth']);
    $router->post('/api/v1/families/{id}/ai/workflows', Api::route([FamilyV2Controller::class, 'createWorkflow']), ['api-auth']);
    $router->get('/api/v1/families/{id}/ai/sessions', Api::route([FamilyV2Controller::class, 'oralSessions']), ['api-auth']);
    $router->post('/api/v1/families/{id}/ai/sessions', Api::route([FamilyV2Controller::class, 'createOralSession']), ['api-auth']);
    $router->get('/api/v1/ai/sessions/{id}', Api::route([FamilyV2Controller::class, 'oralSession']), ['api-auth']);
    $router->post('/api/v1/ai/sessions/{id}/consent', Api::route([FamilyV2Controller::class, 'sessionConsent']), ['api-auth']);
    $router->post('/api/v1/ai/sessions/{id}/transcribe', Api::route([FamilyV2Controller::class, 'transcribeSession']), ['api-auth']);
    $router->get('/api/v1/ai/sessions/{id}/segments', Api::route([FamilyV2Controller::class, 'sessionSegments']), ['api-auth']);
    $router->post('/api/v1/ai/sessions/{id}/segments', Api::route([FamilyV2Controller::class, 'addSegment']), ['api-auth']);
    $router->get('/api/v1/ai/sessions/{id}/export', Api::route([FamilyV2Controller::class, 'exportSession']), ['api-auth']);
    $router->post('/api/v1/ai/segments/{id}/correct', Api::route([FamilyV2Controller::class, 'correctSegment']), ['api-auth']);
    $router->post('/api/v1/ai/segments/{id}/review', Api::route([FamilyV2Controller::class, 'reviewSegment']), ['api-auth']);
    $router->get('/api/v1/families/{id}/events', Api::route([FamilyV2Controller::class, 'events']), ['api-auth']);
    $router->post('/api/v1/families/{id}/events', Api::route([FamilyV2Controller::class, 'createEvent']), ['api-auth']);
    $router->post('/api/v1/family-events/{id}/edit', Api::route([FamilyV2Controller::class, 'updateEvent']), ['api-auth']);
    $router->post('/api/v1/family-events/{id}/archive', Api::route([FamilyV2Controller::class, 'archiveEvent']), ['api-auth']);
    $router->get('/api/v1/families/{id}/exhibitions', Api::route([FamilyV2Controller::class, 'exhibitions']), ['api-auth']);
    $router->post('/api/v1/families/{id}/exhibitions', Api::route([FamilyV2Controller::class, 'createExhibition']), ['api-auth']);
    $router->post('/api/v1/exhibitions/{id}/publish', Api::route([FamilyV2Controller::class, 'publishExhibition']), ['api-auth']);
    // v3.0 Batch D：展馆详情/编辑/展品/章节/下线（移动端运营）
    $router->get('/api/v1/exhibitions/{id}', Api::route([FamilyV2Controller::class, 'exhibition']), ['api-auth']);
    $router->post('/api/v1/exhibitions/{id}/edit', Api::route([FamilyV2Controller::class, 'updateExhibition']), ['api-auth']);
    $router->post('/api/v1/exhibitions/{id}/items', Api::route([FamilyV2Controller::class, 'addExhibitionItem']), ['api-auth']);
    $router->post('/api/v1/exhibition-items/{itemId}/edit', Api::route([FamilyV2Controller::class, 'updateExhibitionItem']), ['api-auth']);
    $router->post('/api/v1/exhibition-items/{itemId}/delete', Api::route([FamilyV2Controller::class, 'removeExhibitionItem']), ['api-auth']);
    $router->post('/api/v1/exhibitions/{id}/chapters', Api::route([FamilyV2Controller::class, 'addExhibitionChapter']), ['api-auth']);
    $router->post('/api/v1/exhibitions/{id}/offline', Api::route([FamilyV2Controller::class, 'offlineExhibition']), ['api-auth']);
    // v3.0 Batch D：家族编辑/状态/成员
    $router->post('/api/v1/families/{id}/edit', Api::route([FamilyV2Controller::class, 'updateFamily']), ['api-auth']);
    $router->post('/api/v1/families/{id}/status/{action}', Api::route([FamilyV2Controller::class, 'familyStatus']), ['api-auth']);

    // v2.2.0 / v2.3.0 移动端与微信小程序对齐接口
    $router->get('/api/v1/anniversaries/upcoming', Api::route([EnhancementsV2Controller::class, 'upcomingAnniversaries']), ['api-auth']);
    $router->get('/api/v1/families/{id}/kinship', Api::route([EnhancementsV2Controller::class, 'kinship']), ['api-auth']);
    $router->get('/api/v1/families/{id}/search', Api::route([EnhancementsV2Controller::class, 'search']), ['api-auth']);
    $router->post('/api/v1/families/{id}/qa', Api::route([EnhancementsV2Controller::class, 'qa']), ['api-auth']);
    $router->get('/api/v1/families/{id}/migration-map', Api::route([EnhancementsV2Controller::class, 'migrationMap']), ['api-auth']);
    $router->get('/api/v1/families/{id}/heirlooms', Api::route([EnhancementsV2Controller::class, 'heirlooms']), ['api-auth']);
    $router->post('/api/v1/families/{id}/heirlooms', Api::route([EnhancementsV2Controller::class, 'createHeirloom']), ['api-auth']);
    $router->get('/api/v1/families/{id}/capsules', Api::route([EnhancementsV2Controller::class, 'capsules']), ['api-auth']);
    $router->post('/api/v1/families/{id}/capsules', Api::route([EnhancementsV2Controller::class, 'createCapsule']), ['api-auth']);
    $router->get('/api/v1/archives/{id}/voice-notes', Api::route([EnhancementsV2Controller::class, 'voiceNotes']), ['api-auth']);
    $router->post('/api/v1/archives/{id}/voice-notes', Api::route([EnhancementsV2Controller::class, 'createVoiceNote']), ['api-auth']);
    $router->get('/api/v1/memorials/{slug}/private-letters', Api::route([EnhancementsV2Controller::class, 'privateLetters']), ['api-auth']);
    $router->post('/api/v1/memorials/{slug}/private-letters', Api::route([EnhancementsV2Controller::class, 'createPrivateLetter']), ['api-auth']);
    $router->post('/api/v1/notifications/wechat/subscribe', Api::route([EnhancementsV2Controller::class, 'grantWechatSubscribe']), ['api-auth']);
    $router->get('/api/v1/calendar/subscriptions', Api::route([EnhancementsV2Controller::class, 'calendarSubscriptions']), ['api-auth']);
    $router->post('/api/v1/calendar/subscriptions', Api::route([EnhancementsV2Controller::class, 'createCalendarSubscription']), ['api-auth']);
    $router->post('/api/v1/calendar/subscriptions/{id}/revoke', Api::route([EnhancementsV2Controller::class, 'revokeCalendarSubscription']), ['api-auth']);
};
