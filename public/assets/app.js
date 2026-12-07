/*!
 * app.js — 水位流量关系曲线定线工具（Vue 3 全局构建，无打包步骤）
 * 前端负责画布交互与即时同构计算（assets/math.js）；
 * PHP 后端（server/lib/Api.php）负责持久化、自动定线与权威三检复核。
 */
(function () {
  'use strict';
  const { createApp } = Vue;
  const RM = window.RatingMath;
  const API_BASE = location.protocol.startsWith('http') ? '' : 'http://127.0.0.1:8080';

  const PHASE_COLOR = { rising: '#e8590c', peak: '#7048e8', falling: '#1971c2', steady: '#868e96' };
  const PHASE_LABEL = { rising: '涨水', peak: '洪峰', falling: '落水', steady: '稳水' };
  const BRANCH_LABEL = { all: '单一线', rising: '涨水支线', falling: '落水支线' };
  const PERIOD_COLORS = ['#2f9e44', '#e8590c', '#1971c2', '#7048e8', '#0ca678', '#d6336c'];
  const CN_INDEX = ['①', '②', '③', '④', '⑤', '⑥', '⑦', '⑧'];
  const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));

  createApp({
    data() {
      return {
        state: null,
        apiOk: false,
        loadError: '',
        activeCurveId: null,
        selectedKnot: -1,
        showLoopLines: true,
        showResiduals: true,
        showLabels: false,
        saveState: 'idle',
        savedAt: '',
        serverStatus: { cls: 'na', text: '本地计算' },
        modal: { kind: null },
        confirm: { show: false, title: '', message: '' },
        toast: '',
        tip: { visible: false, x: 0, y: 0, title: '', body: '' },
        hoverPointId: null,
        pointForm: { t: '', h: '', q: '', phase: 'rising', event: 'manual' },
        csvText: '',
        importMsg: null,
        periodForm: { name: '', start: '', end: '', note: '' },
        history: [],
        future: [],
      };
    },

    computed: {
      station() { return (this.state && this.state.meta && this.state.meta.station) || {}; },
      periods() { return (this.state && this.state.periods) || []; },
      points() { return (this.state && this.state.points) || []; },
      curves() { return (this.state && this.state.curves) || []; },
      activePeriodId() {
        return (this.state && this.state.ui && this.state.ui.activePeriodId) || (this.periods[0] && this.periods[0].id) || null;
      },
      activePeriod() { return this.periods.find((p) => p.id === this.activePeriodId) || null; },
      activeCurve() { return this.curves.find((c) => c.id === this.activeCurveId) || null; },
      activePeriodCurves() { return this.curves.filter((c) => c.periodId === this.activePeriodId); },
      activePoints() {
        const c = this.activeCurve;
        if (!c) return [];
        return this.points.filter((p) => c.pointIds.includes(p.id));
      },
      periodPoints() { return this.points.filter((p) => p.periodId === this.activePeriodId); },
      memberPoints() { return this.activePoints; },
      modalPeriodPoints() { return this.periodPoints; },
      evaluation() {
        if (!this.activeCurve) return null;
        return RM.evaluate(this.activeCurve, this.activePoints, this.station.class || 'II', this.periodPoints);
      },
      metrics() { return (this.evaluation && this.evaluation.metrics) || {}; },
      verdictCls() {
        if (!this.evaluation || !this.evaluation.applicable) return 'bad';
        return this.evaluation.allPass ? 'ok' : 'bad';
      },
      failedGateNames() {
        if (!this.evaluation) return '';
        return this.evaluation.gates.filter((g) => g.pass === false).map((g) => g.name).join('、');
      },
      saveText() {
        if (this.saveState === 'saving') return '保存中…';
        if (this.saveState === 'saved') return '已自动保存 ' + this.savedAt;
        if (this.saveState === 'error') return '后端不可达，已存浏览器本地';
        return this.apiOk ? '已连接 PHP 后端' : '浏览器本地模式';
      },
      evalSig() {
        const c = this.activeCurve;
        if (!c) return 'none';
        return JSON.stringify({
          id: c.id,
          k: (c.knots || []).map((k) => [k.h, k.q, k.ext ? 1 : 0]),
          ids: c.pointIds,
          cls: this.station.class || 'II',
        });
      },

      /* ---------- 图表坐标 ---------- */
      G() {
        const W = 1000, H = 680, ml = 92, mr = 34, mt = 38, mb = 72;
        const pw = W - ml - mr, ph = H - mt - mb;
        const hs = [], qs = [];
        for (const p of this.periodPoints) { hs.push(+p.h); qs.push(+p.q); }
        for (const c of this.activePeriodCurves) {
          for (const k of c.knots || []) { hs.push(+k.h); qs.push(+k.q); }
        }
        const mk = this.activePeriod && this.activePeriod.highWaterMark;
        if (mk) hs.push(+mk.h);
        if (!hs.length) { hs.push(6, 11); qs.push(0, 1000); }
        const hMin = Math.min(...hs), hMax = Math.max(...hs);
        const y0 = Math.floor((hMin - 0.3) / 0.5) * 0.5;
        let y1 = Math.ceil((hMax + 0.3) / 0.5) * 0.5;
        if (y1 - y0 < 2) y1 = y0 + 2;
        const qMax = Math.max(...qs, 100);
        const qStep = this.niceStep(qMax / 7);
        const x1 = Math.ceil(qMax / qStep) * qStep;
        return { W, H, ml, mr, mt, mb, pw, ph, y0, y1, x0: 0, x1, qStep };
      },
      xTicks() {
        const g = this.G, out = [];
        for (let q = 0; q <= g.x1 + 1e-9; q += g.qStep) out.push(Math.round(q * 100) / 100);
        return out;
      },
      yMajorTicks() {
        const g = this.G, out = [];
        for (let h = g.y0; h <= g.y1 + 1e-9; h += 0.5) out.push(Math.round(h * 10) / 10);
        return out;
      },
      yMinorTicks() {
        const g = this.G, out = [];
        for (let h = g.y0; h <= g.y1 + 1e-9; h += 0.1) {
          if (Math.abs((h * 10) % 5) > 1e-6) out.push(Math.round(h * 10) / 10);
        }
        return out;
      },

      activeSamples() { return RM.samples(this.activeCurve ? this.activeCurve.knots : [], 280); },
      activeD() { return this.linePath(this.activeSamples); },
      activeHMax() {
        if (!this.activePoints.length) return null;
        return Math.max(...this.activePoints.map((p) => +p.h));
      },
      activeSolidD() {
        const hMax = this.activeHMax;
        if (hMax === null) return this.activeD;
        return this.linePath(this.activeSamples.filter((s) => s.h <= hMax + 1e-6));
      },
      activeExtD() {
        const hMax = this.activeHMax;
        if (hMax === null) return '';
        return this.linePath(this.activeSamples.filter((s) => s.h >= hMax - 1e-6));
      },
      inactiveCurves() { return this.activePeriodCurves.filter((c) => c.id !== this.activeCurveId); },
      loopPaths() {
        const groups = new Map();
        for (const p of this.periodPoints) {
          if (!p.event || p.event === 'base') continue;
          if (!groups.has(p.event)) groups.set(p.event, []);
          groups.get(p.event).push(p);
        }
        const out = [];
        for (const [key, ps] of groups) {
          const sorted = [...ps].sort((a, b) => (a.t < b.t ? -1 : a.t > b.t ? 1 : 0));
          if (sorted.length >= 2) out.push({ key, d: this.linePath(sorted.map((p) => ({ h: +p.h, q: +p.q }))) });
        }
        return out;
      },

      /* ---------- 外延控件 ---------- */
      extSlider() {
        const c = this.activeCurve;
        if (!c || !c.knots.length) return 0;
        const hMax = this.activeHMax;
        const last = c.knots[c.knots.length - 1];
        if (last && (last.ext || (hMax !== null && last.h > hMax + 1e-6))) {
          return Math.max(0, last.h - (hMax ?? last.h));
        }
        return c.extExtra || 0;
      },
      extMax() {
        const cap = (this.evaluation && this.evaluation.extension && this.evaluation.extension.cap30) || 0;
        return Math.max(1.2, cap * 2.2);
      },
      extRatioPct() {
        const range = (this.evaluation && this.evaluation.extension && this.evaluation.extension.range) || 0;
        return range > 0 ? Math.round((this.extSlider / range) * 100) : 0;
      },
      extTier() {
        const range = (this.evaluation && this.evaluation.extension && this.evaluation.extension.range) || 0;
        if (range <= 0) return { cls: 'tag-na', text: '无测点' };
        if (this.extSlider <= 1e-6) return { cls: 'tag-na', text: '未外延' };
        const r = this.extSlider / range;
        if (r <= 0.30 + 1e-9) return { cls: 'tag-ok', text: '≤30% 规范内' };
        if (r <= 0.50 + 1e-9) return { cls: 'tag-warn', text: '30–50% 需分局审查' };
        return { cls: 'tag-bad', text: '>50% 需省局会商' };
      },
      extEndKnot() {
        const c = this.activeCurve;
        if (!c || !c.knots.length) return null;
        const last = c.knots[c.knots.length - 1];
        const hMax = this.activeHMax;
        if (last.ext || (hMax !== null && last.h > hMax + 0.05)) return last;
        return null;
      },
      selectedKnotInfo() {
        const k = this.activeCurve && this.activeCurve.knots[this.selectedKnot];
        return k ? { h: (+k.h).toFixed(2), q: (+k.q).toFixed(1) } : { h: '–', q: '–' };
      },
    },

    watch: {
      state: { deep: true, handler() { this.scheduleSave(); } },
      evalSig() { this.scheduleServerEval(); },
    },

    async mounted() {
      window.addEventListener('keydown', this.onKeydown);
      await this.load();
    },

    methods: {
      /* ================= 后端 / 状态 ================= */
      async api(path, options = {}) {
        const res = await fetch(API_BASE + path, {
          headers: { 'Content-Type': 'application/json' },
          ...options,
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok) throw new Error(data.error || ('HTTP ' + res.status));
        return data;
      },

      normalizeState(s) {
        for (const c of s.curves || []) {
          if (!Array.isArray(c.pointIds)) c.pointIds = Object.values(c.pointIds || {});
          if (!Array.isArray(c.knots)) c.knots = [];
        }
        return s;
      },

      async load() {
        this.loadError = '';
        try {
          const s = this.normalizeState(await this.api('/api/state'));
          this.state = s;
          this.apiOk = true;
          this.applyUiState();
          this.scheduleServerEval();
        } catch (e) {
          this.apiOk = false;
          try {
            const cached = JSON.parse(localStorage.getItem('rating-tool-state-v1') || 'null');
            if (cached && cached.curves) {
              this.state = this.normalizeState(cached);
              this.applyUiState();
              this.showToast('PHP 后端未连接，已载入浏览器本地缓存数据');
              return;
            }
          } catch (_) { /* ignore */ }
          this.loadError = '无法连接 PHP 后端（' + e.message + '）。请先运行 ./start.sh，再刷新本页。';
        }
      },

      applyUiState() {
        const ui = (this.state && this.state.ui) || {};
        this.showLoopLines = ui.showLoopLines !== false;
        this.showResiduals = ui.showResiduals !== false;
        this.showLabels = !!ui.showLabels;
        const want = ui.activeCurveId;
        if (want && this.curves.some((c) => c.id === want)) this.activeCurveId = want;
        else {
          const pid = ui.activePeriodId || this.periods[0] && this.periods[0].id;
          const first = this.curves.find((c) => c.periodId === pid);
          this.activeCurveId = first ? first.id : (this.curves[0] && this.curves[0].id) || null;
        }
        this.selectedKnot = -1;
      },

      scheduleSave() {
        if (!this.state) return;
        clearTimeout(this._saveTimer);
        this.saveState = 'saving';
        this._saveTimer = setTimeout(async () => {
          try { localStorage.setItem('rating-tool-state-v1', JSON.stringify(this.state)); } catch (_) {}
          try {
            await this.api('/api/state', { method: 'POST', body: JSON.stringify(this.state) });
            this.saveState = 'saved';
            this.savedAt = new Date().toLocaleTimeString('zh-CN', { hour12: false });
          } catch (e) {
            this.saveState = 'error';
          }
        }, 700);
      },

      scheduleServerEval() {
        if (!this.activeCurve || !this.state) return;
        clearTimeout(this._evalTimer);
        this._evalTimer = setTimeout(async () => {
          try {
            const r = await this.api('/api/evaluate', {
              method: 'POST',
              body: JSON.stringify({
                curve: this.activeCurve,
                points: this.activePoints,
                loopPoints: this.periodPoints,
                stationClass: this.station.class || 'II',
              }),
            });
            this.serverEval = r.result;
            this.serverStatus = { cls: 'ok', text: 'PHP 复核 · ' + new Date().toLocaleTimeString('zh-CN', { hour12: false }) };
          } catch (e) {
            this.serverStatus = { cls: 'err', text: '浏览器同构计算' };
          }
        }, 180);
      },

      async openConfirmReset() {
        this.openConfirm('重置为示例数据', '将丢弃当前所有修改（分期、曲线、测点与拖拽结果），恢复内置的“青柳水文站”两期绳套示例。确定继续？', async () => {
          try {
            const s = this.normalizeState(await this.api('/api/reset', { method: 'POST' }));
            this.state = s;
            this.history = []; this.future = [];
            this.applyUiState();
            this.showToast('已重置为示例数据');
          } catch (e) {
            this.showToast('重置失败：' + e.message);
          }
        });
      },

      /* ================= 历史 / 撤销 ================= */
      snapshot() { return JSON.stringify({ periods: this.state.periods, points: this.state.points, curves: this.state.curves }); },
      pushHistory() {
        if (!this.state) return;
        this.history.push(this.snapshot());
        if (this.history.length > 40) this.history.shift();
        this.future = [];
      },
      restoreSnapshot(json) {
        const d = JSON.parse(json);
        this.state.periods = d.periods;
        this.state.points = d.points;
        this.state.curves = d.curves;
        this.selectedKnot = -1;
        this.scheduleSave();
      },
      undo() {
        if (!this.history.length) { this.showToast('没有可撤销的操作'); return; }
        this.future.push(this.snapshot());
        this.restoreSnapshot(this.history.pop());
        this.showToast('已撤销');
      },
      redo() {
        if (!this.future.length) { this.showToast('没有可重做的操作'); return; }
        this.history.push(this.snapshot());
        this.restoreSnapshot(this.future.pop());
        this.showToast('已重做');
      },

      onKeydown(e) {
        const tag = (e.target && e.target.tagName || '').toLowerCase();
        const typing = tag === 'input' || tag === 'textarea' || tag === 'select' || (e.target && e.target.isContentEditable);
        if ((e.metaKey || e.ctrlKey) && (e.key === 'z' || e.key === 'Z')) {
          e.preventDefault();
          if (e.shiftKey) this.redo(); else this.undo();
          return;
        }
        if (typing) return;
        if (this.modal.kind || this.confirm.show) return;
        if (this.selectedKnot >= 0 && (e.key === 'Delete' || e.key === 'Backspace')) {
          e.preventDefault();
          this.removeKnot(this.selectedKnot);
          return;
        }
        const nudges = { ArrowUp: [0.01, 0], ArrowDown: [-0.01, 0], ArrowRight: [0, 1], ArrowLeft: [0, -1] };
        if (nudges[e.key] && this.selectedKnot >= 0 && this.activeCurve) {
          e.preventDefault();
          if (!e.repeat) this.pushHistory();
          const [dh, dqDir] = nudges[e.key];
          const k = this.activeCurve.knots[this.selectedKnot];
          const hStep = e.shiftKey ? 0.05 : 0.01;
          const qStep = Math.max(1, k.q * 0.004) * (e.shiftKey ? 5 : 1);
          const c = this.constrainKnot(this.selectedKnot, k.h + dh * hStep * (dh !== 0 ? 1 : 0), k.q + dqDir * qStep);
          k.h = Math.round(c.h * 1000) / 1000;
          k.q = Math.round(c.q * 100) / 100;
        }
      },

      /* ================= 选择 ================= */
      selectPeriod(id) {
        if (!this.state.ui) this.state.ui = {};
        this.state.ui.activePeriodId = id;
        const first = this.curves.find((c) => c.periodId === id);
        this.activeCurveId = first ? first.id : null;
        this.selectedKnot = -1;
      },
      selectCurve(id) {
        this.activeCurveId = id;
        if (this.state.ui) this.state.ui.activeCurveId = id;
        this.selectedKnot = -1;
      },

      /* ================= 几何映射 ================= */
      niceStep(raw) {
        if (raw <= 0 || !isFinite(raw)) return 100;
        const pow = Math.pow(10, Math.floor(Math.log10(raw)));
        const n = raw / pow;
        const f = n <= 1 ? 1 : n <= 2 ? 2 : n <= 2.5 ? 2.5 : n <= 5 ? 5 : 10;
        return f * pow;
      },
      X(q) { const g = this.G; return g.ml + ((+q - g.x0) / (g.x1 - g.x0)) * g.pw; },
      Y(h) { const g = this.G; return g.mt + ((g.y1 - +h) / (g.y1 - g.y0)) * g.ph; },
      linePath(pts) {
        return pts.map((p, i) => `${i === 0 ? 'M' : 'L'}${this.X(p.q).toFixed(1)},${this.Y(p.h).toFixed(1)}`).join(' ');
      },
      curvePath(c) { return this.linePath(RM.samples(c.knots || [], 200)); },
      toData(e) {
        const svg = this.$refs.svg;
        const ctm = svg.getScreenCTM();
        const pt = new DOMPoint(e.clientX, e.clientY).matrixTransform(ctm.inverse());
        const g = this.G;
        return {
          q: g.x0 + ((pt.x - g.ml) / g.pw) * (g.x1 - g.x0),
          h: g.y1 - ((pt.y - g.mt) / g.ph) * (g.y1 - g.y0),
        };
      },
      clientOfSvg(x, y) {
        return new DOMPoint(x, y).matrixTransform(this.$refs.svg.getScreenCTM());
      },

      /* ================= 拖拽改线 ================= */
      startKnotDrag(e, i) {
        e.preventDefault();
        this.pushHistory();
        this.selectedKnot = i;
        this.drag = { index: i };
        this.bindDrag();
      },
      startCurveDrag(e) {
        e.preventDefault();
        const d = this.toData(e);
        const c = this.activeCurve;
        if (!c) return;
        // 就近抓已有节点（按屏幕像素距离）
        let best = -1, bestD = 15;
        c.knots.forEach((k, i) => {
          const cp = this.clientOfSvg(this.X(k.q), this.Y(k.h));
          const dist = Math.hypot(cp.x - e.clientX, cp.y - e.clientY);
          if (dist < bestD) { bestD = dist; best = i; }
        });
        this.pushHistory();
        let idx = best;
        if (idx < 0) {
          const h = clamp(d.h, this.G.y0 + 0.02, this.G.y1 - 0.02);
          const q = RM.qAtH(c, h);
          idx = c.knots.findIndex((k) => k.h > h);
          if (idx < 0) idx = c.knots.length;
          c.knots.splice(idx, 0, { h: Math.round(h * 1000) / 1000, q: Math.round(q * 100) / 100, ext: false });
          this.selectedKnot = idx;
        } else {
          this.selectedKnot = idx;
        }
        this.drag = { index: idx };
        this.bindDrag();
      },
      bindDrag() {
        this._move = (ev) => this.onDragMove(ev);
        this._up = () => this.onDragEnd();
        window.addEventListener('pointermove', this._move);
        window.addEventListener('pointerup', this._up, { once: true });
        window.addEventListener('pointercancel', this._up, { once: true });
      },
      constrainKnot(i, h, q) {
        const ks = this.activeCurve.knots;
        h = clamp(h, this.G.y0 + 0.02, this.G.y1 - 0.02);
        q = clamp(q, 0.5, 1e7);
        const prev = ks[i - 1], next = ks[i + 1];
        if (prev) h = Math.max(h, prev.h + 0.02);
        if (next) h = Math.min(h, next.h - 0.02);
        if (prev) q = Math.max(q, prev.q * 1.001 + 0.05);
        if (next) q = Math.min(q, next.q * 0.999 - 0.05);
        return { h, q };
      },
      onDragMove(e) {
        if (!this.drag || !this.activeCurve) return;
        const d = this.toData(e);
        const i = this.drag.index;
        const k = this.activeCurve.knots[i];
        if (!k) return;
        const c = this.constrainKnot(i, d.h, d.q);
        k.h = Math.round(c.h * 1000) / 1000;
        k.q = Math.round(c.q * 100) / 100;
      },
      onDragEnd() {
        if (this._move) window.removeEventListener('pointermove', this._move);
        this.drag = null;
        this.scheduleSave();
      },
      removeKnot(i) {
        const c = this.activeCurve;
        if (!c) return;
        if (c.knots.length <= 2) { this.showToast('每条曲线至少保留 2 个节点'); return; }
        this.pushHistory();
        c.knots.splice(i, 1);
        this.selectedKnot = Math.min(this.selectedKnot, c.knots.length - 1);
        this.scheduleSave();
      },

      onExtInput(e) {
        const v = parseFloat(e.target.value);
        const c = this.activeCurve;
        if (!c) return;
        const hMax = this.activeHMax;
        if (hMax === null) return;
        const rebuilt = RM.withExtension(c, hMax, v);
        c.knots = rebuilt.knots;
        c.extExtra = v;
        c.extHMeasMax = hMax;
        this.selectedKnot = -1;
      },

      /* ================= 定线动作 ================= */
      async autofitActive() {
        const c = this.activeCurve;
        if (!c) return;
        if (this.activePoints.length < 3) { this.showToast('当前曲线归属测点太少，无法自动定线'); return; }
        this.pushHistory();
        const extra = this.extSlider;
        let knots = null;
        try {
          const r = await this.api('/api/autofit', { method: 'POST', body: JSON.stringify({ points: this.activePoints, method: 'center' }) });
          knots = r.knots;
        } catch (e) {
          knots = RM.autofitKnots(this.activePoints);
          this.apiOk = false;
        }
        if (!knots || !knots.length) { this.showToast('自动定线失败：无有效测点'); return; }
        c.knots = knots;
        if (extra > 0 && this.activeHMax !== null) {
          c.knots = RM.withExtension({ knots }, this.activeHMax, extra).knots;
        }
        c.extExtra = extra;
        this.selectedKnot = -1;
        this.showToast('已按点群中心法自动定线，右侧三项检验已刷新');
        this.scheduleSave();
      },

      splitByPhase() {
        const p = this.activePeriod;
        if (!p) return;
        this.pushHistory();
        let rise = this.curves.find((c) => c.periodId === p.id && c.branch === 'rising');
        let fall = this.curves.find((c) => c.periodId === p.id && c.branch === 'falling');
        const rp = this.periodPoints.filter((x) => x.phase === 'rising' || x.phase === 'peak');
        const fp = this.periodPoints.filter((x) => x.phase === 'falling' || x.phase === 'steady');
        if (!rise) {
          rise = {
            id: 'c-' + p.id + '-rise', periodId: p.id, name: p.index + ' 涨水支线',
            branch: 'rising', color: PHASE_COLOR.rising, knots: [], pointIds: [], note: '按涨水相测点自动分枝定线',
          };
          this.state.curves.push(rise);
        }
        if (!fall) {
          fall = {
            id: 'c-' + p.id + '-fall', periodId: p.id, name: p.index + ' 落水支线',
            branch: 'falling', color: PHASE_COLOR.falling, knots: [], pointIds: [], note: '按落水（含稳水）测点自动分枝定线',
          };
          this.state.curves.push(fall);
        }
        rise.pointIds = rp.map((x) => x.id);
        fall.pointIds = fp.map((x) => x.id);
        rise.knots = RM.autofitKnots(rp);
        fall.knots = RM.autofitKnots(fp);
        this.activeCurveId = rise.id;
        if (this.state.ui) this.state.ui.activeCurveId = rise.id;
        this.selectedKnot = -1;
        this.showToast(`已拆分：涨水线 ${rp.length} 点、落水线 ${fp.length} 点，均已自动定线`);
        this.scheduleSave();
      },

      addCurve() {
        const p = this.activePeriod;
        if (!p) return;
        this.pushHistory();
        const n = this.activePeriodCurves.length + 1;
        const c = {
          id: 'c-' + p.id + '-new-' + Date.now().toString(36),
          periodId: p.id,
          name: '新曲线 ' + n,
          branch: 'all',
          color: PERIOD_COLORS[n % PERIOD_COLORS.length] || '#0b5cad',
          knots: RM.autofitKnots(this.periodPoints),
          pointIds: this.periodPoints.map((x) => x.id),
          note: '',
        };
        this.state.curves.push(c);
        this.activeCurveId = c.id;
        if (this.state.ui) this.state.ui.activeCurveId = c.id;
        this.selectedKnot = -1;
        this.showToast('已新建曲线，可拖动节点塑形，或在“测点数据”中调整归属');
        this.scheduleSave();
      },

      askDeleteCurve() {
        const c = this.activeCurve;
        if (!c) return;
        this.openConfirm('删除曲线', `确定删除「${c.name}」吗？其测点数据保留，仅删除该定线。`, () => {
          this.pushHistory();
          const idx = this.state.curves.findIndex((x) => x.id === c.id);
          if (idx >= 0) this.state.curves.splice(idx, 1);
          const next = this.activePeriodCurves[0];
          this.activeCurveId = next ? next.id : null;
          this.selectedKnot = -1;
          this.showToast('曲线已删除');
        });
      },

      /* ================= 分期管理 ================= */
      openPeriodModal() { this.modal.kind = 'period'; },
      addPeriod() {
        const f = this.periodForm;
        if (!f.name.trim()) { this.showToast('请填写分期名称'); return; }
        this.pushHistory();
        const n = this.periods.length;
        const p = {
          id: 'p-' + Date.now().toString(36),
          index: CN_INDEX[n] || String(n + 1),
          name: f.name.trim(),
          start: f.start || '', end: f.end || '',
          color: PERIOD_COLORS[n % PERIOD_COLORS.length],
          note: f.note || '',
          highWaterMark: null,
        };
        this.state.periods.push(p);
        this.periodForm = { name: '', start: '', end: '', note: '' };
        this.modal.kind = null;
        this.selectPeriod(p.id);
        this.showToast('已新增分期，可在“测点数据”中录入或导入该期测点');
        this.scheduleSave();
      },
      askDeletePeriod(pid) {
        const p = this.periods.find((x) => x.id === pid);
        if (!p) return;
        this.openConfirm('删除分期', `将删除「${p.name}」及其全部曲线与 ${this.periodPointCount(pid)} 个测点，确定？`, () => {
          this.pushHistory();
          this.state.periods = this.state.periods.filter((x) => x.id !== pid);
          this.state.curves = this.state.curves.filter((c) => c.periodId !== pid);
          this.state.points = this.state.points.filter((x) => x.periodId !== pid);
          if (this.activePeriodId === pid) {
            const first = this.periods[0];
            this.selectPeriod(first ? first.id : null);
          }
          this.showToast('分期已删除');
        });
      },

      /* ================= 测点管理 ================= */
      openPoints() { this.modal.kind = 'points'; },
      addPoint() {
        const f = this.pointForm;
        const h = parseFloat(f.h), q = parseFloat(f.q);
        if (!f.t.trim() || !(h > 0) || !(q > 0)) { this.showToast('请完整填写时间、水位(>0)、流量(>0)'); return; }
        this.pushHistory();
        const id = 'pt-manual-' + Date.now().toString(36) + Math.floor(Math.random() * 1e3);
        const p = {
          id, periodId: this.activePeriodId, t: f.t.trim(), h: Math.round(h * 100) / 100,
          q: Math.round(q * 10) / 10, phase: f.phase || 'steady', event: f.event || 'manual', method: '人工录入',
        };
        this.state.points.push(p);
        if (this.activeCurve && !this.activeCurve.pointIds.includes(id)) this.activeCurve.pointIds.push(id);
        this.pointForm.t = ''; this.pointForm.h = ''; this.pointForm.q = '';
        this.showToast('测点已添加并纳入当前曲线');
        this.scheduleSave();
      },
      removePoint(id) {
        this.openConfirm('删除测点', '确定删除该实测点？它会同时从所有曲线的归属中移除。', () => {
          this.pushHistory();
          this.state.points = this.state.points.filter((p) => p.id !== id);
          for (const c of this.state.curves) c.pointIds = c.pointIds.filter((x) => x !== id);
          this.showToast('测点已删除');
        });
      },
      toggleMembership(pid) {
        const c = this.activeCurve;
        if (!c) return;
        this.pushHistory();
        const i = c.pointIds.indexOf(pid);
        if (i >= 0) c.pointIds.splice(i, 1); else c.pointIds.push(pid);
        this.scheduleSave();
      },
      changePhase(p, ev) { p.phase = ev.target.value; this.scheduleSave(); },
      onCsvFile(e) {
        const file = e.target.files && e.target.files[0];
        if (!file) return;
        const rd = new FileReader();
        rd.onload = () => { this.csvText = String(rd.result || ''); };
        rd.readAsText(file, 'UTF-8');
      },
      normalizePhase(v) {
        const s = String(v || '').trim().toLowerCase();
        if (/涨|rising|^r$|rise/.test(s)) return 'rising';
        if (/落|falling|^f$|fall|退/.test(s)) return 'falling';
        if (/峰|peak|crest/.test(s)) return 'peak';
        if (/稳|steady|stable|^s$/.test(s)) return 'steady';
        return 'steady';
      },
      importCsv() {
        const text = this.csvText;
        if (!text.trim()) { this.importMsg = { cls: 'err', text: '请先粘贴或选择 CSV 内容' }; return; }
        const lines = text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
        let idx = { t: 0, h: 1, q: 2, phase: 3 };
        let dataLines = lines;
        const first = lines[0].split(/[,\t;]|，/).map((s) => s.trim().toLowerCase());
        if (/时间|time|date/.test(first[0] || '') && /水位|stage|^h$/.test(first[1] || '')) {
          const find = (re) => first.findIndex((c) => re.test(c));
          const ti = find(/时间|time|date/), hi = find(/水位|stage|^h$|height/), qi = find(/流量|discharge|^q$|flow/), pi = find(/水相|phase|涨落/);
          idx = { t: ti >= 0 ? ti : 0, h: hi >= 0 ? hi : 1, q: qi >= 0 ? qi : 2, phase: pi };
          dataLines = lines.slice(1);
        }
        const added = [];
        let bad = 0;
        this.pushHistory();
        for (const line of dataLines) {
          const cells = line.split(/[,\t;]|，|\s{2,}/).map((s) => s.trim().replace(/^["']|["']$/g, ''));
          const t = cells[idx.t] || '';
          const h = parseFloat(cells[idx.h]);
          const q = parseFloat(cells[idx.q]);
          if (!t || !(h > 0) || !(q > 0)) { bad++; continue; }
          const phase = idx.phase >= 0 && cells[idx.phase] ? this.normalizePhase(cells[idx.phase]) : 'steady';
          const id = 'pt-csv-' + Date.now().toString(36) + '-' + added.length;
          const p = { id, periodId: this.activePeriodId, t, h: Math.round(h * 100) / 100, q: Math.round(q * 10) / 10, phase, event: 'csv-import', method: 'CSV导入' };
          this.state.points.push(p);
          added.push(p);
          if (this.activeCurve && !this.activeCurve.pointIds.includes(id)) this.activeCurve.pointIds.push(id);
        }
        this.importMsg = {
          cls: added.length ? 'ok' : 'err',
          text: `成功导入 ${added.length} 个测点到「${this.activePeriod.name}」并纳入当前曲线` + (bad ? `；${bad} 行因字段缺失/数值非法被跳过` : ''),
        };
        if (added.length) { this.csvText = ''; this.showToast(`已导入 ${added.length} 个测点`); this.scheduleSave(); }
      },
      exportCsv() {
        const head = '时间,水位H(m),流量Q(m3/s),水相,事件,方法';
        const rows = this.periodPoints.map((p) => [p.t, p.h, p.q, PHASE_LABEL[p.phase] || p.phase, p.event || '', p.method || ''].join(','));
        this.download(`测点_${this.activePeriod.id}_${new Date().toISOString().slice(0, 10)}.csv`, '﻿' + [head].concat(rows).join('\n'), 'text/csv;charset=utf-8');
        this.showToast('已导出本期 CSV');
      },

      /* ================= 报告 ================= */
      exportReport() {
        const ev = this.evaluation;
        const c = this.activeCurve, p = this.activePeriod, st = this.station;
        if (!ev || !c || !p) { this.showToast('请先选择一条曲线'); return; }
        const gateRow = (name, g, crit) => `<tr><td>${name}</td><td>${g.pass === null ? '—' : (g.pass ? '通过' : '不通过')}</td><td>${crit}</td></tr>`;
        const rows = ev.rows.map((r) => `<tr><td>${r.t || ''}</td><td>${r.h.toFixed(2)}</td><td>${r.q.toFixed(1)}</td><td>${r.qc.toFixed(1)}</td><td style="color:${r.pct >= 0 ? '#2f9e44' : '#0b5cad'}">${r.pct >= 0 ? '+' : ''}${r.pct.toFixed(2)}%</td><td>${r.sign > 0 ? '+' : r.sign < 0 ? '−' : '0'}</td></tr>`).join('\n');
        const html = `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>定线检验报告</title>
<style>body{font-family:"PingFang SC","Microsoft YaHei",sans-serif;max-width:960px;margin:24px auto;color:#1c2733;padding:0 20px;line-height:1.6}
h1{font-size:22px;border-bottom:3px solid #0b5cad;padding-bottom:10px}h2{font-size:16px;margin-top:26px;color:#0b5cad;border-left:5px solid #0b5cad;padding-left:9px}
table{border-collapse:collapse;width:100%;font-size:12.5px;margin:8px 0}th,td{border:1px solid #dce3ec;padding:5px 8px;text-align:right}th:first-child,td:first-child{text-align:left}th{background:#f1f5f9}
.ok{color:#2f9e44;font-weight:700}.bad{color:#e03131;font-weight:700}.meta{background:#f8fafc;border:1px solid #e9eef5;border-radius:8px;padding:10px 16px;font-size:13px}
.banner{padding:12px 16px;border-radius:8px;font-weight:700;margin:14px 0} .banner.ok{background:#ebfbee;color:#1b6b2c;border:1px solid #b2e2bc}.banner.bad{background:#fff0f0;color:#b02020;border:1px solid #f3c2c2}
small{color:#8494a6}</style></head><body>
<h1>水位流量关系曲线定线检验报告</h1>
<div class="meta">
<b>${st.name}</b>（站码 ${st.code}）· ${st.river} · ${st.year} 年度汛后整编<br>
分期：${p.index} ${p.name}（${p.start} ~ ${p.end}）<br>
曲线：${c.name}（${BRANCH_LABEL[c.branch] || c.branch}）· 归属测点 ${ev.n} 个 · 站类：${ev.metrics.classLabel}<br>
生成时间：${new Date().toLocaleString('zh-CN')}　计算：PHP 后端 / 浏览器同构库（公式一致）
</div>
<div class="banner ${ev.allPass ? 'ok' : 'bad'}">${ev.allPass ? '三关结论：符号检验、适线检验、偏离数值检验均接受原假设，定线正确。' : '三关结论：' + this.failedGateNames + ' 未通过，应修改曲线后重检。'}</div>
<h2>一、三项检验</h2>
<table><thead><tr><th>检验</th><th>结论</th><th>统计量与临界值</th></tr></thead><tbody>
<tr><td>符号检验（α=0.25）</td><td class="${ev.sign.pass ? 'ok' : 'bad'}">${ev.sign.verdict}</td><td>n+=${ev.sign.nPlus}，n−=${ev.sign.nMinus}，零=${ev.sign.nZero}；u=${ev.sign.u} &lt; u₁₋α/₂=1.15</td></tr>
<tr><td>适线检验（α=0.05 单侧）</td><td class="${ev.fit.pass ? 'ok' : 'bad'}">${ev.fit.verdict}</td><td>按水位排序符号变换 k=${ev.fit.changes}（期望≈${ev.fit.expected}）；u=${ev.fit.u} &lt; 1.64${ev.fit.needTest ? '' : '（变换充分，免验）'}</td></tr>
<tr><td>偏离数值检验（α=0.10 双尾）</td><td class="${ev.dev.pass ? 'ok' : 'bad'}">${ev.dev.verdict}</td><td>p̄=${ev.dev.pBarPct}%，s=${ev.dev.sdPct}%；t=${ev.dev.t}，|t| &lt; t临界=${ev.dev.tCrit}（df=${ev.dev.df}）</td></tr>
</tbody></table>
<h2>二、定线精度与绳套诊断</h2>
<table><tbody>
<tr><th>系统误差（平均相对偏离）</th><td>${ev.metrics.sysPct}%（限 ±${ev.metrics.sysLimitPct}%）${ev.metrics.sysPass ? ' 合格' : ' 超限'}</td></tr>
<tr><th>随机不确定度 ≈ 2Se</th><td>${ev.metrics.randPct}%（限 ±${ev.metrics.randLimitPct}%）</td></tr>
<tr><th>绳套诊断</th><td>${ev.loop.suspected ? '疑似涨落绳套：' + ev.loop.reason : ev.loop.reason}（平均分离 ${ev.loop.meanSepPct ?? '—'}%）</td></tr>
<tr><th>高水外延</th><td>实测水位 ${ev.extension.hMin}~${ev.extension.hMax} m，变幅 ${ev.extension.range.toFixed(2)} m，规范 30% 上限 ${ev.extension.cap30.toFixed(2)} m；当前外延 ${this.extSlider.toFixed(2)} m（占 ${this.extRatioPct}%）——${this.extTier.text}</td></tr>
</tbody></table>
${p.highWaterMark ? `<p>调查最高水位标记：${p.highWaterMark.label}</p>` : ''}
<h2>三、测点偏离明细（按水位排序）</h2>
<table><thead><tr><th>时间</th><th>H(m)</th><th>Q实测</th><th>Q曲线</th><th>相对偏离</th><th>符号</th></tr></thead><tbody>${rows}</tbody></table>
<p><small>检验公式与临界值依据 SL 247-1999《水文资料整编规范》§2.4.1（SL/T 247-2020 §5.4.1 沿用）、表2.4.1-1/2 及 T/HBSL《时序型水文定线技术规程》附录C；高水延长幅度依据规范“高水延长部分不应超过当年实测流量所占水位变幅的 30%”。本报告由定线工具自动生成，供整编校核使用。</small></p>
</body></html>`;
        this.download(`定线检验报告_${p.id}_${c.id}.html`, html, 'text/html;charset=utf-8');
        this.showToast('检验报告 HTML 已下载');
      },

      download(filename, text, mime) {
        const blob = new Blob([text], { type: mime });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url; a.download = filename;
        document.body.appendChild(a); a.click(); a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 3000);
      },

      /* ================= 提示 / 杂项 ================= */
      phaseColor(ph) { return PHASE_COLOR[ph] || '#868e96'; },
      phaseLabel(ph) { return PHASE_LABEL[ph] || ph || '—'; },
      branchLabel(b) { return BRANCH_LABEL[b] || b || '自定义'; },
      isMember(p) { return !!(this.activeCurve && this.activeCurve.pointIds.includes(p.id)); },
      cardCls(pass) { return pass === null || pass === undefined ? '' : (pass ? 'card-ok' : 'card-bad'); },
      iconOf(pass) { return pass === null || pass === undefined ? '–' : (pass ? '✓' : '✕'); },
      periodPointCount(pid) { return this.points.filter((p) => p.periodId === pid).length; },
      curvesOfPeriod(pid) { return this.curves.filter((c) => c.periodId === pid); },
      curveGateStatus(cid) {
        const c = this.curves.find((x) => x.id === cid);
        if (!c) return [];
        const pts = this.points.filter((p) => c.pointIds.includes(p.id));
        const loopPts = this.points.filter((p) => p.periodId === c.periodId);
        return RM.evaluate(c, pts, this.station.class || 'II', loopPts).gates;
      },
      periodStatus(pid) {
        const cs = this.curvesOfPeriod(pid);
        let applicable = 0, passed = 0, failed = 0;
        for (const c of cs) {
          const pts = this.points.filter((p) => c.pointIds.includes(p.id));
          const ev = RM.evaluate(c, pts, this.station.class || 'II', this.points.filter((p) => p.periodId === pid));
          if (ev.applicable) { applicable++; if (ev.allPass) passed++; else failed++; }
        }
        if (!applicable) return { cls: 'na', icon: '–', text: '测点不足 10 个，未做三检' };
        if (failed === 0) return { cls: 'ok', icon: '✓', text: '该分期全部曲线三关通过' };
        if (passed > 0) return { cls: 'partial', icon: '◐', text: passed + ' 条线通过，' + failed + ' 条未过' };
        return { cls: 'bad', icon: '✕', text: '该分期曲线三关未通过' };
      },
      showTip(p, e) {
        const rect = this.$refs.chartWrap.getBoundingClientRect();
        const row = this.evaluation && this.evaluation.rows.find((r) => r.id === p.id);
        const member = this.isMember(p);
        this.tip.title = `${p.t || '—'} · ${this.phaseLabel(p.phase)}${p.event ? ' · ' + p.event : ''}`;
        this.tip.body = `水位 <b>${(+p.h).toFixed(2)}</b> m<br>实测流量 <b>${(+p.q).toFixed(1)}</b> m³/s`
          + (member && row ? `<br>线查流量 <b>${row.qc.toFixed(1)}</b> · 偏离 <b>${row.pct >= 0 ? '+' : ''}${row.pct.toFixed(2)}%</b>`
            : '<br><span style="opacity:.72">未纳入当前曲线</span>');
        this.tip.x = clamp(e.clientX - rect.left + 14, 8, rect.width - 190);
        this.tip.y = clamp(e.clientY - rect.top + 12, 8, rect.height - 120);
        this.tip.visible = true;
        this.hoverPointId = p.id;
      },
      moveTip(e) {
        if (!this.tip.visible) return;
        const rect = this.$refs.chartWrap.getBoundingClientRect();
        this.tip.x = clamp(e.clientX - rect.left + 14, 8, rect.width - 190);
        this.tip.y = clamp(e.clientY - rect.top + 12, 8, rect.height - 120);
      },
      hideTip() { this.tip.visible = false; this.hoverPointId = null; },
      onPointClick(p) { this.hoverPointId = p.id; },

      openConfirm(title, message, cb) {
        this.confirm = { show: true, title, message };
        this._confirmCb = cb;
      },
      async runConfirm() {
        this.confirm.show = false;
        const cb = this._confirmCb;
        this._confirmCb = null;
        if (typeof cb === 'function') {
          try { await cb(); } catch (e) { this.showToast('操作失败：' + e.message); }
        }
      },
      showToast(msg) {
        this.toast = msg;
        clearTimeout(this._toastTimer);
        this._toastTimer = setTimeout(() => { this.toast = ''; }, 2600);
      },
    },
  }).mount('#app');
})();
