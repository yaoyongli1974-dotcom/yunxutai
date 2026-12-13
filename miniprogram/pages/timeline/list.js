/**
 * 家族时间轴：GET /families/{id}/events。
 * v2.9 E6-1：端侧支持新增 / 编辑 / 归档家族事件，与 Web 端对等。
 * 列表展示日期、标题与来源（source_type 为服务端枚举，这里翻译成中文）。
 */
const api = require('../../utils/api');

const SOURCE_LABELS = {
  user_input: '用户录入',
  archive: '数字档案',
  oral_history: '口述历史',
  person_profile: '人物资料',
  imported: '资料导入',
};
const EVENT_LABELS = {
  birth: '出生',
  death: '逝世',
  marriage: '婚嫁',
  migration: '迁徙',
  other: '其他',
};
const EVENT_TYPES = [
  { value: 'birth', label: '出生' },
  { value: 'death', label: '逝世' },
  { value: 'marriage', label: '婚嫁' },
  { value: 'migration', label: '迁徙' },
  { value: 'other', label: '其他' },
];
const PRIVACY_OPTIONS = [
  { value: 'family', label: '家族可见' },
  { value: 'private', label: '仅自己' },
  { value: 'public', label: '公开' },
];

function text(value) {
  return value === undefined || value === null ? '' : String(value);
}

Page({
  data: {
    familyId: 0,
    familyName: '',
    events: [],
    loading: true,
    eventTypes: EVENT_TYPES,
    privacyOptions: PRIVACY_OPTIONS,
    showForm: false,
    editing: null, // 正在编辑事件 id；0 表示新增
    form: { title: '', event_date: '', location: '', event_type: 'other', privacy: 'family', description: '', source_type: 'user_input' },
    submitting: false,
  },

  onLoad: function (q) {
    const id = Number((q && q.id) || 0);
    this.setData({ familyId: id });
    if (!id) {
      this.setData({ loading: false });
      wx.showToast({ title: '缺少家族参数', icon: 'none' });
    }
  },

  onShow: function () {
    if (this.data.familyId) {
      this.load();
    }
  },

  onPullDownRefresh: function () {
    if (!this.data.familyId) {
      wx.stopPullDownRefresh();
      return;
    }
    this.load(function () { wx.stopPullDownRefresh(); });
  },

  load: function (done) {
    const that = this;
    Promise.all([api.listEvents(this.data.familyId), api.getFamily(this.data.familyId)]).then(function (res) {
      const events = ((res[0] && res[0].items) || []).map(function (e) {
        const row = e || {};
        return {
          id: row.id,
          title: text(row.title) || '未命名事件',
          date: text(row.event_date) || '日期未知',
          eventDate: text(row.event_date),
          source: SOURCE_LABELS[row.source_type] || text(row.source_type) || '来源未知',
          sourceType: text(row.source_type) || 'user_input',
          eventType: text(row.event_type) || 'other',
          typeLabel: EVENT_LABELS[row.event_type] || text(row.event_type) || '其他',
          privacy: text(row.privacy) || 'family',
          description: text(row.description),
          location: text(row.location),
        };
      });
      that.setData({
        events: events,
        familyName: (res[1] && res[1].family && res[1].family.name) || '',
        loading: false,
      });
      if (done) done();
    }).catch(function (err) {
      that.setData({ loading: false });
      wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' });
      if (done) done();
    });
  },

  openCreate: function () {
    this.setData({
      showForm: true,
      editing: 0,
      form: { title: '', event_date: '', location: '', event_type: 'other', privacy: 'family', description: '', source_type: 'user_input' },
    });
  },

  openEdit: function (e) {
    const id = Number(e.currentTarget.dataset.id || 0);
    const ev = (this.data.events || []).filter(function (x) { return x.id === id; })[0];
    if (!ev) return;
    this.setData({
      showForm: true,
      editing: id,
      form: {
        title: ev.title,
        event_date: ev.eventDate,
        location: ev.location,
        event_type: ev.eventType,
        privacy: ev.privacy || 'family',
        description: ev.description,
        source_type: ev.sourceType,
      },
    });
  },

  closeForm: function () {
    this.setData({ showForm: false, editing: null });
  },

  onField: function (e) {
    const key = e.currentTarget.dataset.key;
    const patch = {};
    patch['form.' + key] = e.detail.value;
    this.setData(patch);
  },

  onPickerField: function (e) {
    const key = e.currentTarget.dataset.key;
    const list = key === 'event_type' ? EVENT_TYPES : PRIVACY_OPTIONS;
    const idx = Number(e.detail.value || 0);
    const patch = {};
    patch['form.' + key] = (list[idx] && list[idx].value) || list[0].value;
    this.setData(patch);
  },

  onSubmit: function () {
    const that = this;
    const form = this.data.form;
    if (!form.title) { wx.showToast({ title: '请填写事件标题', icon: 'none' }); return; }
    if (!/^\d{4}-\d{2}-\d{2}$/.test(form.event_date)) { wx.showToast({ title: '日期格式应为 2000-01-31', icon: 'none' }); return; }
    const payload = {
      title: form.title,
      event_date: form.event_date,
      location: form.location,
      event_type: form.event_type,
      privacy: form.privacy,
      description: form.description,
      source_type: form.source_type || 'user_input',
    };
    this.setData({ submitting: true });
    const req = this.data.editing
      ? api.updateEvent(this.data.editing, payload)
      : api.createEvent(this.data.familyId, payload);
    req.then(function () {
      that.setData({ submitting: false, showForm: false, editing: null });
      wx.showToast({ title: that.data.editing ? '已更新' : '已新增', icon: 'success' });
      that.load();
    }).catch(function (err) {
      that.setData({ submitting: false });
      wx.showToast({ title: (err && err.message) || '保存失败', icon: 'none' });
    });
  },

  onDelete: function (e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    wx.showModal({
      title: '归档该事件',
      content: '归档后该事件不再显示在时间轴，可由 Web 端恢复。',
      success: function (r) {
        if (!r.confirm) return;
        api.deleteEvent(id).then(function () {
          wx.showToast({ title: '已归档', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '归档失败', icon: 'none' });
        });
      },
    });
  },
});
