/** 我的贡献记录（GET /me/contributions）。 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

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
    api.getMyContributions({ limit: 50 }).then(function (res) {
      that.setData({ loading: false, items: (res && res.items) || [] });
      if (done) done();
    }).catch(function (err) {
      that.setData({ loading: false, error: (err && err.message) || '加载失败' });
      if (done) done();
    });
  },
});
