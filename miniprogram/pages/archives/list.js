const api = require('../../utils/api');

const TYPES = ['document', 'photo', 'audio', 'video', 'letter', 'certificate', 'other'];
const TYPE_LABELS = {
  document: '文书', photo: '照片', audio: '音频', video: '视频',
  letter: '书信', certificate: '证书', other: '其他',
};
const PRIVACY_OPTIONS = [
  { value: 'family', label: '家族可见' },
  { value: 'private', label: '仅自己' },
  { value: 'public', label: '公开' },
];
const STATUS_LABELS = {
  active: '在用', archived: '已归档', delete_requested: '待删除', deleted: '已删除',
};

function text(v) { return v === undefined || v === null ? '' : String(v); }

Page({
  data: {
    familyId: 0,
    familyName: '',
    archives: [],
    loading: true,
    showForm: false,
    mode: 'create', // create | edit
    editingId: 0,
    form: { title: '', archive_type: 'document', event_date: '', location: '', privacy: 'family', description: '' },
    types: TYPES,
    privacyOptions: PRIVACY_OPTIONS,
    submitting: false,
  },

  onLoad(q) {
    const id = Number(q.familyId || 0); this.setData({ familyId: id });
    if (id) api.getFamily(id).then(function (res) { this.setData({ familyName: (res && res.family && res.family.name) || '' }); }.bind(this)).catch(function () {});
  },
  onShow() { if (this.data.familyId) this.load(); },
  onPullDownRefresh() { this.load(function () { wx.stopPullDownRefresh(); }); },

  load(done) {
    const that = this;
    api.listArchives(this.data.familyId).then(function (res) {
      const rows = ((res && res.items) || []).map(function (a) {
        const r = a || {};
        return Object.assign({}, r, {
          typeLabel: TYPE_LABELS[r.archive_type] || text(r.archive_type) || '未分类',
          statusLabel: STATUS_LABELS[r.status] || text(r.status) || '在用',
          date: text(r.event_date) || '日期未知',
          canRestore: r.status === 'archived' || r.status === 'delete_requested',
        });
      });
      that.setData({ archives: rows, loading: false }); if (done) done();
    }).catch(function (err) { that.setData({ loading: false }); wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' }); if (done) done(); });
  },

  openCreate() {
    this.setData({
      showForm: true, mode: 'create', editingId: 0,
      form: { title: '', archive_type: 'document', event_date: '', location: '', privacy: 'family', description: '' },
    });
  },
  openEdit(e) {
    const id = Number(e.currentTarget.dataset.id || 0);
    const a = (this.data.archives || []).filter(function (x) { return x.id === id; })[0];
    if (!a) return;
    this.setData({
      showForm: true, mode: 'edit', editingId: id,
      form: {
        title: text(a.title), archive_type: text(a.archive_type) || 'document',
        event_date: text(a.event_date), location: text(a.location),
        privacy: text(a.privacy) || 'family', description: text(a.description),
      },
    });
  },
  closeForm() { this.setData({ showForm: false, editingId: 0 }); },

  onField(e) { const patch = {}; patch['form.' + e.currentTarget.dataset.key] = e.detail.value; this.setData(patch); },
  onPickType(e) { this.setData({ 'form.archive_type': TYPES[Number(e.detail.value || 0)] || 'document' }); },
  onPickPrivacy(e) {
    const idx = Number(e.detail.value || 0);
    this.setData({ 'form.privacy': (PRIVACY_OPTIONS[idx] && PRIVACY_OPTIONS[idx].value) || 'family' });
  },

  onSubmit() {
    const that = this;
    const f = this.data.form;
    if (!f.title) { wx.showToast({ title: '请填写标题', icon: 'none' }); return; }
    this.setData({ submitting: true });
    const req = this.data.mode === 'edit'
      ? api.updateArchive(this.data.editingId, f)
      : api.createArchive(this.data.familyId, f);
    req.then(function () {
      that.setData({ submitting: false, showForm: false, editingId: 0 });
      wx.showToast({ title: that.data.mode === 'edit' ? '已更新' : '已创建', icon: 'success' });
      that.load();
    }).catch(function (err) {
      that.setData({ submitting: false });
      wx.showToast({ title: (err && err.message) || '保存失败', icon: 'none' });
    });
  },

  onRestore(e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    api.restoreArchive(id).then(function () {
      wx.showToast({ title: '已恢复', icon: 'success' });
      that.load();
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '恢复失败', icon: 'none' });
    });
  },
});
