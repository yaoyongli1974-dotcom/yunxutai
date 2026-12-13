/**
 * 纪念文章管理（v3.0 Batch A）
 *
 * - 列表 GET /manage/memorials/{id}/articles
 * - 增 POST /manage/memorials/{id}/articles（action: draft|publish）
 * - 改 POST /manage/memorials/{id}/articles/{articleId}/edit
 * - 删 POST /manage/memorials/{id}/articles/{articleId}/delete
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
    articles: [],
    loading: true,
    showForm: false,
    editingId: '',
    form: { title: '', author_name: '', content: '' },
    errors: {},
    submitting: false,
  },

  onLoad: function (options) {
    const id = options && options.id ? String(options.id) : '';
    const title = options && options.title ? String(options.title) : '';
    this.setData({ id: id, memorialTitle: title });
    if (!id) {
      this.setData({ loading: false, errors: { _: '缺少纪念馆参数' } });
      return;
    }
    this.load();
  },

  load: function () {
    const that = this;
    if (!auth.isLoggedIn()) {
      wx.navigateTo({ url: '/pages/login/login' });
      return;
    }
    this.setData({ loading: true });
    api.listManagedArticles(this.data.id)
      .then(function (res) {
        that.setData({ loading: false, articles: (res && res.items) || [], errors: {} });
      })
      .catch(function (err) {
        that.setData({ loading: false, errors: { _: (err && err.message) || '加载失败' } });
      });
  },

  openCreate: function () {
    this.setData({ showForm: true, editingId: '', form: { title: '', author_name: '', content: '' }, errors: {} });
  },

  openEdit: function (e) {
    const id = e.currentTarget.dataset.id;
    const item = this.data.articles.filter(function (a) { return String(a.id) === String(id); })[0];
    if (!item) {
      return;
    }
    this.setData({
      showForm: true,
      editingId: String(item.id),
      form: { title: item.title || '', author_name: item.author_name || '', content: item.content || '' },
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

  validate: function () {
    const form = this.data.form;
    const errors = {};
    if (!String(form.title || '').trim()) {
      errors.title = '请填写文章标题';
    }
    if (String(form.content || '').trim().length < 20) {
      errors.content = '正文至少 20 字';
    }
    this.setData({ errors: errors });
    return Object.keys(errors).length === 0;
  },

  onSubmit: function (e) {
    const that = this;
    if (this.data.submitting) {
      return;
    }
    const action = e && e.currentTarget && e.currentTarget.dataset && e.currentTarget.dataset.action;
    const publish = action === 'publish';
    if (!this.validate()) {
      toast('请检查必填项');
      return;
    }
    const form = this.data.form;
    const payload = {
      title: String(form.title).trim(),
      author_name: String(form.author_name || '').trim(),
      content: String(form.content).trim(),
      action: publish ? 'publish' : 'draft',
    };
    const isEdit = !!this.data.editingId;
    const req = isEdit
      ? api.updateArticle(this.data.id, this.data.editingId, payload)
      : api.createArticle(this.data.id, payload);
    this.setData({ submitting: true });
    req
      .then(function () {
        that.setData({ submitting: false, showForm: false, editingId: '' });
        toast(publish ? '已发布' : '草稿已保存');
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
      title: '删除文章',
      content: '确定删除这篇文章吗？',
      success: function (res) {
        if (res.confirm) {
          api.deleteArticle(that.data.id, id)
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
