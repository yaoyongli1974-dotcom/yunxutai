/**
 * 家族谱系：GET /families/{id}/genealogy。
 * 服务端返回 { persons, relations, truncated }，只含当前用户可见的节点与已确认关系。
 * 这里用「成员 + 关系」两张可读列表呈现，不绘制 SVG。
 */
const api = require('../../utils/api');

const RELATION_LABELS = {
  parent: '父母',
  child: '子女',
  spouse: '配偶',
  sibling: '兄弟姐妹',
  adoptive_parent: '养父母',
  adoptive_child: '养子女',
  step_parent: '继父母',
  step_child: '继子女',
  other: '其他亲属',
};

function text(value) {
  return value === undefined || value === null ? '' : String(value);
}

Page({
  data: {
    familyId: 0,
    familyName: '',
    persons: [],
    relations: [],
    branches: [],
    truncated: false,
    loading: true,
    canEdit: false,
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
    Promise.all([api.getGenealogy(this.data.familyId), api.getFamily(this.data.familyId), api.listBranches(this.data.familyId)]).then(function (res) {
      const tree = res[0] || {};
      const family = (res[1] && res[1].family) || {};
      const persons = ((tree.persons) || []).map(function (p) {
        const row = p || {};
        return {
          id: row.id,
          name: text(row.name) || '未命名',
          dates: (text(row.birth_date) || '?') + ' — ' + (text(row.death_date) || '?'),
        };
      });
      const byId = {};
      persons.forEach(function (p) { byId[String(p.id)] = p.name; });
      const relations = ((tree.relations) || []).map(function (r) {
        const row = r || {};
        const a = byId[String(row.person_a_id)] || text(row.person_a_name) || '人物 ' + text(row.person_a_id);
        const b = byId[String(row.person_b_id)] || text(row.person_b_name) || '人物 ' + text(row.person_b_id);
        return {
          id: row.id,
          label: a + ' — ' + b,
          typeLabel: RELATION_LABELS[row.relationship_type] || text(row.relationship_type) || '亲属',
          note: text(row.note),
        };
      });
      const branches = ((res[2] && res[2].items) || []).map(function (b) {
        const row = b || {};
        return {
          id: row.id,
          name: text(row.name) || '未命名',
          parentName: text(row.parent_branch_name) || (row.parent_branch_id ? '支系 ' + text(row.parent_branch_id) : ''),
        };
      });
      that.setData({
        persons: persons,
        relations: relations,
        branches: branches,
        truncated: tree.truncated === true,
        familyName: family.name || '',
        canEdit: (res[2] && res[2].can_edit) === true,
        loading: false,
      });
      if (done) done();
    }).catch(function (err) {
      that.setData({ loading: false });
      wx.showToast({ title: (err && err.message) || '加载失败', icon: 'none' });
      if (done) done();
    });
  },

  onPersons: function () {
    wx.navigateTo({ url: '/pages/persons/list?id=' + this.data.familyId });
  },

  /* ------------------------------ 支系维护 ------------------------------ */

  onCreateBranch: function () {
    const that = this;
    wx.showModal({
      title: '新增支系',
      editable: true,
      placeholderText: '支系名称',
      success: function (res) {
        if (!res.confirm) return;
        const name = String(res.content || '').trim();
        if (!name) { wx.showToast({ title: '请填写支系名称', icon: 'none' }); return; }
        api.createBranch(that.data.familyId, { name: name }).then(function () {
          wx.showToast({ title: '已创建', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '创建失败', icon: 'none' });
        });
      },
    });
  },

  onRenameBranch: function (e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    const cur = e.currentTarget.dataset.name || '';
    if (!id) return;
    wx.showModal({
      title: '重命名支系',
      editable: true,
      content: cur,
      success: function (res) {
        if (!res.confirm) return;
        const name = String(res.content || '').trim();
        if (!name) { wx.showToast({ title: '名称不能为空', icon: 'none' }); return; }
        api.updateBranch(that.data.familyId, id, { name: name }).then(function () {
          wx.showToast({ title: '已保存', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '保存失败', icon: 'none' });
        });
      },
    });
  },

  onDeleteBranch: function (e) {
    const that = this;
    const id = Number(e.currentTarget.dataset.id || 0);
    if (!id) return;
    wx.showModal({
      title: '删除支系',
      content: '删除支系不会删除家族人物，但会移除该支系下人物的所属关系。确定删除？',
      confirmColor: '#c0392b',
      success: function (res) {
        if (!res.confirm) return;
        api.deleteBranch(that.data.familyId, id).then(function () {
          wx.showToast({ title: '已删除', icon: 'success' });
          that.load();
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '删除失败', icon: 'none' });
        });
      },
    });
  },

  onAssignBranch: function (e) {
    const that = this;
    const branchId = Number(e.currentTarget.dataset.branchId || 0);
    if (!branchId) return;
    if (!this.data.persons.length) { wx.showToast({ title: '暂无家族人物', icon: 'none' }); return; }
    const persons = this.data.persons.map(function (p) { return { name: p.name, id: p.id }; });
    wx.showActionSheet({
      itemList: persons.map(function (p) { return p.name; }),
      success: function (res) {
        const target = persons[res.tapIndex];
        if (!target) return;
        api.assignBranch(that.data.familyId, target.id, branchId).then(function () {
          wx.showToast({ title: '已分配', icon: 'success' });
        }).catch(function (err) {
          wx.showToast({ title: (err && err.message) || '分配失败', icon: 'none' });
        });
      },
    });
  },
});
