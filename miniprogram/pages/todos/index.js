/**
 * 事务中心
 *
 * - GET /me/todos 聚合：待审人物关系、待审记忆投稿、待接受家族邀请、草稿纪念馆。
 * - 各分组仅展示数量与条目，点击跳转到对应处理页面（家族谱系/征集/家族详情/纪念馆）。
 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

const RELATION_LABEL = {
  parent_child: '亲子',
  spouse: '配偶',
  sibling: '兄弟姐妹',
  other: '其他',
};

Page({
  data: {
    loading: true,
    error: '',
    counts: {},
    relationships: [],
    submissions: [],
    invitations: [],
    drafts: [],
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
    this.load(function () {
      wx.stopPullDownRefresh();
    });
  },

  load: function (done) {
    const that = this;
    this.setData({ loading: true, error: '' });
    api.listTodos()
      .then(function (res) {
        const data = res || {};
        that.setData({
          loading: false,
          counts: data.counts || {},
          relationships: (data.pending_relationships || []).map(function (row) {
            return Object.assign({}, row, {
              typeLabel: RELATION_LABEL[row.relationship_type] || row.relationship_type || '关系',
            });
          }),
          submissions: data.pending_submissions || [],
          invitations: data.pending_invitations || [],
          drafts: data.draft_memorials || [],
        });
        if (done) done();
      })
      .catch(function (err) {
        that.setData({ loading: false, error: (err && err.message) || '加载失败' });
        if (done) done();
      });
  },

  onRelationshipTap: function (e) {
    const familyId = e.currentTarget.dataset.family;
    if (!familyId) {
      return;
    }
    wx.navigateTo({ url: '/pages/genealogy/index?id=' + encodeURIComponent(String(familyId)) });
  },

  onSubmissionTap: function (e) {
    const memorialId = e.currentTarget.dataset.memorial;
    if (!memorialId) {
      return;
    }
    // 记忆投稿在纪念馆管理端审核；小程序端无独立审核页，跳转纪念馆详情供馆主查看。
    wx.navigateTo({ url: '/pages/manage/articles?id=' + encodeURIComponent(String(memorialId)) });
  },

  onInvitationTap: function (e) {
    const familyId = e.currentTarget.dataset.family;
    if (!familyId) {
      return;
    }
    wx.navigateTo({ url: '/pages/families/detail?id=' + encodeURIComponent(String(familyId)) });
  },

  onDraftTap: function (e) {
    const slug = e.currentTarget.dataset.slug;
    if (!slug) {
      return;
    }
    wx.navigateTo({ url: '/pages/memorial/detail?slug=' + encodeURIComponent(String(slug)) });
  },
});
