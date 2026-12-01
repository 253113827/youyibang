<?php
/* 有医帮 - 检验结构化
 * 流程：选就诊 → 按项目录结果（字典带参考区间与危急值）→ 自动判读高低/危急 → 异常汇总 → 写入病历。
 * 口径：判定只按字典区间（判定逻辑在 lib/lab.php，前端预览用同一套规则，避免"预览说正常、保存说异常"）。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/lab.php';
need_login();
if (!can('lab_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('lab_edit');
$pdo = db();
$NAV_CURRENT = 'lab.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>检验结构化 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<script src="assets/localdate.js"></script>
<style>
.wrap{max-width:1180px;margin:18px auto 40px;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sub{color:#66707a;font-size:12px}
.hd .sp{margin-left:auto}
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.btn.sm{padding:4px 10px;font-size:12px}
.btn.del{background:#fff;color:#c0392b;border:1px solid #f0c9c4}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:20px;color:#1f6f43}
.kpi.hot b{color:#c0392b}
.kpi span{font-size:12px;color:#66707a}
.frow{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px}
.frow label{font-size:12px;color:#66707a}
.frow input,.frow select{padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
/* 全局 input{width:100%} 会把"检验单/日期"拉成整行，同排控件被挤掉；这里按内容宽度收住 */
.frow input{width:auto}
.frow input[type=date]{width:150px}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:7px 8px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable td.num{text-align:right;font-variant-numeric:tabular-nums}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .ops button,.utable td button{white-space:nowrap}
.utable tr.crit td{background:#fdf3f2}
.pill{display:inline-block;border-radius:3px;padding:2px 8px;font-size:12px}
.pill.ok{background:#e8f5ec;color:#1f6f43}
.pill.high{background:#fdecea;color:#c0392b}
.pill.low{background:#eaf2fd;color:#1f4f9c}
.pill.crit{background:#c0392b;color:#fff}
.pill.pending{background:#eef1f5;color:#66707a}
.msg{position:fixed;top:14px;left:50%;transform:translateX(-50%);padding:8px 16px;border-radius:6px;font-size:13px;opacity:0;pointer-events:none;transition:.2s;z-index:200}
.msg.ok{background:#1f6f43;color:#fff;opacity:1}
.msg.err{background:#c0392b;color:#fff;opacity:1}
.empty{color:#99a1ad;font-size:13px;padding:10px 0}
.hint{font-size:12px;color:#8a939b;margin:0 0 8px}
.warnbox{background:#fdf3f2;border:1px solid #f0c9c4;color:#c0392b;border-radius:6px;padding:8px 10px;font-size:12.5px;margin-bottom:10px}
.summary{background:#f7f9fb;border:1px solid #eef1f5;border-radius:6px;padding:10px 12px;font-size:12.5px;line-height:1.7}
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<div class="wrap">
  <div class="hd">
    <h2>🧪 检验结构化</h2>
    <span class="sub">按项目录结果，自动判读高低与危急值，异常项汇总后可写入病历</span>
  </div>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card">
    <h3>① 录入结果</h3>
    <div class="frow">
      <label>就诊号</label><input id="fVisit" type="number" min="0" placeholder="如 6535" style="width:110px">
      <label>患者号</label><input id="fPid" type="number" min="0" placeholder="可空" style="width:110px">
      <label>检验单</label><input id="fName" placeholder="血常规/肝功能…" style="width:170px">
      <label>日期</label><input id="fDate" type="date">
    </div>
    <div id="rows"></div>
    <?php if ($canEdit): ?>
    <div class="frow" style="margin-top:8px">
      <button class="btn ghost sm" onclick="addRow()">＋ 加一项</button>
      <button class="btn" onclick="submitRows()">保存检验结果</button>
    </div>
    <?php endif; ?>
    <p class="hint">参考区间来自字典（成人区间）；定性项目（如阴性/阳性）直接在"结果"里填文字，不做数值判读。</p>
  </div>

  <div class="card">
    <h3>② 结果与判读<span class="sp"></span><span class="dim" style="font-size:12px" id="sumTip"></span></h3>
    <div id="sumBox"></div>
    <div id="resBox"><div class="empty">加载中…</div></div>
    <?php if ($canEdit): ?>
    <div class="frow" style="margin-top:8px"><button class="btn" onclick="adopt()">异常摘要写入病历</button></div>
    <?php endif; ?>
  </div>
</div>
<div class="msg" id="msg"></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const ESC = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
let ITEMS = [], CATS = [], ROWS = [], STATS = {}, SUM = {};
function msg(t, ok) { const m = document.getElementById('msg'); m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err'); setTimeout(() => { m.className = 'msg'; }, 4500); }
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
const FLAG_CN = {normal:'正常', high:'偏高', low:'偏低', crit_high:'危急（高）', crit_low:'危急（低）'};
/* 数值展示：去掉尾随零（20.000 → 20），不改变判定用的原值 */
function fmtNum(v) {
  if (v === null || v === undefined || v === '') return '';
  const n = Number(v);
  if (!isFinite(n)) return String(v);
  return String(parseFloat(n.toFixed(3)));
}
const flagPill = f => f === 'normal' ? '<span class="pill ok">正常</span>'
  : (String(f).startsWith('crit') ? '<span class="pill crit">' + FLAG_CN[f] + '</span>' : '<span class="pill ' + (f === 'high' ? 'high' : 'low') + '">' + FLAG_CN[f] + '</span>');

/* 前端预览判读：与 lib/lab.php 的 lab_flag 同一套规则（顺序也一样），只用于即时提示 */
function previewFlag(it, v) {
  if (!it) return {flag:'normal', why:'字典无此项，不做判读'};
  if (v === '' || v === null || isNaN(Number(v))) return {flag:'normal', why:'未填数值'};
  const n = Number(v);
  const g = (x) => (x === null || x === undefined || x === '') ? null : Number(x);
  const cl = g(it.crit_low), ch = g(it.crit_high), lo = g(it.ref_low), hi = g(it.ref_high);
  if (cl !== null && n < cl) return {flag:'crit_low', why:'低于危急值 ' + cl};
  if (ch !== null && n > ch) return {flag:'crit_high', why:'高于危急值 ' + ch};
  if (lo !== null && n < lo) return {flag:'low', why:'低于参考下限 ' + lo};
  if (hi !== null && n > hi) return {flag:'high', why:'高于参考上限 ' + hi};
  return {flag:'normal', why:'在参考区间内'};
}

async function boot() {
  try {
    const j = await api('lab_stats');
    ITEMS = j.items || []; CATS = j.cats || []; STATS = j.stats || {};
    /* 常用类别前置：血常规/生化排前面，避免下拉默认停在"内分泌"上让人以为录错了 */
    const PRI = ['血常规', '生化', '血糖', '血脂', '炎症', '电解质', '内分泌'];
    CATS.sort((a, b) => (PRI.indexOf(a) + 1 || 99) - (PRI.indexOf(b) + 1 || 99));
    document.getElementById('kpis').innerHTML = [
      ['检验结果', STATS.cnt || 0], ['异常项', STATS.abn || 0, 'hot'], ['危急值', STATS.crit || 0, 'hot'],
      ['涉及患者', STATS.pts || 0], ['字典项目', STATS.item_cnt || 0],
    ].map(([t, v, cls]) => '<div class="kpi ' + (cls || '') + '"><b>' + ESC(v) + '</b><span>' + ESC(t) + '</span></div>').join('');
    const qp = new URLSearchParams(location.search);
    if (qp.get('visit')) { document.getElementById('fVisit').value = qp.get('visit'); }
    if (qp.get('patient')) { document.getElementById('fPid').value = qp.get('patient'); }
    if (!document.getElementById('fDate').value) document.getElementById('fDate').value = ymdLocal();
    if (!document.getElementById('rows').children.length) { addRow(); }
    await loadResults();
  } catch (e) { msg(e.message, false); }
}

function itemOptions(sel) {
  return CATS.map(c => '<optgroup label="' + ESC(c) + '">'
    + ITEMS.filter(i => i.category === c).map(i => '<option value="' + ESC(i.code) + '"' + (sel === i.code ? ' selected' : '') + '>'
      + ESC(i.name) + (i.ref_text ? '（' + ESC(i.ref_text) + '）' : '') + '</option>').join('') + '</optgroup>').join('');
}

function addRow() {
  const box = document.getElementById('rows');
  const idx = box.children.length;
  const div = document.createElement('div');
  div.className = 'frow';
  div.innerHTML = '<select class="rItem" style="width:260px">' + itemOptions(ITEMS.some(i => i.code === 'WBC') ? 'WBC' : '') + '</select>'
    + '<input class="rVal" placeholder="结果值/阴性/阳性" style="width:140px" oninput="preview(' + idx + ')">'
    + '<span class="dim rFlag" style="font-size:12px"></span>'
    + '<button class="btn del sm" onclick="this.parentNode.remove();">删除</button>';
  box.appendChild(div);
}

function preview(idx) {
  const box = document.getElementById('rows');
  const div = box.children[idx];
  if (!div) return;
  const code = div.querySelector('.rItem').value;
  const it = ITEMS.find(i => i.code === code);
  const v = div.querySelector('.rVal').value;
  const p = previewFlag(it, v);
  div.querySelector('.rFlag').innerHTML = flagPill(p.flag) + ' <span class="dim">' + ESC(p.why) + '</span>';
}

async function submitRows() {
  const vid = document.getElementById('fVisit').value || 0;
  const pid = document.getElementById('fPid').value || 0;
  const items = [];
  for (const div of document.getElementById('rows').children) {
    const code = div.querySelector('.rItem').value;
    const raw = div.querySelector('.rVal').value.trim();
    if (raw === '') continue;
    const numeric = /^-?\d+(\.\d+)?$/.test(raw);
    items.push({ code: code, value: numeric ? raw : '', value_text: numeric ? '' : raw });
  }
  if (!items.length) { msg('至少填一项结果', false); return; }
  try {
    const j = await api('lab_save', {
      visit_id: vid, patient_id: pid, lab_name: document.getElementById('fName').value,
      tested_at: document.getElementById('fDate').value, items: JSON.stringify(items),
    });
    const crit = j.crit || [];
    msg('已保存 ' + (j.rows || []).length + ' 项' + (crit.length ? '，其中危急值 ' + crit.length + ' 项' : ''), crit.length === 0);
    await boot();
  } catch (e) { msg(e.message, false); }
}

async function loadResults() {
  const vid = document.getElementById('fVisit').value || 0;
  const pid = document.getElementById('fPid').value || 0;
  try {
    const j = await api('lab_stats&visit_id=' + vid + '&patient_id=' + pid);
    ROWS = j.rows || []; SUM = j.summary || {};
    renderSum(); renderResults();
  } catch (e) { msg(e.message, false); }
}

function renderSum() {
  const box = document.getElementById('sumBox');
  document.getElementById('sumTip').textContent = '异常 ' + (SUM.abn_cnt || 0) + ' 项，危急 ' + (SUM.crit_cnt || 0) + ' 项';
  if (!SUM.text) { box.innerHTML = ''; return; }
  box.innerHTML = (SUM.crit_cnt > 0 ? '<div class="warnbox">存在危急值，需立即处理并复核</div>' : '')
    + '<div class="summary">' + ESC(SUM.text) + '</div>';
}

function renderResults() {
  const box = document.getElementById('resBox');
  if (!ROWS.length) { box.innerHTML = '<div class="empty">还没有检验结果</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>日期</th><th>检验单</th><th>项目</th><th>结果</th><th>参考区间</th><th>判读</th><th>录入</th><th>操作</th></tr></thead><tbody>'
    + ROWS.map(r => '<tr class="' + (String(r.flag).startsWith('crit') ? 'crit' : '') + '"><td class="dim">' + ESC(r.tested_at || '') + '</td>'
      + '<td>' + ESC(r.lab_name || '—') + '</td><td>' + ESC(r.item_name) + '</td>'
      + '<td class="num">' + ESC(r.value_text || fmtNum(r.value)) + (r.unit ? ' ' + ESC(r.unit) : '') + '</td>'
      + '<td class="dim">' + ESC(r.ref_text || '—') + '</td><td>' + flagPill(r.flag) + '</td>'
      + '<td class="dim">' + ESC(r.created_at || '') + '</td>'
      + '<td>' + (CAN_EDIT ? '<button class="btn del sm" data-act="del" data-id="' + r.id + '">删除</button>' : '') + '</td></tr>').join('')
    + '</tbody></table>';
}

async function adopt() {
  const vid = document.getElementById('fVisit').value || 0;
  try {
    const j = await api('lab_adopt', { visit_id: vid });
    msg('已写入病历备注（异常 ' + (j.summary.abn_cnt || 0) + ' 项，危急 ' + (j.summary.crit_cnt || 0) + ' 项）', true);
  } catch (e) { msg(e.message, false); }
}

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  if (b.dataset.act === 'del') {
    if (!confirm('删除这一项结果？')) return;
    try { await api('lab_delete', { id: b.dataset.id }); await loadResults(); msg('已删除', true); } catch (e) { msg(e.message, false); }
  }
});

/* 项目下拉变更后即时预览 */
document.getElementById('rows').addEventListener('change', ev => {
  if (ev.target.classList.contains('rItem')) {
    const div = ev.target.closest('.frow');
    const idx = [...document.getElementById('rows').children].indexOf(div);
    preview(idx);
  }
});

boot();
</script>
</body>
</html>
