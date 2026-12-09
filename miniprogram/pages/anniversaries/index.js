var api = require('../../utils/api');

Page({
  data: {
    loading: true,
    items: [],
  },
  onShow: function () {
    var self = this;
    self.setData({ loading: true });
    api.getUpcomingAnniversaries(30).then(function (res) {
      var data = (res && res.data) || res || {};
      self.setData({ items: data.items || [], loading: false });
    }).catch(function () {
      self.setData({ loading: false });
      wx.showToast({ title: '加载纪念日失败', icon: 'none' });
    });
  },
});
