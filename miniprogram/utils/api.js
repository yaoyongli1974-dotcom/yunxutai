/**
 * /api/v1 方法映射：与 docs/api.md 一一对应。
 * 所有方法返回 Promise，成功时是响应包络中的 data，失败时是 { code, message }。
 */
const config = require('../config');
const request = require('./request');

// request.js 的 buildUrl 已拼接 config.API_PREFIX（/api/v1），这里只写资源路径，
// 避免出现 /api/v1/api/v1/... 的重复前缀（既有方法同样受益，端点语义不变）。
const BASE = '';

/** 把 { page: 1, per_page: 20 } 拼成 query string，自动跳过空值。 */
function query(params) {
  const pairs = [];
  Object.keys(params || {}).forEach(function (key) {
    const value = params[key];
    if (value === undefined || value === null || value === '') {
      return;
    }
    pairs.push(encodeURIComponent(key) + '=' + encodeURIComponent(value));
  });
  return pairs.length ? '?' + pairs.join('&') : '';
}

function slugPath(slug) {
  return encodeURIComponent(String(slug || ''));
}

function idPath(id) {
  return encodeURIComponent(String(id === undefined || id === null ? '' : id));
}

/* ------------------------------------------------------------------ */
/* 鉴权                                                                */
/* ------------------------------------------------------------------ */

/** POST /auth/token —— 邮箱密码登录（demo/测试与邮箱密码模式）。 */
function login(email, password) {
  return request.post(BASE + '/auth/token', { email: email, password: password }, { auth: false });
}

/** POST /auth/wechat —— 微信 code 换 token（服务端未配置 WX_APPID/WX_SECRET 时 503）。 */
function wechatLogin(code) {
  return request.post(BASE + '/auth/wechat', { code: code }, { auth: false });
}

/** POST /auth/logout —— 注销当前 token。 */
function logout() {
  return request.post(BASE + '/auth/logout');
}

/** GET /me —— 当前用户 + 成员身份列表。 */
function me() {
  return request.get(BASE + '/me');
}

/* ------------------------------------------------------------------ */
/* 纪念馆（访客/成员）                                                  */
/* ------------------------------------------------------------------ */

/** GET /memorials?page=&per_page= —— 公开纪念馆列表。 */
function listMemorials(params) {
  return request.get(BASE + '/memorials' + query(params));
}

/** GET /memorials/{slug} —— 纪念馆详情：summary + profile + life + articles + media（含签名 media_url）。 */
function getMemorial(slug) {
  return request.get(BASE + '/memorials/' + slugPath(slug));
}

/** GET /memorials/{slug}/articles/{id} —— 单篇文章。 */
function getArticle(slug, id) {
  return request.get(BASE + '/memorials/' + slugPath(slug) + '/articles/' + encodeURIComponent(String(id)));
}

/** POST /memorials/{slug}/tribute —— 献花/点烛/上香/鞠躬，可带附言与匿名。 */
function createTribute(slug, payload) {
  const body = payload || {};
  return request.post(BASE + '/memorials/' + slugPath(slug) + '/tribute', {
    type: body.type,
    appendix: body.appendix === undefined ? '' : body.appendix,
    anonymous: body.anonymous === true,
  });
}

/** GET /memorials/{slug}/messages —— 留言簿列表（分页）。 */
function listMessages(slug, params) {
  return request.get(BASE + '/memorials/' + slugPath(slug) + '/messages' + query(params));
}

/** POST /memorials/{slug}/message —— 发表留言，content 2–1000 字（待审时返回 202）。 */
function createMessage(slug, content) {
  return request.post(BASE + '/memorials/' + slugPath(slug) + '/message', { content: content });
}

/**
 * POST /memorials/{slug}/message —— 发表留言（契约字段 body，可匿名）。
 * 与 createMessage 的差异：使用 docs/api.md 的 `body` 字段并支持 anonymous；
 * 服务端两种字段都接受，待审时仍返回 202 + status=pending。
 */
function sendMessage(slug, payload) {
  const body = payload || {};
  return request.post(BASE + '/memorials/' + slugPath(slug) + '/message', {
    body: body.body === undefined ? '' : body.body,
    anonymous: body.anonymous === true,
  });
}

/** POST /memorials/{slug}/claim —— 申领纪念馆，提交关系与理由。 */
function claimMemorial(slug, payload) {
  const body = payload || {};
  return request.post(BASE + '/memorials/' + slugPath(slug) + '/claim', {
    relationship: body.relationship,
    reason: body.reason,
  });
}

/**
 * POST /reports —— 投诉与举报（活人被祭拜等紧急场景）。
 * payload: { target_type, target_id, reason, detail, reporter_name?, contact? }
 */
function sendReport(payload) {
  const body = payload || {};
  return request.post(BASE + '/reports', {
    target_type: body.target_type,
    target_id: body.target_id,
    reason: body.reason,
    detail: body.detail,
    reporter_name: body.reporter_name === undefined ? '' : String(body.reporter_name),
    contact: body.contact === undefined ? '' : String(body.contact),
  });
}

/* ------------------------------------------------------------------ */
/* 馆内管理                                                             */
/* ------------------------------------------------------------------ */

/** GET /manage/memorials —— 我创建或参与管理的纪念馆。 */
function listManagedMemorials(params) {
  return request.get(BASE + '/manage/memorials' + query(params));
}

/**
 * POST /manage/memorials —— 创建纪念馆（新馆固定为私密草稿，需身份核验后才可公开）。
 * payload 字段与 web 建馆表单一致：full_name、gender、title、summary、slug、
 * birth_date、death_date、birth_place、death_place、bio、declaration。
 */
function createMemorial(payload) {
  return request.post(BASE + '/manage/memorials', payload || {});
}

/* ------------------------------------------------------------------ */
/* 成员与邀请（仅馆主）                                                  */
/* ------------------------------------------------------------------ */

/** GET /manage/memorials/{id}/members —— 成员列表 + 待接受邀请。 */
function listMemorialMembers(memorialId) {
  return request.get(BASE + '/manage/memorials/' + idPath(memorialId) + '/members');
}

/** POST /manage/memorials/{id}/members/invite —— 邀请成员，email 可为空（链接邀请）。 */
function inviteMember(memorialId, payload) {
  const body = payload || {};
  return request.post(BASE + '/manage/memorials/' + idPath(memorialId) + '/members/invite', {
    email: body.email === undefined || body.email === null ? '' : String(body.email),
    role: body.role || 'viewer',
  });
}

/** POST /manage/memorials/{id}/members/{memberId}/role —— 修改成员角色（editor/viewer）。 */
function updateMemberRole(memorialId, memberId, role) {
  return request.post(
    BASE + '/manage/memorials/' + idPath(memorialId) + '/members/' + idPath(memberId) + '/role',
    { role: role }
  );
}

/** POST /manage/memorials/{id}/members/{memberId}/remove —— 移除成员。 */
function removeMember(memorialId, memberId) {
  return request.post(
    BASE + '/manage/memorials/' + idPath(memorialId) + '/members/' + idPath(memberId) + '/remove',
    {}
  );
}

/** POST /manage/memorials/{id}/invitations/{invitationId}/revoke —— 作废邀请链接。 */
function revokeInvitation(memorialId, invitationId) {
  return request.post(
    BASE + '/manage/memorials/' + idPath(memorialId) + '/invitations/' + idPath(invitationId) + '/revoke',
    {}
  );
}

/* ------------------------------------------------------------------ */
/* 云叙台 2.0：家族 / 谱系 / 档案 / AI / 通知                              */
/* ------------------------------------------------------------------ */

function listFamilies() { return request.get(BASE + '/families'); }
function createFamily(payload) { return request.post(BASE + '/families', payload); }
function getFamily(id) { return request.get(BASE + '/families/' + idPath(id)); }
function listFamilyMembers(id) { return request.get(BASE + '/families/' + idPath(id) + '/members'); }
function inviteFamilyMember(id, payload) { return request.post(BASE + '/families/' + idPath(id) + '/invitations', payload); }
function acceptInvitation(token) { return request.post(BASE + '/invitations/accept', { token: token }); }
function listPersons(id) { return request.get(BASE + '/families/' + idPath(id) + '/persons'); }
function createPerson(id, payload) { return request.post(BASE + '/families/' + idPath(id) + '/persons', payload); }
function getPerson(id) { return request.get(BASE + '/persons/' + idPath(id)); }
/** GET /families/{id}/persons/deleted —— 已删除人物列表（可恢复）。 */
function listDeletedPersons(id) { return request.get(BASE + '/families/' + idPath(id) + '/persons/deleted'); }
function getGenealogy(id, centerId) { return request.get(BASE + '/families/' + idPath(id) + '/genealogy' + query({ center_id: centerId })); }
function listArchives(id, keyword) { return request.get(BASE + '/families/' + idPath(id) + '/archives' + query({ q: keyword })); }
function getArchive(id) { return request.get(BASE + '/archives/' + idPath(id)); }
function createArchive(id, payload) { return request.post(BASE + '/families/' + idPath(id) + '/archives', payload); }
function createWorkflow(id, payload) { return request.post(BASE + '/families/' + idPath(id) + '/ai/workflows', payload); }
function getWorkflow(id) { return request.get(BASE + '/ai/workflows/' + idPath(id)); }
/** GET /families/{id}/ai/sessions —— 家族口述采访会话列表。 */
function listOralSessions(id) { return request.get(BASE + '/families/' + idPath(id) + '/ai/sessions'); }
function cancelWorkflow(id) { return request.post(BASE + '/ai/workflows/' + idPath(id) + '/cancel'); }
function listEvents(id) { return request.get(BASE + '/families/' + idPath(id) + '/events'); }
/** POST /families/{id}/events —— 新增家族事件（v2.9 E6-1 端侧已接）。 */
function createEvent(id, payload) { return request.post(BASE + '/families/' + idPath(id) + '/events', payload); }
/** POST /family-events/{id}/edit —— 编辑家族事件。 */
function updateEvent(id, payload) { return request.post(BASE + '/family-events/' + idPath(id) + '/edit', payload); }
/** POST /family-events/{id}/archive —— 归档（软删除）家族事件，可经 Web 恢复。 */
function deleteEvent(id) { return request.post(BASE + '/family-events/' + idPath(id) + '/archive'); }
/** POST /archives/{id}/edit —— 编辑档案。 */
function updateArchive(id, payload) { return request.post(BASE + '/archives/' + idPath(id) + '/edit', payload); }
/** POST /archives/{id}/restore —— 撤回删除申请 / 恢复归档档案。 */
function restoreArchive(id) { return request.post(BASE + '/archives/' + idPath(id) + '/restore'); }
// v3.0 Batch B：档案移动维护
function deleteArchive(id) { return request.post(BASE + '/archives/' + idPath(id) + '/delete-request'); }
function listArchiveVersions(id) { return request.get(BASE + '/archives/' + idPath(id) + '/versions'); }
function rollbackArchive(id, version) { return request.post(BASE + '/archives/' + idPath(id) + '/rollback', { version: version }); }
function addArchiveTag(id, name) { return request.post(BASE + '/archives/' + idPath(id) + '/tags', { name: name }); }
function linkArchivePerson(id, personId, relationType) { return request.post(BASE + '/archives/' + idPath(id) + '/persons', { person_id: personId, relation_type: relationType || 'subject' }); }
function bulkArchives(familyId, action, ids, tag) {
  var payload = { action: action, ids: ids || [] };
  if (tag) { payload.tag = tag; }
  return request.post(BASE + '/families/' + idPath(familyId) + '/archives/bulk', payload);
}
// v3.0 Batch B：签名直传（upload_key 预留容量；wx.uploadFile 兼容）
function archiveUploadToken(id, size) {
  return request.post(BASE + '/archives/' + idPath(id) + '/upload-token', { size: size || 0 });
}
function uploadArchiveFile(id, filePath, uploadKey, extra) {
  return new Promise(function (resolve, reject) {
    var token = request.getToken ? request.getToken() : '';
    wx.uploadFile({
      url: String(config.BASE_URL || '').replace(/\/+$/, '') + String(config.API_PREFIX || '/api/v1').replace(/\/+$/, '') + '/archives/' + idPath(id) + '/files',
      filePath: filePath,
      name: 'file',
      header: { 'Authorization': 'Bearer ' + token },
      formData: Object.assign({ upload_key: uploadKey || '' }, extra || {}),
      success: function (res) {
        var data = {};
        try { data = JSON.parse(res.data || '{}'); } catch (e) { data = {}; }
        if (res.statusCode >= 200 && res.statusCode < 300) {
          resolve((data && data.data) || {});
        } else {
          var err = (data && data.error) || {};
          reject({ code: err.code || ('http_' + res.statusCode), message: err.message || '上传失败' });
        }
      },
      fail: function (err) { reject({ code: 'network', message: (err && err.errMsg) || '网络异常' }); },
    });
  });
}
function listExhibitions(id) { return request.get(BASE + '/families/' + idPath(id) + '/exhibitions'); }
/** POST /exhibitions/{id}/publish —— 发布展馆（草稿 → 已发布）。 */
function publishExhibition(id) { return request.post(BASE + '/exhibitions/' + idPath(id) + '/publish', {}); }
function listNotifications() { return request.get(BASE + '/notifications'); }
function readNotification(id) { return request.post(BASE + '/notifications/' + idPath(id) + '/read'); }
function readAllNotifications() { return request.post(BASE + '/notifications/read-all'); }

/* ------------------------------------------------------------------ */
/*  v2.2.0 / v2.3.0 增强能力接口                                        */
/* ------------------------------------------------------------------ */
function getUpcomingAnniversaries(days) { return request.get(BASE + '/anniversaries/upcoming' + query({ days: days || 30 })); }
function getKinship(familyId, focusId) { return request.get(BASE + '/families/' + idPath(familyId) + '/kinship' + query({ focus: focusId })); }
function searchFamily(familyId, params) { return request.get(BASE + '/families/' + idPath(familyId) + '/search' + query(params || {})); }
function getMigrationMap(familyId) { return request.get(BASE + '/families/' + idPath(familyId) + '/migration-map'); }
function listHeirlooms(familyId) { return request.get(BASE + '/families/' + idPath(familyId) + '/heirlooms'); }
function createHeirloom(familyId, payload) { return request.post(BASE + '/families/' + idPath(familyId) + '/heirlooms', payload); }
function listCapsules(familyId) { return request.get(BASE + '/families/' + idPath(familyId) + '/capsules'); }
function createCapsule(familyId, payload) { return request.post(BASE + '/families/' + idPath(familyId) + '/capsules', payload); }
function listVoiceNotes(archiveId) { return request.get(BASE + '/archives/' + idPath(archiveId) + '/voice-notes'); }
function createVoiceNote(archiveId, payload) { return request.post(BASE + '/archives/' + idPath(archiveId) + '/voice-notes', payload); }
function listPrivateLetters(slug) { return request.get(BASE + '/memorials/' + encodeURIComponent(String(slug)) + '/private-letters'); }
function createPrivateLetter(slug, payload) { return request.post(BASE + '/memorials/' + encodeURIComponent(String(slug)) + '/private-letters', payload); }

/** POST /notifications/wechat/subscribe —— 微信订阅消息授权配额（v2.9 E6-3）。 */
function grantWechatSubscribe(payload) { return request.post(BASE + '/notifications/wechat/subscribe', payload || {}); }
/** GET /calendar/subscriptions —— 个人日历订阅列表。 */
function listCalendarSubscriptions() { return request.get(BASE + '/calendar/subscriptions'); }
/** POST /calendar/subscriptions —— 创建日历订阅，返回含 feed_url。 */
function createCalendarSubscription(payload) { return request.post(BASE + '/calendar/subscriptions', payload || {}); }
/** POST /calendar/subscriptions/{id}/revoke —— 撤销日历订阅。 */
function revokeCalendarSubscription(id) { return request.post(BASE + '/calendar/subscriptions/' + idPath(id) + '/revoke', {}); }
/** GET /me/todos —— 事务中心聚合：待审关系/待审投稿/待接受邀请/草稿纪念馆。 */
function listTodos() { return request.get(BASE + '/me/todos'); }

/* v3.0 Batch A：纪念馆移动编辑 */
/** POST /manage/memorials/{id}/edit —— 编辑纪念馆资料（姓名/性别/生平/标题/引言/家族归属）。 */
function updateMemorial(id, payload) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/edit', payload || {}); }
/** GET /manage/memorials/{id}/life —— 生平事件列表。 */
function listLifeEvents(id) { return request.get(BASE + '/manage/memorials/' + idPath(id) + '/life'); }
/** POST /manage/memorials/{id}/life-events —— 新增生平事件。 */
function createLifeEvent(id, payload) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/life-events', payload || {}); }
/** POST /manage/memorials/{id}/life-events/{eventId}/edit —— 编辑生平事件。 */
function updateLifeEvent(id, eventId, payload) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/life-events/' + idPath(eventId) + '/edit', payload || {}); }
/** POST /manage/memorials/{id}/life-events/{eventId}/delete —— 删除生平事件。 */
function deleteLifeEvent(id, eventId) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/life-events/' + idPath(eventId) + '/delete'); }
/** GET /manage/memorials/{id}/articles —— 文章列表。 */
function listManagedArticles(id) { return request.get(BASE + '/manage/memorials/' + idPath(id) + '/articles'); }
/** POST /manage/memorials/{id}/articles —— 新增文章（action: draft|publish）。 */
function createArticle(id, payload) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/articles', payload || {}); }
/** POST /manage/memorials/{id}/articles/{articleId}/edit —— 编辑文章。 */
function updateArticle(id, articleId, payload) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/articles/' + idPath(articleId) + '/edit', payload || {}); }
/** POST /manage/memorials/{id}/articles/{articleId}/delete —— 删除文章。 */
function deleteArticle(id, articleId) { return request.post(BASE + '/manage/memorials/' + idPath(id) + '/articles/' + idPath(articleId) + '/delete'); }

/* v3.0 Batch C：人物/支系移动维护 */
/** POST /persons/{id}/edit —— 编辑人物资料。 */
function updatePerson(id, payload) { return request.post(BASE + '/persons/' + idPath(id) + '/edit', payload || {}); }
/** POST /persons/{id}/delete —— 软删除人物。 */
function deletePerson(id) { return request.post(BASE + '/persons/' + idPath(id) + '/delete'); }
/** POST /persons/{id}/restore —— 恢复已删除人物。 */
function restorePerson(id) { return request.post(BASE + '/persons/' + idPath(id) + '/restore'); }
/** POST /persons/{id}/transfer —— 转移人物到另一家族。 */
function transferPerson(id, targetFamilyId) { return request.post(BASE + '/persons/' + idPath(id) + '/transfer', { target_family_id: targetFamilyId }); }
/** POST /families/{id}/persons/{pid}/merge/{dupId} —— 人物合并。 */
function mergePersons(familyId, pid, dupId) { return request.post(BASE + '/families/' + idPath(familyId) + '/persons/' + idPath(pid) + '/merge/' + idPath(dupId), {}); }
/** POST /families/{id}/branches —— 新增支系。 */
function createBranch(familyId, payload) { return request.post(BASE + '/families/' + idPath(familyId) + '/branches', payload || {}); }
/** POST /families/{id}/branches/{branchId}/edit —— 编辑支系。 */
function updateBranch(familyId, branchId, payload) { return request.post(BASE + '/families/' + idPath(familyId) + '/branches/' + idPath(branchId) + '/edit', payload || {}); }
/** POST /families/{id}/branches/{branchId}/delete —— 删除支系。 */
function deleteBranch(familyId, branchId) { return request.post(BASE + '/families/' + idPath(familyId) + '/branches/' + idPath(branchId) + '/delete'); }
/** POST /families/{id}/persons/{pid}/branch —— 分配人物到支系。 */
function assignBranch(familyId, pid, branchId) { return request.post(BASE + '/families/' + idPath(familyId) + '/persons/' + idPath(pid) + '/branch', { branch_id: branchId }); }
/** GET /families/{id}/branches —— 支系列表。 */
function listBranches(familyId) { return request.get(BASE + '/families/' + idPath(familyId) + '/branches'); }

/* v3.0 Batch D：展馆/家族移动管理 */
/** GET /exhibitions/{id} —— 展馆详情（含展品、章节）。 */
function getExhibition(id) { return request.get(BASE + '/exhibitions/' + idPath(id)); }
/** POST /exhibitions/{id}/edit —— 编辑展馆信息。 */
function updateExhibition(id, payload) { return request.post(BASE + '/exhibitions/' + idPath(id) + '/edit', payload || {}); }
/** POST /exhibitions/{id}/items —— 添加展品。 */
function addExhibitionItem(id, payload) { return request.post(BASE + '/exhibitions/' + idPath(id) + '/items', payload || {}); }
/** POST /exhibition-items/{itemId}/edit —— 编辑展品（说明/栏目/排序）。 */
function updateExhibitionItem(itemId, payload) { return request.post(BASE + '/exhibition-items/' + idPath(itemId) + '/edit', payload || {}); }
/** POST /exhibition-items/{itemId}/delete —— 移除展品。 */
function removeExhibitionItem(itemId) { return request.post(BASE + '/exhibition-items/' + idPath(itemId) + '/delete'); }
/** POST /exhibitions/{id}/chapters —— 新增策展章节。 */
function addExhibitionChapter(id, payload) { return request.post(BASE + '/exhibitions/' + idPath(id) + '/chapters', payload || {}); }
/** POST /exhibitions/{id}/offline —— 下线展馆。 */
function offlineExhibition(id) { return request.post(BASE + '/exhibitions/' + idPath(id) + '/offline', {}); }
/** POST /families/{id}/edit —— 编辑家族信息。 */
function updateFamily(id, payload) { return request.post(BASE + '/families/' + idPath(id) + '/edit', payload || {}); }
/** POST /families/{id}/status/{action} —— 家族状态（archive/suspend/restore）。 */
function familyStatus(id, action) { return request.post(BASE + '/families/' + idPath(id) + '/status/' + encodeURIComponent(String(action)), {}); }

/* v3.2.0：个人数字记忆中心 / 工作台 / 贡献记录 / 事实异议 */
function getOverview() { return request.get(BASE + '/me/overview'); }
function getMyMemory(params) { return request.get(BASE + '/me/memory' + query(params || { limit: 20 })); }
function getMyArchives(params) { return request.get(BASE + '/me/archives' + query(params || { limit: 20 })); }
function getMyAiTasks(params) { return request.get(BASE + '/me/ai-tasks' + query(params || { limit: 20 })); }
function getMyContributions(params) { return request.get(BASE + '/me/contributions' + query(params || { limit: 50 })); }
function disputeFact(id, reason) { return request.post(BASE + '/ai/facts/' + idPath(id) + '/dispute', { reason: reason || '' }); }

module.exports = {
  // auth
  login: login,
  wechatLogin: wechatLogin,
  logout: logout,
  me: me,
  // memorials
  listMemorials: listMemorials,
  getMemorial: getMemorial,
  getArticle: getArticle,
  createTribute: createTribute,
  listMessages: listMessages,
  createMessage: createMessage,
  sendMessage: sendMessage,
  claimMemorial: claimMemorial,
  sendReport: sendReport,
  // manage
  listManagedMemorials: listManagedMemorials,
  createMemorial: createMemorial,
  listMemorialMembers: listMemorialMembers,
  inviteMember: inviteMember,
  updateMemberRole: updateMemberRole,
  removeMember: removeMember,
  revokeInvitation: revokeInvitation,
  // v3.0 Batch A：纪念馆移动编辑
  updateMemorial: updateMemorial,
  listLifeEvents: listLifeEvents,
  createLifeEvent: createLifeEvent,
  updateLifeEvent: updateLifeEvent,
  deleteLifeEvent: deleteLifeEvent,
  listManagedArticles: listManagedArticles,
  createArticle: createArticle,
  updateArticle: updateArticle,
  deleteArticle: deleteArticle,
  // v3.0 Batch B：档案移动维护
  deleteArchive: deleteArchive,
  listArchiveVersions: listArchiveVersions,
  rollbackArchive: rollbackArchive,
  addArchiveTag: addArchiveTag,
  linkArchivePerson: linkArchivePerson,
  bulkArchives: bulkArchives,
  archiveUploadToken: archiveUploadToken,
  uploadArchiveFile: uploadArchiveFile,
  // family 2.0
  listFamilies: listFamilies,
  createFamily: createFamily,
  getFamily: getFamily,
  listFamilyMembers: listFamilyMembers,
  inviteFamilyMember: inviteFamilyMember,
  acceptInvitation: acceptInvitation,
  listPersons: listPersons,
  createPerson: createPerson,
  getPerson: getPerson,
  listDeletedPersons: listDeletedPersons,
  getGenealogy: getGenealogy,
  listArchives: listArchives,
  getArchive: getArchive,
  createArchive: createArchive,
  createWorkflow: createWorkflow,
  getWorkflow: getWorkflow,
  listOralSessions: listOralSessions,
  cancelWorkflow: cancelWorkflow,
  listEvents: listEvents,
  createEvent: createEvent,
  updateEvent: updateEvent,
  deleteEvent: deleteEvent,
  updateArchive: updateArchive,
  restoreArchive: restoreArchive,
  listExhibitions: listExhibitions,
  publishExhibition: publishExhibition,
  listNotifications: listNotifications,
  readNotification: readNotification,
  readAllNotifications: readAllNotifications,
  // v2.2.0 / v2.3.0
  getUpcomingAnniversaries: getUpcomingAnniversaries,
  getKinship: getKinship,
  searchFamily: searchFamily,
  getMigrationMap: getMigrationMap,
  listHeirlooms: listHeirlooms,
  createHeirloom: createHeirloom,
  listCapsules: listCapsules,
  createCapsule: createCapsule,
  listVoiceNotes: listVoiceNotes,
  createVoiceNote: createVoiceNote,
  listPrivateLetters: listPrivateLetters,
  createPrivateLetter: createPrivateLetter,
  // v2.9 E6 端侧编辑对等
  grantWechatSubscribe: grantWechatSubscribe,
  listCalendarSubscriptions: listCalendarSubscriptions,
  createCalendarSubscription: createCalendarSubscription,
  revokeCalendarSubscription: revokeCalendarSubscription,
  listTodos: listTodos,
  // v3.0 Batch C：人物/支系移动维护
  updatePerson: updatePerson,
  deletePerson: deletePerson,
  restorePerson: restorePerson,
  transferPerson: transferPerson,
  mergePersons: mergePersons,
  createBranch: createBranch,
  updateBranch: updateBranch,
  deleteBranch: deleteBranch,
  assignBranch: assignBranch,
  listBranches: listBranches,
  // v3.0 Batch D：展馆/家族移动管理
  getExhibition: getExhibition,
  updateExhibition: updateExhibition,
  addExhibitionItem: addExhibitionItem,
  updateExhibitionItem: updateExhibitionItem,
  removeExhibitionItem: removeExhibitionItem,
  addExhibitionChapter: addExhibitionChapter,
  offlineExhibition: offlineExhibition,
  updateFamily: updateFamily,
  familyStatus: familyStatus,
  // v3.2.0
  getOverview: getOverview,
  getMyMemory: getMyMemory,
  getMyArchives: getMyArchives,
  getMyAiTasks: getMyAiTasks,
  getMyContributions: getMyContributions,
  disputeFact: disputeFact,
};
