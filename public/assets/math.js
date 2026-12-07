/*!
 * math.js — 水位流量关系定线的同构数值/检验库（浏览器与 Node 共用）
 * 与 server/lib/Math.php、Tests.php、Rating.php 逐公式对应；
 * tools/crosscheck.mjs 用 PHP 导出的向量核对两边结果一致。
 * 检验依据：SL 247-1999 §2.4.1 / SL/T 247-2020 §5.4.1，
 * 公式与临界值表同 T/HBSL《时序型水文定线技术规程》附录 C。
 */
(function (root, factory) {
  const api = factory();
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  if (root) root.RatingMath = api;
})(typeof self !== 'undefined' ? self : globalThis, function () {
  'use strict';

  const MIN_POINTS = 10;
  const CLASS_LIMITS = {
    I: { sysPct: 1.0, randPct: 8.0, label: '一类精度水文站' },
    II: { sysPct: 1.0, randPct: 10.0, label: '二类精度水文站' },
    III: { sysPct: 2.0, randPct: 11.0, label: '三类精度水文站' },
  };

  const sgn = (v) => (v > 0 ? 1 : v < 0 ? -1 : 0);
  const round3 = (v) => Math.round(v * 1000) / 1000;
  const round2 = (v) => Math.round(v * 100) / 100;

  /* ---------------- PCHIP 单调三次插值 ---------------- */

  function pchipSlopes(x, y) {
    const n = x.length;
    const d = new Array(n).fill(0);
    if (n < 2) return d;
    const h = [], delta = [];
    for (let i = 0; i < n - 1; i++) {
      h[i] = x[i + 1] - x[i];
      delta[i] = h[i] === 0 ? 0 : (y[i + 1] - y[i]) / h[i];
    }
    d[0] = endpointDerivative(h[0], h[1] ?? h[0], delta[0], delta[1] ?? delta[0]);
    d[n - 1] = endpointDerivative(
      h[n - 2], h[n - 3] ?? h[n - 2], delta[n - 2], delta[n - 3] ?? delta[n - 2]
    );
    for (let i = 1; i < n - 1; i++) {
      if (delta[i - 1] === 0 || delta[i] === 0 || sgn(delta[i - 1]) !== sgn(delta[i])) {
        d[i] = 0;
        continue;
      }
      const w1 = 2 * h[i] + h[i - 1];
      const w2 = h[i] + 2 * h[i - 1];
      d[i] = (w1 + w2) / (w1 / delta[i - 1] + w2 / delta[i]);
      const alpha = d[i] / delta[i - 1];
      const beta = d[i] / delta[i];
      const tau = 3 / Math.sqrt(alpha * alpha + beta * beta + 1e-30);
      if (tau < 1) d[i] *= tau;
    }
    return d;
  }

  function endpointDerivative(hNear, hFar, dNear, dFar) {
    let d = ((2 * hNear + hFar) * dNear - hNear * dFar) / (hNear + hFar + 1e-12);
    if (dNear === 0) return 0;
    if (sgn(d) !== sgn(dNear)) d = 0;
    else if (Math.abs(d) > 3 * Math.abs(dNear)) d = 3 * dNear;
    return d;
  }

  function pchipEval(x, y, d, xx) {
    const n = x.length;
    if (n === 0) return 0;
    if (n === 1) return y[0];
    if (xx <= x[0]) return y[0] + d[0] * (xx - x[0]);
    if (xx >= x[n - 1]) return y[n - 1] + d[n - 1] * (xx - x[n - 1]);
    let i = 0;
    while (i < n - 2 && xx > x[i + 1]) i++;
    const h = x[i + 1] - x[i];
    const t = (xx - x[i]) / h;
    const t2 = t * t, t3 = t2 * t;
    const h00 = 2 * t3 - 3 * t2 + 1;
    const h10 = t3 - 2 * t2 + t;
    const h01 = -2 * t3 + 3 * t2;
    const h11 = t3 - t2;
    return h00 * y[i] + h10 * h * d[i] + h01 * y[i + 1] + h11 * h * d[i + 1];
  }

  function sortedKnots(knots) {
    const ks = (knots || []).map((k) => ({
      h: Number(k.h), q: Number(k.q), ext: !!k.ext,
    }));
    ks.sort((a, b) => a.h - b.h);
    const clean = [];
    for (const k of ks) {
      if (!(k.q > 0)) k.q = 1;
      const last = clean[clean.length - 1];
      if (last && k.h <= last.h + 1e-9) {
        last.q = Math.max(last.q, k.q);
        continue;
      }
      clean.push(k);
    }
    return clean;
  }

  function buildCurve(curve) {
    const knots = sortedKnots(curve && curve.knots);
    const x = knots.map((k) => k.h);
    const y = knots.map((k) => k.q);
    const d = pchipSlopes(x, y);
    return { x, y, d, knots };
  }

  function qAtH(curve, h) {
    const b = buildCurve(curve);
    return pchipEval(b.x, b.y, b.d, h);
  }

  function samples(curve, steps = 260) {
    const knots = sortedKnots(curve && curve.knots);
    const n = knots.length;
    if (n === 0) return [];
    if (n === 1) return [{ h: knots[0].h, q: knots[0].q }];
    const x = knots.map((k) => k.h);
    const y = knots.map((k) => k.q);
    const d = pchipSlopes(x, y);
    const h0 = x[0], h1 = x[n - 1];
    const out = [];
    for (let i = 0; i <= steps; i++) {
      const h = h0 + ((h1 - h0) * i) / steps;
      out.push({ h, q: pchipEval(x, y, d, h) });
    }
    return out;
  }

  /* ---------------- t 临界值表（SL 247 表2.4.1-2，α=0.10 双尾为主） ---------------- */

  const T_TABLE = {
    6: { '0.05': 2.45, '0.10': 1.94, '0.20': 1.44, '0.30': 1.13 },
    8: { '0.05': 2.31, '0.10': 1.86, '0.20': 1.40, '0.30': 1.11 },
    10: { '0.05': 2.23, '0.10': 1.81, '0.20': 1.37, '0.30': 1.09 },
    15: { '0.05': 2.13, '0.10': 1.75, '0.20': 1.34, '0.30': 1.07 },
    20: { '0.05': 2.09, '0.10': 1.73, '0.20': 1.33, '0.30': 1.06 },
    30: { '0.05': 2.04, '0.10': 1.70, '0.20': 1.31, '0.30': 1.05 },
    60: { '0.05': 2.00, '0.10': 1.67, '0.20': 1.30, '0.30': 1.04 },
    inf: { '0.05': 1.96, '0.10': 1.65, '0.20': 1.28, '0.30': 1.04 },
  };

  function alphaKey(alpha) {
    if (Math.abs(alpha - 0.05) < 1e-9) return '0.05';
    if (Math.abs(alpha - 0.10) < 1e-9) return '0.10';
    if (Math.abs(alpha - 0.20) < 1e-9) return '0.20';
    if (Math.abs(alpha - 0.30) < 1e-9) return '0.30';
    return '0.10';
  }

  function tCritical(df, alpha = 0.1) {
    const ak = alphaKey(alpha);
    const cols = [6, 8, 10, 15, 20, 30, 60];
    if (df <= cols[0]) return T_TABLE[6][ak];
    if (df >= 1e6) return T_TABLE.inf[ak];
    if (df >= 60) return T_TABLE[60][ak];
    for (let i = 0; i < cols.length - 1; i++) {
      if (df >= cols[i] && df <= cols[i + 1]) {
        const t = (df - cols[i]) / (cols[i + 1] - cols[i]);
        return T_TABLE[cols[i]][ak] + (T_TABLE[cols[i + 1]][ak] - T_TABLE[cols[i]][ak]) * t;
      }
    }
    return T_TABLE[60][ak];
  }

  /* ---------------- 偏离残差 ---------------- */

  function residuals(curve, points) {
    const b = buildCurve(curve);
    const rows = (points || []).map((p) => {
      const h = Number(p.h), q = Number(p.q);
      const qc = pchipEval(b.x, b.y, b.d, h) || 1e-6;
      const pRel = (q - qc) / qc;
      const zero = Math.abs(q - qc) < 1e-9 * Math.max(1, qc);
      return {
        id: p.id ?? null,
        t: p.t || '',
        phase: p.phase || '',
        event: p.event || '',
        h, q, qc,
        p: pRel,
        pct: pRel * 100,
        sign: zero ? 0 : sgn(q - qc),
      };
    });
    rows.sort((a, b2) => (a.h === b2.h ? 0 : a.h - b2.h));
    return rows;
  }

  /* ---------------- 三项检验 ---------------- */

  function signTest(rows, n, applicable) {
    let nPlus = 0, nMinus = 0, nZero = 0;
    for (const r of rows) {
      if (r.sign > 0) nPlus++;
      else if (r.sign < 0) nMinus++;
      else nZero++;
    }
    const kPlus = nPlus + nZero / 2;
    const kMinus = nMinus + nZero / 2;
    const k = Math.min(kPlus, kMinus);
    let u = null, pass = null;
    const uCrit = 1.15;
    if (n > 0) {
      u = (Math.abs(kPlus - 0.5 * n) - 0.5) / (0.5 * Math.sqrt(n));
      pass = u < uCrit;
    }
    return {
      alpha: 0.25, uCrit, stat: 'u',
      u: u === null ? null : Math.round(u * 1000) / 1000,
      k: Math.round(k * 10) / 10,
      nPlus, nMinus, nZero,
      pass: applicable ? pass : null,
      verdict: pass === null ? '无测点' : pass ? '通过' : '不通过',
      rule: 'u = (|k − 0.5n| − 0.5) / (0.5√n)，α=0.25，u₁₋α/₂=1.15；u < 1.15 通过',
    };
  }

  function fitTest(rows, n, applicable) {
    const seq = rows.filter((r) => r.sign !== 0).map((r) => r.sign);
    const m = seq.length;
    let changes = 0;
    const changeAt = [];
    for (let i = 1; i < m; i++) {
      if (seq[i] !== seq[i - 1]) { changes++; changeAt.push(i); }
    }
    const uCrit = 1.64;
    let u = null, pass = null;
    const needTest = m >= 2 && changes < 0.5 * (m - 1);
    if (m >= 2) {
      u = (0.5 * (m - 1) - changes - 0.5) / (0.5 * Math.sqrt(m - 1));
      pass = !needTest || u < uCrit;
    }
    return {
      alpha: 0.05, uCrit, stat: 'u',
      u: u === null ? null : Math.round(u * 1000) / 1000,
      changes, expected: Math.round(0.5 * (m - 1) * 10) / 10,
      seqLen: m, seq, changeAt, needTest,
      pass: applicable ? pass : null,
      verdict: pass === null ? '点数不足' : pass ? '通过' : '不通过',
      rule: '按水位由低到高排列偏离符号，统计变换次数 k；u = [0.5(n−1) − k − 0.5] / [0.5√(n−1)]，α=0.05 单侧，u₁₋α=1.64；u < 1.64 通过',
    };
  }

  function deviationTest(rows, n, applicable) {
    if (n < 2) {
      return {
        alpha: 0.10, tCrit: null, t: null, pBarPct: null, sdPct: null, sePct: null,
        df: Math.max(0, n - 1), pass: null, verdict: '点数不足',
        rule: 'pᵢ=(Qᵢ−Qci)/Qci；t = p̄ / (s/√n)，α=0.10 双尾，|t| < t₁₋α/₂(n−1) 通过',
      };
    }
    const ps = rows.map((r) => r.p);
    const pBar = ps.reduce((a, b) => a + b, 0) / n;
    let ss = 0;
    for (const p of ps) ss += (p - pBar) ** 2;
    const sd = Math.sqrt(ss / (n - 1));
    const se = sd / Math.sqrt(n);
    const t = se > 1e-12 ? pBar / se : 0;
    const df = n - 1;
    const tCrit = tCritical(df, 0.10);
    const pass = Math.abs(t) < tCrit;
    return {
      alpha: 0.10,
      tCrit: Math.round(tCrit * 1000) / 1000,
      t: Math.round(t * 1000) / 1000,
      pBarPct: Math.round(pBar * 10000) / 100,
      sdPct: Math.round(sd * 10000) / 100,
      sePct: Math.round(se * 10000) / 100,
      df, pass: applicable ? pass : null,
      verdict: pass ? '通过' : '不通过',
      rule: 'pᵢ=(Qᵢ−Qci)/Qci；p̄ 为平均相对偏离，s 为标准差；t = p̄/(s/√n)，α=0.10 双尾查 t 表，|t| < t₁₋α/₂(n−1) 通过',
    };
  }

  function precisionMetrics(rows, stationClass) {
    const n = rows.length;
    const lim = CLASS_LIMITS[stationClass] || CLASS_LIMITS.II;
    let sysPct = null, sePct = null, randPct = null;
    if (n > 0) {
      sysPct = rows.reduce((a, r) => a + r.p, 0) / n * 100;
    }
    if (n > 2) {
      const ss = rows.reduce((a, r) => a + r.p * r.p, 0);
      sePct = Math.sqrt(ss / (n - 2)) * 100;
      randPct = 2 * sePct;
    }
    return {
      stationClass, classLabel: lim.label,
      sysPct: sysPct === null ? null : Math.round(sysPct * 100) / 100,
      sysLimitPct: lim.sysPct,
      sysPass: sysPct === null ? null : Math.abs(sysPct) <= lim.sysPct,
      sePct: sePct === null ? null : Math.round(sePct * 100) / 100,
      randPct: randPct === null ? null : Math.round(randPct * 100) / 100,
      randLimitPct: lim.randPct,
      randPass: randPct === null ? null : randPct <= lim.randPct,
    };
  }

  function loopDiagnosis(points) {
    const rise = [], fall = [];
    for (const p of points || []) {
      if (p.phase === 'rising' || p.phase === 'peak') rise.push({ h: Number(p.h), q: Number(p.q) });
      else if (p.phase === 'falling') fall.push({ h: Number(p.h), q: Number(p.q) });
    }
    if (!rise.length || !fall.length) {
      return { suspected: false, reason: '缺少涨水或落水相测点', bands: [], meanSepPct: null, consistent: 0, bandsWithBoth: 0 };
    }
    const allH = rise.map((p) => p.h).concat(fall.map((p) => p.h));
    const hMin = Math.min(...allH), hMax = Math.max(...allH);
    const bandCount = 6, width = (hMax - hMin) / bandCount;
    const bands = [], seps = [];
    let consistent = 0, both = 0;
    for (let b = 0; b < bandCount; b++) {
      const lo = hMin + b * width;
      const hi = b === bandCount - 1 ? hMax + 1e-9 : lo + width;
      const rq = rise.filter((p) => p.h >= lo - 1e-9 && p.h < hi).map((p) => p.q);
      const fq = fall.filter((p) => p.h >= lo - 1e-9 && p.h < hi).map((p) => p.q);
      if (!rq.length || !fq.length) continue;
      const rMean = rq.reduce((a, x) => a + x, 0) / rq.length;
      const fMean = fq.reduce((a, x) => a + x, 0) / fq.length;
      const mid = (rMean + fMean) / 2;
      const sep = ((rMean - fMean) / mid) * 100;
      seps.push(sep);
      if (sep > 0) consistent++;
      both++;
      bands.push({
        hMid: round2((lo + hi) / 2), riseQ: round2(rMean), fallQ: round2(fMean),
        sepPct: Math.round(sep * 10) / 10, nRise: rq.length, nFall: fq.length,
      });
    }
    const meanSep = seps.length ? seps.reduce((a, x) => a + x, 0) / seps.length : null;
    const suspected = both >= 3 && meanSep !== null && Math.abs(meanSep) >= 4
      && consistent >= Math.max(3, Math.ceil(both * 0.7));
    return {
      suspected,
      meanSepPct: meanSep === null ? null : Math.round(meanSep * 10) / 10,
      consistent, bandsWithBoth: both, bands,
      reason: suspected
        ? '同水位级涨水点流量系统大于落水点，点群呈绳套，单一线无法同时贴合，建议分涨水/落水支线定线'
        : '未发现显著涨落系统分离',
    };
  }

  function extensionCap(points) {
    const hs = (points || []).map((p) => Number(p.h));
    if (!hs.length) return { hMin: 0, hMax: 0, range: 0, cap30: 0 };
    const hMin = Math.min(...hs), hMax = Math.max(...hs), range = hMax - hMin;
    return { hMin, hMax, range, cap30: 0.3 * range };
  }

  function evaluate(curve, points, stationClass = 'II', loopPoints = null) {
    const rows = residuals(curve, points);
    const n = rows.length;
    const applicable = n >= MIN_POINTS;
    const sign = signTest(rows, n, applicable);
    const fit = fitTest(rows, n, applicable);
    const dev = deviationTest(rows, n, applicable);
    const metrics = precisionMetrics(rows, stationClass);
    const gates = [
      { key: 'sign', name: '符号检验', pass: sign.pass, applicable },
      { key: 'fit', name: '适线检验', pass: fit.pass, applicable },
      { key: 'dev', name: '偏离数值检验', pass: dev.pass, applicable },
    ];
    const allPass = applicable && sign.pass === true && fit.pass === true && dev.pass === true;
    return {
      n, applicable, rows, sign, fit, dev, metrics, gates, allPass,
      loop: loopDiagnosis(loopPoints || points),
      extension: extensionCap(points),
    };
  }

  /* ---------------- 自动定线 / 外延（与 Rating.php 同算法） ---------------- */

  function pavaIncreasing(knots) {
    const blocks = [];
    for (const k of knots) {
      blocks.push({ h: k.h, q: k.q, n: 1, hSum: k.h, qSum: k.q });
      while (blocks.length >= 2) {
        const b = blocks.length - 1;
        if (blocks[b - 1].q <= blocks[b].q + 1e-9) break;
        const a = blocks[b - 1], c = blocks[b];
        const merged = {
          h: (a.hSum + c.hSum) / (a.n + c.n),
          q: (a.qSum + c.qSum) / (a.n + c.n),
          n: a.n + c.n, hSum: a.hSum + c.hSum, qSum: a.qSum + c.qSum,
        };
        blocks.splice(b - 1, 2, merged);
      }
    }
    return blocks.map((b) => ({ h: b.h, q: b.q }));
  }

  function autofitKnots(points) {
    const pts = (points || [])
      .map((p) => ({ h: Number(p.h), q: Number(p.q) }))
      .filter((p) => p.h > 0 && p.q > 0)
      .sort((a, b) => a.h - b.h);
    const n = pts.length;
    if (n === 0) return [];
    if (n <= 3) return pts.map((p) => ({ h: round3(p.h), q: round2(p.q) }));
    const bins = n >= 12 ? 6 : Math.max(2, Math.round(n / 2));
    const per = Math.ceil(n / bins);
    const raw = [];
    for (let i = 0; i < n; i += per) {
      const g = pts.slice(i, i + per);
      const hs = g.map((p) => p.h).sort((a, b) => a - b);
      const qs = g.map((p) => p.q).sort((a, b) => a - b);
      const mid = Math.floor(g.length / 2);
      const hMed = g.length % 2 === 1 ? hs[mid] : (hs[mid - 1] + hs[mid]) / 2;
      const qMed = g.length % 2 === 1 ? qs[mid] : (qs[mid - 1] + qs[mid]) / 2;
      raw.push({ h: hMed, q: qMed });
    }
    return pavaIncreasing(raw).map((k) => ({ h: round3(k.h), q: round2(Math.max(1, k.q)) }));
  }

  function linearChordKnots(points, segments = 5) {
    const pts = (points || []).map((p) => [Number(p.h), Number(p.q)]).filter(([h, q]) => h > 0 && q > 0);
    const n = pts.length;
    if (n < 2) return [];
    let sh = 0, sq = 0, shh = 0, shq = 0;
    for (const [h, q] of pts) { sh += h; sq += q; shh += h * h; shq += h * q; }
    const den = n * shh - sh * sh;
    const b = Math.abs(den) < 1e-12 ? 1 : (n * shq - sh * sq) / den;
    const a = (sq - b * sh) / n;
    const hLo = Math.min(...pts.map((p) => p[0]));
    const hHi = Math.max(...pts.map((p) => p[0]));
    const qMin = Math.min(...pts.map((p) => p[1]));
    const qFloor = Math.max(1, qMin * 0.15);
    const knots = [];
    for (let i = 0; i < segments; i++) {
      const h = hLo + ((hHi - hLo) * i) / Math.max(1, segments - 1);
      knots.push({ h: round3(h), q: round2(Math.max(qFloor, a + b * h)) });
    }
    return knots;
  }

  function withExtension(curve, hMeasMax, extraM) {
    const knots = sortedKnots(curve && curve.knots).filter((k) => !k.ext);
    const out = { ...curve, knots, extExtra: Math.round(Math.max(0, extraM) * 1000) / 1000, extHMeasMax: hMeasMax };
    if (extraM <= 1e-6 || knots.length < 2) { out.knots = knots; return out; }
    const top = knots[knots.length - 1];
    const prev = knots[knots.length - 2];
    const slope = (top.q - prev.q) / Math.max(1e-9, top.h - prev.h);
    const hExt = hMeasMax + extraM;
    let qExt = top.q + slope * (hExt - top.h);
    qExt = Math.max(top.q * 1.01, qExt);
    out.knots = knots.concat([{ h: round3(hExt), q: round2(qExt), ext: true }]);
    return out;
  }

  return {
    MIN_POINTS, CLASS_LIMITS,
    pchipSlopes, pchipEval, samples, sortedKnots, buildCurve, qAtH,
    tCritical, residuals, evaluate, autofitKnots, linearChordKnots,
    pavaIncreasing, withExtension, extensionCap, loopDiagnosis,
  };
});
