<?php
/* 有医帮 - 代煎与快递工作台
 * 定位：饮片处方收款后，把「谁该煎、煎到哪一步、要不要寄、寄到哪」串成一条可追溯的流水线。
 * 口径：状态机、代煎费、发货校验全部在 lib/decoction.php，页面不重复实现任何判定。
 * 权限：查看 decoction_view；开单/流转/发货 decoction_edit。
 * 实现说明：表格按钮一律用 data-act + 事件委托，不在内联 onclick 里拼字符串，
 *           姓名/地址含引号也不会截断 JS 字面量（这是本项目踩过的坑）。
 */
require __DIR__ . '/config.php';
require __DIR__ . '/lib/perm.php';
require __DIR__ . '/lib/decoction.php';
need_login();
if (!can('decoction_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('decoction_edit');
$unitFee = deco_unit_fee(db());
/* 默认标签页可用 ?tab=list 直达流水（可收藏、可截图工具定位），避免每次都要手点 */
$tab = ($_GET['tab'] ?? '') === 'list' ? 'list' : 'cand';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>代煎与快递 - 有医帮</title>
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
.btn:disabled{opacity:.45;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.warn b{color:#d48806}
.kpi.money b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.tabs{display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap}
.tabs button{background:#fff;border:1px solid #d9dee3;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer;color:#66707a}
.tabs button.on{background:#1f6f43;color:#fff;border-color:#1f6f43}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters select,.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff;flex:0 0 auto}
.filters select{width:auto;min-width:110px;max-width:180px}
/* 关键词框必须限宽：不限宽会占满整行，把「查询」按钮挤到下一行，看着像断版 */
.filters input#fKw{width:240px;max-width:100%}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.st-pending{background:#fff7e6;color:#d48806}
.st-soaking{background:#e8f1fd;color:#1f6f43}
.st-decocting{background:#fdeee0;color:#c0392b}
.st-packing{background:#f3e8fd;color:#7c3aed}
.st-ready{background:#e6f9ef;color:#00a05a}
.st-shipped{background:#e0f0ff;color:#1f6f43}
.st-done{background:#f2f4f7;color:#66707a}
.st-cancelled{background:#f2f4f7;color:#a0a8b0;text-decoration:line-through}
.exp{background:#fff2e8;color:#d4380d;font-size:11px;padding:1px 5px;border-radius:3px}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:620px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;margin-bottom:9px;align-items:center;flex-wrap:wrap}
.modal label{font-size:13px;color:#66707a;min-width:86px}
.modal select,.modal input,.modal textarea{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;font-family:inherit}
.modal textarea{width:100%;min-height:60px}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.modal .hint{font-size:12px;color:#8a939b;line-height:1.6;margin:6px 0 10px}
.logline{font-size:12px;color:#66707a;padding:4px 0;border-bottom:1px dashed #eee}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th.hide,.utable td.hide{display:none}
}
</style>
</head>
<body>
<div class="navbar">
  <span class="logo">有医帮</span>
  <a href="index.php">工作台</a>
  <a href="reception.php">接诊</a>
  <a href="charge.php">收费</a>
  <a href="dispense.php">发药</a>
  <a href="decoction.php" class="act">代煎快递</a>
  <a href="therapy.php">理疗执行</a>
  <a href="trace.php">追溯码</a>
  <a href="stock.php">库存</a>
  <a href="member.php">会员储值</a>
  <a href="followup.php">客户维护</a>
  <span class="right"><a href="logout.php">退出</a></span>
</div>

<div class="wrap">
  <div class="hd">
    <h2>🍵 代煎与快递</h2>
    <span class="sub">饮片处方收款后开代煎单，按浸泡→煎制→包装→待取/待发推进；快递发货必须登记公司与单号。</span>
    <span class="sp"></span>
    <span class="sub">代煎单价 <?= htmlspecialchars(number_format($unitFee, 2)) ?> 元/付</span>
    <button class="btn ghost" onclick="loadAll()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="kpis" id="kpis"></div>

  <div class="tabs">
    <button id="tabCand" class="<?= $tab === 'cand' ? 'on' : '' ?>" onclick="switchTab('cand')">待开单（已收款饮片处方）</button>
    <button id="tabList" class="<?= $tab === 'list' ? 'on' : '' ?>" onclick="switchTab('list')">代煎单流水</button>
  </div>

  <div class="card" id="paneCand"<?= $tab === 'list' ? ' style="display:none"' : '' ?>>
    <h3>🧾 可开代煎的就诊<span class="sp"></span>
      <span class="sub" style="font-size:12px;color:#8a939b;font-weight:400">条件：已收款 + 有饮片处方 + 尚未开代煎单</span></h3>
    <div id="candBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card" id="paneList"<?= $tab === 'cand' ? ' style="display:none"' : '' ?>>
    <h3>📦 代煎单流水<span class="sp"></span></h3>
    <div class="filters">
      <select id="fStatus" onchange="loadList()">
        <option value="">全部状态</option>
      </select>
      <select id="fExpress" onchange="loadList()">
        <option value="">快递/自取不限</option>
        <option value="1">需快递</option>
        <option value="0">自取</option>
      </select>
      <input id="fKw" placeholder="患者姓名/电话/快递单号" onkeydown="if(event.key==='Enter')loadList()">
      <button class="btn sm" onclick="loadList()">查询</button>
    </div>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>

<script>
const A = 'api.php';
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const TAB = <?= json_encode($tab) ?>;
const UNIT_FEE = <?= json_encode($unitFee) ?>;
let ST = {};          /* 状态中文名 */
let CAND = [];        /* 可开单列表 */
let ORDERS = [];      /* 代煎单列表 */
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = n => Number(n || 0).toFixed(2);

function msg(t, ok) {
  const m = document.getElementById('msg');
  m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err');
  setTimeout(() => { m.className = 'msg'; }, 4000);
}
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch(A + '?act=' + action + (data ? '' : ''), opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
function stPill(s) {
  return '<span class="pill st-' + esc(s) + '">' + esc(ST[s] || s) + '</span>';
}
function switchTab(t) {
  document.getElementById('tabCand').classList.toggle('on', t === 'cand');
  document.getElementById('tabList').classList.toggle('on', t === 'list');
  document.getElementById('paneCand').style.display = t === 'cand' ? '' : 'none';
  document.getElementById('paneList').style.display = t === 'list' ? '' : 'none';
  if (t === 'list') loadList(); else loadCand();
}

async function loadAll() {
  try {
    const s = await api('decoction_stats');
    const k = s.stats || {};
    document.getElementById('kpis').innerHTML = [
      ['待煎', k.pending || 0, ''],
      ['煎制中（浸泡/煎制/包装）', k.working || 0, 'warn'],
      ['待取/待发', k.ready || 0, 'warn'],
      ['已发货', k.shipped || 0, ''],
      ['今日完成', k.done_today || 0, ''],
      ['今日代煎费（元）', money(k.fee_today), 'money'],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    ST = s.statuses || {};
    const sel = document.getElementById('fStatus');
    if (sel.options.length <= 1) {
      Object.entries(ST).forEach(([k2, v2]) => {
        const o = document.createElement('option'); o.value = k2; o.textContent = v2; sel.appendChild(o);
      });
    }
    await loadCand();
  } catch (e) { msg(e.message, false); }
}

async function loadCand() {
  const box = document.getElementById('candBox');
  try {
    const j = await api('decoction_candidates');
    CAND = j.rows || [];
    if (!CAND.length) { box.innerHTML = '<div class="empty">没有待开单的就诊（已收款饮片处方都已开过代煎单）</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>患者</th><th>电话</th><th class="hide">就诊</th>'
      + '<th>付数建议</th><th class="hide">饮片处方金额</th><th>操作</th></tr></thead><tbody>'
      + CAND.map(r => '<tr><td>' + esc(r.patient_name) + '</td><td class="dim">' + esc(r.patient_phone) + '</td>'
        + '<td class="hide dim">' + esc((r.finished_at || r.registered_at || '').slice(0, 16)) + '</td>'
        + '<td>' + esc(r.packs_suggest) + ' 付</td>'
        + '<td class="hide dim">' + money(r.rx_total) + ' 元</td>'
        + '<td><div class="ops">'
        + (CAN_EDIT ? '<button class="btn sm" data-act="create" data-id="' + esc(r.visit_id) + '">开代煎单</button>' : '<span class="dim">—</span>')
        + '</div></td></tr>').join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function loadList() {
  const box = document.getElementById('listBox');
  try {
    const p = new URLSearchParams({
      status: document.getElementById('fStatus').value,
      express: document.getElementById('fExpress').value,
      kw: document.getElementById('fKw').value.trim(),
    });
    const r = await fetch(A + '?act=decoction_list&' + p.toString());
    const j = await r.json();
    if (!j.ok) throw new Error(j.error || '加载失败');
    ST = j.statuses || ST;
    ORDERS = j.rows || [];
    if (!ORDERS.length) { box.innerHTML = '<div class="empty">没有符合条件的代煎单</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>单号</th><th>患者</th><th>付数/煎法</th><th>状态</th>'
      + '<th class="hide">快递</th><th class="hide">开单</th><th>操作</th></tr></thead><tbody>'
      + ORDERS.map(o => {
        const ops = [];
        if (CAN_EDIT) {
          ops.push('<button class="btn sm ghost" data-act="detail" data-id="' + esc(o.id) + '">详情</button>');
          ops.push('<button class="btn sm ghost" data-act="print" data-id="' + esc(o.id) + '">打印</button>');
          if (['pending', 'soaking'].includes(o.status)) ops.push('<button class="btn sm ghost" data-act="edit" data-id="' + esc(o.id) + '">改单</button>');
          if (!['done', 'cancelled'].includes(o.status)) ops.push('<button class="btn sm" data-act="flow" data-id="' + esc(o.id) + '">推进</button>');
        } else {
          ops.push('<button class="btn sm ghost" data-act="detail" data-id="' + esc(o.id) + '">详情</button>');
        }
        const exp = Number(o.express_required) === 1
          ? '<span class="exp">快递</span> ' + esc(o.express_co || '未定') + (o.express_no ? ' ' + esc(o.express_no) : '')
          : '<span class="dim">自取</span>';
        return '<tr><td>#' + esc(o.id) + '</td>'
          + '<td>' + esc(o.patient_name) + '<div class="dim">' + esc(o.patient_phone) + '</div></td>'
          + '<td>' + esc(o.packs) + ' 付<div class="dim">' + esc(o.method || '常规煎法') + (o.urgency === 'urgent' ? ' · 加急' : '') + '</div></td>'
          + '<td>' + stPill(o.status) + (Number(o.fee) > 0 ? '<div class="dim">' + money(o.fee) + ' 元</div>' : '') + '</td>'
          + '<td class="hide">' + exp + '</td>'
          + '<td class="hide dim">' + esc(o.created_at ? o.created_at.slice(5, 16) : '') + '<div>' + esc(o.created_username || '') + '</div></td>'
          + '<td><div class="ops">' + ops.join('') + '</div></td></tr>';
      }).join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

/* ---- 弹窗 ---- */
function closeDlg() { document.getElementById('dlg').classList.remove('show'); }
function openDlg(html) {
  document.getElementById('dlgBody').innerHTML = html;
  document.getElementById('dlg').classList.add('show');
}

function formRow(label, inner) {
  return '<div class="row"><label>' + esc(label) + '</label>' + inner + '</div>';
}

/* 开单 */
function dlgCreate(visitId) {
  feeTouched = false; /* 新开单要重新按付数算费，不能被上一次改单的手工值卡住 */
  const r = CAND.find(x => String(x.visit_id) === String(visitId)) || {};
  const packs = Number(r.packs_suggest || 7);
  openDlg('<h4>开代煎单</h4>'
    + '<div class="hint">患者：' + esc(r.patient_name || '') + ' · ' + esc(r.patient_phone || '')
    + '<br>代煎单价 ' + money(UNIT_FEE) + ' 元/付，代煎费按付数自动算出，可手工改（如加急加价）。</div>'
    + formRow('付数', '<input id="fPacks" type="number" min="1" max="60" value="' + packs + '" style="width:90px" oninput="feeSync()">')
    + formRow('煎法', '<input id="fMethod" placeholder="如：常规煎服 / 先煎后下 / 包煎" style="width:320px" value="常规煎服">')
    + formRow('紧急度', '<select id="fUrg"><option value="normal">普通</option><option value="urgent">加急</option></select>')
    + formRow('代煎费', '<input id="fFee" type="number" step="0.01" min="0" value="' + money(packs * UNIT_FEE) + '" style="width:110px"> 元')
    + formRow('取药方式', '<select id="fExp" onchange="expToggle()"><option value="0">到店自取</option><option value="1">快递寄送</option></select>')
    + '<div id="expBox" style="display:none">'
    + formRow('收件人', '<input id="fRecv" style="width:150px" value="' + esc(r.patient_name || '') + '">')
    + formRow('收件电话', '<input id="fRPhone" style="width:150px" value="' + esc(r.patient_phone || '') + '">')
    + formRow('收件地址', '<input id="fAddr" placeholder="省市区+详细地址" style="width:380px">')
    + '</div>'
    + formRow('备注', '<input id="fRemark" style="width:380px" placeholder="如：客户要求煎浓一点">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doCreate(' + esc(visitId) + ')">保存</button></div>');
  feeSync();
}

/* 付数变化时同步代煎费；用户改过费用后不再覆盖 */
let feeTouched = false;
function feeSync() {
  const fee = document.getElementById('fFee');
  if (!fee || feeTouched) return;
  const p = Number(document.getElementById('fPacks').value || 0);
  fee.value = money(p * UNIT_FEE);
}
function expToggle() {
  const on = document.getElementById('fExp').value === '1';
  document.getElementById('expBox').style.display = on ? '' : 'none';
}

async function doCreate(visitId) {
  const d = {
    visit_id: visitId,
    packs: document.getElementById('fPacks').value,
    method: document.getElementById('fMethod').value,
    urgency: document.getElementById('fUrg').value,
    fee: document.getElementById('fFee').value,
    express_required: document.getElementById('fExp').value === '1' ? 1 : 0,
    receiver: document.getElementById('fRecv') ? document.getElementById('fRecv').value : '',
    receiver_phone: document.getElementById('fRPhone') ? document.getElementById('fRPhone').value : '',
    address: document.getElementById('fAddr') ? document.getElementById('fAddr').value : '',
    remark: document.getElementById('fRemark').value,
  };
  try {
    await api('decoction_save', d);
    feeTouched = false;
    closeDlg(); msg('代煎单已开，付数 ' + d.packs + '，代煎费 ' + money(d.fee) + ' 元', true);
    await loadAll(); switchTab('list');
  } catch (e) { msg(e.message, false); }
}

/* 改单 */
function dlgEdit(id) {
  const o = ORDERS.find(x => String(x.id) === String(id));
  if (!o) return;
  feeTouched = true;
  openDlg('<h4>修改代煎单 #' + esc(o.id) + '</h4>'
    + '<div class="hint">仅「待煎 / 浸泡」阶段可改付数与煎法；已下锅再改会与实物不符。</div>'
    + formRow('付数', '<input id="fPacks" type="number" min="1" max="60" value="' + esc(o.packs) + '" style="width:90px">')
    + formRow('煎法', '<input id="fMethod" style="width:320px" value="' + esc(o.method) + '">')
    + formRow('紧急度', '<select id="fUrg"><option value="normal"' + (o.urgency === 'normal' ? ' selected' : '') + '>普通</option>'
      + '<option value="urgent"' + (o.urgency === 'urgent' ? ' selected' : '') + '>加急</option></select>')
    + formRow('代煎费', '<input id="fFee" type="number" step="0.01" min="0" value="' + money(o.fee) + '" style="width:110px"> 元')
    + formRow('取药方式', '<select id="fExp"><option value="0"' + (Number(o.express_required) ? '' : ' selected') + '>到店自取</option>'
      + '<option value="1"' + (Number(o.express_required) ? ' selected' : '') + '>快递寄送</option></select>')
    + formRow('收件人', '<input id="fRecv" style="width:150px" value="' + esc(o.receiver) + '">')
    + formRow('收件电话', '<input id="fRPhone" style="width:150px" value="' + esc(o.receiver_phone) + '">')
    + formRow('收件地址', '<input id="fAddr" style="width:380px" value="' + esc(o.address) + '">')
    + formRow('备注', '<input id="fRemark" style="width:380px" value="' + esc(o.remark || '') + '">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doEdit(' + esc(o.id) + ')">保存</button></div>');
}

async function doEdit(id) {
  const d = {
    order_id: id,
    packs: document.getElementById('fPacks').value,
    method: document.getElementById('fMethod').value,
    urgency: document.getElementById('fUrg').value,
    fee: document.getElementById('fFee').value,
    express_required: document.getElementById('fExp').value === '1' ? 1 : 0,
    receiver: document.getElementById('fRecv').value,
    receiver_phone: document.getElementById('fRPhone').value,
    address: document.getElementById('fAddr').value,
    remark: document.getElementById('fRemark').value,
  };
  try {
    await api('decoction_update', d);
    feeTouched = false; closeDlg(); msg('已保存', true); await loadAll(); switchTab('list');
  } catch (e) { msg(e.message, false); }
}

/* 流转 */
async function dlgFlow(id) {
  try {
    const j = await api('decoction_get&order_id=' + id);
    const o = j.order;
    const next = (j.next_statuses || []).filter(s => s !== 'cancelled');
    const needExp = Number(o.express_required) === 1;
    openDlg('<h4>推进代煎单 #' + esc(o.id) + '（' + esc(ST[o.status] || o.status) + '）</h4>'
      + '<div class="hint">患者 ' + esc(o.patient_name) + ' · ' + esc(o.packs) + ' 付 · ' + esc(o.method || '常规煎服')
      + (needExp ? '<br>此单为<b>快递</b>：到「已发货」必须填快递公司与单号。' : '<br>此单为<b>到店自取</b>。') + '</div>'
      + formRow('下一步', '<select id="fTo">' + next.map(s => '<option value="' + esc(s) + '">' + esc(ST[s] || s) + '</option>').join('') + '</select>')
      + '<div id="shipBox" style="display:none">'
      + formRow('快递公司', '<input id="fCo" style="width:130px" placeholder="顺丰/京东/邮政" value="' + esc(o.express_co || '') + '">')
      + formRow('快递单号', '<input id="fNo" style="width:200px" value="' + esc(o.express_no || '') + '">')
      + formRow('收件人', '<input id="fRecv" style="width:150px" value="' + esc(o.receiver || o.patient_name) + '">')
      + formRow('收件电话', '<input id="fRPhone" style="width:150px" value="' + esc(o.receiver_phone || o.patient_phone) + '">')
      + formRow('收件地址', '<input id="fAddr" style="width:380px" value="' + esc(o.address || '') + '">')
      + '</div>'
      + formRow('备注', '<input id="fNote" style="width:380px" placeholder="如：已煎好 7 付，客户自取">')
      + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
      + '<button class="btn warn" onclick="doCancel(' + esc(o.id) + ')">作废此单</button>'
      + '<button class="btn" onclick="doFlow(' + esc(o.id) + ')">确认推进</button></div>');
    const sel = document.getElementById('fTo');
    const sync = () => { document.getElementById('shipBox').style.display = sel.value === 'shipped' ? '' : 'none'; };
    sel.onchange = sync; sync();
  } catch (e) { msg(e.message, false); }
}

async function doFlow(id) {
  const to = document.getElementById('fTo').value;
  const d = { order_id: id, status: to, note: document.getElementById('fNote').value };
  if (to === 'shipped') {
    d.express_co = document.getElementById('fCo').value;
    d.express_no = document.getElementById('fNo').value;
    d.receiver = document.getElementById('fRecv').value;
    d.receiver_phone = document.getElementById('fRPhone').value;
    d.address = document.getElementById('fAddr').value;
  }
  try {
    await api('decoction_set_status', d);
    closeDlg(); msg('已推进到「' + (ST[to] || to) + '」', true); await loadAll(); switchTab('list');
  } catch (e) { msg(e.message, false); }
}

function dlgCancel(id) {
  const o = ORDERS.find(x => String(x.id) === String(id)) || {};
  openDlg('<h4>作废代煎单 #' + esc(id) + '</h4>'
    + '<div class="hint">作废后该就诊可重新开单（沿用原单号）。已发货的单需先确认客户已收到。</div>'
    + formRow('作废原因', '<input id="fReason" style="width:380px" placeholder="如：客户改方 / 客户要求自煎">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn danger" onclick="doCancel(' + esc(id) + ')">确认作废</button></div>');
}

async function doCancel(id) {
  /* 作废入口有两处：流转弹窗（无原因输入框）与专用作废弹窗（有输入框）。
     前者用 prompt 收集原因，避免「点了作废却因为取不到原因被拒」这种哑巴亏。 */
  const el = document.getElementById('fReason');
  let reason = el ? el.value.trim() : '';
  if (!el) reason = (window.prompt('作废原因（必填）', '客户改方') || '').trim();
  if (!reason) { msg('作废必须填写原因', false); return; }
  try {
    await api('decoction_cancel', { order_id: id, reason });
    closeDlg(); msg('已作废', true); await loadAll(); switchTab('list');
  } catch (e) { msg(e.message, false); }
}

/* 详情：含处方明细与流转留痕 */
async function dlgDetail(id) {
  try {
    const j = await api('decoction_get&order_id=' + id);
    const o = j.order, items = j.items || [], logs = j.logs || [];
    const rx = items.length
      ? '<table class="utable"><thead><tr><th>饮片</th><th>克数</th><th>特殊煎法</th></tr></thead><tbody>'
        + items.map(it => '<tr><td>' + esc(it.name || '') + (it.prep ? '<div class="dim">' + esc(it.prep) + '</div>' : '') + '</td>'
          + '<td>' + esc(it.qty || '') + 'g</td><td class="dim">' + esc(it.decoct || '—') + '</td></tr>').join('')
        + '</tbody></table>'
      : '<div class="empty">处方明细为空</div>';
    openDlg('<h4>代煎单 #' + esc(o.id) + ' ' + stPill(o.status) + '</h4>'
      + '<div class="hint">患者 ' + esc(o.patient_name) + ' · ' + esc(o.patient_phone) + ' · 来源就诊 #' + esc(o.visit_id)
      + '<br>付数 ' + esc(o.packs) + ' · 煎法 ' + esc(o.method || '常规煎服') + ' · 紧急度 ' + (o.urgency === 'urgent' ? '加急' : '普通')
      + ' · 代煎费 ' + money(o.fee) + ' 元'
      + (Number(o.express_required) === 1
        ? '<br>快递：' + esc(o.express_co || '未定') + ' ' + esc(o.express_no || '无单号') + ' → ' + esc(o.receiver || '') + ' ' + esc(o.receiver_phone || '') + ' ' + esc(o.address || '')
        : '<br>取药方式：到店自取')
      + (o.cancel_reason ? '<br>作废原因：' + esc(o.cancel_reason) : '') + '</div>'
      + '<h4 style="font-size:13px;margin-top:12px">饮片明细</h4>' + rx
      + '<h4 style="font-size:13px;margin-top:12px">流转留痕（' + logs.length + ' 条）</h4>'
      + (logs.length ? logs.map(l => '<div class="logline">' + esc((l.created_at || '').slice(0, 16)) + ' · ' + esc(l.username || '系统')
        + ' · ' + esc(l.action) + ' ' + esc((ST[l.from_status] || l.from_status || '') + ' → ' + (ST[l.to_status] || l.to_status || ''))
        + (l.note ? ' · ' + esc(l.note) : '') + '</div>').join('') : '<div class="empty">暂无记录</div>')
      + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">关闭</button></div>');
  } catch (e) { msg(e.message, false); }
}

/* 打印：药房联 + 客户联同页，客户联带取药/快递信息 */
async function doPrint(id) {
  try {
    const j = await api('decoction_print&order_id=' + id);
    const o = j.order, items = j.items || [];
    const list = items.map(it => esc(it.name || '') + ' ' + esc(it.qty || '') + 'g' + (it.decoct ? '（' + esc(it.decoct) + '）' : '')).join('　');
    const exp = Number(o.express_required) === 1
      ? '快递：' + esc(o.express_co || '未定') + ' ' + esc(o.express_no || '') + '<br>收件：' + esc(o.receiver || '') + ' ' + esc(o.receiver_phone || '') + '<br>' + esc(o.address || '')
      : '取药方式：到店自取';
    const html = '<html><head><meta charset="utf-8"><title>代煎单 #' + esc(o.id) + '</title>'
      + '<style>body{font:13px/1.7 "PingFang SC",sans-serif;padding:16px}'
      + '.t{font-size:18px;font-weight:700;margin-bottom:6px}.m{color:#666;font-size:12px;margin-bottom:10px}'
      + 'table{width:100%;border-collapse:collapse;margin:8px 0}td,th{border:1px solid #ccc;padding:5px 7px;font-size:12px}'
      + '.hr{border-top:1px dashed #999;margin:14px 0}</style></head><body>'
      + '<div class="t">代煎单（药房联） #' + esc(o.id) + '</div>'
      + '<div class="m">患者：' + esc(o.patient_name) + '　电话：' + esc(o.patient_phone) + '　就诊号：' + esc(o.visit_id) + '</div>'
      + '<div class="m">付数：' + esc(o.packs) + ' 付　煎法：' + esc(o.method || '常规煎服') + '　紧急度：' + (o.urgency === 'urgent' ? '加急' : '普通') + '</div>'
      + '<table><tr><th>饮片组成</th></tr><tr><td>' + list + '</td></tr></table>'
      + '<div class="m">代煎费：' + money(o.fee) + ' 元　开单人：' + esc(o.created_username || '') + '　开单时间：' + esc((o.created_at || '').slice(0, 16)) + '</div>'
      + '<div class="hr"></div>'
      + '<div class="t">取药/快递凭据（客户联） #' + esc(o.id) + '</div>'
      + '<div class="m">患者：' + esc(o.patient_name) + '　付数：' + esc(o.packs) + ' 付</div>'
      + '<div class="m">' + exp + '</div>'
      + '<div class="m">当前状态：' + esc(j.status_label || '') + '　咨询电话请拨本馆前台</div>'
      + '</body></html>';
    const w = window.open('', '_blank');
    w.document.write(html); w.document.close(); w.focus(); setTimeout(() => w.print(), 300);
  } catch (e) { msg(e.message, false); }
}

/* 事件委托：所有表格按钮都从这里走，不在内联 onclick 拼字符串 */
document.addEventListener('click', ev => {
  const b = ev.target.closest('[data-act]');
  if (!b) return;
  const id = b.getAttribute('data-id');
  const act = b.getAttribute('data-act');
  if (act === 'create') dlgCreate(id);
  else if (act === 'edit') dlgEdit(id);
  else if (act === 'flow') dlgFlow(id);
  else if (act === 'detail') dlgDetail(id);
  else if (act === 'print') doPrint(id);
});
document.getElementById('dlg').addEventListener('click', ev => {
  if (ev.target.id === 'dlg') closeDlg();
});

loadAll().then(() => { if (TAB === 'list') switchTab('list'); });
</script>
</body>
</html>
