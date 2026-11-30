<?php
/* 有医帮 · 门诊数据分析（全院维度：就诊趋势 / 诊断分布 / 费用结构 / 患者价值 / 沉睡唤醒） */
require __DIR__ . '/config.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>门诊数据分析 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
body{background:#f5f6f7;color:#1f2d3d}
.wrap{max-width:1180px;margin:0 auto;padding:14px}
.bar{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:12px;background:#fff;padding:10px 12px;border-radius:10px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.bar h1{font-size:17px;margin:0 auto 0 0}
.bar input[type=date]{padding:7px 9px;border:1px solid #dde1e6;border-radius:6px;font:inherit;font-size:13px}
.kpis{display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin-bottom:12px}
.kpi{background:#fff;border-radius:10px;padding:11px 12px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:19px;color:#1f2d3d}
.kpi span{font-size:11px;color:#8a929b}
.card{background:#fff;border-radius:10px;padding:14px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:12px}
.card h3{font-size:15px;margin:0 0 10px}
.chart{width:100%;height:200px}
.bar-row{display:flex;align-items:center;gap:8px;margin:6px 0;font-size:12px}
.bar-row .lbl{width:150px;color:#66707a;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar-row .bar{height:14px;background:#2e9159;border-radius:3px;min-width:2px}
.bar-row .track{flex:1 1 auto;height:14px;background:#f1f3f5;border-radius:3px;overflow:hidden;min-width:60px}
.bar-row .track .bar{display:block;height:14px}
.bar-row .val{color:#1f2d3d;flex:none}
table.dt{width:100%;border-collapse:collapse}
table.dt th,table.dt td{padding:8px 9px;border-bottom:1px solid #f0f2f5;font-size:13px;text-align:left;white-space:nowrap}
table.dt th{background:#fafbfc;color:#66707a;font-weight:600;font-size:12px}
table.dt tr:hover td{background:#f8fbfa}
table.dt a{color:#1f6f43;text-decoration:none}
.two{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.empty{color:#99a1ad;font-size:13px;padding:8px 0}
.tag{font-size:11px;padding:1px 7px;border-radius:8px;background:#f0f2f5;color:#66707a}
@media (max-width:860px){.kpis{grid-template-columns:repeat(2,1fr)}.two{grid-template-columns:1fr}}
</style>
<link rel="stylesheet" href="assets/mobile.css?v=1">
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <a href="reception.php">门诊</a>
  <a href="index.php">医案问诊</a>
  <a href="patients.php">患者管理</a>
  <a class="act" href="analytics.php">数据分析</a>
  <a href="report.php">业绩报表</a>
  <a href="export.php">数据导出</a>
  <a href="upload.php">数据导入</a>
<?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
  <a href="users.php">账号管理</a>
<?php endif; ?>
  <span class="right"><a href="account.php">我的账号</a> <a href="logout.php">退出</a></span>
</nav>

<div class="wrap">
  <div class="bar">
    <h1>📊 门诊数据分析</h1>
    <label style="font-size:12px;color:#66707a">起<input type="date" id="from"></label>
    <label style="font-size:12px;color:#66707a">止<input type="date" id="to"></label>
    <button class="btn primary sm" onclick="load()">应用</button>
    <button class="btn sm" onclick="resetRange()">全部</button>
    <span id="msg" style="font-size:12px;color:#8a929b"></span>
  </div>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card" id="sec-trend"><h3>📈 月度就诊量与收入趋势</h3><div id="trend"></div></div>

  <div class="two">
    <div class="card" id="sec-diag"><h3>🩺 诊断分布 Top20</h3><div id="diag"></div></div>
    <div class="card"><h3>💰 费用构成</h3><div id="fee"></div></div>
  </div>

  <div class="two">
    <div class="card" id="sec-age"><h3>👥 年龄结构</h3><div id="age"></div></div>
    <div class="card"><h3>🚻 性别与初复诊</h3><div id="gender"></div></div>
  </div>

  <div class="card" id="sec-top"><h3>🏆 患者价值榜（累计消费 Top15）</h3>
    <table class="dt"><thead><tr><th>#</th><th>患者</th><th>档案号</th><th>性别/年龄</th><th>就诊次数</th><th>累计消费</th><th>最近就诊</th></tr></thead>
    <tbody id="topBody"></tbody></table>
  </div>

  <div class="card" id="sec-dormant"><h3>😴 沉睡患者（≥180 天未就诊，建议唤醒）</h3>
    <table class="dt"><thead><tr><th>患者</th><th>档案号</th><th>电话</th><th>历史就诊</th><th>最近就诊</th><th>沉睡天数</th></tr></thead>
    <tbody id="dormantBody"></tbody></table>
  </div>

  <div class="card" id="sec-new"><h3>🆕 月度新增患者</h3><div id="newMonthly"></div></div>
</div>

<script>
const A = 'api.php?act=';
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = v => '¥' + Number(v || 0).toLocaleString('zh-CN', {minimumFractionDigits: 2, maximumFractionDigits: 2});

function resetRange() { $('from').value = ''; $('to').value = ''; load(); }

async function load() {
  const q = '&from=' + encodeURIComponent($('from').value) + '&to=' + encodeURIComponent($('to').value);
  const r = await fetch(A + 'analytics_overview' + q);
  const j = await r.json();
  if (!j.ok) { $('msg').textContent = j.error || '加载失败'; return; }
  const c = j.core;
  $('msg').textContent = ($('from').value || $('to').value) ? '已按所选区间统计' : '全量数据';
  $('kpis').innerHTML = [
    ['就诊人次', c.visits], ['就诊患者', c.patients], ['总收入', money(c.revenue)],
    ['次均消费', money(c.avg_fee)], ['复诊占比', c.revisit_rate + '%'], ['患者总数', c.total_patients],
  ].map(([k, v]) => `<div class="kpi"><b>${v}</b><span>${k}</span></div>`).join('');

  const m = j.monthly || [];
  if (!m.length) { $('trend').innerHTML = '<div class="empty">区间内无就诊数据</div>'; }
  else {
    const max = Math.max(...m.map(x => Number(x.f) || 0), 1);
    const W = 900, H = 165, padL = 30, usable = W - padL - 14;
    const step = usable / m.length, bw = Math.max(4, Math.min(22, step * 0.68));
    $('trend').innerHTML = `<svg class="chart" viewBox="0 0 ${W} ${H}" preserveAspectRatio="none">
      ${m.map((x, i) => {
        const h = (Number(x.f) || 0) / max * (H - 40);
        const x0 = padL + i * step + (step - bw) / 2;
        return `<rect x="${x0}" y="${H - 22 - h}" width="${bw}" height="${h}" fill="#2e9159" rx="2"><title>${esc(x.m)}：${x.c} 人次 · ${money(x.f)}</title></rect>
          <text x="${x0 + bw / 2}" y="${H - 6}" font-size="9" fill="#8a929b" text-anchor="middle">${esc((x.m || '').slice(2))}</text>`;
      }).join('')}
      <text x="2" y="12" font-size="10" fill="#8a929b">峰值 ${money(max)}</text></svg>`;
  }

  const dg = j.diagnosis || [];
  $('diag').innerHTML = dg.length ? (() => {
    const mx = Math.max(...dg.map(x => Number(x.c) || 0), 1);
    return dg.map(x => `<div class="bar-row"><span class="lbl" title="${esc(x.d)}">${esc(x.d)}</span>
      <span class="track"><span class="bar" style="width:${Math.max(0.5, Number(x.c) / mx * 100)}%"></span></span><span class="val">${x.c} 次</span></div>`).join('');
  })() : '<div class="empty">暂无诊断数据</div>';

  const fb = j.fee_breakdown || {};
  const tot = ['reg','herb','treat','drug'].reduce((a, k) => a + Number(fb[k] || 0), 0) || 1;
  $('fee').innerHTML = [['挂号费','reg','#1f6f43'],['草药费','herb','#2e9159'],['治疗费','treat','#7bc49a'],['西成药费','drug','#b9dcc8']]
    .map(([n, k, c]) => `<div class="bar-row"><span class="lbl">${n}</span><span class="track"><span class="bar" style="width:${Math.max(0.5, Number(fb[k] || 0) / tot * 100)}%;background:${c}"></span></span>
      <span class="val">${money(fb[k])} · ${(Number(fb[k] || 0) / tot * 100).toFixed(1)}%</span></div>`).join('');

  const ag = j.age_dist || [];
  const amx = Math.max(...ag.map(x => Number(x.c) || 0), 1);
  $('age').innerHTML = ag.map(x => `<div class="bar-row"><span class="lbl">${esc(x.bucket)} 岁</span>
    <span class="track"><span class="bar" style="width:${Math.max(0.5, Number(x.c) / amx * 100)}%"></span></span><span class="val">${x.c} 人</span></div>`).join('');

  const gd = j.gender || [], vt = j.visit_types || [];
  const gtot = gd.reduce((a, x) => a + Number(x.c), 0) || 1;
  $('gender').innerHTML = gd.map(x => `<div class="bar-row"><span class="lbl">${esc(x.gender)}</span>
    <span class="track"><span class="bar" style="width:${Math.max(0.5, Number(x.c) / gtot * 100)}%"></span></span><span class="val">${x.c} 人 · ${(x.c / gtot * 100).toFixed(1)}%</span></div>`).join('')
    + '<div style="margin-top:10px;font-size:12px;color:#66707a">就诊类型：' + vt.map(x => `${esc(x.visit_type)} ${x.c}`).join(' · ') + '</div>';

  const top = j.top_patients || [];
  $('topBody').innerHTML = top.map((p, i) => `<tr>
    <td>${i + 1}</td>
    <td><a href="patient_profile.php?id=${p.id}">${esc(p.name)}</a></td>
    <td>${esc(p.archive_no || '-')}</td>
    <td>${esc(p.gender)} / ${esc(p.age || '-')}</td>
    <td>${p.cnt} 次</td>
    <td><b>${money(p.fee)}</b></td>
    <td>${esc((p.last_at || '').slice(0, 10))}</td></tr>`).join('') || '<tr><td colspan="7" class="empty">暂无数据</td></tr>';

  const dm = j.dormant || [];
  $('dormantBody').innerHTML = dm.map(p => `<tr>
    <td><a href="patient_profile.php?id=${p.id}">${esc(p.name)}</a></td>
    <td>${esc(p.archive_no || '-')}</td>
    <td>${esc(p.phone || '-')}</td>
    <td>${p.cnt} 次</td>
    <td>${esc((p.last_at || '').slice(0, 10))}</td>
    <td><span class="tag">${p.days_gap} 天</span></td></tr>`).join('') || '<tr><td colspan="6" class="empty">无沉睡患者</td></tr>';

  const nm = j.new_monthly || [];
  const nmx = Math.max(...nm.map(x => Number(x.c) || 0), 1);
  $('newMonthly').innerHTML = nm.length ? nm.map(x => `<div class="bar-row"><span class="lbl">${esc(x.m)}</span>
    <span class="track"><span class="bar" style="width:${Math.max(0.5, Number(x.c) / nmx * 100)}%;background:#7bc49a"></span></span><span class="val">${x.c} 人</span></div>`).join('')
    : '<div class="empty">暂无新增患者数据</div>';

  if (new URLSearchParams(location.search).get('debug') === '1') {
    const ids = ['sec-trend', 'sec-diag', 'sec-age', 'sec-top', 'sec-dormant', 'sec-new'];
    document.title = 'H=' + document.body.scrollHeight + ' | ' + ids.map(i => {
      const e = document.getElementById(i);
      return i + '=' + (e ? Math.round(e.getBoundingClientRect().top + scrollY) + '/' + Math.round(e.offsetHeight) : '-');
    }).join(' ');
  }
}

load();
</script>
</body>
</html>
