/*
 * Platzierungslogik (rein rechnerisch, ohne DOM) – auch in Node testbar.
 *
 * Punkte (Bildkoordinaten in Pixel, Original-Auflösung):
 *   hpsA, hpsB   Schulterpunkte: dort, wo Kragen und Schulternaht sich treffen
 *   collar       Kragenunterkante hinten in der Mitte (nur Rückseite)
 *   chestA/B     Brustlinie: linke und rechte Körperkante knapp unter den Achseln
 *
 * Achtung Seiten: "linke Brust" ist links vom Träger aus gesehen. Auf der Vorderansicht
 * liegt sie also im Bild RECHTS.
 */
(function (root) {
  'use strict';

  const POSITIONS = {
    chest_left:  { label: 'Linke Brust',  view: 'front', rule: 'chest' },
    chest_right: { label: 'Rechte Brust', view: 'front', rule: 'chest' },
    back_center: { label: 'Rücken mittig', view: 'back', rule: 'back' },
  };

  function normSize(s) {
    s = String(s || '').trim().toUpperCase();
    if (s === '2XL') return 'XXL';
    // "Damen L" o. ä.: letzte Größe im Text nehmen
    const m = s.match(/(XXS|XS|XXL|3XL|4XL|5XL|6XL|XL|S|M|L)\b(?!.*\b(XXS|XS|XXL|3XL|4XL|5XL|6XL|XL|S|M|L)\b)/);
    return m ? m[1] : s;
  }

  /** Abstand unter dem Kragen in cm für eine Größe (Damen = Herren). */
  function distanceCm(rule, size, rules) {
    const order = rules.size_order;
    const idx = order.indexOf(normSize(size));
    const xs = order.indexOf('XS');
    if (idx < 0) return null;
    const steps = idx - xs;
    if (rule === 'chest') return round1(rules.chest_base_cm + steps * rules.chest_step_cm);
    if (rule === 'back') return round1(rules.back_base_cm + steps * rules.back_step_cm);
    return null;
  }

  /** Pixel pro cm aus der Brustlinie und der halben Brustweite der gewählten Größe. */
  function pxPerCm(points, halfChestCm) {
    if (!points || !points.chestA || !points.chestB || !(halfChestCm > 0)) return null;
    return Math.abs(points.chestB.x - points.chestA.x) / halfChestCm;
  }

  /**
   * Berechnet das Rechteck des Logos im Bild.
   * opts: { position, size, logoWidthCm, logoAspect (Breite/Höhe), points, halfChestCm, rules }
   * Vorderseite: Bezug ist immer Schulterpunkt + Referenz-Kragentiefe (10 cm). Damit ist die Kragenform
   * egal (Rundhals, V-Ausschnitt, Polo mit Label). Rückseite: gemessene Kragenunterkante hinten.
   */
  function computePlacement(opts) {
    const pos = POSITIONS[opts.position];
    if (!pos) throw new Error('Unbekannte Position: ' + opts.position);
    const p = opts.points;
    const ppc = pxPerCm(p, opts.halfChestCm);
    if (!ppc) return { error: 'Maßstab fehlt: Brustlinie oder halbe Brustweite für diese Größe' };
    const dist = distanceCm(pos.rule, opts.size, opts.rules);
    if (dist === null) return { error: 'Größe "' + opts.size + '" ist in der Abstandstabelle nicht vorhanden' };
    if (!p.hpsA || !p.hpsB) return { error: 'Schulterpunkte fehlen' };

    const right = p.hpsA.x >= p.hpsB.x ? p.hpsA : p.hpsB; // im Bild rechts
    const left = right === p.hpsA ? p.hpsB : p.hpsA;
    const hpsY = (p.hpsA.y + p.hpsB.y) / 2;

    let anchorX;
    if (opts.position === 'chest_left') anchorX = right.x;       // Träger-links = Bild-rechts
    else if (opts.position === 'chest_right') anchorX = left.x;
    else anchorX = (p.hpsA.x + p.hpsB.x) / 2;

    let refY, refSource;
    if (pos.view === 'front') {
      refY = hpsY + opts.rules.reference_collar_depth_cm * ppc;
      refSource = 'shoulder';
    } else if (p.collar) {
      refY = p.collar.y;
      refSource = 'collar';
    } else {
      return { error: 'Kragenunterkante fehlt' };
    }

    const w = opts.logoWidthCm * ppc;
    const h = w / (opts.logoAspect || 1);
    const offset = dist * ppc;
    let top = opts.rules.distance_to === 'center' ? refY + offset - h / 2 : refY + offset;

    // Vorderseite: Logo-Unterkante höchstens bis armpit_clearance_cm über der Achsellinie (Brustlinie).
    // Liegt sie tiefer, wird das Logo angehoben, aber nie über die Referenz-Kragentiefe.
    let raisedCm = 0;
    const clearance = opts.rules.armpit_clearance_cm;
    if (pos.view === 'front' && clearance != null && p.chestA && p.chestB) {
      const maxBottom = (p.chestA.y + p.chestB.y) / 2 - clearance * ppc;
      if (top + h > maxBottom) {
        const newTop = Math.max(refY, maxBottom - h);
        if (newTop < top) { raisedCm = round1((top - newTop) / ppc); top = newTop; }
      }
    }

    return {
      x: anchorX - w / 2, y: top, w: w, h: h,
      anchorX: anchorX, refY: refY, refSource: refSource,
      pxPerCm: ppc, distanceCm: dist, raisedCm: raisedCm,
      widthCm: round1(opts.logoWidthCm), heightCm: round1(opts.logoWidthCm / (opts.logoAspect || 1)),
      view: pos.view, label: pos.label,
    };
  }

  // ---------------------------------------------------------------------------
  // Automatische Erkennung auf einem freigestellten Packshot (heller, gleichmäßiger Hintergrund).
  // data: Uint8ClampedArray RGBA, w/h: Bildgröße. Liefert Vorschläge, die man im Editor korrigiert.
  function autoDetect(data, w, h) {
    const px = (x, y) => (y * w + x) * 4;
    // Hintergrund aus den vier Ecken
    const corners = [[2, 2], [w - 3, 2], [2, h - 3], [w - 3, h - 3]];
    const bg = [0, 1, 2].map(c => corners.reduce((s, [x, y]) => s + data[px(x, y) + c], 0) / 4);
    // Hintergrund per Flutfüllung vom Bildrand aus bestimmen. So bleibt auch ein weißes Shirt auf weißem
    // Grund ein zusammenhängendes Stück, solange es eine Kontur (Schatten/Kante) hat.
    const TOL = 7;
    const nearBg = (i) => data[i + 3] < 128 ||
      Math.max(Math.abs(data[i] - bg[0]), Math.abs(data[i + 1] - bg[1]), Math.abs(data[i + 2] - bg[2])) <= TOL;
    const bgMask = new Uint8Array(w * h);
    const stack = [];
    const push = (x, y) => { const k = y * w + x; if (!bgMask[k] && nearBg(k * 4)) { bgMask[k] = 1; stack.push(k); } };
    for (let x = 0; x < w; x++) { push(x, 0); push(x, h - 1); }
    for (let y = 0; y < h; y++) { push(0, y); push(w - 1, y); }
    while (stack.length) {
      const k = stack.pop(), x = k % w, y = (k - x) / w;
      if (x > 0) push(x - 1, y); if (x < w - 1) push(x + 1, y);
      if (y > 0) push(x, y - 1); if (y < h - 1) push(x, y + 1);
    }
    const isG = (x, y) => !bgMask[y * w + x];
    const runsAt = (y) => {
      const runs = [];
      let start = -1;
      for (let x = 0; x < w; x++) {
        const g = isG(x, y);
        if (g && start < 0) start = x;
        if ((!g || x === w - 1) && start >= 0) { const end = g ? x : x - 1; if (end - start > 2) runs.push([start, end]); start = -1; }
      }
      return runs;
    };

    // Umriss
    let top = -1, bottom = -1, minX = w, maxX = 0;
    for (let y = 0; y < h; y += 1) {
      const r = runsAt(y);
      if (!r.length) continue;
      const width = r[r.length - 1][1] - r[0][0];
      if (width < w * 0.03) continue;
      if (top < 0) top = y;
      bottom = y;
      minX = Math.min(minX, r[0][0]); maxX = Math.max(maxX, r[r.length - 1][1]);
    }
    if (top < 0) return null;
    const cx = Math.round((minX + maxX) / 2);
    const gh = bottom - top;

    // Oberkante pro Spalte -> Schulterpunkte = höchste Stellen links/rechts der Mitte (äußerster Punkt nahe Minimum)
    const topY = new Array(w).fill(Infinity);
    for (let x = minX; x <= maxX; x++) {
      for (let y = top; y < top + gh * 0.3; y++) { if (isG(x, y)) { topY[x] = y; break; } }
    }
    function hps(fromX, toX, dir) {
      let best = Infinity;
      for (let x = fromX; x !== toX; x += dir) best = Math.min(best, topY[x]);
      let pick = null;
      for (let x = fromX; x !== toX; x += dir) if (topY[x] <= best + 2) pick = x; // äußerster
      return pick === null ? null : { x: pick, y: topY[pick] };
    }
    const halfW = maxX - minX;
    const topL = hps(cx, Math.max(minX, Math.round(cx - halfW * 0.35)), -1);
    const topR = hps(cx, Math.min(maxX, Math.round(cx + halfW * 0.35)), 1);

    // Schulterpunkt = wo die Schulter auf den Kragen trifft. Ein aufgesetzter Kragen (Polo) ragt als steile
    // Stufe über die Schulter hinaus und darf nicht zählen. Von außen nach innen gehen: Kommt vor dem höchsten
    // Punkt eine steile Stufe nach oben, liegt der Schulterpunkt am Fuß dieser Stufe. Sonst (Rundhals) ist der
    // höchste Punkt der Schulterpunkt.
    function shoulderPoint(dir, top) {
      if (!top) return null;
      const half = (dir > 0 ? maxX - cx : cx - minX);
      const start = Math.round(cx + dir * half * 0.6);
      const step = Math.max(2, Math.round(half * 0.015));     // Messabstand
      const rise = Math.max(4, half * 0.03);                   // so viel höher muss es auf kurzer Strecke werden
      for (let x = start; (x - top.x) * dir > 0; x -= dir) {
        const inner = x - dir * step;
        if (topY[x] === Infinity || topY[inner] === Infinity) continue;
        if (topY[x] - topY[inner] > rise) {
          // Fuß der Kragenstufe gefunden. Der umgelegte Kragen liegt noch ein Stück auf der Schulter auf,
          // die Naht sitzt darunter: um ~3/4 der Kragenhöhe tiefer und etwas nach außen
          // (abgestimmt am J&N 8010 Polo nach Vorgabe von stick.at).
          const stepH = Math.max(0, topY[x] - top.y);
          return { x: Math.round(x + dir * stepH * 0.35), y: Math.round(topY[x] + stepH * 0.75), step: true };
        }
      }
      return top;
    }
    let hL = shoulderPoint(-1, topL);
    let hR = shoulderPoint(1, topR);
    // Kragenstufe nur auf einer Seite erkannt: gespiegelt auf die andere Seite übernehmen
    if (hL && hR && hL.step !== hR.step) {
      const s = hL.step ? hL : hR;
      const m = { x: Math.round(2 * cx - s.x), y: s.y };
      if (hL.step) hR = m; else hL = m;
    }
    if (hL) hL = { x: hL.x, y: hL.y };
    if (hR) hR = { x: hR.x, y: hR.y };

    // Achsel: erste Zeile unter den Schultern, in der der Rumpf (Lauf durch die Mitte) schmaler ist als die Gesamtbreite
    let chestRow = null, chestRun = null;
    const startY = Math.round(top + gh * 0.12), endY = Math.round(top + gh * 0.6);
    for (let y = startY; y < endY; y++) {
      const r = runsAt(y);
      const mid = r.find(([a, b]) => a <= cx && b >= cx);
      if (!mid) continue;
      if (r.length >= 2 && (mid[1] - mid[0]) < (r[r.length - 1][1] - r[0][0]) * 0.92) {
        chestRow = Math.min(endY, y + Math.round(gh * 0.03)); // knapp unter der Achsel
        chestRun = (runsAt(chestRow).find(([a, b]) => a <= cx && b >= cx)) || mid;
        break;
      }
    }
    if (!chestRow) {
      chestRow = Math.round(top + gh * 0.3);
      chestRun = runsAt(chestRow).find(([a, b]) => a <= cx && b >= cx) || [minX, maxX];
    }

    // Kragenunterkante: stärkster Helligkeitssprung auf der Mittellinie unterhalb der Schulterpunkte
    const lum = (x, y) => { const i = px(x, y); return 0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2]; };
    const hpsY = hL && hR ? (hL.y + hR.y) / 2 : top;
    let collarY = null, bestG = 0;
    const cFrom = Math.round(hpsY + (chestRow - hpsY) * 0.08), cTo = Math.round(hpsY + (chestRow - hpsY) * 0.6);
    for (let y = cFrom; y < cTo; y++) {
      let g = 0;
      for (let dx = -3; dx <= 3; dx++) g += Math.abs(lum(cx + dx, y + 2) - lum(cx + dx, y - 2));
      if (g > bestG) { bestG = g; collarY = y; }
    }

    return {
      hpsA: hL, hpsB: hR,
      collar: { x: cx, y: collarY !== null ? collarY : Math.round(hpsY + (chestRow - hpsY) * 0.35) },
      chestA: { x: chestRun[0], y: chestRow }, chestB: { x: chestRun[1], y: chestRow },
      bbox: { top: top, bottom: bottom, minX: minX, maxX: maxX },
    };
  }

  function round1(v) { return Math.round(v * 10) / 10; }

  const api = { POSITIONS, normSize, distanceCm, pxPerCm, computePlacement, autoDetect };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.Placement = api;
})(this);
