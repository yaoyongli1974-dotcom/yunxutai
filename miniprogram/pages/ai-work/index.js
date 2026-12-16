/** 我的 AI 工作（跨家族 AI 任务列表，GET /me/ai-tasks）。 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

const TYPE_LABELS = {
  extract_facts: '人物与事件提取', transcribe_audio: '语音转写', ocr_document: '文档 OCR',
  biography_draft: '人物传记草稿', family_history_draft: '家族史草稿', oral_assist: '口述历史追问',
};
const STATUS_LABELS = { queued: '排队中', processing: '处理中', completed: '已完成', failed: '失败', cancelled: '已取消' };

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
    api.getMyAiTasks({ limit: 50 }).then(function (res) {
      that.setData({
        loading: false,
        items: ((res && res.items) || []).map(function (row) {
          return Object.assign({}, row, {
            typeLabel: TYPE_LABELS[row.workflow_type] || row.workflow_type || 'AI 任务',
            statusLabel: STATUS_LABELS[row.status] || row.status || '',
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
    if (fid) wx.navigateTo({ url: '/pages/ai/workflow?id=' + fid });
  },
});
