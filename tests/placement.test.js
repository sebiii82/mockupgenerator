// node tests/placement.test.js
const assert = require('assert');
const P = require('../assets/placement.js');

const rules = {
  size_order: ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', '3XL', '4XL', '5XL', '6XL'],
  chest_base_cm: 7.5, chest_step_cm: 0.5, back_base_cm: 7, back_step_cm: 1,
  reference_collar_depth_cm: 10, distance_to: 'top', armpit_clearance_cm: 2.5,
};
let n = 0;
function t(name, fn) { fn(); n++; console.log('ok  ', name); }

t('Abstände Brust laut Tabelle', () => {
  assert.strictEqual(P.distanceCm('chest', 'XS', rules), 7.5);
  assert.strictEqual(P.distanceCm('chest', 'M', rules), 8.5);
  assert.strictEqual(P.distanceCm('chest', 'XL', rules), 9.5);
  assert.strictEqual(P.distanceCm('chest', 'XXS', rules), 7);
  assert.strictEqual(P.distanceCm('chest', '2XL', rules), 10);
});
t('Abstände Rücken laut Tabelle', () => {
  assert.strictEqual(P.distanceCm('back', 'XS', rules), 7);
  assert.strictEqual(P.distanceCm('back', 'L', rules), 10);
  assert.strictEqual(P.distanceCm('back', '3XL', rules), 13);
});
t('Damengröße = Herrengröße', () => {
  assert.strictEqual(P.distanceCm('chest', 'Damen M', rules), 8.5);
});
t('Unbekannte Größe -> null', () => {
  assert.strictEqual(P.distanceCm('chest', '128', rules), null);
});

// Packshot: Brustlinie 535 px breit, halbe Brustweite M = 53.5 cm -> 10 px/cm
const points = {
  hpsA: { x: 420, y: 100 }, hpsB: { x: 580, y: 102 },
  collar: { x: 500, y: 180 },
  chestA: { x: 232, y: 400 }, chestB: { x: 767, y: 400 },
};
t('Maßstab aus Brustlinie', () => {
  assert.strictEqual(P.pxPerCm(points, 53.5), 10);
});
t('Linke Brust: Bild-rechts, 8 cm breit, Schulterpunkt + 10 cm + 8,5 cm (M)', () => {
  const r = P.computePlacement({ position: 'chest_left', size: 'M', logoWidthCm: 8, logoAspect: 2, points, halfChestCm: 53.5, rules });
  assert.strictEqual(r.anchorX, 580);
  assert.strictEqual(r.w, 80);
  assert.strictEqual(r.h, 40);
  assert.strictEqual(r.x, 540);
  assert.strictEqual(r.refY, 101 + 100);
  assert.strictEqual(r.y, 201 + 85);
});
t('Vorderseite ignoriert Kragenpunkt (V-Ausschnitt, Polo-Label)', () => {
  const deep = { ...points, collar: { x: 500, y: 350 } };
  const r = P.computePlacement({ position: 'chest_right', size: 'M', logoWidthCm: 8, logoAspect: 2, points: deep, halfChestCm: 53.5, rules });
  assert.strictEqual(r.anchorX, 420);
  assert.strictEqual(r.y, 201 + 85);
});
t('Rücken mittig: Mitte zwischen Schulterpunkten, 9 cm (M)', () => {
  const r = P.computePlacement({ position: 'back_center', size: 'M', logoWidthCm: 25, logoAspect: 1, points, halfChestCm: 53.5, rules });
  assert.strictEqual(r.anchorX, 500);
  assert.strictEqual(r.y, 180 + 90);
});
t('Abstand bis Logomitte (Einstellung)', () => {
  const r = P.computePlacement({ position: 'chest_left', size: 'M', logoWidthCm: 8, logoAspect: 2, points, halfChestCm: 53.5, rules: { ...rules, distance_to: 'center' } });
  assert.strictEqual(r.y + r.h / 2, 286);
});

t('Achsellinie als Grenze: großes Logo wird angehoben', () => {
  // Achsellinie y=400, Grenze 400-25=375. Logo 8x8 cm (80 px) ab 286 -> Unterkante 366, passt
  const ok = P.computePlacement({ position: 'chest_left', size: 'M', logoWidthCm: 8, logoAspect: 1, points, halfChestCm: 53.5, rules });
  assert.strictEqual(ok.y, 286); assert.strictEqual(ok.raisedCm, 0);
  // 10x10 cm: Unterkante 386 > 375 -> Oberkante 275, 1,1 cm angehoben
  const big = P.computePlacement({ position: 'chest_left', size: 'M', logoWidthCm: 10, logoAspect: 1, points, halfChestCm: 53.5, rules });
  assert.strictEqual(big.y, 275); assert.strictEqual(big.raisedCm, 1.1);
  // nie über Schulterpunkt + 10 cm
  const huge = P.computePlacement({ position: 'chest_left', size: 'M', logoWidthCm: 20, logoAspect: 1, points, halfChestCm: 53.5, rules });
  assert.strictEqual(huge.y, 201);
  // Rücken nicht betroffen
  const back = P.computePlacement({ position: 'back_center', size: 'M', logoWidthCm: 30, logoAspect: 0.5, points, halfChestCm: 53.5, rules });
  assert.strictEqual(back.y, 270); assert.strictEqual(back.raisedCm, 0);
});

// Synthetisches T-Shirt auf weißem Grund für die Auto-Erkennung
t('Auto-Erkennung auf synthetischem Packshot', () => {
  const w = 400, h = 500, data = new Uint8ClampedArray(w * h * 4).fill(255);
  const fill = (x0, y0, x1, y1, v) => { for (let y = y0; y < y1; y++) for (let x = x0; x < x1; x++) { const i = (y * w + x) * 4; data[i] = data[i + 1] = data[i + 2] = v; } };
  fill(100, 80, 300, 460, 60);        // Rumpf
  fill(40, 90, 100, 130, 60);         // linker Ärmel, oben am Rumpf angesetzt
  fill(40, 130, 92, 200, 60);         // ... darunter mit Lücke zum Rumpf (Achsel)
  fill(300, 90, 360, 130, 60);        // rechter Ärmel
  fill(308, 130, 360, 200, 60);
  fill(40, 80, 360, 90, 60);          // Schulterlinie
  fill(170, 70, 230, 80, 60);         // Nacken erhöht -> sollte nicht als Schulterpunkt zählen? (Rückenkragen)
  fill(170, 80, 230, 120, 255);       // Halsausschnitt (hell)
  const d = P.autoDetect(data, w, h);
  assert.ok(d, 'erkannt');
  assert.ok(d.chestA.x <= 101 && d.chestA.x >= 99, 'Brust links ' + d.chestA.x);
  assert.ok(d.chestB.x >= 298 && d.chestB.x <= 300, 'Brust rechts ' + d.chestB.x);
  assert.ok(d.chestA.y > 130, 'Brustlinie unter Achsel ' + d.chestA.y);
});

console.log(n + ' Tests bestanden');
