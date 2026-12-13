/**
 * 家族展馆：GET /families/{id}/exhibitions
 * 运营：编辑信息（标题/简介/隐私）、添加/编辑/移除展品、新增章节、发布/下线。
 * 发布前服务端会逐项复核展品可见性，确保访客可见。
 */
const api = require('../../utils/api');

const STATUS_LABELS = { draft: '草稿', published: '已发布', offline: '已下线', review: '待审' };
const PRIVACY_LABELS = { private: '私密', family: '家族可见', public: '公开' };
const PRIVACY_OPTIONS = [
  { value: 'family', label: '家族可见' },
  { value: 'public', label: '公开' },
  { value: 'private', label: '私密' },
];
const ITEM_TYPES = [
  { value: 'archive', label: '档案' },
  { value: 'person', label: '人物' },
  { value: 'event', label: '家族事件' },
  { value: 'life_event', label: '生平事件' },
];

function text(value) {
  return value === undefined || value === null ? '' : String(value);
}

Page({
  data: {
    familyId: 0,
    familyName: '',
    exhibitions: [],
    loading: true,
    busyId: 0,
    // 详情/编辑态
    detail: null,
    detailItems: [],
    detailChapters: [],
    editForm: { title: '', description: '', privacy: 'family' },
    privacyOptions: PRIVACY_OPTIONS,
    privacyIndex: 0,
    itemTypes: ITEM_TYPES,
    itemForm: { item_type: 'archive', item_id: '', caption: '', sort_order: 0 },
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
    Promise.all([api.listExhibitions(this.data.familyId), api.getFamily(this.data.familyId)]).then(function (res) {
      const items = ((res[0] && res[0].items) || []).map(function (x) {
        const row = x || {};
        const status = text(row.status) || 'draft';
        return {
          id: row.id,
          title: text(row.title) || '未命名展馆',
          description: text(row.description),
          theme: text(row.theme),
          status: status,
          statusLabel: STATUS_LABELS[status] || status,
          privacy: row.privacy,
          privacyLabel: PRIVACY_LABELS[row.privacy] || text(row.privacy) || '家族可见',
          canPublish: status === 'draft' || status === 'offline',
          canOffline: status === 'published',
        };
      });
      that.setData({
        exhibitions: items,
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

  /* ------------------------------ 发布 / 下线 ------------------------------ */

  onPublish: function (e) {
    const that = this;
    const id = e.currentTarget.dataset.id;
    if (!id || this.data.busyId) {
      return;
    }
    wx.showModal({
      title: '发布展馆',
      content: '发布后将按展馆的可见范围对外开放，确认发布吗？',
      confirmText: '发布',
      success: function (res) {
        if (!res.confirm) {
          return;
        }
        that.setData({ busyId: id });
        api.publishExhibition(id).then(function () {
          wx.showToast({ title: '展馆已发布', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '发布失败', icon: 'none' });
        }).then(function () {
          that.setData({ busyId: 0 });
        });
      },
    });
  },

  onOffline: function (e) {
    const that = this;
    const id = e.currentTarget.dataset.id;
    if (!id || this.data.busyId) {
      return;
    }
    wx.showModal({
      title: '下线展馆',
      content: '下线后访客将无法访问，确认下线吗？',
      confirmText: '下线',
      success: function (res) {
        if (!res.confirm) {
          return;
        }
        that.setData({ busyId: id });
        api.offlineExhibition(id).then(function () {
          wx.showToast({ title: '展馆已下线', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '下线失败', icon: 'none' });
        }).then(function () {
          that.setData({ busyId: 0 });
        });
      },
    });
  },

  /* ------------------------------ 详情 / 编辑 ------------------------------ */

  onOpen: function (e) {
    const that = this;
    const id = e.currentTarget.dataset.id;
    if (!id) {
      return;
    }
    api.getExhibition(id).then(function (res) {
      const ex = (res && res.exhibition) || {};
      const privacyIndex = Math.max(0, PRIVACY_OPTIONS.findIndex(function (o) { return o.value === ex.privacy; }));
      that.setData({
        detail: ex,
        detailItems: (res && res.items) || [],
        detailChapters: (res && res.chapters) || [],
        editForm: { title: text(ex.title), description: text(ex.description), privacy: ex.privacy || 'family' },
        privacyIndex: privacyIndex,
      });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' });
    });
  },

  onCloseDetail: function () {
    this.setData({ detail: null, detailItems: [], detailChapters: [] });
  },

  onEditField: function (e) {
    const field = e.currentTarget.dataset.field;
    const patch = {};
    patch['editForm.' + field] = e.detail.value;
    this.setData(patch);
  },

  onPickPrivacy: function (e) {
    const index = Number(e.detail.value);
    const option = PRIVACY_OPTIONS[index] || PRIVACY_OPTIONS[0];
    this.setData({ privacyIndex: index, 'editForm.privacy': option.value });
  },

  onSaveExhibition: function () {
    const that = this;
    const detail = this.data.detail;
    if (!detail || !detail.id) {
      return;
    }
    const form = this.data.editForm;
    if (!text(form.title).trim()) {
      wx.showToast({ title: '请填写展馆标题', icon: 'none' });
      return;
    }
    api.updateExhibition(detail.id, {
      title: text(form.title).trim(),
      description: text(form.description).trim(),
      privacy: form.privacy,
    }).then(function () {
      wx.showToast({ title: '已保存', icon: 'success' });
      that.onOpen({ currentTarget: { dataset: { id: detail.id } } });
      that.load();
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '保存失败', icon: 'none' });
    });
  },

  /* ------------------------------ 展品 ------------------------------ */

  onPickItemType: function (e) {
    const index = Number(e.detail.value);
    const option = ITEM_TYPES[index] || ITEM_TYPES[0];
    this.setData({ 'itemForm.item_type': option.value });
  },

  onItemField: function (e) {
    const field = e.currentTarget.dataset.field;
    const patch = {};
    patch['itemForm.' + field] = e.detail.value;
    this.setData(patch);
  },

  onAddItem: function () {
    const that = this;
    const detail = this.data.detail;
    if (!detail || !detail.id) {
      return;
    }
    const form = this.data.itemForm;
    const itemId = Number(text(form.item_id).trim());
    if (!itemId) {
      wx.showToast({ title: '请填写内容编号', icon: 'none' });
      return;
    }
    api.addExhibitionItem(detail.id, {
      item_type: form.item_type,
      item_id: itemId,
      caption: text(form.caption).trim(),
      sort_order: Number(form.sort_order) || 0,
    }).then(function () {
      wx.showToast({ title: '展品已添加', icon: 'success' });
      that.setData({ itemForm: { item_type: 'archive', item_id: '', caption: '', sort_order: 0 } });
      that.onOpen({ currentTarget: { dataset: { id: detail.id } } });
    }).catch(function (err) {
      wx.showToast({ title: (err && err.message) || '添加失败', icon: 'none' });
    });
  },

  onRemoveItem: function (e) {
    const that = this;
    const itemId = e.currentTarget.dataset.itemId;
    const detail = this.data.detail;
    if (!itemId || !detail) {
      return;
    }
    wx.showModal({
      title: '移除展品',
      content: '仅从展馆移除，不影响原始档案或人物。确认移除吗？',
      confirmText: '移除',
      success: function (res) {
        if (!res.confirm) {
          return;
        }
        api.removeExhibitionItem(itemId).then(function () {
          wx.showToast({ title: '已移除', icon: 'success' });
          that.onOpen({ currentTarget: { dataset: { id: detail.id } } });
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '移除失败', icon: 'none' });
        });
      },
    });
  },

  /* ------------------------------ 章节 ------------------------------ */

  onAddChapter: function () {
    const that = this;
    const detail = this.data.detail;
    if (!detail || !detail.id) {
      return;
    }
    wx.showModal({
      title: '新增章节',
      editable: true,
      placeholderText: '章节标题',
      success: function (res) {
        if (!res.confirm) {
          return;
        }
        const title = text(res.content).trim();
        if (!title) {
          wx.showToast({ title: '请填写章节标题', icon: 'none' });
          return;
        }
        api.addExhibitionChapter(detail.id, { title: title }).then(function () {
          wx.showToast({ title: '章节已添加', icon: 'success' });
          that.onOpen({ currentTarget: { dataset: { id: detail.id } } });
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '添加失败', icon: 'none' });
        });
      },
    });
  },
});
