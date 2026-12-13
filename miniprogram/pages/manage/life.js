/**
 * 生平事件管理（v3.0 Batch A）
 *
 * - 传入纪念馆 id。
 * - 列表 GET /manage/memorials/{id}/life
 * - 增 POST /manage/memorials/{id}/life-events
 * - 改 POST /manage/memorials/{id}/life-events/{eventId}/edit
 * - 删 POST /manage/memorials/{id}/life-events/{eventId}/delete
 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

function toast(title) {
  wx.showToast({ title: title, icon: 'none', duration: 2500 });
}

Page({
  data: {
    id: '',
    memorialTitle: '',
    events: [],
    loading: true,
    showForm: false,
    editingId: '',
    form: { event_date: '', year_label: '', title: '', description: '', location: '', sort_order: '0' },
    errors: {},
    submitting: false,
    birthMax: '',
  },

  onLoad: function (options) {
    const id = options && options.id ? String(options.id) : '';
    const title = options && options.title ? String(options.title) : '';
    this.setData({ id: id, memorialTitle: title, birthMax: new Date().toISOString().slice(0, 10) });
    if (!id) {
      this.setData({ loading: false, errors: { _: '缺少纪念馆参数' } });
      return;
    }
    this.load();
  },

  onShow: function () {
    if (this.data.id && !this.data.loading) {
      this.load();
    }
  },

  load: function () {
    const that = this;
    if (!auth.isLoggedIn()) {
      wx.navigateTo({ url: '/pages/login/login' });
      return;
    }
    if (!this.data.id) {
      return;
    }
    this.setData({ loading: true });
    api.listLifeEvents(this.data.id)
      .then(function (res) {
        const items = (res && res.items) || [];
        that.setData({ loading: false, events: items, errors: {} });
      })
      .catch(function (err) {
        that.setData({ loading: false, errors: { _: (err && err.message) || '加载失败' } });
      });
  },

  openCreate: function () {
    this.setData({
      showForm: true,
      editingId: '',
      form: { event_date: '', year_label: '', title: '', description: '', location: '', sort_order: '0' },
      errors: {},
    });
  },

  openEdit: function (e) {
    const id = e.currentTarget.dataset.id;
    const item = this.data.events.filter(function (ev) { return String(ev.id) === String(id); })[0];
    if (!item) {
      return;
    }
    this.setData({
      showForm: true,
      editingId: String(item.id),
      form: {
        event_date: item.event_date || '',
        year_label: item.year_label || '',
        title: item.title || '',
        description: item.description || '',
        location: item.location || '',
        sort_order: String(item.sort_order || '0'),
      },
      errors: {},
    });
  },

  closeForm: function () {
    this.setData({ showForm: false, editingId: '', errors: {} });
  },

  onInput: function (e) {
    const field = e.currentTarget.dataset.field;
    const patch = {};
    patch['form.' + field] = e.detail.value;
    patch['errors.' + field] = '';
    this.setData(patch);
  },

  onDate: function (e) {
    this.setData({ 'form.event_date': e.detail.value, 'errors.event_date': '' });
  },

  validate: function () {
    const form = this.data.form;
    const errors = {};
    if (!String(form.title || '').trim()) {
      errors.title = '请填写事件标题';
    }
    this.setData({ errors: errors });
    return Object.keys(errors).length === 0;
  },

  onSubmit: function () {
    const that = this;
    if (this.data.submitting) {
      return;
    }
    if (!this.validate()) {
      toast('请检查必填项');
      return;
    }
    const form = this.data.form;
    const payload = {
      event_date: form.event_date || '',
      year_label: form.year_label || '',
      title: String(form.title).trim(),
      description: form.description || '',
      location: form.location || '',
      sort_order: form.sort_order || '0',
    };
    const isEdit = !!this.data.editingId;
    const req = isEdit
      ? api.updateLifeEvent(this.data.id, this.data.editingId, payload)
      : api.createLifeEvent(this.data.id, payload);
    this.setData({ submitting: true });
    req
      .then(function () {
        that.setData({ submitting: false, showForm: false, editingId: '' });
        toast(isEdit ? '已更新' : '已添加');
        that.load();
      })
      .catch(function (err) {
        that.setData({ submitting: false });
        if (err && err.code === 'validation_failed' && err.fields) {
          that.setData({ errors: err.fields });
          toast('请检查表单内容');
          return;
        }
        toast((err && err.message) || '保存失败');
      });
  },

  onDelete: function (e) {
    const that = this;
    const id = e.currentTarget.dataset.id;
    wx.showModal({
      title: '删除生平事件',
      content: '确定删除这条生平事件吗？',
      success: function (res) {
        if (res.confirm) {
          api.deleteLifeEvent(that.data.id, id)
            .then(function () {
              toast('已删除');
              that.load();
            })
            .catch(function (err) {
              toast((err && err.message) || '删除失败');
            });
        }
      },
    });
  },
});
