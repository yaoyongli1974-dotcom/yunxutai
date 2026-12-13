const api = require('../../utils/api');

const TYPE_LABELS = {
  family_invitation: '家族邀请',
  family_member_joined: '成员加入',
  relationship_review: '关系审核',
  archive_review: '档案审核',
  ai_workflow_completed: 'AI 任务',
  oral_review: '口述审核',
  anniversary: '纪念日',
  exhibition_review: '展馆审核',
  export_ready: '导出完成',
  memory_submission: '记忆投稿',
  ownership_transfer: '负责人变更',
};

function typeLabel(type) {
  return TYPE_LABELS[type] || '通知';
}

Page({
  data: { items: [], unreadCount: 0, loading: true },
  onShow() { this.load(); },
  onPullDownRefresh() { this.load(function () { wx.stopPullDownRefresh(); }); },
  load(done) {
    const that = this;
    api.listNotifications().then(function (res) {
      const raw = (res && res.items) || [];
      const items = raw.map(function (row) {
        return Object.assign({}, row, { typeLabel: typeLabel(row.type) });
      });
      that.setData({ items: items, unreadCount: (res && res.unread_count) || 0, loading: false });
      if (done) done();
    }).catch(function (err) { that.setData({ loading: false }); wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' }); if (done) done(); });
  },
  onRead(e) {
    const that = this; const id = e.currentTarget.dataset.id;
    api.readNotification(id).then(function () { that.load(); }).catch(function (err) { wx.showToast({ title: (err && err.message) || '操作失败', icon: 'none' }); });
  },
  onReadAll() {
    const that = this;
    api.readAllNotifications().then(function () { wx.showToast({ title: '已全部标为已读', icon: 'success' }); that.load(); })
      .catch(function (err) { wx.showToast({ title: (err && err.message) || '操作失败', icon: 'none' }); });
  }
});
