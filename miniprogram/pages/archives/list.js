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
    bulkMode: false,
    selected: [],
    bulkAction: 'archive',
    bulkActionLabel: '批量归档',
    bulkActionIndex: 0,
    bulkActions: [
      { value: 'archive', label: '批量归档' },
      { value: 'restore', label: '批量恢复' },
      { value: 'request_delete', label: '批量删除申请' },
      { value: 'tag', label: '批量打标签' },
    ],
  },

  onLoad(q) {
    const id = Number(q.familyId || 0); this.setData({ familyId: id });
    if (id) api.getFamily(id).then(function (res) { this.setData({ familyName: (res && res.family && res.family.name) || '' }); }.bind(this)).catch(function () {});
  },
  onShow() { if (this.data.familyId) this.load(); },
  onPullDownRefresh() { this.load(function () { wx.stopPullDownRefresh(); }); },

  load(done) {
    const that = this;
    const selected = (this.data.selected || []).slice();
    api.listArchives(this.data.familyId).then(function (res) {
      const rows = ((res && res.items) || []).map(function (a) {
        const r = a || {};
        return Object.assign({}, r, {
          typeLabel: TYPE_LABELS[r.archive_type] || text(r.archive_type) || '未分类',
          statusLabel: STATUS_LABELS[r.status] || text(r.status) || '在用',
          date: text(r.event_date) || '日期未知',
          canRestore: r.status === 'archived' || r.status === 'delete_requested',
          isSelected: selected.indexOf(Number(r.id)) >= 0,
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

  /* ------------------------ v3.0 Batch B：档案移动维护 ------------------------ */

  onRequestDelete(e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    wx.showModal({
      title: '提交删除申请',
      content: '提交后需家族管理者审批删除；可随时撤回恢复。确定提交？',
      success: function (r) {
        if (!r.confirm) return;
        api.deleteArchive(id).then(function () {
          wx.showToast({ title: '已提交删除申请', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '操作失败', icon: 'none' });
        });
      },
    });
  },

  openVersions(e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    wx.showLoading({ title: '加载中', mask: true });
    api.listArchiveVersions(id).then(function (res) {
      wx.hideLoading();
      const versions = ((res && res.versions) || []).map(function (v, i) {
        return 'v' + (v.version || (i + 1)) + ' · ' + text(v.change_note || '') + ' · ' + text(v.created_at || '');
      });
      if (!versions.length) {
        wx.showToast({ title: '暂无历史版本', icon: 'none' });
        return;
      }
      wx.showActionSheet({
        itemList: versions.slice(0, 6),
        success: function (r) {
          const target = (res.versions || [])[r.tapIndex];
          if (!target || !target.version) return;
          wx.showModal({
            title: '确认回滚',
            content: '将把档案还原到 v' + target.version + '，并生成一条新版本记录。确定？',
            success: function (c) { if (c.confirm) that.onRollback(id, target.version); },
          });
        },
      });
    }).catch(function (err) {
      wx.hideLoading();
      wx.showToast({ title: (err && err.message) || '加载版本失败', icon: 'none' });
    });
  },

  onRollback(id, version) {
    const that = this;
    api.rollbackArchive(id, version).then(function () {
      wx.showToast({ title: '已回滚', icon: 'success' });
      that.load();
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '回滚失败', icon: 'none' });
    });
  },

  onAddTag(e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    wx.showModal({
      title: '添加标签',
      editable: true,
      placeholderText: '输入标签名（60 字以内）',
      success: function (r) {
        if (!r.confirm || !r.content || !String(r.content).trim()) return;
        api.addArchiveTag(id, String(r.content).trim()).then(function () {
          wx.showToast({ title: '已添加标签', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '添加失败', icon: 'none' });
        });
      },
    });
  },

  onLinkPerson(e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    api.listPersons(this.data.familyId).then(function (res) {
      const persons = ((res && res.items) || []).filter(function (p) { return p && !p.deleted_at; });
      if (!persons.length) {
        wx.showToast({ title: '家族暂无人物可关联', icon: 'none' });
        return;
      }
      const labels = persons.map(function (p) { return p.name || '人物' + p.id; });
      wx.showActionSheet({
        itemList: labels.slice(0, 6),
        success: function (r) {
          const target = persons[r.tapIndex];
          if (!target || !target.id) return;
          api.linkArchivePerson(id, target.id, 'subject').then(function () {
            wx.showToast({ title: '已关联 ' + (target.name || ''), icon: 'success' });
            that.load();
          }).catch(function (err) {
            wx.showToast({ title: (err && err.message) || '关联失败', icon: 'none' });
          });
        },
      });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '加载人物失败', icon: 'none' });
    });
  },

  /* ------------------------ 批量操作 ------------------------ */

  onToggleBulk() {
    this.setData({ bulkMode: !this.data.bulkMode, selected: [] });
  },

  onSelect(e) {
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    const sel = (this.data.selected || []).slice();
    const idx = sel.indexOf(id);
    if (idx >= 0) { sel.splice(idx, 1); } else { sel.push(id); }
    this.setData({ selected: sel });
  },

  onPickBulkAction(e) {
    const idx = Number(e.detail.value || 0);
    const acts = this.data.bulkActions;
    const a = acts[idx] || acts[0];
    if (a) this.setData({ bulkAction: a.value, bulkActionLabel: a.label, bulkActionIndex: idx });
  },

  onBulkSubmit() {
    const that = this;
    const sel = this.data.selected || [];
    if (!sel.length) { wx.showToast({ title: '请先勾选档案', icon: 'none' }); return; }
    const action = this.data.bulkAction || 'archive';
    const label = this.data.bulkActionLabel || '批量操作';
    const run = function (tag) {
      api.bulkArchives(that.data.familyId, action, sel, tag).then(function (res) {
        const done = (res && res.done) || 0;
        const skipped = (res && res.skipped) || 0;
        wx.showToast({ title: '完成 ' + done + '，跳过 ' + skipped, icon: 'none' });
        that.setData({ bulkMode: false, selected: [], bulkAction: '', bulkActionLabel: '' });
        that.load();
      }).catch(function (err) {
        wx.showToast({ title: (err && err.message) || label + '失败', icon: 'none' });
      });
    };
    if (action === 'tag') {
      wx.showModal({
        title: '批量打标签',
        editable: true,
        placeholderText: '输入标签名（60 字以内）',
        success: function (r) { if (r.confirm && r.content && String(r.content).trim()) run(String(r.content).trim()); },
      });
    } else {
      wx.showModal({
        title: '确认' + label,
        content: '将对所选 ' + sel.length + ' 条档案执行' + label + '，无权限的条目会被自动跳过。确定？',
        success: function (r) { if (r.confirm) run(''); },
      });
    }
  },

  /* ------------------------ 签名直传 ------------------------ */

  onUploadFile(e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    wx.chooseMessageFile({
      count: 1,
      type: 'file',
      success: function (r) {
        const file = r.tempFiles && r.tempFiles[0];
        if (!file) return;
        const size = file.size || 0;
        wx.showLoading({ title: '获取上传凭证', mask: true });
        api.archiveUploadToken(id, size).then(function (res) {
          wx.hideLoading();
          const key = (res && res.upload_key) || '';
          wx.showLoading({ title: '上传中', mask: true });
          api.uploadArchiveFile(id, file.path, key).then(function () {
            wx.hideLoading();
            wx.showToast({ title: '已上传', icon: 'success' });
            that.load();
          }).catch(function (err) {
            wx.hideLoading();
            wx.showToast({ title: (err && err.message) || '上传失败', icon: 'none' });
          });
        }).catch(function (err) {
          wx.hideLoading();
          wx.showToast({ title: (err && err.message) || '获取凭证失败', icon: 'none' });
        });
      },
    });
  },
});
