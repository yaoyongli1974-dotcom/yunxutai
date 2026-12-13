const api = require('../../utils/api');
const PRIVACY_OPTIONS = [
  { value: 'private', label: '私密' },
  { value: 'unlisted', label: '仅链接可见' },
  { value: 'public', label: '公开' },
];
Page({
  data: {
    familyId: 0,
    family: {},
    persons: [],
    events: [],
    editing: false,
    editForm: { name: '', surname: '', description: '', origin_place: '', privacy: 'private' },
    privacyOptions: PRIVACY_OPTIONS,
    privacyIndex: 0,
  },
  onLoad(q) { this.setData({ familyId: Number(q.id || 0) }); },
  onShow() { if (this.data.familyId) this.load(); },
  load() {
    const that = this; const id = this.data.familyId;
    Promise.all([api.getFamily(id), api.listPersons(id), api.listEvents(id)]).then(function (res) {
      const family = (res[0] && res[0].family) || {};
      const privacyIndex = Math.max(0, PRIVACY_OPTIONS.findIndex(function (o) { return o.value === family.privacy; }));
      that.setData({
        family: family,
        persons: (res[1] && res[1].items) || [],
        events: (res[2] && res[2].items) || [],
        editForm: {
          name: String(family.name || ''),
          surname: String(family.surname || ''),
          description: String(family.description || ''),
          origin_place: String(family.origin_place || ''),
          privacy: family.privacy || 'private',
        },
        privacyIndex: privacyIndex,
      });
    }).catch(function (err) { wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' }); });
  },
  onNav(e) { wx.navigateTo({ url: e.currentTarget.dataset.url }); },
  onToggleEdit() { this.setData({ editing: !this.data.editing }); },
  onEditField(e) {
    const field = e.currentTarget.dataset.field; const patch = {};
    patch['editForm.' + field] = e.detail.value; this.setData(patch);
  },
  onPickPrivacy(e) {
    const index = Number(e.detail.value); const opt = PRIVACY_OPTIONS[index] || PRIVACY_OPTIONS[0];
    this.setData({ privacyIndex: index, 'editForm.privacy': opt.value });
  },
  onSaveFamily() {
    const that = this;
    const form = this.data.editForm;
    if (!String(form.name).trim()) { wx.showToast({ title: '请填写家族名称', icon: 'none' }); return; }
    api.updateFamily(this.data.familyId, form).then(function (res) {
      const proposal = res && res.privacy_proposal;
      wx.showToast({ title: proposal ? '已提交隐私变更待审' : '已保存', icon: 'none' });
      that.setData({ editing: false });
      that.load();
    }).catch(function (err) { wx.showToast({ title: (err && err.message) || '保存失败', icon: 'none' }); });
  },
  onFamilyStatus(e) {
    const that = this;
    const action = e.currentTarget.dataset.action;
    const labels = { suspend: '停用', archive: '归档', restore: '恢复' };
    wx.showModal({
      title: (labels[action] || action) + '家族',
      content: '确认' + (labels[action] || action) + '该家族吗？',
      success(r) {
        if (!r.confirm) return;
        api.familyStatus(that.data.familyId, action).then(function () {
          wx.showToast({ title: '操作成功', icon: 'success' });
          that.load();
        }).catch(function (err) { wx.showToast({ title: (err && err.message) || '操作失败', icon: 'none' }); });
      },
    });
  },
  onGenealogy() {
    const that = this;
    api.getGenealogy(this.data.familyId).then(function (res) {
      const names = ((res && res.nodes) || []).map(function (n) { return n.name || ''; }).filter(Boolean).join('、');
      wx.showModal({ title: '家族谱系', content: names || '暂无已确认的关系节点', showCancel: false });
    }).catch(function (err) { wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' }); });
  },
  onWorkflow() {
    const that = this;
    wx.showModal({
      title: 'AI 家族记忆工坊',
      content: '从档案与采访文字中提取候选事实，所有结果都需要人工确认。是否创建提取任务？',
      success(r) {
        if (!r.confirm) return;
        api.createWorkflow(that.data.familyId, { type: 'extract_facts', text: '家族口述资料整理', idempotency_key: 'mp-' + that.data.familyId + '-' + Date.now() })
          .then(function () { wx.showToast({ title: '任务已提交', icon: 'success' }); })
          .catch(function (err) { wx.showToast({ title: (err && err.message) || '提交失败', icon: 'none' }); });
      }
    });
  }
});
