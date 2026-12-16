/**
 * 家族人物列表：GET /families/{id}/persons、POST /families/{id}/persons、GET /persons/{id}。
 * createPerson 字段与 FamilyV2Controller::personData 一致：
 * name / gender / birth_date / death_date / birth_place / death_place / biography / privacy。
 * 服务端要求活人资料保持私密，因此隐私默认 private。
 */
const api = require('../../utils/api');

const GENDERS = ['unknown', 'male', 'female', 'other'];
const GENDER_LABELS = { unknown: '未知', male: '男', female: '女', other: '其他' };
const PRIVACIES = ['private', 'family', 'public'];
const PRIVACY_LABELS = { private: '私密', family: '家族可见', public: '公开' };

function text(value) {
  return value === undefined || value === null ? '' : String(value);
}

Page({
  data: {
    familyId: 0,
    familyName: '',
    persons: [],
    loading: true,
    showForm: false,
    name: '',
    genderIndex: 0,
    genderLabels: ['未知', '男', '女', '其他'],
    birthDate: '',
    deathDate: '',
    birthPlace: '',
    deathPlace: '',
    biography: '',
    privacyIndex: 0,
    privacyLabels: ['私密', '家族可见', '公开'],
    detail: null,
    editing: false,
    editForm: {},
    deletedPersons: [],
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
    const that = this;
    if (!this.data.familyId) {
      wx.stopPullDownRefresh();
      return;
    }
    this.load(function () { wx.stopPullDownRefresh(); });
  },

  load: function (done) {
    const that = this;
    Promise.all([
      api.listPersons(this.data.familyId),
      api.getFamily(this.data.familyId),
      api.listDeletedPersons(this.data.familyId),
    ]).then(function (res) {
      const items = ((res[0] && res[0].items) || []).map(function (p) {
        const row = p || {};
        return Object.assign({}, row, {
          genderLabel: GENDER_LABELS[row.gender] || '未知',
          privacyLabel: PRIVACY_LABELS[row.privacy] || '私密',
        });
      });
      that.setData({
        persons: items,
        familyName: (res[1] && res[1].family && res[1].family.name) || '',
        deletedPersons: ((res[2] && res[2].items) || []),
        loading: false,
      });
      if (done) done();
    }).catch(function (err) {
      that.setData({ loading: false });
      wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' });
      if (done) done();
    });
  },

  toggleForm: function () { this.setData({ showForm: !this.data.showForm }); },
  onName: function (e) { this.setData({ name: e.detail.value }); },
  onGender: function (e) { this.setData({ genderIndex: Number(e.detail.value) }); },
  onBirthDate: function (e) { this.setData({ birthDate: e.detail.value }); },
  onDeathDate: function (e) { this.setData({ deathDate: e.detail.value }); },
  onBirthPlace: function (e) { this.setData({ birthPlace: e.detail.value }); },
  onDeathPlace: function (e) { this.setData({ deathPlace: e.detail.value }); },
  onBiography: function (e) { this.setData({ biography: e.detail.value }); },
  onPrivacy: function (e) { this.setData({ privacyIndex: Number(e.detail.value) }); },
  onOpen: function (e) {
    const that = this;
    const id = e.currentTarget.dataset.id;
    api.getPerson(id).then(function (res) {
      const p = (res && res.person) || {};
      const detail = {
          id: p.id || id,
          name: text(p.name),
          genderLabel: GENDER_LABELS[p.gender] || '未知',
          birthDate: text(p.birth_date),
          deathDate: text(p.death_date),
          birthPlace: text(p.birth_place),
          deathPlace: text(p.death_place),
          biography: text(p.biography),
          privacyLabel: PRIVACY_LABELS[p.privacy] || '私密',
          verificationLabel: p.verification_status === 'verified' ? '已核验' : '待核验',
          linkedFamilies: (res && res.linked_families) || [],
          relations: (res && res.relations) || [],
          oralSessions: (res && res.oral_sessions) || [],
          facts: (res && res.facts) || [],
          disputes: (res && res.disputes) || [],
        };
      that.setData({
        detail: detail,
        editForm: {
          name: text(p.name),
          birthDate: text(p.birth_date),
          deathDate: text(p.death_date),
          birthPlace: text(p.birth_place),
          deathPlace: text(p.death_place),
          biography: text(p.biography),
          privacyIndex: Math.max(0, PRIVACIES.indexOf(p.privacy)),
        },
      });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' });
    });
  },
  onCloseDetail: function () { this.setData({ detail: null }); },

  onCreate: function () {
    const that = this;
    const name = String(this.data.name || '').trim();
    if (!name) {
      wx.showToast({ title: '请填写姓名', icon: 'none' });
      return;
    }
    api.createPerson(this.data.familyId, {
      name: name,
      gender: GENDERS[this.data.genderIndex],
      birth_date: this.data.birthDate,
      death_date: this.data.deathDate,
      birth_place: this.data.birthPlace,
      death_place: this.data.deathPlace,
      biography: this.data.biography,
      privacy: PRIVACIES[this.data.privacyIndex],
    }).then(function () {
      that.setData({
        showForm: false, name: '', birthDate: '', deathDate: '',
        birthPlace: '', deathPlace: '', biography: '', privacyIndex: 0,
      });
      wx.showToast({ title: '已创建', icon: 'success' });
      that.load();
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '创建失败', icon: 'none' });
    });
  },

  /* ---- 编辑人物 ---- */
  toggleEdit: function () { this.setData({ editing: !this.data.editing }); },
  onEditName: function (e) { this.setData({ 'editForm.name': e.detail.value }); },
  onEditBirthDate: function (e) { this.setData({ 'editForm.birthDate': e.detail.value }); },
  onEditDeathDate: function (e) { this.setData({ 'editForm.deathDate': e.detail.value }); },
  onEditBirthPlace: function (e) { this.setData({ 'editForm.birthPlace': e.detail.value }); },
  onEditDeathPlace: function (e) { this.setData({ 'editForm.deathPlace': e.detail.value }); },
  onEditBiography: function (e) { this.setData({ 'editForm.biography': e.detail.value }); },
  onEditPrivacy: function (e) { this.setData({ 'editForm.privacyIndex': Number(e.detail.value) }); },
  onSaveEdit: function () {
    const that = this;
    const id = this.data.detail.id;
    const f = this.data.editForm || {};
    api.updatePerson(id, {
      name: String(f.name || '').trim(),
      birth_date: f.birthDate || '',
      death_date: f.deathDate || '',
      birth_place: f.birthPlace || '',
      death_place: f.deathPlace || '',
      biography: f.biography || '',
      privacy: PRIVACIES[f.privacyIndex] || 'private',
    }).then(function () {
      that.setData({ editing: false });
      wx.showToast({ title: '已保存', icon: 'success' });
      that.load();
      that.onOpen({ currentTarget: { dataset: { id: id } } });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '保存失败', icon: 'none' });
    });
  },

  /* ---- 删除 / 恢复 / 转移 ---- */
  onDeletePerson: function () {
    const that = this;
    const id = this.data.detail.id;
    wx.showModal({
      title: '确认删除',
      content: '将软删除该人物，恢复需有编辑权限。确定？',
      success: function (r) {
        if (!r.confirm) { return; }
        api.deletePerson(id).then(function () {
          that.setData({ detail: null });
          wx.showToast({ title: '已删除', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '删除失败', icon: 'none' });
        });
      },
    });
  },
  onRestorePerson: function () {
    const that = this;
    const id = this.data.detail.id;
    api.restorePerson(id).then(function () {
      wx.showToast({ title: '已恢复', icon: 'success' });
      that.load();
      that.onOpen({ currentTarget: { dataset: { id: id } } });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '恢复失败', icon: 'none' });
    });
  },
  onTransferPerson: function () {
    const that = this;
    const id = this.data.detail.id;
    api.listFamilies().then(function (res) {
      const families = ((res && res.items) || []).filter(function (fam) {
        return fam.id !== that.data.familyId;
      });
      const names = families.map(function (fam) { return fam.name; });
      if (!names.length) {
        wx.showToast({ title: '没有其他家族可转移', icon: 'none' });
        return;
      }
      wx.showActionSheet({
        itemList: names,
        success: function (r) {
          const target = families[r.tapIndex];
          if (!target) { return; }
          api.transferPerson(id, target.id).then(function () {
            wx.showToast({ title: '已转移', icon: 'success' });
            that.setData({ detail: null });
            that.load();
          }).catch(function (err) {
            wx.showToast({ title: (err && err.message) || '转移失败', icon: 'none' });
          });
        },
      });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '加载家族失败', icon: 'none' });
    });
  },

  /* ---- 合并 ---- */
  onMergePerson: function () {
    const that = this;
    const id = this.data.detail.id;
    api.listPersons(this.data.familyId).then(function (res) {
      const others = ((res && res.items) || []).filter(function (p) { return p.id !== id; });
      if (!others.length) {
        wx.showToast({ title: '没有可合并的人物', icon: 'none' });
        return;
      }
      const names = others.map(function (p) { return p.name || ('人物 ' + p.id); });
      wx.showActionSheet({
        itemList: names,
        success: function (r) {
          const dup = others[r.tapIndex];
          if (!dup) { return; }
          api.mergePersons(that.data.familyId, id, dup.id).then(function () {
            wx.showToast({ title: '已合并', icon: 'success' });
            that.setData({ detail: null });
            that.load();
          }).catch(function (err) {
            wx.showToast({ title: (err && err.message) || '合并失败', icon: 'none' });
          });
        },
      });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '加载人物失败', icon: 'none' });
    });
  },
});
