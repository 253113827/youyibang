<?php
/* 有医帮 - 医保合规工作台
 * 定位：定点机构的三件硬事——品种对码（贯标）、结算前合规校验（防拒付）、结算上报与日对账（防稽核）。
 * 口径：对码一对一校验、合规扫描规则、金额拆分、上报与对账全部在 lib/insurance.php，
 *       页面只展示结果、收集参数，不自己算金额。
 * 权限：查看 ins_view；对码维护与结算上报 ins_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/insurance.php';
need_login();
if (!can('ins_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('ins_edit');
$today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>医保合规 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px;overflow-x:auto;-webkit-overflow-scrolling:touch}
.navbar .logo{font-weight:700;margin-right:14px;white-space:nowrap}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px;white-space:nowrap}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto;white-space:nowrap}
.wrap{max-width:1180px;margin:18px auto 40px;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sub{color:#66707a;font-size:12px}
.hd .sp{margin-left:auto}
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.btn.sm{padding:4px 10px;font-size:12px}
.btn.warn{background:#d48806}
.btn.danger{background:#c0392b}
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
.filters select,.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
.filters select{width:auto;flex:0 0 auto;min-width:150px;max-width:280px}
.filters input[type=date]{width:150px;flex:0 0 auto}
.filters input#kw{width:200px;max-width:100%}
.filters label{white-space:nowrap;font-size:13px;color:#66707a}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .mono{font-family:ui-monospace,Menlo,monospace;font-size:12px}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.ist-pending{background:#fff7e6;color:#d48806}
.ist-settled{background:#e6f9ef;color:#00a05a}
.ist-failed{background:#fdecec;color:#c62828}
.iss-block{background:#fdecec;color:#c62828}
.iss-warn{background:#fff7e6;color:#d48806}
.issuebox{border-radius:8px;padding:10px 12px;margin:10px 0;font-size:13px}
.issuebox.bad{background:#fdecec;color:#c62828}
.issuebox.warn{background:#fff8e6;color:#a06b00}
.issuebox.good{background:#e6f9ef;color:#00794d}
.issuebox .it{padding:4px 0;border-bottom:1px dashed rgba(0,0,0,.08)}
.issuebox .it:last-child{border-bottom:0}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:560px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;margin-bottom:9px;align-items:center;flex-wrap:wrap}
.modal label{font-size:13px;color:#66707a;min-width:90px}
.modal select,.modal input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;font-family:inherit}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.modal .hint{font-size:12px;color:#8a939b;line-height:1.6;margin:6px 0 10px}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th.hide,.utable td.hide{display:none}
  .utable td.opscell{min-width:104px}
  .utable .btn.sm{padding:3px 7px;font-size:11px}
}
</style>
</head>
<body>
<?php $NAV_CURRENT='insurance.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>🏛️ 医保合规</h2>
    <span class="sub">品种对码贯标、结算前拒付风险校验、结算上报与日对账。金额一律按校验结果落库。</span>
    <span class="sp"></span>
    <button class="btn ghost" onclick="boot()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="card">
    <div class="filters">
      <label>统计区间</label>
      <input type="date" id="from" value="<?= date('Y-m-01') ?>">
      <label>至</label>
      <input type="date" id="to" value="<?= $today ?>">
      <button class="btn sm" onclick="boot()">查看</button>
    </div>
    <div class="kpis" id="kpis"></div>
  </div>

  <div class="tabs" id="tabs">
    <a href="javascript:;" data-tab="settle" class="act">结算与上报</a>
    <a href="javascript:;" data-tab="catalog">目录对码</a>
    <a href="javascript:;" data-tab="recon">日对账</a>
  </div>

  <div class="card" id="tabSettle">
    <h3>💳 医保结算<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">先校验再结算：有拦截项的单不能报，避免带病上报</span></h3>
    <div class="filters">
      <label>日期</label>
      <input type="date" id="day" value="<?= $today ?>" onchange="loadDay()">
      <input id="oid" placeholder="收费单号 ID" style="width:130px">
      <button class="btn sm ghost" onclick="doCheck()">合规校验</button>
    </div>
    <div id="checkBox"></div>
    <div id="dayBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card" id="tabCatalog" style="display:none">
    <h3>🔗 目录对码<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">未对码的品种医保不能结算——这是被拒付最常见的原因</span></h3>
    <div class="filters">
      <select id="ckind" onchange="loadCatalog()">
        <option value="">全部类型</option>
      </select>
      <input id="ckw" placeholder="医保码 / 目录名 / 品种名" onkeydown="if(event.key==='Enter')loadCatalog()">
      <button class="btn sm ghost" onclick="loadCatalog()">查询</button>
    </div>
    <div id="catBox"><div class="empty">加载中…</div></div>
    <div id="unmapBox" style="margin-top:12px"></div>
  </div>

  <div class="card" id="tabRecon" style="display:none">
    <h3>🧮 日对账<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">差异分三类：未结算 / 金额不一致 / 未上报</span></h3>
    <div class="filters">
      <label>日期</label>
      <input type="date" id="rday" value="<?= $today ?>" onchange="loadRecon()">
      <button class="btn sm ghost" onclick="loadRecon()">对账</button>
    </div>
    <div id="reconBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>

<script>
const A = 'api.php';
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let KINDS = {}, ROWS = [], UNMAP = [];
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = n => Number(n || 0).toFixed(2);
const IST = { pending:'待上报', settled:'已结算', failed:'上报失败' };
const insPill = s => '<span class="pill ist-' + esc(s) + '">' + esc(IST[s] || s) + '</span>';

function msg(t, ok) {
  const m = document.getElementById('msg');
  m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err');
  setTimeout(() => { m.className = 'msg'; }, 4000);
}
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch(A + '?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
/* 只认三个真 tab；传了不认识的值（外链打错字、旧链接残留）就回落到结算 tab，
 * 否则三块内容全部 display:none，用户看到的是一整页空白，还以为页面坏了。
 * 数据由 boot() 一次载入三块，这里只负责显隐，不重复请求。 */
function switchTab(t) {
  const known = ['settle', 'catalog', 'recon'];
  if (known.indexOf(t) < 0) t = 'settle';
  document.querySelectorAll('#tabs a').forEach(a => a.classList.toggle('act', a.dataset.tab === t));
  document.getElementById('tabSettle').style.display = t === 'settle' ? '' : 'none';
  document.getElementById('tabCatalog').style.display = t === 'catalog' ? '' : 'none';
  document.getElementById('tabRecon').style.display = t === 'recon' ? '' : 'none';
}

async function boot() {
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  try {
    const j = await api('ins_stats&from=' + from + '&to=' + to);
    const s = j.stats || {};
    KINDS = j.kinds || {};
    document.getElementById('kpis').innerHTML = [
      ['医保结算单数', s.cnt || 0, ''],
      ['医保支付合计（元）', money(s.ins), 'ok'],
      ['个人自费合计（元）', money(s.self), ''],
      ['待上报', s.pending || 0, 'hot'],
      ['上报失败', s.failed || 0, 'hot'],
      ['已对码品种', s.catalog_cnt || 0, ''],
      ['未对码药品', s.unmapped_drug || 0, 'hot'],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    const sel = document.getElementById('ckind');
    if (sel.options.length <= 1) {
      Object.entries(KINDS).forEach(([k, v]) => sel.insertAdjacentHTML('beforeend', '<option value="' + esc(k) + '">' + esc(v) + '</option>'));
    }
    await loadDay();
    await loadCatalog();
    await loadRecon();
  } catch (e) { msg(e.message, false); }
}

async function loadDay() {
  const box = document.getElementById('dayBox');
  try {
    const j = await api('ins_day&date=' + document.getElementById('day').value);
    const rows = j.rows || [];
    if (!rows.length) { box.innerHTML = '<div class="empty">这天没有医保结算记录</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>结算</th><th>收费单</th><th>患者</th>'
      + '<th>医保/自费</th><th>状态</th><th class="hide">结算流水号</th><th>操作</th></tr></thead><tbody>'
      + rows.map(r => {
        const ops = [];
        if (CAN_EDIT && r.status !== 'settled') ops.push('<button class="btn sm" data-act="rep" data-id="' + esc(r.id) + '">上报</button>');
        return '<tr><td>#' + esc(r.id) + '</td>'
          + '<td>' + esc(r.order_no || '') + '<div class="dim">总额 ' + money(r.total) + '</div></td>'
          + '<td>' + esc(r.patient_name || '') + '</td>'
          + '<td>' + money(r.insurance_pay) + ' / ' + money(r.self_pay) + '</td>'
          + '<td>' + insPill(r.status) + (r.report_msg ? '<div class="dim">' + esc(r.report_msg) + '</div>' : '') + '</td>'
          + '<td class="hide mono">' + esc(r.settle_no || '—') + '</td>'
          + '<td class="opscell"><div class="ops">' + (ops.join('') || '<span class="dim">—</span>') + '</div></td></tr>';
      }).join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function loadCatalog() {
  const box = document.getElementById('catBox');
  try {
    const kind = document.getElementById('ckind').value, kw = document.getElementById('ckw').value.trim();
    const j = await api('ins_catalog_list&kind=' + kind + '&kw=' + encodeURIComponent(kw));
    ROWS = j.rows || []; UNMAP = j.unmapped || [];
    if (!ROWS.length) { box.innerHTML = '<div class="empty">还没有对码记录</div>'; }
    else {
      box.innerHTML = '<table class="utable"><thead><tr><th>类型</th><th>品种</th><th>医保编码</th>'
        + '<th class="hide">目录名</th><th>限价</th><th>自费比例</th><th>状态</th></tr></thead><tbody>'
        + ROWS.map(r => '<tr><td>' + esc(KINDS[r.kind] || r.kind) + '</td>'
          + '<td>' + esc(r.item_name || ('#' + r.ref_id)) + '<div class="dim">' + esc(r.item_spec || '') + '</div></td>'
          + '<td class="mono">' + esc(r.ins_code) + '</td>'
          + '<td class="hide dim">' + esc(r.ins_name || '—') + '</td>'
          + '<td>' + (Number(r.price_limit) > 0 ? money(r.price_limit) : '<span class="dim">不限</span>') + '</td>'
          + '<td>' + (Number(r.self_pay_ratio) * 100).toFixed(1) + '%</td>'
          + '<td>' + (Number(r.enabled) === 1 ? '<span class="pill ist-settled">启用</span>' : '<span class="pill ist-failed">停用</span>') + '</td></tr>').join('')
        + '</tbody></table>';
    }
    const ub = document.getElementById('unmapBox');
    ub.innerHTML = UNMAP.length
      ? '<div class="issuebox warn"><b>未对码品种（' + UNMAP.length + ' 个，医保不能结算）：</b>'
        + UNMAP.slice(0, 40).map(u => '<div class="it">' + esc(KINDS[u.kind] || u.kind) + ' · ' + esc(u.name) + ' '
          + esc(u.spec || '') + (CAN_EDIT ? ' <button class="btn sm ghost" data-act="map" data-kind="' + esc(u.kind) + '" data-ref="' + esc(u.ref_id) + '" data-name="' + esc(u.name) + '">对码</button>' : '') + '</div>').join('')
        + (UNMAP.length > 40 ? '<div class="it dim">…另有 ' + (UNMAP.length - 40) + ' 个</div>' : '')
        + '</div>'
      : '<div class="issuebox good">全部品种都已对码</div>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function loadRecon() {
  const box = document.getElementById('reconBox');
  try {
    const j = await api('ins_reconcile&date=' + document.getElementById('rday').value);
    const sum = '<div style="font-size:13px;color:#66707a;margin-bottom:10px">'
      + '医保应收（收费单）' + money(j.sum_order) + ' 元 · 已建结算 ' + money(j.sum_settled) + ' 元 · 已上报 ' + money(j.sum_reported) + ' 元；'
      + '差异：未结算 ' + esc(j.cnt_unsettled) + ' 单、金额不一致 ' + esc(j.cnt_amount_diff) + ' 单、未上报 ' + esc(j.cnt_unreported) + ' 单</div>';
    if (!j.rows.length) { box.innerHTML = sum + '<div class="issuebox good">这天没有差异，账平</div>'; return; }
    box.innerHTML = sum + '<table class="utable"><thead><tr><th>收费单</th><th>总额</th>'
      + '<th>结算金额</th><th>状态</th><th>差异</th></tr></thead><tbody>'
      + j.rows.map(r => '<tr><td>' + esc(r.order_no) + '</td><td>' + money(r.total) + '</td>'
        + '<td>' + (r.settlement_total === null ? '<span class="dim">未建结算</span>' : money(r.settlement_total)) + '</td>'
        + '<td>' + (r.status ? insPill(r.status) : '<span class="dim">—</span>') + '</td>'
        + '<td>' + r.diff.map(d => '<span class="pill iss-block">' + esc(d) + '</span>').join(' ') + '</td></tr>').join('')
      + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function doCheck() {
  const oid = document.getElementById('oid').value.trim();
  const box = document.getElementById('checkBox');
  if (!oid) { msg('填收费单 ID 再校验', false); return; }
  try {
    const j = await api('ins_check&order_id=' + oid);
    const cls = j.block ? 'bad' : (j.warn ? 'warn' : 'good');
    let html = '<div class="issuebox ' + cls + '"><b>合规校验结果（收费单 #' + esc(j.order_id) + '，'
      + esc(j.items) + ' 项明细，总额 ' + money(j.total) + ' 元）：'
      + (j.block ? '拦截 ' + esc(j.block) + ' 项' : '无拦截项') + (j.warn ? '，风险提示 ' + esc(j.warn) + ' 项' : '')
      + '。医保可报 ' + money(j.insurance_pay) + ' 元，个人自付 ' + money(j.self_pay) + ' 元。</b>'
      + (j.issues.length ? j.issues.map(i => '<div class="it"><span class="pill iss-' + esc(i.level) + '">'
        + (i.level === 'block' ? '拦截' : '提示') + '</span> ' + esc(i.item) + ' — ' + esc(i.msg) + '</div>').join('') : '<div class="it">全部明细都已对码且未超限价</div>')
      + '</div>'
      + (CAN_EDIT && j.ok ? '<div style="margin-bottom:10px"><button class="btn" onclick="doSettle(' + esc(j.order_id) + ')">按此结果建结算</button></div>' : '');
    box.innerHTML = html;
  } catch (e) { box.innerHTML = '<div class="issuebox bad">' + esc(e.message) + '</div>'; }
}

async function doSettle(orderId) {
  try {
    const j = await api('ins_settle', { order_id: orderId, note: '' });
    msg('已建结算 #' + j.settlement.id + '：医保 ' + money(j.settlement.insurance_pay) + ' 元，自费 ' + money(j.settlement.self_pay) + ' 元', true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

async function doReport(id) {
  try {
    const j = await api('ins_report', { settlement_id: id });
    msg('上报成功，结算流水号 ' + j.settlement.settle_no, true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

function openMap(kind, refId, name) {
  showDlg('<h4>医保对码 · ' + esc(name) + '</h4>'
    + '<div class="hint">医保编码要与目录一致（贯标）；限价与自费比例按当地目录填，留空表示不限价/全报。</div>'
    + '<div class="row"><label>类型</label><input value="' + esc(KINDS[kind] || kind) + '" disabled></div>'
    + '<div class="row"><label>医保编码</label><input id="fCode" style="flex:1" placeholder="如 XJ01AAA001 / 110100001"></div>'
    + '<div class="row"><label>目录名称</label><input id="fName" style="flex:1" placeholder="医保目录里的名称"></div>'
    + '<div class="row"><label>限价</label><input id="fLimit" type="number" step="0.01" value="0" style="width:110px">'
    + '<label style="min-width:auto">自费比例</label><input id="fRatio" type="number" step="0.01" value="0" min="0" max="1" style="width:80px">'
    + '<span class="dim" style="font-size:12px">0.2 = 自费 20%</span></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="saveMap(\'' + esc(kind) + '\',' + esc(refId) + ')">保存</button></div>');
}
function closeDlg() { document.getElementById('dlg').className = 'modal'; }
function showDlg(html) {
  document.getElementById('dlgBody').innerHTML = html;
  document.getElementById('dlg').className = 'modal show';
}

async function saveMap(kind, refId) {
  const d = {
    kind: kind, ref_id: refId,
    ins_code: document.getElementById('fCode').value,
    ins_name: document.getElementById('fName').value,
    price_limit: document.getElementById('fLimit').value,
    self_pay_ratio: document.getElementById('fRatio').value,
    enabled: 1,
  };
  try {
    await api('ins_catalog_save', d);
    closeDlg();
    msg('已对码：' + d.ins_code, true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  const act = b.dataset.act, id = b.dataset.id;
  try {
    if (act === 'rep') await doReport(id);
    else if (act === 'map') openMap(b.dataset.kind, b.dataset.ref, b.dataset.name);
  } catch (e) { msg(e.message, false); }
});
document.querySelectorAll('#tabs a').forEach(a => a.onclick = () => switchTab(a.dataset.tab));
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });

const QS = new URLSearchParams(location.search);
if (QS.get('tab')) switchTab(QS.get('tab'));
boot();
</script>
</body>
</html>
