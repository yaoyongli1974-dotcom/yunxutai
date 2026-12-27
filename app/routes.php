<?php
declare(strict_types=1);

use App\Controllers\AccountController;
use App\Controllers\AiWorkshopController;
use App\Controllers\BillingController;
use App\Controllers\CalendarController;
use App\Controllers\ChunkUploadController;
use App\Controllers\CosMultipartUploadController;
use App\Controllers\ExhibitionController;
use App\Controllers\NotificationController;
use App\Controllers\TimelineController;
use App\Controllers\Admin\ClaimController as AdminClaimController;
use App\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Controllers\Admin\DataRequestController as AdminDataRequestController;
use App\Controllers\Admin\AiJobController as AdminAiJobController;
use App\Controllers\Admin\AiOrderController as AdminAiOrderController;
use App\Controllers\Admin\AiServiceController as AdminAiServiceController;
use App\Controllers\Admin\AuthSettingsController as AdminAuthSettingsController;
use App\Controllers\Admin\FamilyController as AdminFamilyController;
use App\Controllers\Admin\ArchiveController as AdminArchiveController;
use App\Controllers\Admin\ExhibitionController as AdminExhibitionController;
use App\Controllers\Admin\QuotaController as AdminQuotaController;
use App\Controllers\Admin\PaymentSettingsController as AdminPaymentSettingsController;
use App\Controllers\Admin\PaymentTransactionController as AdminPaymentTransactionController;
use App\Controllers\Admin\WechatSettingsController as AdminWechatSettingsController;
use App\Controllers\Admin\GovernanceController as AdminGovernanceController;
use App\Controllers\Admin\InstitutionController as AdminInstitutionController;
use App\Controllers\Admin\LogController as AdminLogController;
use App\Controllers\Admin\MemorialController as AdminMemorialController;
use App\Controllers\Admin\ModerationController as AdminModerationController;
use App\Controllers\Admin\OssSettingsController as AdminOssSettingsController;
use App\Controllers\Admin\StorageBackendsController as AdminStorageBackendsController;
use App\Controllers\Admin\ReportController as AdminReportController;
use App\Controllers\Admin\ServiceController as AdminServiceController;
use App\Controllers\Admin\SiteSettingsController as AdminSiteSettingsController;
use App\Controllers\Admin\SpaceSettingsController as AdminSpaceSettingsController;
use App\Controllers\Admin\UserController as AdminUserController;
use App\Controllers\Admin\VerificationController as AdminVerificationController;
use App\Controllers\AuthController;
use App\Controllers\CollectController;
use App\Controllers\ContributionController;
use App\Controllers\DashboardController;
use App\Controllers\ArchiveController;
use App\Controllers\FamilyController;
use App\Controllers\FamilyPersonController;
use App\Controllers\FamilyQaController;
use App\Controllers\GatheringController;
use App\Controllers\GenealogyController;
use App\Controllers\HeirloomController;
use App\Controllers\HomeController;
use App\Controllers\InstitutionPortalController;
use App\Controllers\InvitationController;
use App\Controllers\Manage\AiController as ManageAiController;
use App\Controllers\Manage\ContentController;
use App\Controllers\Manage\MemberController;
use App\Controllers\Manage\MemorialController as ManageMemorialController;
use App\Controllers\Manage\ModerationController as ManageModerationController;
use App\Controllers\Manage\StewardshipController as ManageStewardshipController;
use App\Controllers\Manage\SubmissionController as ManageSubmissionController;
use App\Controllers\Manage\VerificationController as ManageVerificationController;
use App\Controllers\MediaController;
use App\Controllers\MemorialController;
use App\Controllers\PageController;
use App\Controllers\ReportController;
use App\Controllers\TimeCapsuleController;
use App\Controllers\TributeController;
use App\Controllers\WechatLoginController;
use App\Controllers\WechatOfficialAccountController;
use App\Core\Response;
use App\Core\Router;

/** @var Router $router */
$router = new Router();

// 公共页面
$router->get('/', [HomeController::class, 'index']);
$router->get('/memorials', [HomeController::class, 'memorials']);
$router->get('/m/{slug}', [MemorialController::class, 'show']);
$router->get('/m/{slug}/gallery', [MemorialController::class, 'gallery']);
$router->get('/m/{slug}/life', [MemorialController::class, 'life']);
$router->get('/m/{slug}/articles', [MemorialController::class, 'articles']);
$router->get('/m/{slug}/articles/{id}', [MemorialController::class, 'article']);
$router->get('/m/{slug}/tributes', [MemorialController::class, 'tributes']);
$router->get('/m/{slug}/messages', [MemorialController::class, 'messages']);
$router->get('/m/{slug}/poster', [MemorialController::class, 'poster']);
$router->get('/m/{slug}/qr.svg', [MemorialController::class, 'qrSvg']);
$router->get('/m/{slug}/print', [MemorialController::class, 'printBook']);
$router->get('/collect/done', [CollectController::class, 'done']);
$router->get('/collect/{token}', [CollectController::class, 'show']);
$router->post('/collect/{token}', [CollectController::class, 'store']);
$router->get('/gathering/{token}', [GatheringController::class, 'show']);
$router->get('/gathering/{token}/screen', [GatheringController::class, 'screen']);
$router->get('/gathering/{token}/feed', [GatheringController::class, 'feed']);
$router->post('/gathering/{token}', [GatheringController::class, 'signIn']);
$router->get('/verify-email/{token}', [AuthController::class, 'verifyEmail']);
$router->get('/calendar/feed/{token}.ics', [CalendarController::class, 'feed']);
$router->get('/media/{id}', [MediaController::class, 'show']);
$router->get('/media/{id}/thumb', [MediaController::class, 'thumb']);
$router->get('/sitemap.xml', [HomeController::class, 'sitemap']);
$router->get('/robots.txt', [HomeController::class, 'robots']);

$router->get('/site/logo', [PageController::class, 'logo']);
$router->get('/about', [PageController::class, 'about']);
$router->get('/privacy', [PageController::class, 'privacy']);
$router->get('/terms', [PageController::class, 'terms']);
$router->get('/services', [PageController::class, 'services']);
$router->post('/services', [PageController::class, 'submitService']);
$router->post('/services/requests/{id}/confirm', [PageController::class, 'confirmServiceRequest'], ['auth']);

// 举报
$router->get('/report', [ReportController::class, 'create']);
$router->post('/report', [ReportController::class, 'store']);
$router->get('/report/success', [ReportController::class, 'success']);

// 注册与登录
$router->get('/register', [AuthController::class, 'showRegister'], ['guest']);
$router->post('/register', [AuthController::class, 'register'], ['guest']);
$router->get('/login', [AuthController::class, 'showLogin'], ['guest']);
$router->post('/login', [AuthController::class, 'login'], ['guest']);
$router->get('/login/phone', [AuthController::class, 'showPhoneLogin'], ['guest']);
$router->post('/login/phone/send', [AuthController::class, 'sendPhoneCode'], ['guest']);
$router->post('/login/phone/verify', [AuthController::class, 'verifyPhoneLogin'], ['guest']);
$router->get('/login/wechat', [WechatLoginController::class, 'show'], ['guest']);
$router->post('/login/wechat/create', [WechatLoginController::class, 'create'], ['guest']);
$router->get('/login/wechat/status/{token}', [WechatLoginController::class, 'status']);
$router->post('/login/wechat/consume/{token}', [WechatLoginController::class, 'consume'], ['guest']);
$router->get('/login/wechat/confirm/{token}', [WechatLoginController::class, 'showConfirm']);
$router->post('/login/wechat/confirm/{token}', [WechatLoginController::class, 'doConfirm'], ['auth']);
$router->post('/login/wechat/demo-confirm/{token}', [WechatLoginController::class, 'demoConfirm'], ['guest']);
$router->get('/login/wechat/oauth', [WechatLoginController::class, 'oauthStart'], ['guest']);
$router->get('/login/wechat/callback', [WechatLoginController::class, 'oauthCallback'], ['guest']);
$router->get('/login/wechat/oa', [WechatOfficialAccountController::class, 'oauthStart'], ['guest']);
$router->get('/login/wechat/oa/callback', [WechatOfficialAccountController::class, 'oauthCallback'], ['guest']);
$router->get('/wechat/oa/serve', [WechatOfficialAccountController::class, 'serveGet']);
$router->post('/wechat/oa/serve', [WechatOfficialAccountController::class, 'servePost']);
$router->get('/forgot-password', [AuthController::class, 'showForgot'], ['guest']);
$router->post('/forgot-password', [AuthController::class, 'sendReset'], ['guest']);
$router->get('/reset-password/{token}', [AuthController::class, 'showReset'], ['guest']);
$router->post('/reset-password/{token}', [AuthController::class, 'resetPassword'], ['guest']);
$router->get('/2fa', [AuthController::class, 'showTwofactor'], ['guest']);
$router->post('/2fa', [AuthController::class, 'loginTwofactorVerify'], ['guest']);
$router->post('/logout', [AuthController::class, 'logout'], ['auth']);

// 登录用户
$router->get('/dashboard', [DashboardController::class, 'index'], ['auth']);
$router->get('/contributions', [ContributionController::class, 'index'], ['auth']);
$router->get('/account', [AccountController::class, 'show'], ['auth']);
$router->post('/account/profile', [AccountController::class, 'updateProfile'], ['auth']);
$router->post('/account/password', [AccountController::class, 'updatePassword'], ['auth']);
$router->post('/account/totp/activate', [AccountController::class, 'activateTotp'], ['auth']);
$router->post('/account/totp/disable', [AccountController::class, 'disableTotp'], ['auth']);
$router->post('/account/data-request', [AccountController::class, 'requestData'], ['auth']);
$router->post('/account/verify-email/resend', [AccountController::class, 'resendVerification'], ['auth']);
$router->post('/account/wechat/unbind', [AccountController::class, 'unbindWechat'], ['auth']);
$router->post('/account/calendar-subscriptions', [CalendarController::class, 'store'], ['auth']);
$router->post('/account/calendar-subscriptions/{id}/revoke', [CalendarController::class, 'revoke'], ['auth']);

// 祭奠与留言
$router->post('/m/{slug}/tributes', [TributeController::class, 'store'], ['auth']);
$router->post('/m/{slug}/messages', [TributeController::class, 'message'], ['auth']);
$router->get('/m/{slug}/claim', [MemorialController::class, 'claimForm'], ['auth']);
$router->post('/m/{slug}/claim', [MemorialController::class, 'claimStore'], ['auth']);

// 邀请与馆主移交确认
$router->get('/invitations/{token}', [InvitationController::class, 'show'], ['auth']);
$router->post('/invitations/{token}', [InvitationController::class, 'accept'], ['auth']);
$router->get('/stewardship/transfer/{token}', [ManageStewardshipController::class, 'showTransfer'], ['auth']);
$router->post('/stewardship/transfer/{token}', [ManageStewardshipController::class, 'acceptTransfer'], ['auth']);

// 云叙台 2.0：家族空间、人物与谱系（阶段 C）
$router->get('/families', [FamilyController::class, 'index'], ['auth']);
$router->get('/families/new', [FamilyController::class, 'create'], ['auth']);
$router->post('/families', [FamilyController::class, 'store'], ['auth']);
$router->get('/families/{id}', [FamilyController::class, 'show'], ['auth']);
$router->get('/families/{id}/edit', [FamilyController::class, 'edit'], ['auth']);
$router->post('/families/{id}/edit', [FamilyController::class, 'update'], ['auth']);
$router->get('/families/{id}/members', [FamilyController::class, 'members'], ['auth']);
$router->post('/families/{id}/members/invite', [FamilyController::class, 'invite'], ['auth']);
$router->post('/families/{id}/members/{userId}/role', [FamilyController::class, 'updateRole'], ['auth']);
$router->post('/families/{id}/members/{userId}/remove', [FamilyController::class, 'removeMember'], ['auth']);
$router->post('/families/{id}/invitations/{invitationId}/revoke', [FamilyController::class, 'revokeInvitation'], ['auth']);
$router->post('/families/{id}/leave', [FamilyController::class, 'leave'], ['auth']);
$router->post('/families/{id}/status/archive', [FamilyController::class, 'archive'], ['auth']);
$router->post('/families/{id}/status/suspend', [FamilyController::class, 'suspend'], ['auth']);
$router->post('/families/{id}/status/restore', [FamilyController::class, 'restore'], ['auth']);
$router->post('/families/{id}/export-zip', [ManageStewardshipController::class, 'exportFamily'], ['auth']);
$router->get('/families/{id}/chronicle', [FamilyController::class, 'chronicle'], ['auth']);
$router->post('/families/{id}/chronicle/archive', [FamilyController::class, 'archiveChronicle'], ['auth']);
$router->get('/families/{id}/search', [FamilyController::class, 'search'], ['auth']);
$router->get('/families/{id}/qa', [FamilyQaController::class, 'index'], ['auth']);
$router->post('/families/{id}/qa', [FamilyQaController::class, 'ask'], ['auth']);
$router->get('/families/{id}/migration-map', [FamilyController::class, 'migrationMap'], ['auth']);
$router->get('/families/{id}/heirlooms', [HeirloomController::class, 'index'], ['auth']);
$router->post('/families/{id}/heirlooms', [HeirloomController::class, 'store'], ['auth']);
$router->post('/families/{id}/heirlooms/{heirloomId}/archive', [HeirloomController::class, 'archive'], ['auth']);
$router->get('/families/{id}/capsules', [TimeCapsuleController::class, 'index'], ['auth']);
$router->post('/families/{id}/capsules', [TimeCapsuleController::class, 'store'], ['auth']);
$router->post('/families/{id}/capsules/{capsuleId}/revoke', [TimeCapsuleController::class, 'revoke'], ['auth']);
$router->get('/families/{id}/approvals', [FamilyController::class, 'approvals'], ['auth']);
$router->post('/families/{id}/approvals/toggle', [FamilyController::class, 'toggleDualApproval'], ['auth']);
$router->post('/families/{id}/approvals', [FamilyController::class, 'proposeApproval'], ['auth']);
$router->post('/families/{id}/approvals/{approvalId}/review', [FamilyController::class, 'reviewApproval'], ['auth']);

$router->get('/families/{id}/persons', [FamilyPersonController::class, 'index'], ['auth']);
$router->get('/families/{id}/persons/new', [FamilyPersonController::class, 'create'], ['auth']);
$router->post('/families/{id}/persons', [FamilyPersonController::class, 'store'], ['auth']);
$router->get('/families/{id}/persons/merge', [FamilyPersonController::class, 'mergeForm'], ['auth']);
$router->post('/families/{id}/persons/merge', [FamilyPersonController::class, 'merge'], ['auth']);
$router->post('/families/{id}/persons/merge/{mergeLogId}/restore', [FamilyPersonController::class, 'restoreMerge'], ['auth']);
$router->post('/families/{id}/persons/merge-candidates/{candidateId}/review', [FamilyPersonController::class, 'reviewMergeCandidate'], ['auth']);
$router->get('/families/{id}/persons/{personId}', [FamilyPersonController::class, 'show'], ['auth']);
$router->get('/families/{id}/persons/{personId}/edit', [FamilyPersonController::class, 'edit'], ['auth']);
$router->post('/families/{id}/persons/{personId}/edit', [FamilyPersonController::class, 'update'], ['auth']);
$router->post('/families/{id}/persons/{personId}/memorial', [FamilyPersonController::class, 'linkMemorial'], ['auth']);
$router->post('/families/{id}/persons/{personId}/branch', [GenealogyController::class, 'assignBranch'], ['auth']);
$router->post('/families/{id}/persons/{personId}/delete', [FamilyPersonController::class, 'delete'], ['auth']);
$router->post('/families/{id}/persons/{personId}/restore', [FamilyPersonController::class, 'restore'], ['auth']);
$router->post('/families/{id}/persons/{personId}/transfer', [FamilyPersonController::class, 'transfer'], ['auth']);

$router->get('/families/{id}/genealogy', [GenealogyController::class, 'index'], ['auth']);
$router->get('/families/{id}/genealogy/graph', [GenealogyController::class, 'graph'], ['auth']);
$router->get('/families/{id}/genealogy/book', [GenealogyController::class, 'book'], ['auth']);
$router->get('/families/{id}/genealogy/transfer', [GenealogyController::class, 'transfer'], ['auth']);
$router->get('/families/{id}/genealogy/export.ged', [GenealogyController::class, 'exportGedcom'], ['auth']);
$router->post('/families/{id}/genealogy/import-gedcom', [GenealogyController::class, 'importGedcom'], ['auth']);
$router->post('/families/{id}/genealogy/import-csv', [GenealogyController::class, 'importCsv'], ['auth']);
$router->post('/families/{id}/genealogy/relationships', [GenealogyController::class, 'submit'], ['auth']);
$router->post('/families/{id}/genealogy/relationships/{relationId}/review', [GenealogyController::class, 'review'], ['auth']);
$router->post('/families/{id}/genealogy/relationships/{relationId}/revoke', [GenealogyController::class, 'revoke'], ['auth']);
$router->post('/families/{id}/genealogy/branches', [GenealogyController::class, 'createBranch'], ['auth']);
$router->post('/families/{id}/genealogy/branches/{branchId}/edit', [GenealogyController::class, 'updateBranch'], ['auth']);
$router->post('/families/{id}/genealogy/branches/{branchId}/delete', [GenealogyController::class, 'deleteBranch'], ['auth']);

// 纪念馆管理
$router->get('/manage', static fn () => Response::redirect('/dashboard'), ['auth']);
$router->get('/manage/memorials/new', [ManageMemorialController::class, 'create'], ['auth']);
$router->post('/manage/memorials', [ManageMemorialController::class, 'store'], ['auth']);
$router->get('/manage/memorials/{id}', [ManageMemorialController::class, 'overview'], ['auth']);
$router->get('/manage/memorials/{id}/profile', [ManageMemorialController::class, 'profile'], ['auth']);
$router->post('/manage/memorials/{id}/profile', [ManageMemorialController::class, 'updateProfile'], ['auth']);
$router->get('/manage/memorials/{id}/settings', [ManageMemorialController::class, 'settings'], ['auth']);
$router->post('/manage/memorials/{id}/settings', [ManageMemorialController::class, 'updateSettings'], ['auth']);
$router->get('/manage/memorials/{id}/verification', [ManageVerificationController::class, 'show'], ['auth']);
$router->post('/manage/memorials/{id}/verification', [ManageVerificationController::class, 'store'], ['auth']);
$router->get('/manage/memorials/{id}/ai', [ManageAiController::class, 'index'], ['auth']);
$router->post('/manage/memorials/{id}/ai/jobs', [ManageAiController::class, 'store'], ['auth']);
$router->get('/manage/memorials/{id}/ai/jobs/{jobId}', [ManageAiController::class, 'showJob'], ['auth']);
$router->post('/manage/memorials/{id}/ai/jobs/{jobId}/retry', [ManageAiController::class, 'retry'], ['auth']);
$router->post('/manage/memorials/{id}/publish', [ManageMemorialController::class, 'publish'], ['auth']);
$router->post('/manage/memorials/{id}/pause', [ManageMemorialController::class, 'pause'], ['auth']);
$router->post('/manage/memorials/{id}/resume', [ManageMemorialController::class, 'resume'], ['auth']);

$router->get('/manage/memorials/{id}/life', [ContentController::class, 'life'], ['auth']);
$router->post('/manage/memorials/{id}/life', [ContentController::class, 'lifeStore'], ['auth']);
$router->post('/manage/memorials/{id}/life/{eventId}/update', [ContentController::class, 'lifeUpdate'], ['auth']);
$router->post('/manage/memorials/{id}/life/{eventId}/delete', [ContentController::class, 'lifeDelete'], ['auth']);

$router->get('/manage/memorials/{id}/articles', [ContentController::class, 'articles'], ['auth']);
$router->post('/manage/memorials/{id}/articles', [ContentController::class, 'articleStore'], ['auth']);
$router->get('/manage/memorials/{id}/articles/{articleId}', [ContentController::class, 'articleEdit'], ['auth']);
$router->post('/manage/memorials/{id}/articles/{articleId}', [ContentController::class, 'articleUpdate'], ['auth']);
$router->post('/manage/memorials/{id}/articles/{articleId}/delete', [ContentController::class, 'articleDelete'], ['auth']);

$router->get('/manage/memorials/{id}/media', [ContentController::class, 'media'], ['auth']);
$router->post('/manage/memorials/{id}/media', [ContentController::class, 'mediaStore'], ['auth']);
$router->post('/manage/memorials/{id}/media/{mediaId}/delete', [ContentController::class, 'mediaDelete'], ['auth']);
$router->post('/manage/memorials/{id}/media/{mediaId}/hide', [ContentController::class, 'mediaHide'], ['auth']);
$router->post('/manage/memorials/{id}/media/{mediaId}/show', [ContentController::class, 'mediaShow'], ['auth']);
$router->post('/manage/memorials/{id}/media/{mediaId}/visibility', [ContentController::class, 'mediaVisibility'], ['auth']);
$router->post('/manage/memorials/{id}/media/{mediaId}/cover', [ContentController::class, 'mediaCover'], ['auth']);

$router->get('/manage/memorials/{id}/members', [MemberController::class, 'index'], ['auth']);
$router->post('/manage/memorials/{id}/members/invite', [MemberController::class, 'invite'], ['auth']);
$router->post('/manage/memorials/{id}/members/{memberId}/role', [MemberController::class, 'updateRole'], ['auth']);
$router->post('/manage/memorials/{id}/members/{memberId}/remove', [MemberController::class, 'revoke'], ['auth']);
$router->post('/manage/memorials/{id}/invitations/{invitationId}/revoke', [MemberController::class, 'revokeInvitation'], ['auth']);

$router->get('/manage/memorials/{id}/moderation', [ManageModerationController::class, 'index'], ['auth']);
$router->post('/manage/memorials/{id}/moderation/messages/{messageId}', [ManageModerationController::class, 'messageStatus'], ['auth']);
$router->post('/manage/memorials/{id}/moderation/tributes/{tributeId}', [ManageModerationController::class, 'tributeStatus'], ['auth']);

// 记忆征集、长期托付与全量离线导出
$router->get('/manage/memorials/{id}/submissions', [ManageSubmissionController::class, 'index'], ['auth']);
$router->post('/manage/memorials/{id}/submissions/links', [ManageSubmissionController::class, 'createLink'], ['auth']);
$router->post('/manage/memorials/{id}/submissions/links/{linkId}/revoke', [ManageSubmissionController::class, 'revokeLink'], ['auth']);
$router->get('/manage/memorials/{id}/submissions/{submissionId}/audio', [ManageSubmissionController::class, 'audio'], ['auth']);
$router->post('/manage/memorials/{id}/submissions/{submissionId}/review', [ManageSubmissionController::class, 'review'], ['auth']);
$router->post('/manage/memorials/{id}/steward', [ManageStewardshipController::class, 'saveSteward'], ['auth']);
$router->post('/manage/memorials/{id}/transfer', [ManageStewardshipController::class, 'initiateTransfer'], ['auth']);
$router->post('/manage/memorials/{id}/transfer/{transferId}/cancel', [ManageStewardshipController::class, 'cancelTransfer'], ['auth']);
$router->post('/manage/memorials/{id}/export-zip', [ManageStewardshipController::class, 'exportMemorial'], ['auth']);
$router->get('/manage/memorials/{id}/gatherings', [GatheringController::class, 'manageIndex'], ['auth']);
$router->post('/manage/memorials/{id}/gatherings', [GatheringController::class, 'create'], ['auth']);
$router->post('/manage/memorials/{id}/gatherings/{gatheringId}/archive', [GatheringController::class, 'archive'], ['auth']);

// 平台运营后台
// 阶段 E：AI 家族记忆工坊（新链路，不触碰旧 ai_jobs / ManageAiController）
$router->get('/families/{id}/ai', [AiWorkshopController::class, 'index'], ['auth']);
$router->post('/families/{id}/ai/workflows', [AiWorkshopController::class, 'createWorkflow'], ['auth']);
$router->post('/families/{id}/ai/batch-workflows', [AiWorkshopController::class, 'batchCreateWorkflows'], ['auth']);
$router->get('/families/{id}/ai/workflows/{jobId}', [AiWorkshopController::class, 'showWorkflow'], ['auth']);
$router->post('/families/{id}/ai/workflows/{jobId}/run', [AiWorkshopController::class, 'runWorkflow'], ['auth']);
$router->post('/families/{id}/ai/workflows/{jobId}/retry', [AiWorkshopController::class, 'retryWorkflow'], ['auth']);
$router->post('/families/{id}/ai/workflows/{jobId}/cancel', [AiWorkshopController::class, 'cancelWorkflow'], ['auth']);
$router->post('/ai/facts/{id}/review', [AiWorkshopController::class, 'reviewFact'], ['auth']);
$router->post('/ai/facts/{id}/dispute', [AiWorkshopController::class, 'disputeFact'], ['auth']);
$router->post('/ai/facts/{id}/promote-timeline', [AiWorkshopController::class, 'promoteFact'], ['auth']);
$router->post('/families/{id}/ai/oral-sessions', [AiWorkshopController::class, 'createSession'], ['auth']);
$router->post('/families/{id}/ai/oral-sessions/{sessionId}/consent', [AiWorkshopController::class, 'consent'], ['auth']);
$router->post('/families/{id}/ai/oral-sessions/{sessionId}/segments', [AiWorkshopController::class, 'addSegment'], ['auth']);
$router->post('/ai/segments/{id}/review', [AiWorkshopController::class, 'reviewSegment'], ['auth']);

// 阶段 F：家族时间轴、数字展馆与统一通知中心
$router->get('/families/{id}/timeline', [TimelineController::class, 'index'], ['auth']);
$router->post('/families/{id}/timeline', [TimelineController::class, 'store'], ['auth']);
$router->post('/family-events/{id}/archive', [TimelineController::class, 'archive'], ['auth']);
$router->post('/family-events/{id}/edit', [TimelineController::class, 'update'], ['auth']);
$router->post('/family-events/{id}/restore', [TimelineController::class, 'restore'], ['auth']);
$router->get('/families/{id}/exhibitions', [ExhibitionController::class, 'index'], ['auth']);
$router->post('/families/{id}/exhibitions', [ExhibitionController::class, 'store'], ['auth']);
$router->get('/exhibitions/share/{token}/qr.svg', [ExhibitionController::class, 'shareQr']);
$router->get('/exhibitions/share/{token}', [ExhibitionController::class, 'viewShared']);
$router->post('/exhibitions/share/{token}/unlock', [ExhibitionController::class, 'unlockShared']);
$router->get('/exhibitions/{id}', [ExhibitionController::class, 'show'], ['auth']);
$router->post('/exhibitions/{id}/edit', [ExhibitionController::class, 'update'], ['auth']);
$router->post('/exhibitions/{id}/items', [ExhibitionController::class, 'addItem'], ['auth']);
$router->post('/exhibitions/{id}/items/{itemId}/edit', [ExhibitionController::class, 'updateItem'], ['auth']);
$router->post('/exhibitions/{id}/items/{itemId}/delete', [ExhibitionController::class, 'removeItem'], ['auth']);
$router->post('/exhibitions/{id}/chapters', [ExhibitionController::class, 'addChapter'], ['auth']);
$router->post('/exhibitions/{id}/share', [ExhibitionController::class, 'createShare'], ['auth']);
$router->post('/exhibitions/{id}/share/revoke', [ExhibitionController::class, 'revokeShare'], ['auth']);
$router->post('/exhibitions/{id}/publish', [ExhibitionController::class, 'publish'], ['auth']);
$router->post('/exhibitions/{id}/offline', [ExhibitionController::class, 'offline'], ['auth']);
$router->post('/exhibitions/{id}/theme', [ExhibitionController::class, 'updateTheme'], ['auth']);
$router->get('/notifications', [NotificationController::class, 'index'], ['auth']);
$router->post('/notifications/read-all', [NotificationController::class, 'markAllRead'], ['auth']);
$router->post('/notifications/{id}/read', [NotificationController::class, 'markRead'], ['auth']);
$router->post('/notifications/preferences', [NotificationController::class, 'savePreference'], ['auth']);

// 阶段 D：数字档案馆（家族资源统一走 ArchiveService + Policy）
$router->get('/families/{id}/archives', [ArchiveController::class, 'index'], ['auth']);
$router->get('/families/{id}/archives/new', [ArchiveController::class, 'create'], ['auth']);
$router->post('/families/{id}/archives/new', [ArchiveController::class, 'store'], ['auth']);
$router->post('/families/{id}/archives/bulk', [ArchiveController::class, 'bulk'], ['auth']);
$router->get('/archives/files/{id}/download', [ArchiveController::class, 'download'], ['auth']);
$router->get('/archives/voice-notes/{noteId}/play', [ArchiveController::class, 'playVoiceNote'], ['auth']);
$router->get('/archives/{id}', [ArchiveController::class, 'show'], ['auth']);
$router->post('/archives/{id}/edit', [ArchiveController::class, 'update'], ['auth']);
$router->post('/archives/{id}/memorial-links', [ArchiveController::class, 'linkMemorial'], ['auth']);
$router->post('/archives/{id}/memorial-links/remove', [ArchiveController::class, 'unlinkMemorial'], ['auth']);
$router->post('/archives/{id}/event-links', [ArchiveController::class, 'linkEvent'], ['auth']);
$router->post('/archives/{id}/event-links/remove', [ArchiveController::class, 'unlinkEvent'], ['auth']);
$router->post('/archives/{id}/restore', [ArchiveController::class, 'restore'], ['auth']);
$router->post('/archives/{id}/rollback', [ArchiveController::class, 'rollback'], ['auth']);
$router->post('/archives/{id}/files', [ArchiveController::class, 'upload'], ['auth']);
$router->post('/archives/{id}/voice-notes', [ArchiveController::class, 'addVoiceNote'], ['auth']);
$router->post('/archives/{id}/tags', [ArchiveController::class, 'addTag'], ['auth']);
$router->post('/archives/{id}/persons', [ArchiveController::class, 'linkPerson'], ['auth']);
$router->post('/archives/{id}/files/{fileId}/tags', [ArchiveController::class, 'addPhotoTag'], ['auth']);
$router->post('/archives/tags/{tagId}/review', [ArchiveController::class, 'reviewPhotoTag'], ['auth']);
$router->get('/archives/{id}/export', [ArchiveController::class, 'export'], ['auth']);
$router->post('/archives/{id}/delete-request', [ArchiveController::class, 'requestDelete'], ['auth']);
$router->post('/archives/{id}/delete-decision', [ArchiveController::class, 'decideDelete'], ['auth']);

$router->get('/admin', [AdminDashboardController::class, 'index'], ['admin']);
$router->get('/admin/memorials', [AdminMemorialController::class, 'index'], ['admin']);
$router->get('/admin/memorials/{id}', [AdminMemorialController::class, 'show'], ['admin']);
$router->post('/admin/memorials/{id}/suspend', [AdminMemorialController::class, 'suspend'], ['admin']);
$router->post('/admin/memorials/{id}/restore', [AdminMemorialController::class, 'restore'], ['admin']);

$router->get('/admin/verifications', [AdminVerificationController::class, 'index'], ['admin']);
$router->get('/admin/verifications/{id}', [AdminVerificationController::class, 'show'], ['admin']);
$router->get('/admin/verifications/{id}/document', [AdminVerificationController::class, 'document'], ['admin']);
$router->post('/admin/verifications/{id}/review', [AdminVerificationController::class, 'review'], ['admin']);

$router->get('/admin/moderation', [AdminModerationController::class, 'index'], ['admin']);
$router->post('/admin/moderation/messages/batch', [AdminModerationController::class, 'messageBatch'], ['admin']);
$router->post('/admin/moderation/articles/batch', [AdminModerationController::class, 'articleBatch'], ['admin']);
$router->post('/admin/moderation/media/batch', [AdminModerationController::class, 'mediaBatch'], ['admin']);
$router->post('/admin/moderation/messages/{id}', [AdminModerationController::class, 'messageStatus'], ['admin']);
$router->post('/admin/moderation/articles/{id}', [AdminModerationController::class, 'articleStatus'], ['admin']);
$router->post('/admin/moderation/media/{id}', [AdminModerationController::class, 'mediaStatus'], ['admin']);
$router->post('/admin/moderation/tributes/batch', [AdminModerationController::class, 'tributeBatch'], ['admin']);
$router->post('/admin/moderation/tributes/{id}', [AdminModerationController::class, 'tributeStatus'], ['admin']);
$router->post('/admin/moderation/submissions/{id}', [AdminModerationController::class, 'submissionStatus'], ['admin']);

$router->get('/admin/families', [AdminFamilyController::class, 'index'], ['admin']);
$router->get('/admin/families/{id}', [AdminFamilyController::class, 'show'], ['admin']);
$router->post('/admin/families/{id}/suspend', [AdminFamilyController::class, 'suspend'], ['admin']);
$router->post('/admin/families/{id}/restore', [AdminFamilyController::class, 'restore'], ['admin']);

$router->get('/admin/archives', [AdminArchiveController::class, 'index'], ['admin']);
$router->get('/admin/archives/{id}', [AdminArchiveController::class, 'show'], ['admin']);
$router->post('/admin/archives/{id}/delete-decision', [AdminArchiveController::class, 'decideDelete'], ['admin']);

$router->get('/admin/exhibitions', [AdminExhibitionController::class, 'index'], ['admin']);
$router->get('/admin/exhibitions/{id}', [AdminExhibitionController::class, 'show'], ['admin']);
$router->post('/admin/exhibitions/{id}/offline', [AdminExhibitionController::class, 'offline'], ['admin']);

$router->get('/admin/quotas', [AdminQuotaController::class, 'index'], ['admin']);
$router->get('/admin/quotas/{type}/{id}', [AdminQuotaController::class, 'show'], ['admin']);

$router->get('/admin/reports', [AdminReportController::class, 'index'], ['admin']);
$router->get('/admin/reports/{id}', [AdminReportController::class, 'show'], ['admin']);
$router->post('/admin/reports/{id}/resolve', [AdminReportController::class, 'resolve'], ['admin']);

$router->get('/admin/claims', [AdminClaimController::class, 'index'], ['admin']);
$router->post('/admin/claims/{id}', [AdminClaimController::class, 'handle'], ['admin']);

$router->get('/admin/data-requests', [AdminDataRequestController::class, 'index'], ['admin']);
$router->post('/admin/data-requests/{id}', [AdminDataRequestController::class, 'handle'], ['admin']);

$router->get('/admin/services', [AdminServiceController::class, 'index'], ['admin']);
$router->post('/admin/services/{id}', [AdminServiceController::class, 'updateStatus'], ['admin']);

$router->get('/admin/ai-services', [AdminAiServiceController::class, 'index'], ['admin']);
$router->post('/admin/ai-services/{id}', [AdminAiServiceController::class, 'update'], ['admin']);
$router->get('/admin/ai-settings', [AdminAiServiceController::class, 'settings'], ['admin']);
$router->post('/admin/ai-settings', [AdminAiServiceController::class, 'saveSettings'], ['admin']);
$router->post('/admin/ai-settings/models', [AdminAiServiceController::class, 'models'], ['admin']);
$router->get('/admin/ai-orders', [AdminAiOrderController::class, 'index'], ['admin']);
$router->post('/admin/ai-orders/{id}/confirm', [AdminAiOrderController::class, 'confirm'], ['admin']);
$router->post('/admin/ai-orders/{id}/reject', [AdminAiOrderController::class, 'reject'], ['admin']);
$router->get('/admin/ai-jobs', [AdminAiJobController::class, 'index'], ['admin']);
$router->post('/admin/ai-jobs/{id}/retry', [AdminAiJobController::class, 'retry'], ['admin']);

$router->get('/admin/users', [AdminUserController::class, 'index'], ['admin']);
$router->post('/admin/users/{id}/status', [AdminUserController::class, 'updateStatus'], ['admin']);
$router->post('/admin/users/{id}/totp/reset', [AdminUserController::class, 'resetTotp'], ['admin']);

$router->get('/admin/governance', [AdminGovernanceController::class, 'index'], ['admin']);
$router->post('/admin/governance/provider-requests/{requestId}/reconcile', [AdminGovernanceController::class, 'reconcileProvider'], ['admin']);
$router->post('/admin/governance/file-approvals', [AdminGovernanceController::class, 'issueFileApproval'], ['admin']);
$router->post('/admin/governance/file-approvals/revoke', [AdminGovernanceController::class, 'revokeFileApproval'], ['admin']);
$router->post('/admin/governance/verification-proofs/purge', [AdminGovernanceController::class, 'purgeVerificationProofs'], ['admin']);

$router->get('/admin/institutions', [AdminInstitutionController::class, 'index'], ['admin']);
$router->post('/admin/institutions', [AdminInstitutionController::class, 'create'], ['admin']);
$router->post('/admin/institutions/{id}/status', [AdminInstitutionController::class, 'updateStatus'], ['admin']);
$router->post('/admin/institutions/{id}/families', [AdminInstitutionController::class, 'attachFamily'], ['admin']);
$router->post('/admin/institutions/{id}/families/detach', [AdminInstitutionController::class, 'detachFamily'], ['admin']);
$router->post('/admin/institutions/{id}/members', [AdminInstitutionController::class, 'addMember'], ['admin']);

$router->get('/admin/logs', [AdminLogController::class, 'index'], ['admin']);
$router->get('/admin/auth-settings', [AdminAuthSettingsController::class, 'index'], ['admin']);
$router->post('/admin/auth-settings', [AdminAuthSettingsController::class, 'save'], ['admin']);
$router->post('/admin/auth-settings/test-mail', [AdminAuthSettingsController::class, 'testMail'], ['admin']);
$router->post('/admin/auth-settings/test-sms', [AdminAuthSettingsController::class, 'testSms'], ['admin']);
$router->get('/admin/wechat-settings', [AdminWechatSettingsController::class, 'index'], ['admin']);
$router->post('/admin/wechat-settings', [AdminWechatSettingsController::class, 'save'], ['admin']);
$router->get('/admin/payment-settings', [AdminPaymentSettingsController::class, 'index'], ['admin']);
$router->post('/admin/payment-settings', [AdminPaymentSettingsController::class, 'save'], ['admin']);
$router->get('/admin/payment-transactions', [AdminPaymentTransactionController::class, 'index'], ['admin']);
$router->post('/admin/payment-transactions/{tradeNo}/retry', [AdminPaymentTransactionController::class, 'retry'], ['admin']);
$router->post('/admin/wechat-settings/test-miniapp', [AdminWechatSettingsController::class, 'testMiniapp'], ['admin']);
$router->post('/admin/wechat-settings/test-oa', [AdminWechatSettingsController::class, 'testOa'], ['admin']);
$router->get('/admin/site-settings', [AdminSiteSettingsController::class, 'index'], ['admin']);
$router->post('/admin/site-settings', [AdminSiteSettingsController::class, 'save'], ['admin']);
$router->get('/admin/space-settings', [AdminSpaceSettingsController::class, 'index'], ['admin']);
$router->post('/admin/space-settings', [AdminSpaceSettingsController::class, 'save'], ['admin']);
$router->get('/admin/oss-settings', [AdminOssSettingsController::class, 'index'], ['admin']);
$router->post('/admin/oss-settings', [AdminOssSettingsController::class, 'save'], ['admin']);
$router->post('/admin/oss-settings/test', [AdminOssSettingsController::class, 'test'], ['admin']);

$router->get('/admin/storage-backends', [AdminStorageBackendsController::class, 'index'], ['admin']);
$router->post('/admin/storage-backends', [AdminStorageBackendsController::class, 'save'], ['admin']);
$router->post('/admin/storage-backends/test/{id}', [AdminStorageBackendsController::class, 'test'], ['admin']);
$router->post('/admin/storage-backends/status/{id}', [AdminStorageBackendsController::class, 'status'], ['admin']);
$router->post('/admin/storage-backends/delete/{id}', [AdminStorageBackendsController::class, 'delete'], ['admin']);
$router->post('/admin/storage-backends/migrations/retry', [AdminStorageBackendsController::class, 'retryMigration'], ['admin']);
$router->post('/admin/storage-backends/migrations/cancel', [AdminStorageBackendsController::class, 'cancelMigration'], ['admin']);
$router->post('/admin/storage-backends/migrations/resolve', [AdminStorageBackendsController::class, 'resolveMigration'], ['admin']);

// 机构独立工作台与公开品牌页
$router->get('/institution', [InstitutionPortalController::class, 'index'], ['auth']);
$router->get('/institution/{id}', [InstitutionPortalController::class, 'dashboard'], ['auth']);
$router->get('/institution/{id}/brand', [InstitutionPortalController::class, 'brand'], ['auth']);
$router->post('/institution/{id}/brand', [InstitutionPortalController::class, 'updateBrand'], ['auth']);
$router->post('/institution/{id}/memorials', [InstitutionPortalController::class, 'createMemorial'], ['auth']);
$router->post('/institution/{id}/memorials/{memorialId}/handover', [InstitutionPortalController::class, 'handover'], ['auth']);
$router->get('/org/{slug}', [InstitutionPortalController::class, 'publicPage']);

// 存储空间配额、收银台与在线支付回调
$router->get('/billing', [BillingController::class, 'index'], ['auth']);
$router->post('/billing/checkout', [BillingController::class, 'checkout'], ['auth']);
$router->get('/billing/pay/{tradeNo}', [BillingController::class, 'pay'], ['auth']);
$router->post('/billing/pay/{tradeNo}/confirm-demo', [BillingController::class, 'confirmDemo'], ['auth']);
$router->post('/payments/notify/{provider}', [BillingController::class, 'notify']);

// 大文件分片断点续传
$router->post('/uploads/chunks/init', [ChunkUploadController::class, 'init'], ['auth']);
$router->get('/uploads/chunks/{uid}/status', [ChunkUploadController::class, 'status'], ['auth']);
$router->post('/uploads/chunks/{uid}/part', [ChunkUploadController::class, 'part'], ['auth']);
$router->post('/uploads/chunks/{uid}/complete', [ChunkUploadController::class, 'complete'], ['auth']);
$router->post('/uploads/chunks/{uid}/abort', [ChunkUploadController::class, 'abort'], ['auth']);
// v3.2.0 Phase 2.1.2：COS Multipart 业务上传（大文件，服务端转发分片）
$router->post('/uploads/multipart', [CosMultipartUploadController::class, 'create'], ['auth']);
$router->get('/uploads/multipart/{uploadKey}', [CosMultipartUploadController::class, 'status'], ['auth']);
$router->get('/uploads/multipart/{uploadKey}/status', [CosMultipartUploadController::class, 'status'], ['auth']);
$router->get('/uploads/multipart/{uploadKey}/parts', [CosMultipartUploadController::class, 'parts'], ['auth']);
$router->post('/uploads/multipart/{uploadKey}/part/{partNumber}', [CosMultipartUploadController::class, 'part'], ['auth']);
$router->post('/uploads/multipart/{uploadKey}/complete', [CosMultipartUploadController::class, 'complete'], ['auth']);
$router->post('/uploads/multipart/{uploadKey}/abort', [CosMultipartUploadController::class, 'abort'], ['auth']);

return $router;
