/**
 * 个人中心
 *
 * - 展示 /me 的用户信息与成员馆；退出登录走 auth.logout（服务端撤销 token + 清本地）。
 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

const ROLE_LABEL = {
  owner: '馆主',
  editor: '协作者',
  viewer: '亲友',
};

Page({
  data: {
    user: null,
    membershipText: '',
    loading: true,
    error: '',
    subscriptions: [],
    subLoading: false,
    subscribeQuota: null,
    subscribeTemplateId: '',
    reminderEnabled: false,
    todoCount: 0,
  },

  onShow: function () {
    if (!auth.isLoggedIn()) {
      wx.redirectTo({ url: '/pages/login/login' });
      return;
    }
    this.load();
  },

  load: function () {
    const that = this;
    this.setData({ loading: true, error: '' });
    api.me()
      .then(function (res) {
        const user = (res && res.user) || null;
        const memberships = (res && res.memberships) || [];
        const labels = memberships.map(function (item) {
          const label = ROLE_LABEL[item.role] || '成员';
          const name = item.title || item.name || item.slug || '';
          return name ? name + '（' + label + '）' : label;
        });
        that.setData({
          loading: false,
          user: user,
          membershipText: labels.join('、'),
        });
        that.loadSubscriptions();
      })
      .catch(function (err) {
        that.setData({ loading: false, error: (err && err.message) || '加载失败' });
      });
  },

  loadSubscriptions: function () {
    const that = this;
    this.setData({ subLoading: true });
    Promise.all([api.listCalendarSubscriptions(), api.getUpcomingAnniversaries(7), api.listTodos()])
      .then(function (res) {
        const items = (res[0] && res[0].items) || [];
        const todo = (res[2] && res[2].counts) || {};
        that.setData({
          subscriptions: items,
          subLoading: false,
          subscribeQuota: null,
          todoCount: todo.total || 0,
        });
        // 纪念日提醒可用性：有即将到来纪念日时引导订阅授权。
        that.setData({ reminderEnabled: ((res[1] && res[1].items) || []).length > 0 });
      })
      .catch(function () { that.setData({ subLoading: false }); });
  },

  onTodosTap: function () {
    wx.navigateTo({ url: '/pages/todos/index' });
  },

  onWorkspaceTap: function () {
    wx.switchTab({ url: '/pages/workspace/index' });
  },

  onRevokeSubscription: function (e) {
    const that = this;
    const id = e.currentTarget.dataset.id;
    if (!id) {
      return;
    }
    wx.showModal({
      title: '撤销订阅',
      content: '撤销后该日历地址将失效，确定撤销？',
      confirmText: '撤销',
      confirmColor: '#b4453a',
      success: function (res) {
        if (!res.confirm) {
          return;
        }
        api.revokeCalendarSubscription(id)
          .then(function () {
            wx.showToast({ title: '已撤销', icon: 'success' });
            that.loadSubscriptions();
          })
          .catch(function (err) {
            wx.showToast({ title: (err && err.message) || '撤销失败', icon: 'none' });
          });
      },
    });
  },

  onSubscribeTap: function () {
    const that = this;
    // 小程序端真实授权需模板 ID；未配置时直接走接口授予配额（dummy 环境可测）。
    if (typeof wx.requestSubscribeMessage === 'function') {
      const tmplId = this.data.subscribeTemplateId || '';
      if (tmplId) {
        wx.requestSubscribeMessage({
          tmplIds: [tmplId],
          success: function (r) {
            const accepted = r && r[tmplId] === 'accept';
            that.grantSubscribe(accepted ? 'anniversary' : 'anniversary', accepted ? 2 : 1);
          },
          fail: function () { that.grantSubscribe('anniversary', 1); },
        });
        return;
      }
    }
    this.grantSubscribe('anniversary', 1);
  },

  grantSubscribe: function (scene, delta) {
    const that = this;
    api.grantWechatSubscribe({ scene: scene, delta: delta })
      .then(function (res) {
        const quota = (res && res.remaining_quota) || 0;
        that.setData({ subscribeQuota: quota });
        wx.showToast({ title: '已开启提醒授权', icon: 'success' });
      })
      .catch(function (err) {
        wx.showToast({ title: (err && err.message) || '授权失败', icon: 'none' });
      });
  },

  onCreateSubscription: function () {
    const that = this;
    api.createCalendarSubscription({})
      .then(function (res) {
        const feed = (res && res.feed_url) || '';
        if (feed) {
          wx.showModal({
            title: '日历订阅已创建',
            content: '可将以下地址添加到系统日历：\n' + feed,
            showCancel: false,
          });
        } else {
          wx.showToast({ title: '已创建订阅', icon: 'success' });
        }
        that.loadSubscriptions();
      })
      .catch(function (err) {
        wx.showToast({ title: (err && err.message) || '创建失败', icon: 'none' });
      });
  },

  onLogoutTap: function () {
    const that = this;
    wx.showModal({
      title: '退出登录',
      content: '退出后将无法使用馆主管理功能，确定退出？',
      confirmText: '退出',
      confirmColor: '#3f5a4c',
      success: function (res) {
        if (!res.confirm) {
          return;
        }
        auth.logout().then(function () {
          wx.showToast({ title: '已退出登录', icon: 'none', duration: 1500 });
          setTimeout(function () {
            wx.reLaunch({ url: '/pages/memorials/list' });
          }, 900);
        });
      },
    });
  },
});
