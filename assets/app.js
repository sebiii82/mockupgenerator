/* stick.at Mockup – Editor */
(function () {
  'use strict';
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => Array.from(el.querySelectorAll(s));
  const P = window.Placement;

  const S = {
    config: null,
    product: null,
    colour: null,       // { name, front, back }
    size: null,
    view: 'front',
    images: { front: null, back: null },
    points: { front: null, back: null },
    sizechart: {},
    placements: [],
    calibrate: false,
    guides: true,
    drag: null,
  };
  let nextId = 1;

  // --- API -------------------------------------------------------------------
  async function api(action, params = {}, body) {
    const qs = new URLSearchParams({ action, ...params }).toString();
    const opt = body instanceof FormData ? { method: 'POST', body }
      : body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : {};
    const res = await fetch('api.php?' + qs, { credentials: 'same-origin', ...opt });
    const data = await res.json().catch(() => ({ error: 'Ungültige Antwort' }));
    if (res.status === 401 && action !== 'login') { showLogin(); throw new Error(data.error); }
    if (!res.ok) throw new Error(data.error || ('Fehler ' + res.status));
    return data;
  }
  const imgUrl = (action, params) => 'api.php?' + new URLSearchParams({ action, ...params }).toString();

  function loadImage(src) {
    return new Promise((resolve, reject) => {
      const img = new Image();
      img.onload = () => resolve(img);
      img.onerror = () => reject(new Error('Bild konnte nicht geladen werden'));
      img.src = src;
    });
  }

  function status(msg, kind) {
    const el = $('#status');
    el.textContent = msg || '';
    el.className = 'status' + (kind ? ' ' + kind : '');
  }

  // --- Anmeldung -------------------------------------------------------------
  function showLogin() { $('#login').classList.remove('hidden'); $('#app').classList.add('hidden'); }
  async function start() {
    try {
      S.config = await api('config');
    } catch (e) { showLogin(); return; }
    $('#login').classList.add('hidden');
    $('#app').classList.remove('hidden');
    if (!S.placements.length) addPlacement();
    setupOdoo();
    render();
  }
  $('#loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    $('#loginError').textContent = '';
    try { await api('login', {}, { password: $('#password').value }); start(); }
    catch (err) { $('#loginError').textContent = err.message; }
  });
  $('#logout').addEventListener('click', async () => { await api('logout').catch(() => {}); location.reload(); });

  // --- Artikelsuche ----------------------------------------------------------
  let searchTimer;
  $('#search').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(doSearch, 300);
  });
  async function doSearch() {
    const q = $('#search').value.trim();
    const ul = $('#results');
    ul.innerHTML = '';
    if (q.length < 2) return;
    try {
      ul.innerHTML = '<li class="muted">Suche …</li>';
      const rows = await api('search', { q });
      ul.innerHTML = '';
      if (!rows.length) { ul.innerHTML = '<li class="muted">Nichts gefunden</li>'; return; }
      for (const r of rows) {
        const li = document.createElement('li');
        li.innerHTML = '<div></div><div class="sku"></div>';
        li.firstChild.textContent = r.name || `${r.b} ${r.m}`;
        li.lastChild.textContent = `${r.b} · Modell ${r.m}`;
        li.addEventListener('click', () => { $$('#results li').forEach(x => x.classList.remove('active')); li.classList.add('active'); loadProduct(r.b, r.m); });
        ul.appendChild(li);
      }
    } catch (e) { status(e.message, 'err'); }
  }

  async function loadProduct(b, m) {
    status('Artikel wird geladen …');
    try {
      const p = await api('product', { b, m });
      S.product = p;
      S.sizechart = p.sizechart || {};
      $('#productInfo').textContent = `${p.brand} · Modell ${p.model}`;
      const cSel = $('#colour');
      cSel.innerHTML = '';
      p.colours.forEach((c, i) => cSel.add(new Option(c.name + (c.back ? '' : ' (ohne Rückenbild)'), i)));
      S.size = null;
      renderSizes();
      S.chartDoc = null;
      api('sizechart_doc', { b, m }).then(d => { if (S.product === p) { S.chartDoc = d; renderDocs(); } }).catch(() => {});
      renderDocs();
      renderChart();
      $('#chartSection').classList.remove('hidden');
      if (!Object.keys(S.sizechart).length) suggestChart(true);
      await selectColour(0);
    } catch (e) { status(e.message, 'err'); }
  }

  $('#colour').addEventListener('change', (e) => selectColour(+e.target.value));
  $('#size').addEventListener('change', (e) => { S.size = e.target.value; renderChart(); render(); });

  // Größen kommen aus der Größentabelle; solange keine da ist, die Standardgrößen
  function productSizes() {
    const order = S.config.rules.size_order;
    const keys = Object.keys(S.sizechart || {});
    const list = keys.length ? keys : ['XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL'];
    return list.sort((a, b) => order.indexOf(P.normSize(a)) - order.indexOf(P.normSize(b)));
  }
  function renderSizes() {
    const sSel = $('#size');
    const sizes = productSizes();
    sSel.innerHTML = '';
    sizes.forEach(s => sSel.add(new Option(s, s)));
    if (!S.size || !sizes.includes(S.size)) S.size = sizes.find(s => P.normSize(s) === 'M') || sizes[0];
    sSel.value = S.size;
  }

  const imgParams = (view) => ({ b: S.product.brand, m: S.product.model, colour: S.colour.name, view });

  async function selectColour(i) {
    S.colour = S.product.colours[i];
    S.images = { front: null, back: null };
    S.points = { front: null, back: null };
    status('Packshot wird geladen …');
    try {
      S.images.front = await loadImage(imgUrl('image', imgParams('front')));
      S.points.front = savedPoints('front') || detect(S.images.front);
    } catch (e) { status(e.message, 'err'); }
    loadBack();
    render();
  }

  async function loadBack() {
    try {
      S.images.back = await loadImage(imgUrl('image', { ...imgParams('back'), t: Date.now() }));
      S.points.back = savedPoints('back') || detect(S.images.back);
    } catch (e) { S.images.back = null; }
    render();
  }

  // --- Maßtabelle ------------------------------------------------------------
  function renderDocs() {
    const d = $('#docs');
    d.innerHTML = '';
    const cd = S.chartDoc;
    if (cd && cd.source === 'Odoo') {
      const a = document.createElement('a');
      a.href = cd.url; a.target = '_blank'; a.rel = 'noopener'; a.className = 'odoo';
      a.textContent = 'Odoo: ' + cd.name; a.title = 'Diese Größentabelle kommt ins Freigabe-PDF';
      d.appendChild(a);
    }
    if (cd && cd.odoo_error) {
      const e = document.createElement('span'); e.className = 'muted small'; e.textContent = cd.odoo_error; d.appendChild(e);
    }
    if (!S.product.sizechartFiles.length) { d.insertAdjacentHTML('beforeend', '<span class="muted small">Keine Größentabelle am FTP</span>'); return; }
    for (const doc of S.product.sizechartFiles) {
      const a = document.createElement('a');
      a.href = doc.url;
      a.target = '_blank';
      a.rel = 'noopener';
      a.textContent = doc.name;
      d.appendChild(a);
    }
  }
  function renderChart() {
    const g = $('#chartGrid');
    g.innerHTML = '';
    for (const s of productSizes()) {
      const key = P.normSize(s);
      const l = document.createElement('label');
      if (s === S.size) l.className = 'current';
      l.textContent = s;
      const inp = document.createElement('input');
      inp.type = 'number'; inp.step = '0.5'; inp.min = '20'; inp.max = '95';
      inp.value = S.sizechart[key] ?? '';
      inp.addEventListener('input', () => { const v = parseFloat(inp.value); if (v > 0) S.sizechart[key] = v; else delete S.sizechart[key]; render(); });
      l.appendChild(inp);
      g.appendChild(l);
    }
  }
  // Maßtabelle automatisch lesen: zuerst PDFs (Server), dann Bilder per Texterkennung im Browser
  async function suggestChart(silent) {
    const tmpl = S.product.id, b = S.product.brand, m = S.product.model;
    const msg = (t) => { if (S.product && S.product.id === tmpl) $('#chartMsg').textContent = t; };
    msg('Lese Größentabelle …');
    try {
      let sizes = (await api('sizechart_suggest', { b, m })).sizes;
      let source = 'PDF';
      if (!Object.keys(sizes).length) {
        const imgs = S.product.sizechartFiles.filter(f => !f.pdf);
        for (const im of imgs) {
          msg(`Texterkennung: ${im.name} …`);
          const text = await ocr(im.url);
          sizes = (await api('sizechart_parse', {}, { text })).sizes;
          if (Object.keys(sizes).length) { source = 'Bild (Texterkennung)'; break; }
        }
      }
      if (S.product.id !== tmpl) return;
      if (Object.keys(sizes).length) {
        S.sizechart = sizes;
        renderSizes(); renderChart(); render();
        await api('sizechart_save', {}, { b, m, sizes });
        msg(`Aus ${source} übernommen und gespeichert. Bitte kurz mit der Tabelle vergleichen.`);
      } else {
        msg('Keine Werte automatisch gefunden. Bitte aus der Maßtabelle oben abtippen (halbe Brustweite) und speichern.');
      }
    } catch (e) { msg(silent ? '' : e.message); }
  }
  $('#chartSuggest').addEventListener('click', () => suggestChart(false));

  let ocrWorker = null;
  async function ocr(url) {
    if (!ocrWorker) {
      ocrWorker = await Tesseract.createWorker('eng', 1, {
        workerPath: 'assets/vendor/tesseract/worker.min.js',
        corePath: 'assets/vendor/tesseract/tesseract-core-simd-lstm.wasm.js',
        langPath: 'assets/vendor/tesseract',
        gzip: true,
        cacheMethod: 'none',
      });
    }
    // kleine 72-dpi-Tabellen vergrößern, das verbessert die Erkennung deutlich
    const img = await loadImage(url);
    const k = Math.max(1, Math.min(4, 2400 / img.naturalWidth));
    const c = document.createElement('canvas');
    c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
    const g = c.getContext('2d');
    g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height);
    g.imageSmoothingQuality = 'high';
    g.drawImage(img, 0, 0, c.width, c.height);
    const { data } = await ocrWorker.recognize(c);
    return data.text;
  }
  $('#chartSave').addEventListener('click', async () => {
    try { await api('sizechart_save', {}, { b: S.product.brand, m: S.product.model, sizes: S.sizechart }); renderSizes(); renderChart(); render(); $('#chartMsg').textContent = 'Gespeichert.'; }
    catch (e) { $('#chartMsg').textContent = e.message; }
  });
  const halfChest = () => S.sizechart[P.normSize(S.size)];

  // --- Kalibrierpunkte -------------------------------------------------------
  function calibKey(view) {
    return `${slug(S.product.id)}:${slug(S.colour.name)}:${view}`;
  }
  function savedPoints(view) { return S.product.calibration?.[calibKey(view)] || null; }
  function detect(img) {
    const c = document.createElement('canvas');
    c.width = img.naturalWidth; c.height = img.naturalHeight;
    const ctx = c.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(img, 0, 0);
    const d = P.autoDetect(ctx.getImageData(0, 0, c.width, c.height).data, c.width, c.height);
    if (!d || !d.hpsA || !d.hpsB) {
      const w = c.width, h = c.height;
      return { hpsA: { x: w * .42, y: h * .08 }, hpsB: { x: w * .58, y: h * .08 }, collar: { x: w * .5, y: h * .16 }, chestA: { x: w * .25, y: h * .35 }, chestB: { x: w * .75, y: h * .35 } };
    }
    return { hpsA: d.hpsA, hpsB: d.hpsB, collar: d.collar, chestA: d.chestA, chestB: d.chestB };
  }
  async function savePoints() {
    const pts = S.points[S.view];
    if (!pts) return;
    const key = calibKey(S.view);
    S.product.calibration = S.product.calibration || {};
    S.product.calibration[key] = pts;
    api('calibration_save', {}, { key, points: pts }).catch(() => {});
  }
  $('#autodetect').addEventListener('click', () => {
    const img = S.images[S.view];
    if (!img) return;
    S.points[S.view] = detect(img);
    savePoints();
    render();
  });

  // --- Logos -----------------------------------------------------------------
  function addPlacement(position) {
    const tpl = $('#placementTpl').content.firstElementChild.cloneNode(true);
    const pl = { id: nextId++, position: position || 'chest_left', widthCm: 8, technique: 'Stick', logo: null, el: tpl };
    $('.p-position', tpl).value = pl.position;
    $('.p-position', tpl).addEventListener('change', (e) => { pl.position = e.target.value; switchViewFor(pl); render(); });
    $('.p-width', tpl).addEventListener('input', (e) => { pl.widthCm = parseFloat(String(e.target.value).replace(',', '.')) || 0; render(); });
    $('.p-technique', tpl).addEventListener('change', (e) => { pl.technique = e.target.value; render(); });
    $('.p-file', tpl).addEventListener('change', async (e) => {
      const f = e.target.files[0];
      if (!f) return;
      const url = await new Promise(r => { const fr = new FileReader(); fr.onload = () => r(fr.result); fr.readAsDataURL(f); });
      const img = await loadImage(url);
      const w = img.naturalWidth || 300, h = img.naturalHeight || 150;
      pl.logo = { img, url, name: f.name, aspect: w / h };
      switchViewFor(pl);
      render();
    });
    $('.p-remove', tpl).addEventListener('click', () => { S.placements = S.placements.filter(x => x !== pl); tpl.remove(); render(); });
    $('#placements').appendChild(tpl);
    S.placements.push(pl);
    return pl;
  }
  $('#addPlacement').addEventListener('click', () => {
    const used = S.placements.map(p => p.position);
    addPlacement(['chest_left', 'back_center', 'chest_right'].find(p => !used.includes(p)) || 'chest_left');
    render();
  });
  function switchViewFor(pl) {
    const v = P.POSITIONS[pl.position].view;
    if (v !== S.view) setView(v);
  }


  // --- Ansicht ---------------------------------------------------------------
  function setView(v) {
    S.view = v;
    $$('.tab').forEach(t => t.classList.toggle('active', t.dataset.view === v));
    render();
  }
  $$('.tab').forEach(t => t.addEventListener('click', () => setView(t.dataset.view)));
  $('#calibrate').addEventListener('change', (e) => { S.calibrate = e.target.checked; render(); });
  $('#guides').addEventListener('change', (e) => { S.guides = e.target.checked; render(); });
  $('#backUpload').addEventListener('change', async (e) => {
    const f = e.target.files[0];
    if (!f || !S.product) return;
    const fd = new FormData();
    fd.append('file', f); fd.append('b', S.product.brand); fd.append('m', S.product.model); fd.append('colour', S.colour.name);
    try { await api('back_upload', {}, fd); delete (S.product.calibration || {})[calibKey('back')]; await loadBack(); }
    catch (err) { status(err.message, 'err'); }
    e.target.value = '';
  });

  // --- Berechnung ------------------------------------------------------------
  function placementsFor(view) {
    const pts = S.points[view];
    return S.placements.filter(p => P.POSITIONS[p.position].view === view).map(p => {
      if (!pts) return { p, r: { error: 'Kein Bild' } };
      const r = P.computePlacement({
        position: p.position, size: S.size, logoWidthCm: p.widthCm,
        logoAspect: p.logo ? p.logo.aspect : 2, points: pts, halfChestCm: halfChest(),
        rules: S.config.rules,
      });
      return { p, r };
    });
  }

  // --- Zeichnen --------------------------------------------------------------
  const canvas = $('#canvas');
  const ctx = canvas.getContext('2d');

  function drawScene(c, view, opts) {
    const img = S.images[view];
    const g = c.getContext('2d');
    c.width = img.naturalWidth; c.height = img.naturalHeight;
    g.drawImage(img, 0, 0);
    const pts = S.points[view];
    const items = placementsFor(view);
    const u = Math.max(c.width, c.height) / 800; // Linienstärke relativ zur Bildgröße

    for (const { p, r } of items) {
      if (r.error) continue;
      if (p.logo) g.drawImage(p.logo.img, r.x, r.y, r.w, r.h);
      else {
        g.save(); g.fillStyle = 'rgba(72,151,185,.15)'; g.strokeStyle = '#4897b9'; g.lineWidth = 1.5 * u;
        g.setLineDash([4 * u, 3 * u]); g.fillRect(r.x, r.y, r.w, r.h); g.strokeRect(r.x, r.y, r.w, r.h);
        g.fillStyle = '#4897b9'; g.font = `${12 * u}px sans-serif`; g.textAlign = 'center'; g.textBaseline = 'middle';
        g.fillText('Logo', r.x + r.w / 2, r.y + r.h / 2); g.restore();
      }
      if (opts.dimensions) drawDimensions(g, r, u);
    }
    if (opts.guides && pts) drawGuides(g, view, pts, items, u);
    if (opts.handles && pts) drawHandles(g, pts, u, view);
  }

  function drawGuides(g, view, pts, items, u) {
    g.save();
    g.lineWidth = 1 * u;
    g.setLineDash([5 * u, 4 * u]);
    // Brustlinie
    g.strokeStyle = '#11998e';
    line(g, pts.chestA.x, pts.chestA.y, pts.chestB.x, pts.chestB.y);
    const hc = halfChest();
    if (hc) label(g, `½ Brust ${fmt(hc)} cm (${S.size})`, (pts.chestA.x + pts.chestB.x) / 2, pts.chestA.y - 6 * u, '#11998e', u);
    for (const { r } of items) {
      if (r.error) continue;
      g.strokeStyle = '#0077cc';
      line(g, r.anchorX, Math.min(pts.hpsA.y, pts.hpsB.y), r.anchorX, r.y + r.h + 10 * u);
      g.strokeStyle = r.refSource === 'shoulder' ? '#8e44ad' : '#e07b00';
      if (r.refSource === 'shoulder') label(g, 'Schulterpunkt + ' + fmt(S.config.rules.reference_collar_depth_cm) + ' cm', r.anchorX, r.refY - 3 * u, '#8e44ad', u);
      line(g, r.anchorX - r.w * 0.8, r.refY, r.anchorX + r.w * 0.8, r.refY);
    }
    g.restore();
  }

  function drawDimensions(g, r, u) {
    g.save();
    g.strokeStyle = '#1a1a1a'; g.fillStyle = '#1a1a1a'; g.lineWidth = 1 * u;
    const off = 8 * u;
    // Breite
    arrow(g, r.x, r.y - off, r.x + r.w, r.y - off, u);
    label(g, `${fmt(r.widthCm)} cm`, r.x + r.w / 2, r.y - off - 4 * u, '#1a1a1a', u);
    // Abstand unter Kragen
    const ax = r.x + r.w + off;
    const topOfDist = r.refY, bottomOfDist = S.config.rules.distance_to === 'center' ? r.y + r.h / 2 : r.y;
    arrow(g, ax, topOfDist, ax, bottomOfDist, u);
    g.textAlign = 'left';
    labelLeft(g, `${fmt(r.distanceCm - (r.raisedCm || 0))} cm${r.raisedCm ? " (angehoben)" : ""}`, ax + 4 * u, (topOfDist + bottomOfDist) / 2, '#1a1a1a', u);
    g.restore();
  }

  const HANDLE_COLORS = { hpsA: '#0077cc', hpsB: '#0077cc', collar: '#e07b00', chestA: '#11998e', chestB: '#11998e' };
  // Vorderseite braucht keinen Kragenpunkt (Bezug = Schulterpunkt + Referenztiefe)
  const handleKeys = (view) => Object.keys(HANDLE_COLORS).filter(k => view === 'back' || k !== 'collar');
  function drawHandles(g, pts, u, view) {
    for (const k of handleKeys(view)) {
      const p = pts[k]; if (!p) continue;
      g.beginPath(); g.arc(p.x, p.y, 7 * u, 0, Math.PI * 2);
      g.fillStyle = HANDLE_COLORS[k]; g.globalAlpha = .85; g.fill(); g.globalAlpha = 1;
      g.lineWidth = 2 * u; g.strokeStyle = '#fff'; g.setLineDash([]); g.stroke();
    }
  }

  function line(g, x1, y1, x2, y2) { g.beginPath(); g.moveTo(x1, y1); g.lineTo(x2, y2); g.stroke(); }
  function arrow(g, x1, y1, x2, y2, u) {
    g.setLineDash([]); line(g, x1, y1, x2, y2);
    const a = Math.atan2(y2 - y1, x2 - x1), s = 5 * u;
    for (const [x, y, d] of [[x1, y1, a + Math.PI], [x2, y2, a]]) {
      g.beginPath(); g.moveTo(x, y);
      g.lineTo(x - s * Math.cos(d - .4), y - s * Math.sin(d - .4));
      g.lineTo(x - s * Math.cos(d + .4), y - s * Math.sin(d + .4)); g.closePath(); g.fill();
    }
  }
  function label(g, t, x, y, color, u) {
    g.save(); g.font = `${11 * u}px sans-serif`; g.textAlign = 'center'; g.textBaseline = 'bottom';
    g.lineWidth = 3 * u; g.strokeStyle = 'rgba(255,255,255,.9)'; g.setLineDash([]); g.strokeText(t, x, y);
    g.fillStyle = color; g.fillText(t, x, y); g.restore();
  }
  function labelLeft(g, t, x, y, color, u) {
    g.save(); g.font = `${11 * u}px sans-serif`; g.textAlign = 'left'; g.textBaseline = 'middle';
    g.lineWidth = 3 * u; g.strokeStyle = 'rgba(255,255,255,.9)'; g.strokeText(t, x, y);
    g.fillStyle = color; g.fillText(t, x, y); g.restore();
  }
  const fmt = (v) => String(Math.round(v * 10) / 10).replace('.', ',');
  const slug = (s) => String(s).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

  function render() {
    $('#backUploadLabel').classList.toggle('hidden', !(S.product && S.view === 'back'));
    $('#legend').classList.toggle('hidden', !S.calibrate);
    const img = S.images[S.view];
    $('#empty').classList.toggle('hidden', !!img);
    canvas.classList.toggle('hidden', !img);
    S.placements.forEach(updatePlacementInfo);
    if (!img) {
      if (S.product && S.view === 'back') status('Keine flache Rückenansicht vorhanden. Bitte Rückenbild hochladen (FTP Cotton Classics folgt).', 'warn');
      return;
    }
    drawScene(canvas, S.view, { guides: S.guides, handles: S.calibrate, dimensions: S.guides });
    const errs = placementsFor(S.view).map(x => x.r.error).filter(Boolean);
    if (!halfChest()) status(`Halbe Brustweite für Größe ${S.size} fehlt. Bitte in der Maßtabelle eintragen.`, 'warn');
    else if (errs.length) status(errs[0], 'warn');
    else status(`Maßstab: ${fmt(P.pxPerCm(S.points[S.view], halfChest()))} px/cm · Größe ${S.size}` + (S.calibrate ? ' · Punkte ziehen zum Anpassen' : ''));
  }

  function updatePlacementInfo(pl) {
    const info = $('.p-info', pl.el);
    if (!S.config) return;
    const rule = P.POSITIONS[pl.position].rule;
    const d = S.size ? P.distanceCm(rule, S.size, S.config.rules) : null;
    const h = pl.logo ? pl.widthCm / pl.logo.aspect : null;
    info.textContent = [
      pl.logo ? pl.logo.name : 'noch kein Logo',
      h ? `${fmt(pl.widthCm)} × ${fmt(h)} cm` : null,
      d !== null ? `${fmt(d)} cm unter Kragen` : null,
    ].filter(Boolean).join(' · ');
  }

  // --- Punkte ziehen ---------------------------------------------------------
  function toImage(e) {
    const r = canvas.getBoundingClientRect();
    return { x: (e.clientX - r.left) * canvas.width / r.width, y: (e.clientY - r.top) * canvas.height / r.height, k: canvas.width / r.width };
  }
  canvas.addEventListener('pointerdown', (e) => {
    if (!S.calibrate || !S.points[S.view]) return;
    const m = toImage(e);
    let best = null, bd = 18 * m.k;
    for (const k of handleKeys(S.view)) {
      const p = S.points[S.view][k]; if (!p) continue;
      const d = Math.hypot(p.x - m.x, p.y - m.y);
      if (d < bd) { bd = d; best = k; }
    }
    if (best) { S.drag = best; canvas.setPointerCapture(e.pointerId); }
  });
  canvas.addEventListener('pointermove', (e) => {
    if (!S.drag) return;
    const m = toImage(e);
    const pts = S.points[S.view];
    pts[S.drag] = { x: Math.round(m.x), y: Math.round(m.y) };
    // Brustlinie waagrecht halten
    if (S.drag === 'chestA') pts.chestB = { ...pts.chestB, y: pts.chestA.y };
    if (S.drag === 'chestB') pts.chestA = { ...pts.chestA, y: pts.chestB.y };
    render();
  });
  canvas.addEventListener('pointerup', () => { if (S.drag) { S.drag = null; savePoints(); } });

  // --- Export ----------------------------------------------------------------
  function baseName() {
    return ['mockup', slug(S.product?.model || ''), slug(S.colour?.name || ''), S.size].filter(Boolean).join('_');
  }
  function usedViews() {
    const v = new Set(S.placements.map(p => P.POSITIONS[p.position].view));
    return ['front', 'back'].filter(x => v.has(x) && S.images[x]);
  }
  const pngName = (view) => `${baseName()}_${view === 'front' ? 'vorne' : 'hinten'}.png`;
  function pngBlob(view) {
    const c = document.createElement('canvas');
    drawScene(c, view, { guides: false, handles: false, dimensions: false });
    return new Promise((resolve) => c.toBlob(resolve, 'image/png'));
  }
  $('#exportPng').addEventListener('click', async () => {
    if (!S.images[S.view]) return;
    download(await pngBlob(S.view), pngName(S.view));
  });

  $('#exportPdf').addEventListener('click', async () => {
    try {
      const doc = await buildPdf();
      if (!doc) return;
      doc.save(`${baseName()}_freigabe.pdf`);
      status('PDF gespeichert.');
    } catch (e) { status('PDF-Fehler: ' + e.message, 'err'); }
  });

  // --- Odoo: Mockup ans Angebot hängen -----------------------------------------
  // Nummer eingeben (z. B. S01029): Die App zeigt Kunde und Status zur Kontrolle und füllt das Feld Kunde.
  // „An Odoo-Angebot hängen“ legt Freigabe-PDF und PNGs als Anhang mit Notiz im Chatter ab und fügt das
  // Freigabe-PDF auf Wunsch als Seite nach dem Angebot ins Angebots-PDF ein.
  let odooOrder = null, odooLookup = 0;
  function setupOdoo() {
    const on = !!S.config.odoo;
    $('#odooBox').classList.toggle('hidden', !on);
    $('#odooInQuoteRow').classList.toggle('hidden', !S.config.odoo_quote_pdf);
    if (on && $('#reference').value.trim()) lookupOrder();
  }
  async function lookupOrder() {
    const ref = $('#reference').value.trim();
    const info = $('#odooOrder');
    odooOrder = null;
    $('#odooAttach').disabled = true;
    if (!S.config.odoo || !ref) { info.textContent = ''; info.className = 'muted small'; return; }
    const n = ++odooLookup;
    info.textContent = 'Suche in Odoo …'; info.className = 'muted small';
    try {
      const o = await api('odoo_order', { ref });
      if (n !== odooLookup) return;
      odooOrder = o;
      info.textContent = `${o.name} · ${o.partner} · ${o.state_label}`;
      info.className = 'small ok';
      if (!$('#customer').value.trim()) $('#customer').value = o.partner;
      if (/^S?\d+$/i.test(ref) && ref !== o.name) $('#reference').value = o.name;
      $('#odooAttach').disabled = false;
      const inQuote = $('#odooInQuote');
      inQuote.disabled = !o.quote_pdf_possible;
      $('#odooInQuoteHint').textContent = o.quote_pdf_possible ? ''
        : 'Bestätigte Aufträge druckt Odoo ohne Zusatzseiten: nur Anhang im Chatter.';
    } catch (e) {
      if (n !== odooLookup) return;
      info.textContent = e.message; info.className = 'small err';
    }
  }
  $('#reference').addEventListener('change', lookupOrder);

  $('#odooAttach').addEventListener('click', async () => {
    if (!odooOrder) { await lookupOrder(); if (!odooOrder) return; }
    const btn = $('#odooAttach');
    btn.disabled = true;
    try {
      const doc = await buildPdf();
      if (!doc) return;
      status(`Wird an ${odooOrder.name} gehängt …`);
      const fd = new FormData();
      fd.append('ref', odooOrder.name);
      fd.append('key', baseName());
      fd.append('article', [articleName().replace(/^[^|]*\|\s*/, ''), S.colour?.name, S.size].filter(Boolean).join(' · '));
      fd.append('in_quote', $('#odooInQuote').checked && !$('#odooInQuote').disabled ? '1' : '');
      fd.append('pdf', doc.output('blob'), `${baseName()}_freigabe.pdf`);
      if ($('#odooWithPng').checked) {
        for (const v of usedViews()) fd.append('png_' + v, await pngBlob(v), pngName(v));
      }
      const r = await api('odoo_attach', {}, fd);
      const parts = [`An ${r.name} gehängt (${r.files} ${r.files === 1 ? 'Datei' : 'Dateien'} im Chatter)`];
      if (r.in_quote) parts.push(r.replaced ? 'Seite im Angebots-PDF ersetzt' : 'als Seite im Angebots-PDF');
      status(parts.join(', ') + '.', 'ok');
      const link = $('#odooLink');
      link.href = r.url; link.classList.remove('hidden');
    } catch (e) {
      status('Odoo: ' + e.message, 'err');
    } finally {
      btn.disabled = !odooOrder;
    }
  });

  // --- Freigabe-PDF im stick.at-CI ---------------------------------------------
  // Aufbau wie die Odoo-Belege: Logo oben links, Titel rechts, Fußzeile mit Firmendaten in vier Spalten.
  // Seite 2: Größentabelle des Artikels (Odoo-Produktdokument, sonst Cotton-Classics-FTP).
  async function buildPdf() {
    const views = usedViews();
    if (!views.length) { status('Bitte zuerst ein Logo platzieren.', 'warn'); return null; }
    const problems = views.flatMap(v => placementsFor(v).map(x => x.r.error)).filter(Boolean);
    if (problems.length) { status('PDF nicht möglich: ' + problems[0], 'err'); return null; }
    if (S.placements.some(p => P.POSITIONS[p.position].view === 'back') && !S.images.back) {
      status('PDF nicht möglich: Für das Rücken-Logo fehlt die Rückenansicht. Bitte unter "Hinten" hochladen.', 'err'); return null;
    }
    status('PDF wird erstellt …');
    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({ unit: 'mm', format: 'a4' });
    const ci = S.config.ci;
    const W = 210, M = 18, CW = W - 2 * M;
    const C = {
      navy: hexToRgb(ci.color || '#0a2d40'), blue: hexToRgb(ci.accent || '#4897b9'), muted: hexToRgb(ci.muted || '#f4fdfd'),
      grey: [96, 108, 122], line: [218, 226, 232], white: [255, 255, 255],
    };
    const F = await pdfFonts(doc);
    const logo = ci.has_logo ? await loadImage('api.php?action=ci_logo').then(toDataUrl).catch(() => null) : null;
    const logoImg = logo ? await loadImage(logo) : null;
    const chart = await sizeChartForPdf();
    const today = new Date().toLocaleDateString('de-AT', { day: '2-digit', month: '2-digit', year: 'numeric' });
    const ref = $('#reference').value.trim();

    const font = (kind, size, color) => {
      if (kind === 'head') doc.setFont(F.head, 'bold');
      else doc.setFont(F.body, kind === 'bold' ? 'bold' : 'normal');
      doc.setFontSize(size);
      doc.setTextColor(...(color || C.navy));
    };
    const header = (title, sub, PW = W) => {
      if (logoImg) {
        const h = 13, w = h * logoImg.naturalWidth / logoImg.naturalHeight;
        doc.addImage(logo, 'PNG', M, 11, w, h);
      } else { font('head', 20); doc.text(ci.company || 'stick.at', M, 21); }
      font('head', 16); doc.text(title, PW - M, 18, { align: 'right' });
      font('body', 8.5, C.grey); doc.text(sub, PW - M, 23.5, { align: 'right' });
      doc.setDrawColor(...C.blue); doc.setLineWidth(0.6); doc.line(M, 30, PW - M, 30);
      doc.setLineWidth(0.2);
    };

    // ---------- Seite 1: Freigabe ----------
    header('Freigabe Mockup', [`Datum ${today}`, ref ? `Angebot / Auftrag ${ref}` : null].filter(Boolean).join('  ·  '));

    const info = [
      ['Kunde', $('#customer').value || '–'],
      ['Artikel', articleName().replace(/^[^|]*\|\s*\S+\s*[-–]\s*/, '')],
      ['Angebot / Auftrag', ref || '–'],
      ['Modell', `${S.product.brand} ${S.product.model}`],
      ['Datum', today],
      ['Farbe / Größe', `${S.colour.name} / ${S.size}`],
    ];
    let y = 35;
    doc.setFillColor(...C.muted); doc.setDrawColor(...C.line); doc.roundedRect(M, y, CW, 25, 2, 2, 'FD');
    info.forEach(([k, v], i) => {
      const x = M + 5 + (i % 2) * (CW / 2), yy = y + 7 + Math.floor(i / 2) * 6.5;
      font('body', 7.5, C.grey); doc.text(k.toUpperCase(), x, yy);
      font('bold', 9); doc.text(doc.splitTextToSize(String(v), CW / 2 - 38)[0], x + 32, yy);
    });
    y += 31;

    // Mockup-Bilder
    const boxW = views.length === 2 ? (CW - 6) / 2 : CW - 40;
    const boxH = 116;
    let x = views.length === 2 ? M : (W - boxW) / 2;
    for (const v of views) {
      const c = document.createElement('canvas');
      drawScene(c, v, { guides: false, handles: false, dimensions: true });
      const ratio = Math.min((boxW - 6) / c.width, (boxH - 12) / c.height);
      const w = c.width * ratio, h = c.height * ratio;
      doc.setDrawColor(...C.line); doc.roundedRect(x, y, boxW, boxH, 2, 2, 'S');
      doc.addImage(c.toDataURL('image/jpeg', 0.9), 'JPEG', x + (boxW - w) / 2, y + 9 + (boxH - 12 - h) / 2, w, h);
      font('bold', 7.5, C.blue); doc.text(v === 'front' ? 'VORDERSEITE' : 'RÜCKSEITE', x + 4, y + 6);
      x += boxW + 6;
    }
    y += boxH + 9;

    // Veredelungen
    font('head', 11); doc.text('Veredelung', M, y); y += 4;
    const cols = [['Position', 38], ['Technik', 24], ['Größe (B × H)', 34], ['Abstand unter Kragen', 38], ['Logo', 40]];
    doc.setFillColor(...C.muted); doc.rect(M, y, CW, 6.5, 'F');
    doc.setDrawColor(...C.blue); doc.line(M, y + 6.5, W - M, y + 6.5);
    font('bold', 8, C.blue);
    let cx = M + 2; cols.forEach(([t, w]) => { doc.text(t, cx, y + 4.4); cx += w; });
    y += 6.5;
    font('body', 8.5);
    for (const v of views) {
      for (const { p, r } of placementsFor(v)) {
        if (r.error) continue;
        const row = [r.label, p.technique, `${fmt(r.widthCm)} × ${fmt(r.heightCm)} cm`,
          `${fmt(r.distanceCm - (r.raisedCm || 0))} cm`, p.logo ? p.logo.name : '–'];
        cx = M + 2; row.forEach((t, i) => { doc.text(doc.splitTextToSize(String(t), cols[i][1] - 3)[0], cx, y + 4.6); cx += cols[i][1]; });
        doc.setDrawColor(...C.line); doc.line(M, y + 7, W - M, y + 7); y += 7;
      }
    }
    const note = $('#note').value.trim();
    if (note) {
      y += 5; font('body', 8, C.grey); doc.text('Bemerkung', M, y);
      font('body', 8.5); const lines = doc.splitTextToSize(note, CW - 24).slice(0, 3); doc.text(lines, M + 24, y); y += lines.length * 4;
    }

    // Hinweis + Unterschrift
    y = Math.max(y + 6, 234);
    font('body', 7.5, C.grey);
    doc.text(doc.splitTextToSize('Darstellung maßstabsgetreu nach der Maßtabelle des Herstellers (siehe Größentabelle). Farben und Details ' +
      'können am Bildschirm und im Ausdruck abweichen. Bitte Position, Größe und Schreibweise prüfen und unterschrieben retournieren. ' +
      'Mit der Freigabe geht der Auftrag in Produktion. Die Logos in Originalgröße finden Sie auf der Folgeseite.', CW), M, y);
    y += 20;
    doc.setDrawColor(...C.navy); doc.line(M, y, M + 60, y); doc.line(M + 80, y, W - M, y);
    font('body', 8, C.grey); doc.text('Ort, Datum', M, y + 4); doc.text('Unterschrift Kunde (Freigabe)', M + 80, y + 4);

    // ---------- Logos in Originalgröße (1:1 beim Druck mit 100 %) ----------
    const logoItems = views.flatMap(v => placementsFor(v).filter(x => !x.r.error && x.p.logo).map(x => ({ ...x, view: v })));
    if (logoItems.length) {
      const startPage = (orient) => {
        doc.addPage('a4', orient);
        const PW = doc.internal.pageSize.getWidth();
        header('Logos in Originalgröße', `${S.product.brand} ${S.product.model}  ·  Größe ${S.size}`, PW);
        // Kontrollmaß: 10 cm mit cm-Strichen, damit man die Druckgröße prüfen kann
        font('body', 7.5, C.grey);
        doc.text('Bitte mit „Tatsächliche Größe“ bzw. 100 % drucken. Das Kontrollmaß muss genau 10 cm lang sein.', M, 37);
        const rx = M, ry = 43;
        doc.setDrawColor(...C.navy); doc.setLineWidth(0.25); doc.line(rx, ry, rx + 100, ry);
        for (let k = 0; k <= 10; k++) doc.line(rx + k * 10, ry - (k % 5 ? 1.5 : 2.5), rx + k * 10, ry);
        font('bold', 7.5); doc.text('10 cm', rx + 102, ry + 0.8);
        doc.setLineWidth(0.2);
        return { PW, y: 54 };
      };
      const maxBottom = (orient) => (orient === 'l' ? 210 : 297) - 32;
      let pg = null, orient = 'p';
      for (const { p, r, view } of logoItems) {
        const wMm = r.widthCm * 10, hMm = r.heightCm * 10;
        const need = hMm + 26;
        const wantOrient = wMm > CW ? 'l' : 'p';
        if (!pg || wantOrient !== orient || pg.y + need > maxBottom(orient)) { orient = wantOrient; pg = startPage(orient); }
        const avail = pg.PW - 2 * M - 14;
        const scale = Math.min(1, avail / wMm, (maxBottom(orient) - pg.y - 26) / hMm);
        const w = wMm * scale, h = hMm * scale;
        font('head', 10.5); doc.text(r.label, M, pg.y);
        font('body', 8.5, scale < 1 ? [176, 96, 0] : C.grey);
        doc.text(`${p.technique}  ·  ${fmt(r.widthCm)} × ${fmt(r.heightCm)} cm  ·  ${view === 'front' ? 'Vorderseite' : 'Rückseite'}  ·  ` +
          (scale < 1 ? `verkleinert auf ${Math.round(scale * 100)} %, passt nicht in Originalgröße aufs Blatt` : 'Originalgröße 1:1'), M, pg.y + 4.5);
        const x0 = M, y0 = pg.y + 8;
        // Hintergrund in Textilfarbe, damit helle Logos sichtbar sind; gestrichelter Rahmen = Logo-Außenmaß
        const bg = garmentColour(view);
        doc.setFillColor(...bg); doc.rect(x0, y0, w + 8, h + 8, 'F');
        doc.addImage(logoPng(p.logo, wMm), 'PNG', x0 + 4, y0 + 4, w, h, undefined, 'FAST');
        doc.setDrawColor(...C.blue); doc.setLineDashPattern([1.2, 1], 0); doc.rect(x0 + 4, y0 + 4, w, h, 'S'); doc.setLineDashPattern([], 0);
        // Bemaßung unten und rechts
        doc.setDrawColor(...C.navy); doc.setFillColor(...C.navy);
        dimLine(doc, x0 + 4, y0 + h + 12, x0 + 4 + w, y0 + h + 12);
        font('bold', 8); doc.text(`${fmt(r.widthCm)} cm`, x0 + 4 + w / 2, y0 + h + 16, { align: 'center' });
        dimLine(doc, x0 + w + 12, y0 + 4, x0 + w + 12, y0 + 4 + h);
        doc.text(`${fmt(r.heightCm)} cm`, x0 + w + 14, y0 + 4 + h / 2 + 1);
        pg.y = y0 + h + 28;
      }
    }

    // ---------- Größentabelle ----------
    const values = productSizes().map(s => [s, S.sizechart[P.normSize(s)]]).filter(([, v]) => v);
    if (chart || values.length) {
      doc.addPage('a4', 'p');
      header('Größentabelle', `${S.product.brand} ${S.product.model}  ·  Größe ${S.size}`);
      y = 40;
      font('head', 12); doc.text(doc.splitTextToSize(articleName(), CW)[0], M, y); y += 5;
      if (chart) {
        font('body', 7.5, C.grey); doc.text(`Quelle: ${chart.source}  ·  ${chart.name}`, M, y); y += 5;
        const maxH = values.length ? 168 : 200;
        const ratio = Math.min(CW / chart.img.naturalWidth, maxH / chart.img.naturalHeight);
        const w = chart.img.naturalWidth * ratio, h = chart.img.naturalHeight * ratio;
        doc.setDrawColor(...C.line); doc.roundedRect(M, y, CW, h + 8, 2, 2, 'S');
        doc.addImage(toJpeg(chart.img), 'JPEG', M + (CW - w) / 2, y + 4, w, h);
        y += h + 16;
      } else { y += 4; }
      if (values.length) {
        font('head', 11); doc.text('Halbe Brustweite in cm', M, y);
        font('body', 7.5, C.grey); doc.text('Grundlage für den Maßstab im Mockup', W - M, y, { align: 'right' });
        y += 4;
        const cell = Math.min(22, CW / values.length);
        values.forEach(([s, v], i) => {
          const cx = M + i * cell, sel = s === S.size;
          doc.setFillColor(...(sel ? C.blue : C.muted)); doc.setDrawColor(...C.line);
          doc.rect(cx, y, cell, 14, 'FD');
          font('bold', 8, sel ? C.white : C.blue); doc.text(s, cx + cell / 2, y + 5, { align: 'center' });
          font(sel ? 'bold' : 'body', 9, sel ? C.white : C.navy); doc.text(fmt(v), cx + cell / 2, y + 11, { align: 'center' });
        });
      }
    }

    // ---------- Fußzeile auf jeder Seite (wie Odoo) ----------
    const pages = doc.getNumberOfPages();
    const footer = ci.footer || [];
    for (let i = 1; i <= pages; i++) {
      doc.setPage(i);
      const PW = doc.internal.pageSize.getWidth(), PH = doc.internal.pageSize.getHeight(), fy = PH - 24;
      font('body', 7, C.grey); doc.text(`Seite ${i} von ${pages}`, PW - M, fy - 3, { align: 'right' });
      doc.setDrawColor(...C.blue); doc.setLineWidth(0.4); doc.line(M, fy, PW - M, fy); doc.setLineWidth(0.2);
      const colW = (PW - 2 * M) / Math.max(1, footer.length);
      footer.forEach((col, k) => {
        (col || []).forEach((t, j) => { font(j === 0 && k === footer.length - 1 ? 'bold' : 'body', 7, j === 0 ? C.navy : C.grey); doc.text(String(t), M + k * colW, fy + 5 + j * 3.6); });
      });
    }

    return doc;
  }

  // Schriften der Homepage (Plus Jakarta Sans für Überschriften, Inter für Text), lokal unter assets/fonts
  let fontCache = null;
  async function pdfFonts(doc) {
    const files = [['Inter-Regular.ttf', 'Inter', 'normal'], ['Inter-SemiBold.ttf', 'Inter', 'bold'], ['PlusJakartaSans-Bold.ttf', 'Jakarta', 'bold']];
    try {
      if (!fontCache) {
        fontCache = await Promise.all(files.map(async ([f]) => {
          const res = await fetch('assets/fonts/' + f);
          if (!res.ok) throw new Error(f);
          return abToB64(await res.arrayBuffer());
        }));
      }
      files.forEach(([f, name, style], i) => { doc.addFileToVFS(f, fontCache[i]); doc.addFont(f, name, style); });
      return { body: 'Inter', head: 'Jakarta' };
    } catch (e) {
      fontCache = null;
      return { body: 'helvetica', head: 'helvetica' };
    }
  }
  function abToB64(buf) {
    const b = new Uint8Array(buf); let s = '';
    for (let i = 0; i < b.length; i += 0x8000) s += String.fromCharCode.apply(null, b.subarray(i, i + 0x8000));
    return btoa(s);
  }
  async function sizeChartForPdf() {
    try {
      const d = S.chartDoc || await api('sizechart_doc', { b: S.product.brand, m: S.product.model });
      if (!d || !d.source) return null;
      return { ...d, img: await loadImage(d.url) };
    } catch (e) { return null; }
  }
  // Logo als PNG mit ca. 200 dpi in der Druckgröße (Transparenz bleibt erhalten)
  function logoPng(logo, widthMm) {
    const px = Math.max(200, Math.min(2000, Math.round(widthMm / 25.4 * 200)));
    const c = document.createElement('canvas'); c.width = px; c.height = Math.max(1, Math.round(px / logo.aspect));
    const g = c.getContext('2d'); g.imageSmoothingQuality = 'high'; g.drawImage(logo.img, 0, 0, c.width, c.height);
    return c.toDataURL('image/png');
  }
  // Textilfarbe aus dem Packshot (Mitte der Brustlinie, etwas darüber), aufgehellt, falls fast weiß
  function garmentColour(view) {
    const img = S.images[view], pts = S.points[view];
    if (!img || !pts) return [235, 238, 240];
    const c = document.createElement('canvas'); c.width = img.naturalWidth; c.height = img.naturalHeight;
    const g = c.getContext('2d', { willReadFrequently: true }); g.drawImage(img, 0, 0);
    const cx = Math.round((pts.chestA.x + pts.chestB.x) / 2), cy = Math.round(pts.chestA.y - Math.abs(pts.chestB.x - pts.chestA.x) * 0.15);
    const d = g.getImageData(Math.max(0, cx - 10), Math.max(0, cy - 10), 20, 20).data;
    const sum = [0, 0, 0]; for (let i = 0; i < d.length; i += 4) { sum[0] += d[i]; sum[1] += d[i + 1]; sum[2] += d[i + 2]; }
    const n = d.length / 4, rgb = sum.map(v => Math.round(v / n));
    return rgb.every(v => v > 245) ? [240, 242, 244] : rgb;
  }
  function dimLine(doc, x1, y1, x2, y2) {
    doc.setLineWidth(0.25); doc.line(x1, y1, x2, y2);
    const a = Math.atan2(y2 - y1, x2 - x1), s = 1.8;
    for (const [x, y, d] of [[x1, y1, a + Math.PI], [x2, y2, a]]) {
      doc.triangle(x, y, x - s * Math.cos(d - .4), y - s * Math.sin(d - .4), x - s * Math.cos(d + .4), y - s * Math.sin(d + .4), 'F');
    }
    doc.setLineWidth(0.2);
  }
  function toJpeg(img) {
    const c = document.createElement('canvas'); c.width = img.naturalWidth; c.height = img.naturalHeight;
    const g = c.getContext('2d'); g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0);
    return c.toDataURL('image/jpeg', 0.92);
  }

  function articleName() {
    const n = S.product.name.replace(/^\[.*?\]\s*/, '');
    return S.product.brand && !n.toLowerCase().startsWith(S.product.brand.toLowerCase()) ? `${S.product.brand} · ${n}` : n;
  }
  function toDataUrl(img) {
    const c = document.createElement('canvas'); c.width = img.naturalWidth; c.height = img.naturalHeight;
    c.getContext('2d').drawImage(img, 0, 0); return c.toDataURL('image/png');
  }
  function hexToRgb(h) { const m = h.replace('#', ''); return [0, 2, 4].map(i => parseInt(m.substr(i, 2), 16)); }
  function download(blob, name) {
    const a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = name;
    document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
  }

  window.addEventListener('resize', () => {});
  start();
})();
