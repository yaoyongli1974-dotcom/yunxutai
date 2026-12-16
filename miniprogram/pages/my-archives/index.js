/** 我的档案（跨家族聚合，GET /me/archives）。 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

const PRIVACY_LABELS = { private: '仅家族管理者', family: '家族成员', public: '公开' };
const STATUS_LABELS = { active: '正常', archived: '已归档', delete_requested: '待删除审批', deleted: '已删除' };

Page({
  data: { loading: true, error: '', items: [] },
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
    api.getMyArchives({ limit: 50 }).then(function (res) {
      that.setData({
        loading: false,
        items: ((res && res.items) || []).map(function (row) {
          return Object.assign({}, row, {
            privacyLabel: PRIVACY_LABELS[row.privacy] || row.privacy,
            statusLabel: STATUS_LABELS[row.status] || row.status,
          });
        }),
      });
      if (done) done();
    }).catch(function (err) {
      that.setData({ loading: false, error: (err && err.message) || '加载失败' });
      if (done) done();
    });
  },
  onOpen: function (e) {
    const fid = e.currentTarget.dataset.family;
    if (fid) wx.navigateTo({ url: '/pages/archives/list?id=' + fid });
  },
});
