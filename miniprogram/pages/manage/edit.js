/**
 * 编辑纪念馆资料（v3.0 Batch A）
 *
 * - 从详情页/列表传入 id、name。
 * - 读取 GET /manage/memorials（我管理的馆）取回当前资料，再编辑。
 * - POST /manage/memorials/{id}/edit 保存；422 逐字段展示。
 */
const api = require('../../utils/api');
const auth = require('../../utils/auth');

const GENDERS = [
  { value: 'unknown', label: '不详' },
  { value: 'male', label: '男' },
  { value: 'female', label: '女' },
];

function toast(title) {
  wx.showToast({ title: title, icon: 'none', duration: 2500 });
}

Page({
  data: {
    id: '',
    memorialTitle: '',
    genders: GENDERS,
    genderIndex: 0,
    form: {
      full_name: '',
      gender: 'unknown',
      title: '',
      summary: '',
      birth_date: '',
      death_date: '',
      birth_place: '',
      death_place: '',
      bio: '',
      slug: '',
    },
    showMore: false,
    errors: {},
    submitting: false,
    birthMax: '',
    loading: true,
  },

  onLoad: function (options) {
    const id = options && options.id ? String(options.id) : '';
    this.setData({ id: id, birthMax: new Date().toISOString().slice(0, 10) });
    if (id) {
      this.loadMemorial(id);
    } else {
      this.setData({ loading: false, errors: { _: '缺少纪念馆参数' } });
    }
  },

  loadMemorial: function (id) {
    const that = this;
    if (!auth.isLoggedIn()) {
      wx.navigateTo({ url: '/pages/login/login' });
      return;
    }
    api.listManagedMemorials()
      .then(function (res) {
        const items = (res && res.items) || [];
        const row = items.filter(function (r) { return String(r.id) === String(id); })[0];
        if (!row) {
          that.setData({ loading: false, errors: { _: '没有找到该纪念馆或你没有编辑权限' } });
          return;
        }
        const slug = row.slug || '';
        if (!slug) {
          that.setData({ loading: false, errors: { _: '纪念馆参数不完整' } });
          return;
        }
        // 用公开详情接口取完整档案（含出生地/安葬地/生平），馆主可读自己的私有馆。
        api.getMemorial(slug)
          .then(function (detail) {
            const summary = (detail && detail.summary) || {};
            const profile = (detail && detail.profile) || {};
            const gender = profile.gender || summary.gender || 'unknown';
            const genderIndex = Math.max(0, GENDERS.map(function (g) { return g.value; }).indexOf(gender));
            that.setData({
              loading: false,
              memorialTitle: summary.title || summary.name || row.title || '',
              genderIndex: genderIndex < 0 ? 0 : genderIndex,
              form: {
                full_name: profile.full_name || summary.full_name || row.full_name || row.name || '',
                gender: gender,
                title: summary.title || '',
                summary: summary.summary || row.summary || '',
                birth_date: profile.birth_date || summary.birth_date || '',
                death_date: profile.death_date || summary.death_date || '',
                birth_place: profile.birth_place || '',
                death_place: profile.death_place || '',
                bio: profile.bio || '',
                slug: summary.slug || slug,
              },
            });
          })
          .catch(function () {
            that.setData({ loading: false, errors: { _: '加载纪念馆失败，请稍后重试' } });
          });
      })
      .catch(function () {
        that.setData({ loading: false, errors: { _: '加载纪念馆失败，请稍后重试' } });
      });
  },

  onInput: function (e) {
    const field = e.currentTarget.dataset.field;
    if (!field) {
      return;
    }
    const patch = {};
    patch['form.' + field] = e.detail.value;
    patch['errors.' + field] = '';
    this.setData(patch);
  },

  onGenderChange: function (e) {
    const index = Number(e.detail.value);
    const gender = GENDERS[index] || GENDERS[0];
    this.setData({ genderIndex: index, 'form.gender': gender.value, 'errors.gender': '' });
  },

  onBirthChange: function (e) {
    this.setData({ 'form.birth_date': e.detail.value, 'errors.birth_date': '' });
  },

  onDeathChange: function (e) {
    this.setData({ 'form.death_date': e.detail.value, 'errors.death_date': '' });
  },

  onToggleMore: function () {
    this.setData({ showMore: !this.data.showMore });
  },

  validate: function () {
    const form = this.data.form;
    const errors = {};
    if (!String(form.full_name || '').trim()) {
      errors.full_name = '请填写逝者姓名';
    }
    if (form.birth_date && form.death_date && form.death_date < form.birth_date) {
      errors.death_date = '逝世日期不能早于出生日期';
    }
    this.setData({ errors: errors });
    return Object.keys(errors).length === 0;
  },

  onSubmit: function () {
    const that = this;
    if (this.data.submitting) {
      return;
    }
    if (!this.data.id) {
      return;
    }
    if (!this.validate()) {
      toast('请检查必填项');
      return;
    }
    const form = this.data.form;
    const payload = {
      full_name: String(form.full_name).trim(),
      gender: form.gender || 'unknown',
      title: String(form.title || '').trim(),
      summary: String(form.summary || '').trim(),
      birth_date: form.birth_date || '',
      death_date: form.death_date || '',
      birth_place: String(form.birth_place || '').trim(),
      death_place: String(form.death_place || '').trim(),
      bio: String(form.bio || '').trim(),
      slug: String(form.slug || '').trim(),
      visibility: 'private',
    };

    this.setData({ submitting: true });
    api.updateMemorial(this.data.id, payload)
      .then(function () {
        that.setData({ submitting: false });
        wx.showToast({ title: '资料已保存', icon: 'success', duration: 1500 });
        setTimeout(function () { wx.navigateBack(); }, 1200);
      })
      .catch(function (err) {
        that.setData({ submitting: false });
        if (err && err.code === 'validation_failed' && err.fields) {
          that.setData({ errors: err.fields });
          toast('请检查表单内容');
          return;
        }
        toast((err && err.message) || '保存失败，请稍后重试');
      });
  },
});
