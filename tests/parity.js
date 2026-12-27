// Hilfsskript für PlacementParityTest.php: rechnet dieselben Aufgaben mit assets/placement.js
const fs = require('fs');
const P = require('../assets/placement.js');
const jobs = JSON.parse(fs.readFileSync(0, 'utf8'));
console.log(JSON.stringify(jobs.map((j) => {
  const d = P.autoDetect(new Uint8ClampedArray(fs.readFileSync(j.raw)), j.w, j.h);
  if (d) delete d.bbox;
  return { detect: d, compute: d ? j.compute.map((c) => P.computePlacement({ ...c, points: d })) : [] };
})));
