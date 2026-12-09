var api = require('../../utils/api');

Page({
  data: {
    familyId: 0,
    tab: 'search',
    q: '',
    searchTotal: 0,
    searchItems: [],
    kinshipList: [],
    capsules: [],
    heirlooms: [],
  },
  onLoad: function (options) {
    var id = parseInt(options.id || options.familyId || '0', 10);
    this.setData({ familyId: id });
    if (id > 0) {
      this.runSearch();
    }
  },
  switchTab: function (e) {
    var next = e.currentTarget.dataset.tab;
    this.setData({ tab: next });
    if (next === 'kinship') this.loadKinship();
    if (next === 'capsules') this.loadCapsules();
    if (next === 'heirlooms') this.loadHeirlooms();
  },
  onQueryInput: function (e) { this.setData({ q: e.detail.value }); },
  runSearch: function () {
    var self = this;
    api.searchFamily(this.data.familyId, { q: this.data.q }).then(function (res) {
      var d = (res && res.data) || res || {};
      var flat = [];
      (d.persons || []).forEach(function (p) { flat.push({ kind: '人物', title: p.name, sub: p.birth_place || '' }); });
      (d.archives || []).forEach(function (a) { flat.push({ kind: '档案', title: a.title, sub: a.event_date || '' }); });
      (d.events || []).forEach(function (ev) { flat.push({ kind: '大事', title: ev.title, sub: ev.event_date || '' }); });
      (d.heirlooms || []).forEach(function (h) { flat.push({ kind: '器物', title: h.name, sub: h.era_label || '' }); });
      self.setData({ searchTotal: d.total || flat.length, searchItems: flat });
    }).catch(function () {});
  },
  loadKinship: function () {
    var self = this;
    api.getKinship(this.data.familyId, 0).then(function (res) {
      var d = (res && res.data) || res || {};
      var map = d.kinship || {};
      var list = (d.persons || []).map(function (p) {
        var k = map[String(p.id)] || map[p.id] || { term: '族人', generation: 0 };
        var g = k.generation || 0;
        return {
          id: p.id,
          name: p.name,
          term: k.term || '族人',
          genLabel: g === 0 ? '同辈' : (g < 0 ? ('长 ' + Math.abs(g) + ' 辈') : ('晚 ' + g + ' 辈')),
        };
      });
      self.setData({ kinshipList: list });
    }).catch(function () {});
  },
  loadCapsules: function () {
    var self = this;
    api.listCapsules(this.data.familyId).then(function (res) {
      var d = (res && res.data) || res || {};
      self.setData({ capsules: d.items || [] });
    }).catch(function () {});
  },
  loadHeirlooms: function () {
    var self = this;
    api.listHeirlooms(this.data.familyId).then(function (res) {
      var d = (res && res.data) || res || {};
      self.setData({ heirlooms: d.items || [] });
    }).catch(function () {});
  },
});
