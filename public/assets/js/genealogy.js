/**
 * 家族谱系交互式世系图与亲属称谓推算前端：
 * 无第三方依赖，支持世系分层/环形排布切换、点击人物切换称谓视角、
 * 拖动节点、平移画布、滚轮/按钮缩放与移动端触摸。
 */
(function () {
  var host = document.getElementById('genealogy-graph');
  if (!host) return;

  var tree;
  try {
    tree = JSON.parse(host.getAttribute('data-tree') || '{"persons":[],"relations":[],"kinship":{}}');
  } catch (e) {
    return;
  }

  var NS = 'http://www.w3.org/2000/svg';
  var layoutMode = 'tree';
  var scale = 1;
  var tx = 0;
  var ty = 0;
  var width = Math.max(720, host.clientWidth || 720);
  var height = Math.max(480, Math.min(760, (tree.persons || []).length * 22 + 340));

  var svg = document.createElementNS(NS, 'svg');
  svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
  svg.setAttribute('width', '100%');
  svg.setAttribute('height', height + 'px');
  svg.style.touchAction = 'none';
  svg.style.background = '#fbf8f1';
  svg.style.border = '1px solid #decfba';
  svg.style.borderRadius = '3px';
  host.appendChild(svg);

  var viewport = document.createElementNS(NS, 'g');
  svg.appendChild(viewport);
  var edgesLayer = document.createElementNS(NS, 'g');
  viewport.appendChild(edgesLayer);
  var nodesLayer = document.createElementNS(NS, 'g');
  viewport.appendChild(nodesLayer);

  var byId = {};

  function applyView() {
    viewport.setAttribute('transform', 'translate(' + tx + ',' + ty + ') scale(' + scale + ')');
  }

  function zoomBy(factor) {
    scale = Math.max(0.4, Math.min(2.5, scale * factor));
    applyView();
  }

  function pointer(event) {
    if (event.touches && event.touches.length) {
      return { x: event.touches[0].clientX, y: event.touches[0].clientY };
    }
    return { x: event.clientX, y: event.clientY };
  }

  function kinshipFor(pid) {
    var map = tree.kinship || {};
    return map[String(pid)] || map[pid] || { term: '族人', generation: 0, path: '' };
  }

  function computePositions(persons) {
    var coords = {};
    if (layoutMode === 'circle') {
      var cols = Math.max(1, Math.ceil(Math.sqrt(persons.length)));
      var radius = Math.min(width, height) * 0.34;
      persons.forEach(function (p, i) {
        var angle = (i / Math.max(1, persons.length)) * Math.PI * 2;
        coords[p.id] = {
          x: width / 2 + Math.cos(angle) * radius + (i % cols) * 6,
          y: height / 2 + Math.sin(angle) * radius + (i % cols) * 6
        };
      });
      return coords;
    }

    // 世系分层布局：按相对世代（generation）自上而下分层
    var buckets = {};
    var gens = [];
    persons.forEach(function (p) {
      var k = kinshipFor(p.id);
      var g = typeof k.generation === 'number' ? k.generation : 0;
      if (!buckets[g]) {
        buckets[g] = [];
        gens.push(g);
      }
      buckets[g].push(p);
    });
    gens.sort(function (a, b) { return a - b; });

    var topPad = 72;
    var bottomPad = 72;
    var spanY = Math.max(120, height - topPad - bottomPad);
    var stepY = gens.length > 1 ? spanY / (gens.length - 1) : 0;

    gens.forEach(function (g, rowIdx) {
      var row = buckets[g];
      var y = gens.length === 1 ? height / 2 : topPad + rowIdx * stepY;
      var stepX = width / (row.length + 1);
      row.forEach(function (p, colIdx) {
        coords[p.id] = {
          x: stepX * (colIdx + 1),
          y: y
        };
      });
    });
    return coords;
  }

  function redrawPositions() {
    (tree.persons || []).forEach(function (p) {
      var n = byId[p.id];
      if (!n) return;
      n.el.setAttribute('transform', 'translate(' + n.x + ',' + n.y + ')');
    });
    (tree.relations || []).forEach(function (rel) {
      if (!rel._line) return;
      var a = byId[rel.person_a_id];
      var b = byId[rel.person_b_id];
      if (!a || !b) return;
      rel._line.setAttribute('x1', a.x);
      rel._line.setAttribute('y1', a.y);
      rel._line.setAttribute('x2', b.x);
      rel._line.setAttribute('y2', b.y);
    });
  }

  function updateKinshipTable() {
    var table = document.getElementById('genealogy-kinship-table');
    if (!table) return;
    var rows = table.querySelectorAll('tbody tr[data-person-row]');
    Array.prototype.forEach.call(rows, function (tr) {
      var pid = parseInt(tr.getAttribute('data-person-row') || '0', 10);
      var k = kinshipFor(pid);
      var gen = typeof k.generation === 'number' ? k.generation : 0;
      var genLabel = gen === 0 ? '同辈' : (gen < 0 ? '长 ' + Math.abs(gen) + ' 辈' : '晚 ' + gen + ' 辈');
      var cells = tr.querySelectorAll('td');
      if (cells[1]) cells[1].textContent = genLabel;
      if (cells[2]) {
        cells[2].textContent = '';
        var strong = document.createElement('strong');
        strong.textContent = k.term || '族人';
        cells[2].appendChild(strong);
      }
    });
  }

  function switchFocus(personId) {
    if (!tree.graph_url || !personId) return;
    var sep = tree.graph_url.indexOf('?') === -1 ? '?' : '&';
    fetch(tree.graph_url + sep + 'focus=' + encodeURIComponent(personId), {
      headers: { 'Accept': 'application/json' },
      credentials: 'same-origin'
    })
      .then(function (resp) { return resp.ok ? resp.json() : null; })
      .then(function (data) {
        if (!data || !data.persons) return;
        tree.focus_id = data.focus_id;
        tree.persons = data.persons;
        tree.relations = data.relations || [];
        tree.kinship = data.kinship || {};
        var sel = document.getElementById('genealogy-focus-select');
        if (sel) sel.value = String(tree.focus_id);
        render();
        updateKinshipTable();
      })
      .catch(function () {});
  }

  function makeDraggable(n) {
    var start = null;
    var moved = false;
    function down(e) {
      e.preventDefault();
      e.stopPropagation();
      moved = false;
      start = { px: pointer(e).x, py: pointer(e).y, x: n.x, y: n.y };
      n.el.style.cursor = 'grabbing';
      document.addEventListener('mousemove', move);
      document.addEventListener('mouseup', up);
      document.addEventListener('touchmove', move, { passive: false });
      document.addEventListener('touchend', up);
    }
    function move(e) {
      if (!start) return;
      e.preventDefault();
      var dx = pointer(e).x - start.px;
      var dy = pointer(e).y - start.py;
      if (Math.abs(dx) > 4 || Math.abs(dy) > 4) {
        moved = true;
      }
      n.x = start.x + dx / scale;
      n.y = start.y + dy / scale;
      redrawPositions();
    }
    function up() {
      var wasClick = start !== null && !moved;
      start = null;
      n.el.style.cursor = 'grab';
      document.removeEventListener('mousemove', move);
      document.removeEventListener('mouseup', up);
      document.removeEventListener('touchmove', move);
      document.removeEventListener('touchend', up);
      if (wasClick && n.id !== tree.focus_id) {
        switchFocus(n.id);
      }
    }
    n.el.addEventListener('mousedown', down);
    n.el.addEventListener('touchstart', down, { passive: false });
  }

  function render() {
    while (edgesLayer.firstChild) edgesLayer.removeChild(edgesLayer.firstChild);
    while (nodesLayer.firstChild) nodesLayer.removeChild(nodesLayer.firstChild);
    byId = {};

    var persons = (tree.persons || []).slice(0, 200);
    var coords = computePositions(persons);

    persons.forEach(function (p) {
      var pos = coords[p.id] || { x: width / 2, y: height / 2 };
      byId[p.id] = { id: p.id, name: p.name, x: pos.x, y: pos.y, el: null };
    });

    (tree.relations || []).forEach(function (rel) {
      var a = byId[rel.person_a_id];
      var b = byId[rel.person_b_id];
      if (!a || !b) return;
      var line = document.createElementNS(NS, 'line');
      line.setAttribute('x1', a.x);
      line.setAttribute('y1', a.y);
      line.setAttribute('x2', b.x);
      line.setAttribute('y2', b.y);
      var isSpouse = rel.relationship_type === 'spouse';
      line.setAttribute('stroke', isSpouse ? '#9c3d33' : '#b8a68d');
      line.setAttribute('stroke-width', isSpouse ? '1.8' : '1.5');
      if (isSpouse) {
        line.setAttribute('stroke-dasharray', '4 3');
      }
      edgesLayer.appendChild(line);
      rel._line = line;
    });

    persons.forEach(function (p) {
      var n = byId[p.id];
      var isFocus = Number(p.id) === Number(tree.focus_id);
      var k = kinshipFor(p.id);
      var g = document.createElementNS(NS, 'g');
      g.style.cursor = 'grab';

      var circle = document.createElementNS(NS, 'circle');
      circle.setAttribute('r', isFocus ? '20' : '17');
      circle.setAttribute('fill', isFocus ? '#9c3d33' : '#5d6f55');
      circle.setAttribute('stroke', isFocus ? '#6b221b' : '#40503b');
      circle.setAttribute('stroke-width', isFocus ? '2' : '1');
      g.appendChild(circle);

      var nameLabel = document.createElementNS(NS, 'text');
      nameLabel.setAttribute('text-anchor', 'middle');
      nameLabel.setAttribute('y', '-25');
      nameLabel.setAttribute('font-size', '13');
      nameLabel.setAttribute('font-weight', isFocus ? '600' : '400');
      nameLabel.setAttribute('fill', '#272119');
      nameLabel.textContent = n.name;
      g.appendChild(nameLabel);

      var termLabel = document.createElementNS(NS, 'text');
      termLabel.setAttribute('text-anchor', 'middle');
      termLabel.setAttribute('y', '34');
      termLabel.setAttribute('font-size', '11');
      termLabel.setAttribute('fill', isFocus ? '#9c3d33' : '#6c6257');
      termLabel.textContent = k.term || '族人';
      g.appendChild(termLabel);

      n.el = g;
      nodesLayer.appendChild(g);
      makeDraggable(n);
    });

    redrawPositions();
  }

  render();

  var buttons = host.parentNode.querySelectorAll('[data-graph-action]');
  Array.prototype.forEach.call(buttons, function (btn) {
    btn.addEventListener('click', function () {
      var action = btn.getAttribute('data-graph-action');
      if (action === 'zoom-in') zoomBy(1.2);
      if (action === 'zoom-out') zoomBy(0.83);
      if (action === 'reset') { scale = 1; tx = 0; ty = 0; applyView(); }
      if (action === 'layout-tree') { layoutMode = 'tree'; render(); }
      if (action === 'layout-circle') { layoutMode = 'circle'; render(); }
    });
  });

  var focusSelect = document.getElementById('genealogy-focus-select');
  if (focusSelect) {
    focusSelect.addEventListener('change', function () {
      var pid = parseInt(focusSelect.value || '0', 10);
      if (pid > 0) switchFocus(pid);
    });
  }

  var panStart = null;
  function panDown(e) {
    if (e.target !== svg && e.target.tagName !== 'g') return;
    panStart = { px: pointer(e).x, py: pointer(e).y, x: tx, y: ty };
    document.addEventListener('mousemove', panMove);
    document.addEventListener('mouseup', panUp);
    document.addEventListener('touchmove', panMove, { passive: false });
    document.addEventListener('touchend', panUp);
  }
  function panMove(e) {
    if (!panStart) return;
    e.preventDefault();
    tx = panStart.x + pointer(e).x - panStart.px;
    ty = panStart.y + pointer(e).y - panStart.py;
    applyView();
  }
  function panUp() {
    panStart = null;
    document.removeEventListener('mousemove', panMove);
    document.removeEventListener('mouseup', panUp);
    document.removeEventListener('touchmove', panMove);
    document.removeEventListener('touchend', panUp);
  }
  svg.addEventListener('mousedown', panDown);
  svg.addEventListener('touchstart', panDown, { passive: false });
  svg.addEventListener('wheel', function (e) {
    e.preventDefault();
    zoomBy(e.deltaY < 0 ? 1.1 : 0.9);
  }, { passive: false });
})();
