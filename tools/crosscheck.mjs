import { createRequire } from 'module';
const require = createRequire(import.meta.url);
const RM = require('../public/assets/math.js');
const fs = require('fs');
const vec = JSON.parse(fs.readFileSync(new URL('../data/vectors.json', import.meta.url), 'utf8'));
let fails = 0;
const close = (a, b, tol) => Math.abs(a - b) <= tol;
for (const c of vec.curves) {
  const ev = RM.evaluate({ knots: c.knots }, c.points, 'II');
  const e = c.expected;
  const checks = [
    ['n', ev.n, e.n, 0],
    ['sign.u', ev.sign.u ?? 0, e.sign.u ?? 0, 0.011],
    ['sign.pass', ev.sign.pass, e.sign.pass, 0],
    ['sign.nPlus', ev.sign.nPlus, e.sign.nPlus, 0],
    ['sign.nMinus', ev.sign.nMinus, e.sign.nMinus, 0],
    ['fit.u', ev.fit.u ?? 0, e.fit.u ?? 0, 0.011],
    ['fit.changes', ev.fit.changes, e.fit.changes, 0],
    ['fit.pass', ev.fit.pass, e.fit.pass, 0],
    ['dev.t', ev.dev.t ?? 0, e.dev.t ?? 0, 0.011],
    ['dev.tCrit', ev.dev.tCrit, e.dev.tCrit, 0.002],
    ['dev.pBarPct', ev.dev.pBarPct ?? 0, e.dev.pBarPct ?? 0, 0.011],
    ['dev.pass', ev.dev.pass, e.dev.pass, 0],
    ['allPass', ev.allPass, e.allPass, 0],
  ];
  for (const [name, got, exp, tol] of checks) {
    const ok = typeof exp === 'number' ? close(got, exp, tol) : got === exp;
    if (!ok) { console.log(`FAIL ${c.id} ${name}: js=${got} php=${exp}`); fails++; }
  }
  // rows qc/pct/sign
  if (ev.rows.length !== e.rows.length) { console.log(`FAIL ${c.id} rows length ${ev.rows.length} != ${e.rows.length}`); fails++; }
  else e.rows.forEach((r, i) => {
    const jr = ev.rows[i];
    if (!close(jr.qc, r.qc, 0.01)) { console.log(`FAIL ${c.id} row${i} qc js=${jr.qc} php=${r.qc}`); fails++; }
    if (!close(jr.pct, r.pct, 0.02)) { console.log(`FAIL ${c.id} row${i} pct js=${jr.pct} php=${r.pct}`); fails++; }
    if (jr.sign !== r.sign) { console.log(`FAIL ${c.id} row${i} sign js=${jr.sign} php=${r.sign}`); fails++; }
  });
  // samples
  const jsS = RM.samples({ knots: c.knots }, 40);
  e.samples.forEach((s, i) => {
    if (!close(jsS[i].q, s.q, 0.05) || !close(jsS[i].h, s.h, 1e-6)) {
      console.log(`FAIL ${c.id} sample${i} js=(${jsS[i].h},${jsS[i].q}) php=(${s.h},${s.q})`); fails++;
    }
  });
  console.log(`${c.id}: js allPass=${ev.allPass} (php ${e.allPass}) n=${ev.n} rows=${ev.rows.length} samples=${jsS.length}`);
}
console.log(fails === 0 ? '\nCROSSCHECK OK — PHP/JS 公式一致' : `\n${fails} 处不一致`);
process.exit(fails ? 1 : 0);
