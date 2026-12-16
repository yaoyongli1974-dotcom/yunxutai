/**
 * 个人数字记忆中心（v3.2.0）
 * GET /me/overview 聚合个人可访问的家族/人物/档案/事件/待办/AI 任务。
 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

const TYPE_LABELS = {
  person: '人物', archive: '档案', event: '历史事件', heirloom: '传家宝',
  exhibition: '数字展馆', oral: '口述历史',
};
const PRI_LABELS = { private: '仅家族管理者', family: '家族成员', public: '公开' };
const STATUS_LABELS = { queued: '排队中', processing: '处理中', completed: '已完成', failed: '失败', cancelled: '已取消' };

function miniUrl(item) {
  const fid = item.family_id || 0;
  switch (item.type) {
    case 'person': return '/pages/persons/list?id=' + fid;
    case 'archive': return '/pages/archives/list?id=' + fid;
    case 'event': return '/pages/timeline/list?id=' + fid;
    case 'heirloom': return '/pages/family-tools/index?id=' + fid;
    case 'exhibition': return '/pages/exhibitions/list?id=' + fid;
    case 'oral': return '/pages/ai/workflow?id=' + fid;
    default: return '/pages/families/detail?id=' + fid;
  }
}

Page({
  data: {
    loading: true, error: '', stats: {}, memoryItems: [], families: [], memorials: [], aiTasks: [], todoCount: 0,
  },
  onShow: function () {
    if (!auth.isLoggedIn()) {
      wx.redirectTo({ url: '/pages/login/login' });
      return;
    }
    this.load();
  },
  onPullDownRefresh: function () {
    const that = this;
    this.load(function () { wx.stopPullDownRefresh(); });
  },
  load: function (done) {
    const that = this;
    this.setData({ loading: true, error: '' });
    api.getOverview().then(function (res) {
      const data = res || {};
      that.setData({
        loading: false,
        stats: data.stats || {},
        todoCount: ((data.todos || {}).counts || {}).total || 0,
        memoryItems: (data.memory_items || []).map(function (item) {
          return Object.assign({}, item, {
            typeLabel: TYPE_LABELS[item.type] || '记忆',
            miniUrl: miniUrl(item),
          });
        }),
        families: (data.families || []).slice(0, 5),
        memorials: (data.memorials || []).slice(0, 5),
        aiTasks: (data.ai_tasks || []).slice(0, 5).map(function (t) {
          return Object.assign({}, t, { statusLabel: STATUS_LABELS[t.status] || t.status });
        }),
      });
      if (done) done();
    }).catch(function (err) {
      that.setData({ loading: false, error: (err && err.message) || '加载失败' });
      if (done) done();
    });
  },
  onMemoryTap: function (e) {
    const url = e.currentTarget.dataset.url;
    if (url) wx.navigateTo({ url: url });
  },
  onFamilyTap: function (e) {
    const id = e.currentTarget.dataset.id;
    if (id) wx.navigateTo({ url: '/pages/families/detail?id=' + id });
  },
  onMemorialTap: function (e) {
    const slug = e.currentTarget.dataset.slug;
    if (slug) wx.navigateTo({ url: '/pages/memorial/detail?slug=' + encodeURIComponent(slug) });
  },
  onNav: function (e) {
    const url = e.currentTarget.dataset.url;
    if (!url) return;
    if (url.indexOf('/pages/account/') === 0 || url === '/pages/families/list' || url === '/pages/memorials/list') {
      wx.switchTab({ url: url });
    } else {
      wx.navigateTo({ url: url });
    }
  },
});
