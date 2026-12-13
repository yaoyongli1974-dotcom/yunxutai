/**
 * /api/v1 方法映射：与 docs/api.md 一一对应。
 * 所有方法返回 Promise，成功时是响应包络中的 data，失败时是 { code, message }。
 */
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
};
