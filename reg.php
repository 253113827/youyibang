<?php
/* 有医帮 - 卫健监管上报工作台
 * 定位：诊所化监管平台按月要的那几组数（门诊人次/初复诊/处方张数/收入构成/医保结算），
 *       以及上报批次台账与事后对账。
 * 口径：指标怎么算、什么能报、回执怎么留，全在 lib/reg.php，页面只收集参数、展示结果。
 *       页面不自己算任何数——否则「页面显示 120 人次、平台收到 118 人次」这种账没法解释。
 * 权限：查看 reg_view；提交上报 reg_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/reg.php';
need_login();
if (!can('reg_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('reg_edit');
/* 默认区间取上一个自然月：月报报的是上月，默认取当月会让人一进来看到一片 0（月初尤其明显） */
$defFrom = date('Y-m-01', strtotime('first day of last month'));
$defTo = date('Y-m-t', strtotime('first day of last month'));
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>卫健监管上报 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.wrap{max-width:1180px;margin:18px auto 40px;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sub{color:#66707a;font-size:12px}
.hd .sp{margin-left:auto}
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.btn.sm{padding:4px 10px;font-size:12px}
.btn[disabled]{opacity:.5;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.kpi.ok b{color:#00a05a}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.tabs{display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap}
.tabs a{padding:6px 12px;border-radius:6px;background:#fff;border:1px solid #dfe6e2;color:#66707a;text-decoration:none;font-size:13px}
.tabs a.act{background:#1f6f43;color:#fff;border-color:#1f6f43}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters input,.filters select{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
.filters input[type=date]{width:150px}
.filters label{white-space:nowrap;font-size:13px;color:#66707a}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable .num{text-align:right;font-variant-numeric:tabular-nums}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .mono{font-family:ui-monospace,Menlo,monospace;font-size:12px}
.utable tfoot td{font-weight:700;background:#f6faf8}
.utable td.nw{white-space:nowrap}
/* 指标有 14 列，窄屏必然横向溢出；给出提示，否则用户以为右边被裁掉了 */
.scrollhint{font-size:12px;color:#8a939b;margin-top:6px}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.rst-pending{background:#fff7e6;color:#d48806}
.rst-reported{background:#e6f9ef;color:#00a05a}
.rst-failed{background:#fdecec;color:#c62828}
.issuebox{border-radius:8px;padding:10px 12px;margin:10px 0;font-size:13px}
.issuebox.bad{background:#fdecec;color:#c62828}
.issuebox.warn{background:#fff8e6;color:#a06b00}
.issuebox.good{background:#e6f9ef;color:#00794d}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
.scroll{overflow-x:auto}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th.hide,.utable td.hide{display:none}
  .utable .btn.sm{padding:3px 7px;font-size:11px}
}
</style>
</head>
<body>
<?php $NAV_CURRENT='reg.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>🏛️ 卫健监管上报</h2>
    <span class="sub">按月上报门诊人次/处方张数/收入构成/医保结算，批次留痕可重报，事后可对账。</span>
    <span class="sp"></span>
    <button class="btn ghost" onclick="boot()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="card">
    <div class="kpis" id="kpis"></div>
  </div>

  <div class="tabs" id="tabs">
    <a href="javascript:;" data-tab="report" class="act">本月上报</a>
    <a href="javascript:;" data-tab="batches">上报批次</a>
    <a href="javascript:;" data-tab="recon">批次对账</a>
  </div>

  <div class="card" id="tabReport">
    <h3>📊 指标计算<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">口径写死在 lib/reg.php：处方按就诊日期归属，缺日补 0（跳日会被当成漏报）</span></h3>
    <div class="filters">
      <label>上报区间</label>
      <input type="date" id="from" value="<?= $defFrom ?>">
      <label>至</label>
      <input type="date" id="to" value="<?= $defTo ?>">
      <button class="btn sm" onclick="loadMetrics()">计算</button>
      <span class="dim" style="font-size:12px;color:#8a939b">月报须按自然月，跨月批次会被平台整批拒收</span>
    </div>
    <div id="metricBox"><div class="empty">加载中…</div></div>
    <div id="submitBox" style="margin-top:12px"></div>
  </div>

  <div class="card" id="tabBatches" style="display:none">
    <h3>🧾 上报批次<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">同区间只允许一条批次；失败的批次修正后可重报</span></h3>
    <div id="batchBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card" id="tabRecon" style="display:none">
    <h3>🔍 批次对账<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">上报快照 vs 现库重算，逐日逐项指出差异</span></h3>
    <div id="reconBox"><div class="empty">选择一个批次查看对账（在上报批次页点「对账」）</div></div>
  </div>
</div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const ORG = <?= json_encode(reg_org_code(), JSON_UNESCAPED_UNICODE) ?>;
let METRICS = {}, ROWS = [], TOTAL = {};
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = n => Number(n || 0).toFixed(2);
const ST = { pending:'待上报', reported:'已上报', failed:'上报失败' };
const stPill = s => '<span class="pill rst-' + esc(s) + '">' + esc(ST[s] || s) + '</span>';

function msg(t, ok) {
  const m = document.getElementById('msg');
  m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err');
  setTimeout(() => { m.className = 'msg'; }, 5000);
}
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
/* 三个真 tab；不认识的值回落上报页，否则三块全隐藏看起来像页面坏了 */
function switchTab(t) {
  const known = ['report', 'batches', 'recon'];
  if (known.indexOf(t) < 0) t = 'report';
  document.querySelectorAll('#tabs a').forEach(a => a.classList.toggle('act', a.dataset.tab === t));
  document.getElementById('tabReport').style.display = t === 'report' ? '' : 'none';
  document.getElementById('tabBatches').style.display = t === 'batches' ? '' : 'none';
  document.getElementById('tabRecon').style.display = t === 'recon' ? '' : 'none';
}

async function boot() {
  try {
    const from = document.getElementById('from').value, to = document.getElementById('to').value;
    const j = await api('reg_stats&from=' + from + '&to=' + to);
    const s = j.stats || {};
    document.getElementById('kpis').innerHTML = [
      ['上报批次', s.cnt || 0, ''],
      ['已上报', s.reported || 0, 'ok'],
      ['上报失败', s.failed || 0, 'hot'],
      ['待上报', s.pending || 0, 'hot'],
      ['失败留痕', s.fail_logs || 0, ''],
      ['机构代码', ORG, ''],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    await loadMetrics();
    await loadBatches();
  } catch (e) { msg(e.message, false); }
}

async function loadMetrics() {
  const box = document.getElementById('metricBox');
  try {
    const from = document.getElementById('from').value, to = document.getElementById('to').value;
    const j = await api('reg_metrics&from=' + from + '&to=' + to);
    METRICS = j.metrics || {}; ROWS = j.rows || []; TOTAL = j.total || {};
    const keys = Object.keys(METRICS);
    const moneyKeys = ['income', 'income_reg', 'income_herb', 'income_drug', 'income_treat', 'ins_pay'];
    const head = '<tr><th>日期</th>' + keys.map(k => '<th class="num' + (moneyKeys.indexOf(k) >= 0 ? '' : ' hide') + '">' + esc(METRICS[k]) + '</th>').join('') + '</tr>';
    const cell = (k, v) => '<td class="num">' + (moneyKeys.indexOf(k) >= 0 ? money(v) : esc(v)) + '</td>';
    let body = ROWS.map(r => '<tr><td class="nw">' + esc(r.date) + '</td>' + keys.map(k => cell(k, r[k])).join('') + '</tr>').join('');
    body += '<tr><td><b>合计</b></td>' + keys.map(k => '<td class="num"><b>' + (moneyKeys.indexOf(k) >= 0 ? money(TOTAL[k]) : esc(TOTAL[k])) + '</b></td>').join('') + '</tr>';
    box.innerHTML = '<div class="scroll"><table class="utable"><thead>' + head + '</thead><tbody>' + body + '</tbody></table></div>'
      + '<div class="scrollhint">指标共 ' + keys.length + ' 项，表格可横向滚动查看全部列。</div>';

    /* 跨月提示：接口不会因为跨月就拒算，但上报会被拒——先在这里说清楚，别让人点了才看到失败 */
    const sameMonth = from.slice(0, 7) === to.slice(0, 7);
    document.getElementById('submitBox').innerHTML = (CAN_EDIT
      ? '<button class="btn" onclick="doReport()">提交上报（' + esc(from) + ' ~ ' + esc(to) + '）</button>'
      : '<span class="dim">当前角色只读，提交上报需「卫健监管上报提交」权限</span>')
      + (sameMonth ? '' : '<div class="issuebox warn">该区间跨自然月，上报会被平台拒收；请按月分别上报。</div>');
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function doReport() {
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  if (!confirm('按 ' + from + ' ~ ' + to + ' 上报卫健监管平台？')) return;
  try {
    const j = await api('reg_report', { from: from, to: to, note: '' });
    msg('上报成功，回执 ' + (j.report.receipt_no || '—'), true);
    await boot();
  } catch (e) { msg(e.message, false); await boot(); }
}

async function loadBatches() {
  const box = document.getElementById('batchBox');
  try {
    const j = await api('reg_list');
    const rows = j.rows || [];
    if (!rows.length) { box.innerHTML = '<div class="empty">还没有上报批次</div>'; return; }
    box.innerHTML = '<div class="scroll"><table class="utable"><thead><tr><th>批次</th><th>区间</th><th>天数</th>'
      + '<th>状态</th><th class="hide">回执号</th><th class="hide">上报时间</th><th>操作</th></tr></thead><tbody>'
      + rows.map(r => '<tr><td class="mono">' + esc(r.batch_no) + '<div class="dim">' + esc(r.uname || '') + '</div></td>'
        + '<td class="nw">' + esc(r.from_date) + ' ~ ' + esc(r.to_date) + '</td>'
        + '<td>' + esc(r.days) + '</td>'
        + '<td>' + stPill(r.status) + (r.report_msg ? '<div class="dim">' + esc(r.report_msg) + '</div>' : '') + '</td>'
        + '<td class="hide mono nw">' + esc(r.receipt_no || '—') + '</td>'
        + '<td class="hide dim nw">' + esc(r.reported_at || '—') + '</td>'
        + '<td><div class="ops"><button class="btn sm ghost" data-act="recon" data-id="' + esc(r.id) + '">对账</button>'
        + ((CAN_EDIT && r.status !== 'reported') ? '<button class="btn sm" data-act="retry" data-id="' + esc(r.id) + '" data-from="' + esc(r.from_date) + '" data-to="' + esc(r.to_date) + '">重报</button>' : '')
        + '</div></td></tr>').join('') + '</tbody></table></div>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function loadRecon(id) {
  switchTab('recon');
  const box = document.getElementById('reconBox');
  box.innerHTML = '<div class="empty">对账中…</div>';
  try {
    const j = await api('reg_recon&id=' + id);
    const r = j.recon || {};
    const head = '<div style="font-size:13px;color:#66707a;margin-bottom:10px">批次 ' + esc(r.batch_no) + '（'
      + esc(r.from) + ' ~ ' + esc(r.to) + '，' + esc(ST[r.status] || r.status) + '）；差异 ' + esc(r.diff_cnt) + ' 项</div>';
    if (!r.diffs.length && !r.total_diffs.length) { box.innerHTML = head + '<div class="issuebox good">上报快照与现库一致，账平</div>'; return; }
    let html = head;
    if (r.diffs.length) {
      html += '<div class="scroll"><table class="utable"><thead><tr><th>日期</th><th>指标</th><th class="num">上报值</th><th class="num">现库值</th></tr></thead><tbody>'
        + r.diffs.map(d => '<tr><td>' + esc(d.date) + '</td><td>' + esc(d.metric) + '</td>'
          + '<td class="num">' + esc(d.reported ?? '—') + '</td><td class="num">' + esc(d.now ?? '—') + '</td></tr>').join('')
        + '</tbody></table></div>';
    }
    if (r.total_diffs.length) {
      html += '<div class="issuebox warn"><b>合计差异：</b>'
        + r.total_diffs.map(d => '<div>' + esc(d.metric) + '：上报 ' + esc(d.reported) + '，现库 ' + esc(d.now) + '</div>').join('') + '</div>';
    }
    box.innerHTML = html;
  } catch (e) { box.innerHTML = '<div class="empty">对账失败：' + esc(e.message) + '</div>'; }
}

async function doRetry(id, from, to) {
  if (!confirm('按 ' + from + ' ~ ' + to + ' 重新上报（指标按现库重算）？')) return;
  try {
    const j = await api('reg_report', { from: from, to: to, note: '重报' });
    msg('重报成功，回执 ' + (j.report.receipt_no || '—'), true);
    await boot();
  } catch (e) { msg(e.message, false); await boot(); }
}

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  try {
    if (b.dataset.act === 'recon') await loadRecon(b.dataset.id);
    else if (b.dataset.act === 'retry') await doRetry(b.dataset.id, b.dataset.from, b.dataset.to);
  } catch (e) { msg(e.message, false); }
});
document.querySelectorAll('#tabs a').forEach(a => a.onclick = () => switchTab(a.dataset.tab));

const QS = new URLSearchParams(location.search);
if (QS.get('tab')) switchTab(QS.get('tab'));
/* 支持 /reg.php?tab=recon&id=N 直接打开某批次对账（外链、截图、审计回看都用得上） */
if (QS.get('id')) loadRecon(QS.get('id'));
boot();
</script>
</body>
</html>
