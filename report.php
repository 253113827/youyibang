<?php
/* 有医帮 · 业绩报表（阶段二第 7 项）
 * 维度：医生业绩 / 项目构成 / 标签人群 / 时段热力 / 复诊周期 / 环比对比 / 日趋势
 * 口径全部由 api.php?act=report_perf 计算，本页不做任何金额重算，避免前后端两套数字。
 */
require __DIR__ . '/config.php';
require __DIR__ . '/lib/perm.php'; /* 缓存清理按钮仅管理员可见，判定走与 api.php 同一份矩阵 */
need_login();
$isAdmin = can('*');
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>业绩报表 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
body{background:#f5f6f7;color:#1f2d3d}
.wrap{max-width:1240px;margin:0 auto;padding:14px}
.bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:12px;background:#fff;padding:10px 12px;border-radius:10px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.bar h1{font-size:17px;margin:0 14px 0 0}
.bar input[type=date]{padding:7px 9px;border:1px solid #dde1e6;border-radius:6px;font:inherit;font-size:13px}
.bar select{padding:7px 9px;border:1px solid #dde1e6;border-radius:6px;font:inherit;font-size:13px;background:#fff}
.qk{display:flex;gap:4px;flex-wrap:wrap}
.qk button{font-size:12px;padding:5px 9px;border:1px solid #dde1e6;background:#fff;border-radius:6px;color:#66707a;cursor:pointer}
.qk button:hover{border-color:#2e9159;color:#1f6f43}
.scope{font-size:12px;padding:4px 9px;border-radius:12px;background:#e8f4ec;color:#1f6f43;display:none}
.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:12px}
.kpi{background:#fff;border-radius:10px;padding:11px 12px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:19px;color:#1f2d3d;letter-spacing:-.3px}
.kpi span.t{font-size:11px;color:#8a929b;display:block;margin-bottom:2px}
.dl{font-size:11px;margin-top:4px;display:inline-block;padding:1px 6px;border-radius:8px}
.dl.up{background:#fdecec;color:#c0392b}
.dl.dn{background:#e8f4ec;color:#1f7a45}
.dl.neu{background:#f0f2f5;color:#8a929b}
.card{background:#fff;border-radius:10px;padding:14px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:12px}
.card h3{font-size:15px;margin:0 0 4px}
.card .sub{font-size:11px;color:#8a929b;margin-bottom:10px;line-height:1.6}
.two{display:grid;grid-template-columns:1fr 1fr;gap:12px}
table.dt{width:100%;border-collapse:collapse}
table.dt th,table.dt td{padding:8px 9px;border-bottom:1px solid #f0f2f5;font-size:13px;text-align:left;white-space:nowrap}
table.dt th{background:#fafbfc;color:#66707a;font-weight:600;font-size:12px}
table.dt tr:hover td{background:#f8fbfa}
table.dt td.num{text-align:right}
.bar-row{display:flex;align-items:center;gap:8px;margin:6px 0;font-size:12px}
.bar-row .lbl{width:110px;color:#66707a;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar-row .track{flex:1 1 auto;height:14px;background:#f1f3f5;border-radius:3px;overflow:hidden;min-width:60px}
.bar-row .track .bar{display:block;height:14px;background:#2e9159;border-radius:3px;min-width:2px}
.bar-row .val{color:#1f2d3d;flex:none;width:120px;text-align:right}
.empty{color:#99a1ad;font-size:13px;padding:8px 0}
.heat{display:grid;grid-template-columns:34px repeat(24,1fr);gap:2px;font-size:9px}
.heat .hl{color:#8a929b;text-align:right;padding-right:3px;line-height:26px}
.heat .hc{height:26px;border-radius:2px;background:#f4f6f7;position:relative}
.heat .hx{color:#8a929b;text-align:center;line-height:16px}
.drill{color:#1f6f43;cursor:pointer;text-decoration:none}
.drill:hover{text-decoration:underline}
.legend{font-size:11px;color:#8a929b;margin-top:6px}
@media (max-width:900px){.kpis{grid-template-columns:repeat(2,1fr)}.two{grid-template-columns:1fr}}
</style>
<link rel="stylesheet" href="assets/mobile.css?v=1">
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <a href="reception.php">门诊</a>
  <a href="index.php">医案问诊</a>
  <a href="patients.php">患者管理</a>
  <a href="analytics.php">数据分析</a>
  <a class="act" href="report.php">业绩报表</a>
  <span class="right"><a href="account.php">我的账号</a> <a href="logout.php">退出</a></span>
</nav>

<div class="wrap">
  <div class="bar">
    <h1>📈 业绩报表</h1>
    <label style="font-size:12px;color:#66707a">起<input type="date" id="from"></label>
    <label style="font-size:12px;color:#66707a">止<input type="date" id="to"></label>
    <div class="qk">
      <button onclick="quick(7)">近7天</button>
      <button onclick="quick(30)">近30天</button>
      <button onclick="quick(90)">近90天</button>
      <button onclick="thisMonth()">本月</button>
      <button onclick="lastMonth()">上月</button>
      <button onclick="thisYear()">本年</button>
    </div>
    <select id="docSel" onchange="onDocSel()"><option value="0">全院（不按医生下钻）</option></select>
    <button class="btn primary sm" onclick="load()">应用</button>
    <a class="btn sm" id="expBtn" href="#" style="text-decoration:none">导出 CSV</a>
    <span class="scope" id="scopeTip"></span>
    <span id="msg" style="font-size:12px;color:#8a929b"></span>
  </div>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card" id="sec-doctor">
    <h3>👨‍⚕️ 医生业绩榜</h3>
    <div class="sub">收入按就诊记账口径（含未收款），占比为区间内收入份额。点医生姓名可下钻到该医生业绩。</div>
    <table class="dt"><thead><tr><th>#</th><th>医生</th><th>就诊人次</th><th>就诊患者</th><th>收入</th><th>占比</th><th>客单价</th><th>初诊/复诊</th><th>复诊率</th></tr></thead>
    <tbody id="docBody"></tbody></table>
  </div>

  <div class="two">
    <div class="card" id="sec-item-book">
      <h3>💰 项目构成（记账口径）</h3>
      <div class="sub">按就诊费用字段拆分，合计等于区间收入。</div>
      <div id="itemBook"></div>
    </div>
    <div class="card" id="sec-item-charged">
      <h3>🧾 收费明细口径（已收款单据）</h3>
      <div class="sub">仅统计 charge_orders 状态为已收款且收款时间落在区间的明细，与记账口径不等价，勿混用。</div>
      <div id="itemCharged"></div>
    </div>
  </div>

  <div class="card" id="sec-tag">
    <h3>🏷 标签人群贡献</h3>
    <div class="sub">按患者标签统计该人群在区间的就诊与消费；同一患者可属多个标签，标签间金额不可直接相加。</div>
    <table class="dt"><thead><tr><th>标签</th><th>就诊患者</th><th>就诊人次</th><th>消费合计</th><th>人均消费</th></tr></thead>
    <tbody id="tagBody"></tbody></table>
  </div>

  <div class="card" id="sec-heat">
    <h3>🕐 就诊时段热力（星期 × 小时）</h3>
    <div class="sub">颜色越深人次越多，用于排班与号源设置参考；悬停可见人次与金额。</div>
    <div class="heat" id="heat"></div>
    <div class="legend" id="heatLegend"></div>
  </div>

  <div class="two">
    <div class="card" id="sec-gap">
      <h3>🔁 初诊后复诊周期</h3>
      <div class="sub">区间内初诊患者到下一次就诊的间隔天数分布，反映疗效黏性与随访节奏。</div>
      <div id="gap"></div>
    </div>
    <div class="card" id="sec-daily">
      <h3>📅 日就诊与收入</h3>
      <div class="sub">区间内按日人次与收入，柱高为收入。</div>
      <div id="daily"></div>
    </div>
  </div>

  <div class="card" id="sec-aicache">
    <h3>🤖 AI 生成与缓存命中率
      <?php if ($isAdmin): ?><button class="qkbtn" id="purgeBtn" onclick="purgeCache()" style="float:right;font-size:12px;padding:4px 9px;border:1px solid #dde1e6;background:#fff;border-radius:6px;color:#66707a;cursor:pointer">清理缓存</button><?php endif; ?>
    </h3>
    <div class="sub">同参数 15 分钟内复用缓存，命中即不调大模型。「实际生成」次数等于真实 LLM 调用次数，命中率 = 复用 /（复用 + 生成），近 7 日口径。</div>
    <div id="aiCacheBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<script>
const A = 'api.php?act=';
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = v => '¥' + Number(v || 0).toLocaleString('zh-CN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const num = v => Number(v || 0).toLocaleString('zh-CN');
/* 条宽：值为 0 时宽度为 0（不出条），非 0 时保底 0.5% 以便可见 */
const bw = (v, max) => (Number(v) > 0 ? Math.max(0.5, Number(v) / Math.max(Number(max), 1) * 100) : 0);
let DOCID = 0;

function ymd(d) { const p = n => String(n).padStart(2, '0'); return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()); }
function quick(n) {
  const to = new Date(); const from = new Date(); from.setDate(from.getDate() - (n - 1));
  $('from').value = ymd(from); $('to').value = ymd(to); DOCID = 0; $('docSel').value = '0'; load();
}
function thisMonth() {
  const d = new Date(); $('from').value = ymd(new Date(d.getFullYear(), d.getMonth(), 1));
  $('to').value = ymd(d); DOCID = 0; $('docSel').value = '0'; load();
}
function lastMonth() {
  const d = new Date(); const f = new Date(d.getFullYear(), d.getMonth() - 1, 1);
  const t = new Date(d.getFullYear(), d.getMonth(), 0);
  $('from').value = ymd(f); $('to').value = ymd(t); DOCID = 0; $('docSel').value = '0'; load();
}
function thisYear() {
  const d = new Date(); $('from').value = d.getFullYear() + '-01-01'; $('to').value = ymd(d);
  DOCID = 0; $('docSel').value = '0'; load();
}
function onDocSel() { DOCID = Number($('docSel').value || 0); load(); }
function drill(id) { DOCID = Number(id); $('docSel').value = String(id); load(); }

/* 环比标签：涨红跌绿（国内习惯），基期为 0 时不报百分比 */
function dl(d) {
  if (d === null || d === undefined) return '<span class="dl neu">基期无数据</span>';
  const v = Number(d);
  if (v === 0) return '<span class="dl neu">持平</span>';
  const cls = v > 0 ? 'up' : 'dn';
  const arrow = v > 0 ? '▲' : '▼';
  return `<span class="dl ${cls}">${arrow} ${Math.abs(v).toFixed(1)}%</span>`;
}

async function load() {
  const qs = new URLSearchParams({from: $('from').value, to: $('to').value});
  if (DOCID > 0) qs.set('doctor_id', String(DOCID));
  const r = await fetch(A + 'report_perf&' + qs.toString());
  const j = await r.json();
  if (!j.ok) { $('msg').textContent = j.error || '加载失败'; $('kpis').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  $('msg').textContent = j.from + ' ~ ' + j.to + '（对比 ' + j.prev_from + ' ~ ' + j.prev_to + '）';

  /* 医生下拉：用本次返回的医生列表补齐，保持当前选择 */
  const sel = $('docSel');
  const cur = String(DOCID);
  const docs = j.by_doctor || [];
  if (sel.options.length <= 1 || sel.dataset.sig !== docs.map(d => d.doctor_id).join(',')) {
    sel.innerHTML = '<option value="0">全院（不按医生下钻）</option>' +
      docs.map(d => `<option value="${d.doctor_id}">${esc(d.doctor)}</option>`).join('');
    sel.dataset.sig = docs.map(d => d.doctor_id).join(',');
  }
  if (cur !== '0') sel.value = cur;

  const s = j.summary || {}, c = j.compare || {};
  $('kpis').innerHTML = [
    ['就诊人次', num(s.visits) + ' 人次', c.visits && c.visits.delta],
    ['收入合计', money(s.revenue), c.revenue && c.revenue.delta],
    ['净收入（扣退款）', money(s.net_revenue), c.net_revenue && c.net_revenue.delta],
    ['客单价', money(s.avg_fee), c.avg_fee && c.avg_fee.delta],
    ['复诊率', (s.revisit_rate || 0) + '%', c.revisit_rate && c.revisit_rate.delta],
    ['新增患者', num(s.new_patients) + ' 人', c.new_patients && c.new_patients.delta],
    ['已收款金额', money(s.charge_paid), c.charge_paid && c.charge_paid.delta],
    ['退款', num(s.refund_cnt) + ' 笔 / ' + money(s.refund_fee), null],
  ].map(([k, v, d]) => `<div class="kpi"><span class="t">${k}</span><b>${v}</b>${dl(d)}</div>`).join('');

  if (j.scope === 'doctor') {
    $('scopeTip').style.display = 'inline-block';
    $('scopeTip').textContent = '当前仅显示医生 #' + j.doctor_id + ' 的业绩' + (j.scope_note ? '｜' + j.scope_note : '');
  } else { $('scopeTip').style.display = 'none'; }

  $('expBtn').href = A + 'report_export&' + qs.toString();

  /* 医生榜 */
  $('docBody').innerHTML = docs.map((d, i) => `<tr>
    <td>${i + 1}</td>
    <td><a class="drill" onclick="drill(${d.doctor_id})">${esc(d.doctor)}</a></td>
    <td class="num">${num(d.visits)}</td>
    <td class="num">${num(d.patients)}</td>
    <td class="num"><b>${money(d.revenue)}</b></td>
    <td class="num">${d.share}%</td>
    <td class="num">${money(d.avg_fee)}</td>
    <td class="num">${num(d.first_cnt)} / ${num(d.revisit_cnt)}</td>
    <td class="num">${d.revisit_rate}%</td></tr>`).join('') || '<tr><td colspan="9" class="empty">区间内无就诊记录</td></tr>';

  /* 项目（记账口径） */
  const ib = j.item_book || [];
  $('itemBook').innerHTML = ib.length ? ib.map(x => `<div class="bar-row"><span class="lbl">${esc(x.item)}</span>
    <span class="track">${x.share > 0 ? `<span class="bar" style="width:${bw(x.share, 100)}%"></span>` : ''}</span>
    <span class="val">${money(x.amount)} · ${x.share}%</span></div>`).join('') : '<div class="empty">暂无数据</div>';

  /* 项目（收费明细口径） */
  const ic = j.item_charged || [];
  const icMax = Math.max(...ic.map(y => y.amount), 1);
  $('itemCharged').innerHTML = ic.length ? ic.map(x => `<div class="bar-row"><span class="lbl">${esc(x.kind_cn)}</span>
    <span class="track">${x.amount > 0 ? `<span class="bar" style="width:${bw(x.amount, icMax)}%;background:#7bc49a"></span>` : ''}</span>
    <span class="val">${money(x.amount)} · ${x.lines} 行</span></div>`).join('')
    : '<div class="empty">区间内无已收款单据</div>';

  /* 标签人群 */
  const tg = j.by_tag || [];
  $('tagBody').innerHTML = tg.map(x => `<tr><td>${esc(x.tag)}</td><td class="num">${num(x.patients)}</td>
    <td class="num">${num(x.visits)}</td><td class="num"><b>${money(x.fee)}</b></td>
    <td class="num">${money(x.avg_fee)}</td></tr>`).join('') || '<tr><td colspan="5" class="empty">区间内无带标签患者就诊</td></tr>';

  /* 时段热力 */
  const heat = j.heat || [];
  const map = {}; heat.forEach(x => { map[x.w + '_' + x.h] = x; });
  const mx = Math.max(...heat.map(x => x.c), 1);
  const wd = ['周一', '周二', '周三', '周四', '周五', '周六', '周日'];
  let hh = '<div class="hl"></div>' + Array.from({length: 24}, (_, h) => `<div class="hx">${h}</div>`).join('');
  for (let w = 0; w < 7; w++) {
    hh += `<div class="hl">${wd[w]}</div>`;
    for (let h = 0; h < 24; h++) {
      const x = map[w + '_' + h];
      const c = x ? x.c : 0;
      const a = c === 0 ? 0 : Math.max(0.08, Math.min(1, c / mx));
      const bg = c === 0 ? '#f4f6f7' : `rgba(46,145,89,${a.toFixed(2)})`;
      hh += `<div class="hc" style="background:${bg}" title="${wd[w]} ${h}:00 · ${c} 人次${x ? ' · ' + money(x.f) : ''}"></div>`;
    }
  }
  $('heat').innerHTML = hh;
  $('heatLegend').textContent = '峰值 ' + mx + ' 人次；空白格为无就诊';

  /* 复诊周期 */
  const gp = j.revisit_gap || [];
  const gmx = Math.max(...gp.map(x => x.c), 1);
  $('gap').innerHTML = gp.map(x => `<div class="bar-row"><span class="lbl">${esc(x.bucket)}</span>
    <span class="track">${x.c > 0 ? `<span class="bar" style="width:${bw(x.c, gmx)}%;background:${x.bucket === '未复诊' ? '#c9a227' : '#2e9159'}"></span>` : ''}</span>
    <span class="val">${num(x.c)} 人</span></div>`).join('')
    + `<div class="legend">有复诊记录 ${j.revisit_gap_cnt} 例，平均间隔 ${j.revisit_gap_avg_days} 天</div>`;

  /* 日趋势 */
  const dy = j.daily || [];
  if (!dy.length) { $('daily').innerHTML = '<div class="empty">区间内无就诊数据</div>'; }
  else {
    const mxf = Math.max(...dy.map(x => Number(x.revenue) || 0), 1);
    const W = 560, H = 150, padL = 26, usable = W - padL - 8;
    const step = usable / dy.length, bw = Math.max(2, Math.min(16, step * 0.7));
    $('daily').innerHTML = `<svg viewBox="0 0 ${W} ${H}" style="width:100%;height:150px">
      ${dy.map((x, i) => {
        const h = (Number(x.revenue) || 0) / mxf * (H - 34);
        const x0 = padL + i * step + (step - bw) / 2;
        return `<rect x="${x0.toFixed(1)}" y="${(H - 20 - h).toFixed(1)}" width="${bw.toFixed(1)}" height="${h.toFixed(1)}" fill="#2e9159" rx="1"><title>${esc(x.date)}：${x.visits} 人次 · ${money(x.revenue)}</title></rect>`;
      }).join('')}
      <text x="2" y="12" font-size="9" fill="#8a929b">峰值 ${money(mxf)}</text>
      <text x="${padL}" y="${H - 5}" font-size="8" fill="#8a929b">${esc(dy[0].date)}</text>
      <text x="${W - 4}" y="${H - 5}" font-size="8" fill="#8a929b" text-anchor="end">${esc(dy[dy.length - 1].date)}</text></svg>`;
  }
}

/* ---------- AI 缓存命中率 ----------
 * 缓存省了多少次模型调用，原来没人知道；这里把命中/生成摆到报表上做对照。
 * 口径与 api.php?act=ai_cache_stats 一致，不在前端重算。 */
const ACTION_LABEL = {aidx: '智能诊断', trt: '治疗方案', org: '病历整理'};
async function loadAiCache() {
  const box = $('aiCacheBox'); if (!box) return;
  try {
    const r = await fetch(A + 'ai_cache_stats&days=7'); const j = await r.json();
    if (!j.ok) { box.innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
    const acts = Object.keys(j.by_action || {});
    box.innerHTML = `<div class="kpis" style="margin-bottom:8px">
        <div class="kpi"><span class="t">命中率（近 7 日）</span><b>${j.hit_rate}%</b></div>
        <div class="kpi"><span class="t">缓存复用</span><b>${num(j.hit)} 次</b></div>
        <div class="kpi"><span class="t">实际生成（LLM 调用）</span><b>${num(j.miss)} 次</b></div>
        <div class="kpi"><span class="t">缓存条目 / 已过期</span><b>${num(j.entries)} / ${num(j.stale_entries)}</b></div>
      </div>
      <table class="dt"><thead><tr><th>业务动作</th><th>复用</th><th>实际生成</th><th>命中率</th></tr></thead><tbody>
      ${acts.length ? acts.map(a => {
        const h = Number(j.by_action[a].hit) || 0, m = Number(j.by_action[a].miss) || 0, t = h + m;
        return `<tr><td>${esc(ACTION_LABEL[a] || a)}</td><td>${num(h)}</td><td>${num(m)}</td><td>${t ? (h / t * 100).toFixed(1) : '0.0'}%</td></tr>`;
      }).join('') : '<tr><td colspan="4" class="empty">近 7 日无 AI 调用</td></tr>'}
      </tbody></table>
      <div class="sub" style="margin-top:6px">缓存 TTL ${j.ttl} 秒；目录 ${esc(j.dir)} ${j.writable ? '可写' : '不可写（缓存已降级为直连）'}；最老条目 ${num(j.oldest_age)} 秒前生成</div>`;
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}
async function purgeCache() {
  if (!confirm('清理全部 AI 结果缓存？统计计数保留，仅删除缓存条目。')) return;
  const btn = $('purgeBtn'); if (btn) btn.disabled = true;
  try {
    const r = await fetch(A + 'ai_cache_purge'); const j = await r.json();
    if (!j.ok) alert(j.error || '清理失败');
    else alert('已清理 ' + j.purged + ' 条缓存');
  } catch (e) { alert('清理失败：' + e.message); }
  if (btn) btn.disabled = false;
  loadAiCache();
}

quick(30);
loadAiCache();
</script>
</body>
</html>
