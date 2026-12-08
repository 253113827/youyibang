<?php
/* 有医帮 - 理疗预约与执行单工作台
 * 定位：理疗是按「项目时长占人占床」的资源排期，和门诊叫号不是一回事；执行单是「次数」的账。
 * 口径：时长计算、排期冲突、次数锁行、撤销复算全部在 lib/therapy.php，
  <a href="trace.php">追溯码</a>
 *       页面不自己算时间也不自己改次数，只负责展示与收集参数。
 * 权限：查看 therapy_view；排期与划扣 therapy_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/therapy.php';
need_login();
if (!can('therapy_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('therapy_edit');
$today = date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>理疗预约与执行 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<script src="assets/localdate.js"></script>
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
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.tabs{display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap}
.tabs a{padding:6px 12px;border-radius:6px;background:#fff;border:1px solid #dfe6e2;color:#66707a;text-decoration:none;font-size:13px}
.tabs a.act{background:#1f6f43;color:#fff;border-color:#1f6f43}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters select,.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
.filters input#kw{width:220px;max-width:100%}
/* 日期框默认占满整行，会把「查看」挤到下一行；排期页必须一行看完 */
.filters input[type=date],.filters input[type=time]{width:150px;flex:0 0 auto}
.filters label{white-space:nowrap}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
/* 项目名不能被逐字折行（窄屏下「针灸治疗」会碎成两行）；时长副行在窄屏直接收起 */
.utable td.proc{white-space:nowrap}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.st-booked{background:#eef4fd;color:#2563eb}
.st-arrived{background:#e6f9ef;color:#00a05a}
.st-in_progress{background:#fff7e6;color:#d48806}
.st-done{background:#f2f4f7;color:#66707a}
.st-no_show{background:#fdecec;color:#c62828}
.st-cancelled{background:#f2f4f7;color:#a0a8b0}
.ost-active{background:#e6f9ef;color:#00a05a}
.ost-used{background:#f2f4f7;color:#66707a}
.ost-expired{background:#fff7e6;color:#d48806}
.ost-void{background:#fdecec;color:#c62828}
.timeline{font-size:13px}
.timeline .li{display:flex;gap:10px;padding:7px 0;border-bottom:1px dashed #eef0f2}
.timeline .li .t{color:#8a939b;min-width:140px;font-size:12px}
.timeline .li .a{min-width:60px}
.timeline .li .x{color:#66707a}
.act-execute{color:#00a05a}
.act-revoke{color:#d48806}
.act-create{color:#1f6f43}
.act-void{color:#c62828}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:580px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;margin-bottom:9px;align-items:center;flex-wrap:wrap}
.modal label{font-size:13px;color:#66707a;min-width:80px}
.modal select,.modal input,.modal textarea{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;font-family:inherit}
.modal textarea{width:100%;min-height:60px}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.modal .hint{font-size:12px;color:#8a939b;line-height:1.6;margin:6px 0 10px}
.pick{position:relative}
.pick .list{position:absolute;z-index:60;background:#fff;border:1px solid #dfe6e2;border-radius:6px;box-shadow:0 4px 12px rgba(0,0,0,.1);max-height:220px;overflow:auto;width:320px;display:none}
.pick .list.show{display:block}
.pick .list div{padding:7px 10px;font-size:13px;cursor:pointer;border-bottom:1px solid #f4f6f5}
.pick .list div:hover{background:#f4faf7}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th.hide,.utable td.hide{display:none}
  .utable .durnote{display:none}
  /* 窄屏下操作列要给按钮留出两列宽度，否则四个按钮竖着堆成一条，行高失控 */
  .utable td.opscell{min-width:104px}
  .utable .btn.sm{padding:3px 7px;font-size:11px}
  .pick .list{width:calc(100vw - 60px)}
}
</style>
</head>
<body>
<?php $NAV_CURRENT='therapy.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>🧘 理疗预约与执行单</h2>
    <span class="sub">按项目时长排期、执行划扣、剩余次数与撤销留痕。所有次数变动逐笔可复算。</span>
    <span class="sp"></span>
    <button class="btn ghost" onclick="boot()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="card">
    <div class="filters">
      <label style="font-size:13px;color:#66707a">日期</label>
      <input type="date" id="day" value="<?= $today ?>" onchange="boot()">
      <button class="btn sm" onclick="boot()">查看</button>
      <span class="dim" style="font-size:12px;color:#8a939b" id="dayHint"></span>
    </div>
    <div class="kpis" id="kpis"></div>
  </div>

  <div class="tabs" id="tabs">
    <a href="javascript:;" data-tab="appt" class="act">预约排期</a>
    <a href="javascript:;" data-tab="order">执行单</a>
  </div>

  <div class="card" id="tabAppt">
    <h3>📅 预约排期<span class="sp"></span>
      <?php if ($canEdit): ?><button class="btn sm" onclick="openApptDlg(0)">＋ 新增预约</button>
      <button class="btn sm ghost" onclick="openOpdPending()">🩺 待排期的外治处方</button><?php endif; ?>
    </h3>
    <div id="apptBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card" id="tabOrder" style="display:none">
    <h3>🎫 执行单<span class="sp"></span>
      <?php if ($canEdit): ?><button class="btn sm" onclick="openOrderDlg()">＋ 开执行单</button><?php endif; ?>
    </h3>
    <div class="filters">
      <input id="kw" placeholder="患者姓名 / 电话" onkeydown="if(event.key==='Enter')searchPatient()">
      <button class="btn sm ghost" onclick="searchPatient()">查患者执行单</button>
      <span class="dim" style="font-size:12px;color:#8a939b">不填关键词 = 看当天有执行/开单的流水</span>
    </div>
    <div id="orderBox"><div class="empty">加载中…</div></div>
    <div class="hint" id="trcSum" style="margin-top:10px">加载中…</div>
    <div class="filters" style="margin-top:6px">
      <button class="btn sm ghost" onclick="trcCheck()">先看要修哪些</button>
      <?php if ($canEdit): ?><button class="btn sm" onclick="trcFix(false)">按留痕补记次数</button><?php endif; ?>
      <span class="dim" style="font-size:12px;color:#8a939b">次数是计数、留痕是凭据：只把计数补到留痕净次数，留痕少的一侧只报不动（补计数不往留痕里塞假动作）</span>
    </div>
  </div>

  <div class="card" id="detailCard" style="display:none">
    <h3 id="detailTitle">执行单详情</h3>
    <div id="detailBox"></div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>

<script>
const A = 'api.php';
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let DICT = [], APPTS = [], ORDERS = [], CUR_ORDER = null, DAY = document.getElementById('day').value;
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = n => Number(n || 0).toFixed(2);
const hm = t => String(t || '').slice(0, 5);
const ST = { booked:'已预约', arrived:'已到店', in_progress:'理疗中', done:'已完成', no_show:'未到店', cancelled:'已取消' };
const OST = { active:'生效中', used:'次数已用完', expired:'已过期', void:'已作废' };
const ACT = { create:'开单', execute:'划扣', revoke:'撤销', void:'作废', expire:'过期' };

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
const stPill = s => '<span class="pill st-' + esc(s) + '">' + esc(ST[s] || s) + '</span>';
/* 执行次数对留痕的核对：次数是计数、留痕是凭据（每条 execute 记了变动后次数、撤销占同一个 seq）。
   为什么放在执行单页：次数错了，剩余次数、卡项负债、按剩余次数算的退费金额一起错，而且不报错。
   为什么补计数不往留痕里塞假动作：留痕的 action 枚举里没有 adjust，塞 execute 会把次数算多。 */
async function trcCheck() {
  const box = document.getElementById('trcSum');
  if (!box) return;
  try {
    const j = await api('therapy_selfcheck');
    const bad = (j.cnt_lt_trace || 0) + (j.cnt_gt_trace || 0) + (j.snap_diff || 0) + (j.seq_bad || 0);
    let h = bad ? ('<span style="color:#c0392b">有 ' + bad + ' 项不符</span>') : '<span style="color:#00b578">次数与留痕一致</span>';
    h += ' 执行单 ' + (j.orders || 0) + ' 张；次数少记 ' + (j.cnt_lt_trace || 0) + '（差 ' + (j.delta || 0) + ' 次）· 次数多记 '
      + (j.cnt_gt_trace || 0) + ' · 快照不符 ' + (j.snap_diff || 0) + ' · 序号重复 ' + (j.seq_bad || 0);
    (j.rows || []).slice(0, 6).forEach(x => {
      h += '<br>执行单 #' + x.order_id + '（' + esc(x.procedure_name) + '）：留痕净次数 ' + x.net_exec + ' / 卡上记 ' + x.times_used + '/' + x.times_total;
    });
    (j.seq_rows || []).slice(0, 4).forEach(x => {
      h += '<br>执行单 #' + x.order_id + ' 第 ' + x.seq + ' 次划扣有 ' + x.n + ' 条留痕（序号被复用，撤销后不该再占同一个号）';
    });
    box.innerHTML = h;
  } catch (e) { box.textContent = '核对失败：' + e.message; }
}
async function trcFix(dry) {
  try {
    if (!dry && !confirm('按留痕给执行单补记次数？（只补不削，留痕少的一侧只报不动）')) return;
    const j = await api('therapy_recon_fix', { dry: dry ? 1 : 0 });
    msg((dry ? '将补记 ' : '已补记 ') + (j.fixed || 0) + ' 张执行单次数 +' + (j.delta || 0) + ' 次（留痕少的一侧 ' + (j.skipped || 0) + ' 张只报不动）', true);
    trcCheck(); boot();
  } catch (e) { msg(e.message, false); }
}

const ostPill = s => '<span class="pill ost-' + esc(s) + '">' + esc(OST[s] || s) + '</span>';

function switchTab(t) {
  document.querySelectorAll('#tabs a').forEach(a => a.classList.toggle('act', a.dataset.tab === t));
  document.getElementById('tabAppt').style.display = t === 'appt' ? '' : 'none';
  document.getElementById('tabOrder').style.display = t === 'order' ? '' : 'none';
}

async function boot() {
  DAY = document.getElementById('day').value || ymdLocal();
  document.getElementById('dayHint').textContent = isTodayYmd(DAY) ? '（今天）' : '';
  try {
    const s = await api('therapy_stats&date=' + DAY);
    const d = s.stats || {};
    /* 「未到店」与「爽约率」只在过去日期显示：今天还没过完，判爽约太早，
     * 显示 0% 会被读成"今天没人爽约"，其实是"还没到判定的时候"。 */
    const pastDay = !isTodayYmd(DAY);
    document.getElementById('kpis').innerHTML = [
      ['已预约', d.booked || 0, ''],
      ['已到店', d.arrived || 0, ''],
      ['理疗中', d.in_progress || 0, ''],
      ['今日已完成', d.done || 0, ''],
      ['今日划扣次数', d.exec_today || 0, 'hot'],
      ['生效执行单', d.active_orders || 0, ''],
      ['剩≤2 次待续', d.near_done || 0, 'hot'],
    ].concat(pastDay ? [
      ['未到店', d.no_show || 0, ''],
      ['爽约率（该来 ' + (d.due_total || 0) + ' 人）', ((Number(d.no_show_rate) || 0) * 100).toFixed(1) + '%', 'hot'],
    ] : []).map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    const dt = await api('therapy_dict');
    DICT = dt.rows || [];
    await loadAppts();
    await loadOrders();
  } catch (e) { msg(e.message, false); }
}

async function loadAppts() {
  const box = document.getElementById('apptBox');
  try {
    const j = await api('therapy_appt_list&date=' + DAY);
    APPTS = j.rows || [];
    if (!APPTS.length) { box.innerHTML = '<div class="empty">这天没有理疗预约</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>时间</th><th>患者</th><th>项目</th>'
      + '<th class="hide">执行人</th><th>状态</th><th>操作</th></tr></thead><tbody>'
      + APPTS.map(a => {
        const ops = [];
        if (CAN_EDIT) {
          (a.next || []).forEach(n => ops.push('<button class="btn sm ' + (n === 'cancelled' ? 'ghost' : '') + '" data-act="ast" data-id="' + esc(a.id) + '" data-to="' + esc(n) + '">' + esc(ST[n]) + '</button>'));
          if (!['done','no_show','cancelled'].includes(a.status)) ops.push('<button class="btn sm ghost" data-act="aedit" data-id="' + esc(a.id) + '">改期</button>');
        }
        return '<tr><td>' + esc(hm(a.appt_time)) + '~' + esc(hm(a.end_time)) + '</td>'
          + '<td>' + esc(a.patient_name || '') + '<div class="dim">' + esc(a.patient_phone || '') + '</div></td>'
          + '<td class="proc">' + esc(a.procedure_name) + '<div class="dim durnote">' + esc(a.duration_min) + ' 分钟</div></td>'
          + '<td class="hide dim">' + esc(a.therapist || '—') + '</td>'
          + '<td>' + stPill(a.status) + '</td>'
          + '<td class="opscell"><div class="ops">' + (ops.join('') || '<span class="dim">—</span>') + '</div></td></tr>';
      }).join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function loadOrders(kw) {
  const box = document.getElementById('orderBox');
  try {
    let rows = [];
    if (kw) {
      const pl = await api('patient_list&q=' + encodeURIComponent(kw));
      const pts = pl.rows || pl.patients || [];
      for (const p of pts.slice(0, 8)) {
        const j = await api('therapy_patient_orders&patient_id=' + p.id);
        (j.rows || []).forEach(o => { o.patient_name = p.name; o.patient_phone = p.phone; rows.push(o); });
      }
      if (!rows.length) { box.innerHTML = '<div class="empty">该患者没有执行单</div>'; return; }
    } else {
      const j = await api('therapy_order_list&date=' + DAY);
      rows = j.rows || [];
      if (!rows.length) { box.innerHTML = '<div class="empty">这天没有执行单流水</div>'; return; }
    }
    ORDERS = rows;
    box.innerHTML = '<table class="utable"><thead><tr><th>执行单</th><th>患者</th><th>项目</th>'
      + '<th>次数</th><th class="hide">有效期</th><th>状态</th><th>操作</th></tr></thead><tbody>'
      + rows.map(o => {
        const ops = ['<button class="btn sm ghost" data-act="oget" data-id="' + esc(o.id) + '">详情</button>'];
        if (CAN_EDIT && o.status === 'active' && Number(o.remaining) > 0) ops.push('<button class="btn sm" data-act="oexec" data-id="' + esc(o.id) + '">划扣</button>');
        return '<tr><td>#' + esc(o.id) + '</td>'
          + '<td>' + esc(o.patient_name || '') + '<div class="dim">' + esc(o.patient_phone || '') + '</div></td>'
          + '<td>' + esc(o.procedure_name) + '</td>'
          + '<td>' + esc(o.used_times) + '/' + esc(o.total_times) + ' <span class="dim">剩 ' + esc(o.remaining) + '</span></td>'
          + '<td class="hide dim">' + esc(o.valid_until || '—') + '</td>'
          + '<td>' + ostPill(o.status) + '</td>'
          + '<td class="opscell"><div class="ops">' + ops.join('') + '</div></td></tr>';
      }).join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

function searchPatient() {
  const kw = document.getElementById('kw').value.trim();
  loadOrders(kw);
}

async function openOrderDetail(id) {
  const j = await api('therapy_order_get&order_id=' + id);
  const o = j.order, logs = j.logs || [];
  CUR_ORDER = o;
  document.getElementById('detailCard').style.display = '';
  document.getElementById('detailTitle').innerHTML = '执行单 #' + esc(o.id) + ' · ' + esc(o.patient_name || '')
    + ' · ' + esc(o.procedure_name) + ' ' + ostPill(o.status);
  const ledger = o.ledger_ok ? '<span style="color:#00a05a">账目一致（留痕有效执行 ' + esc(o.valid_exec) + ' 次 = 已用 ' + esc(o.used_times) + ' 次）</span>'
    : '<span style="color:#c0392b">账目不一致：留痕有效执行 ' + esc(o.valid_exec) + ' 次，但已用次数记 ' + esc(o.used_times) + ' 次，请核对</span>';
  const canRevoke = CAN_EDIT && o.status !== 'void' && Number(o.used_times) > 0;
  const canExec = CAN_EDIT && o.status === 'active' && Number(o.remaining) > 0;
  const canVoid = CAN_EDIT && o.status !== 'void' && Number(o.used_times) === 0;
  document.getElementById('detailBox').innerHTML =
    '<div style="font-size:13px;color:#66707a;margin-bottom:8px">'
    + '次数 ' + esc(o.used_times) + '/' + esc(o.total_times) + '，剩 ' + esc(o.remaining) + ' 次；'
    + '有效期至 ' + esc(o.valid_until || '—') + '；金额 ' + money(o.amount) + ' 元。' + ledger + '</div>'
    + '<div class="ops" style="display:flex;gap:6px;margin-bottom:12px">'
    + (canExec ? '<button class="btn sm" data-act="oexec" data-id="' + esc(o.id) + '">划扣一次</button>' : '')
    + (canRevoke ? '<button class="btn sm warn" data-act="orevoke" data-id="' + esc(o.id) + '">撤销最后一次</button>' : '')
    + (canVoid ? '<button class="btn sm danger" data-act="ovoid" data-id="' + esc(o.id) + '">作废</button>' : '')
    + '</div>'
    + '<div class="timeline">' + (logs.length ? logs.map(l =>
        '<div class="li"><span class="t">' + esc(l.created_at) + '</span>'
        + '<span class="a act-' + esc(l.action) + '">' + esc(ACT[l.action] || l.action) + '</span>'
        + '<span class="x">' + (l.seq > 0 ? '第 ' + esc(l.seq) + ' 次 · ' : '')
        + '已用 ' + esc(l.used_after) + ' 次 · ' + esc(l.uname || '') + ' · ' + esc(l.note || '') + '</span></div>'
      ).join('') : '<div class="empty">暂无留痕</div>') + '</div>';
}

/* ---------- 对话框 ---------- */
function closeDlg() { document.getElementById('dlg').className = 'modal'; }
function showDlg(html) {
  document.getElementById('dlgBody').innerHTML = html;
  document.getElementById('dlg').className = 'modal show';
}

function dictOptions(sel) {
  return DICT.map(d => '<option value="' + esc(d.id) + '"' + (String(d.id) === String(sel) ? ' selected' : '') + '>'
    + esc(d.name) + '（' + esc(d.duration_min) + ' 分钟 / ' + money(d.price) + ' 元）</option>').join('');
}

/* 患者联想：输入姓名/电话，回车或点候选。不用下拉 select，患者太多 */
function bindPick(inputId, listId, onPick) {
  const inp = document.getElementById(inputId), list = document.getElementById(listId);
  let timer = null;
  inp.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const kw = inp.value.trim();
      if (!kw) { list.className = 'list'; return; }
      try {
        const j = await api('patient_list&q=' + encodeURIComponent(kw));
        const rows = (j.rows || j.patients || []).slice(0, 10);
        list.innerHTML = rows.map(p => '<div data-id="' + esc(p.id) + '" data-name="' + esc(p.name) + '">'
          + esc(p.name) + ' <span class="dim">' + esc(p.phone || '') + '</span></div>').join('') || '<div class="dim" style="padding:8px 10px">无匹配</div>';
        list.className = 'list show';
        list.querySelectorAll('div[data-id]').forEach(d => d.onclick = () => {
          inp.value = d.dataset.name;
          list.className = 'list';
          onPick(d.dataset.id, d.dataset.name);
        });
      } catch (e) { /* 联想失败不打断填写 */ }
    }, 220);
  });
}

let PICK_PID = 0;
/* 待排期的外治处方：医生开了外治但排期这边没预约，前台看不到就没人排。列出来点一条带入
   排期弹窗——患者与项目预填，时间与执行人由前台定（脚本不猜时间）。 */
async function openOpdPending() {
  const j = await api('therapy_opd_pending');
  if (!j.ok) return msg(j.error || '取待排期失败', false);
  const rows = j.list || [];
  if (!rows.length) return msg('近 30 天没有待排期的外治处方', true);
  window._opdPending = rows;
  const box = 'max-height:300px;overflow:auto;border:1px solid #dfe6e2;border-radius:6px';
  const row = 'padding:8px 10px;font-size:13px;cursor:pointer;border-bottom:1px solid #f4f6f5';
  showDlg('<h4>待排期的外治处方（' + rows.length + '）</h4>'
    + '<div class="hint">医生已开外治处方、但理疗排期这边还没有对应预约。点一条带入排期：项目能按名称对上就预选，对不上由你选；时间与执行人由你定。</div>'
    + '<div style="' + box + '">' + rows.map((r, i) => '<div style="' + row + '" onclick="pickOpdPending(' + i + ')">'
      + esc(r.name) + ' · ' + esc(r.patient_name) + ' · ' + esc(r.point || '—') + ' ' + esc(r.method || '') + ' ×' + r.times
      + ' <span style="color:#8a939b;font-size:12px">（就诊 ' + esc(r.visit_date) + (r.procedure_id ? '' : ' · 未匹配项目') + '）</span></div>').join('')
    + '</div><div class="foot"><button class="btn ghost" onclick="closeDlg()">关闭</button></div>');
}
function pickOpdPending(i) {
  const r = (window._opdPending || [])[i];
  if (!r) return;
  closeDlg();
  openApptDlg(0, { patient_id: r.patient_id, patient_name: r.patient_name,
    procedure_id: r.procedure_id || (DICT[0] ? DICT[0].id : 0),
    note: (r.name + (r.point ? ' ' + r.point : '') + (r.method ? ' ' + r.method : '')).slice(0, 200) });
}
async function openApptDlg(id, preset) {
  PICK_PID = 0;
  let a = { patient_id: 0, procedure_id: DICT[0] ? DICT[0].id : 0, appt_date: DAY, appt_time: '09:00', therapist: '', note: '', patient_name: '' };
  if (id) {
    const cur = APPTS.find(x => String(x.id) === String(id));
    if (cur) a = cur;
    PICK_PID = a.patient_id;
  }
  if (preset) { a = Object.assign({}, a, preset); PICK_PID = preset.patient_id || 0; }
  showDlg('<h4>' + (id ? '预约改期 #' + esc(id) : '新增理疗预约') + '</h4>'
    + '<div class="hint">按项目时长自动算出结束时间；同一执行人在重叠时段已有预约会被拒（排期冲突检测）。</div>'
    + '<div class="row"><label>患者</label><div class="pick" style="flex:1">'
    + '<input id="pkName" value="' + esc(a.patient_name || '') + '" placeholder="输入姓名/电话检索" style="width:100%">'
    + '<div class="list" id="pkList"></div></div></div>'
    + '<div class="row"><label>项目</label><select id="fProc" style="flex:1">' + dictOptions(a.procedure_id) + '</select></div>'
    + '<div class="row"><label>日期</label><input type="date" id="fDate" value="' + esc(a.appt_date) + '">'
    + '<label style="min-width:auto">时间</label><input type="time" id="fTime" value="' + esc(hm(a.appt_time)) + '"></div>'
    + '<div class="row"><label>执行人</label><input id="fTh" value="' + esc(a.therapist || '') + '" placeholder="护士/理疗师姓名，可留空" style="flex:1"></div>'
    + '<div class="row"><label>建议</label><div style="flex:1"><button class="btn ghost" onclick="suggestSlots()">🕐 看这天有空档</button>'
    + '<span class="hint" style="margin-left:6px">按当天已排期找空档，只是建议</span></div></div>'
    + '<div id="slotBox"></div>'
    + '<div class="row"><label>备注</label><input id="fNote" value="' + esc(a.note || '') + '" style="flex:1"></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="saveAppt(' + (id || 0) + ')">保存</button></div>');
  bindPick('pkName', 'pkList', (pid, nm) => { PICK_PID = pid; });
}

/* 建议时段：只按当天已排期算空档。系统不知道床位/器械数量、也不知道患者几点能到，
 * 所以给的是"起点"——人点了才填进去，随时可改。 */
async function suggestSlots() {
  const box = document.getElementById('slotBox');
  box.innerHTML = '<span class="hint">查询中…</span>';
  try {
    const j = await api('therapy_slot_suggest', {
      date: document.getElementById('fDate').value,
      procedure_id: document.getElementById('fProc').value,
      therapist: document.getElementById('fTh').value.trim(),
    });
    let h = '<div class="hint">' + esc(j.scope) + ' · 项目时长 ' + esc(j.duration_min) + ' 分钟 · ' + esc(j.note) + '</div>';
    h += '<div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">';
    if (!j.slots.length) h += '<span class="hint">这天 08:00~20:00 已排满，需改期或换人</span>';
    j.slots.forEach(s => {
      h += '<button class="btn ghost" onclick="pickSlot(\'' + esc(s.time) + '\')">' + esc(s.time) + '~' + esc(s.end) + '</button>';
    });
    h += '</div>';
    if (j.busy.length) {
      h += '<div class="hint" style="margin-top:6px">当天已排 ' + j.busy.length + ' 条：'
        + j.busy.map(b => esc(b.time + '~' + b.end + ' ' + b.name + (b.therapist ? '（' + b.therapist + '）' : ''))).join('；')
        + '</div>';
    }
    box.innerHTML = h;
  } catch (e) { box.innerHTML = '<span class="hint">' + esc(e.message) + '</span>'; }
}
function pickSlot(t) { document.getElementById('fTime').value = t; }

async function saveAppt(id) {
  const pid = PICK_PID || (APPTS.find(x => String(x.id) === String(id)) || {}).patient_id || 0;
  const d = {
    id: id, patient_id: pid,
    procedure_id: document.getElementById('fProc').value,
    appt_date: document.getElementById('fDate').value,
    appt_time: document.getElementById('fTime').value,
    therapist: document.getElementById('fTh').value,
    note: document.getElementById('fNote').value,
  };
  if (!pid) { msg('先选患者（在姓名框里检索后点选）', false); return; }
  try {
    const j = await api('therapy_appt_save', d);
    closeDlg();
    msg('已保存：' + j.appt.procedure_name + ' ' + hm(j.appt.appt_time) + '~' + hm(j.appt.end_time), true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

let PICK_OPID = 0;
async function openOrderDlg() {
  PICK_OPID = 0;
  showDlg('<h4>开理疗执行单</h4>'
    + '<div class="hint">执行单就是疗程卡：总次数 + 有效期。次数用完自动置「已用完」，过期自动置「已过期」。</div>'
    + '<div class="row"><label>患者</label><div class="pick" style="flex:1">'
    + '<input id="pkName" placeholder="输入姓名/电话检索" style="width:100%"><div class="list" id="pkList"></div></div></div>'
    + '<div class="row"><label>项目</label><select id="fProc" style="flex:1">' + dictOptions(DICT[0] ? DICT[0].id : 0) + '</select></div>'
    + '<div class="row"><label>次数</label><input type="number" id="fTimes" value="10" min="1" max="200" style="width:90px">'
    + '<label style="min-width:auto">金额</label><input type="number" id="fAmount" value="0" step="0.01" style="width:110px">'
    + '<label style="min-width:auto">有效期</label><input type="date" id="fValid" value="' + ymdLocal(new Date(Date.now() + 365 * 864e5)) + '"></div>'
    + '<div class="row"><label>备注</label><input id="fNote" style="flex:1" placeholder="如：收费单号 / 赠送次数说明"></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="saveOrder()">开单</button></div>');
  bindPick('pkName', 'pkList', (pid) => { PICK_OPID = pid; });
}

async function saveOrder() {
  if (!PICK_OPID) { msg('先选患者（在姓名框里检索后点选）', false); return; }
  const d = {
    patient_id: PICK_OPID,
    procedure_id: document.getElementById('fProc').value,
    times: document.getElementById('fTimes').value,
    amount: document.getElementById('fAmount').value,
    valid_until: document.getElementById('fValid').value,
    note: document.getElementById('fNote').value,
  };
  try {
    const j = await api('therapy_order_create', d);
    closeDlg();
    msg('已开单 #' + j.order.id + '：' + j.order.procedure_name + ' ' + j.order.total_times + ' 次', true);
    await boot();
    await openOrderDetail(j.order.id);
  } catch (e) { msg(e.message, false); }
}

async function doExecute(id) {
  const o = ORDERS.find(x => String(x.id) === String(id)) || CUR_ORDER || {};
  showDlg('<h4>划扣一次 · #' + esc(id) + '</h4>'
    + '<div class="hint">当前 ' + esc(o.used_times || 0) + '/' + esc(o.total_times || 0) + ' 次，划扣后剩 '
    + esc(Math.max(0, Number(o.total_times || 0) - Number(o.used_times || 0) - 1)) + ' 次。次数用完自动置「已用完」。</div>'
    + '<div class="row"><label>执行人</label><input id="fTh" style="flex:1" placeholder="护士/理疗师姓名"></div>'
    + '<div class="row"><label>备注</label><input id="fNote" style="flex:1" placeholder="如：第 3 次，针灸留针 30 分钟"></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="submitExecute(' + id + ')">确认划扣</button></div>');
}

async function submitExecute(id) {
  try {
    const j = await api('therapy_execute', {
      order_id: id,
      therapist: document.getElementById('fTh').value,
      note: document.getElementById('fNote').value,
    });
    closeDlg();
    msg('已划扣第 ' + j.order.seq + ' 次，剩 ' + j.order.remaining + ' 次' + (j.order.remaining <= 2 ? '（该提醒续卡了）' : ''), true);
    await boot();
    await openOrderDetail(id);
  } catch (e) { msg(e.message, false); }
}

function doRevoke(id) {
  showDlg('<h4>撤销最后一次划扣 · #' + esc(id) + '</h4>'
    + '<div class="hint">只能从最后一次往前撤：撤中间那次会让序号与次数对不上账。撤销要写原因，留痕保留空号。</div>'
    + '<div class="row"><label>原因</label><input id="fNote" style="flex:1" placeholder="如：患者中途离店，本次未做"></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn warn" onclick="submitRevoke(' + id + ')">确认撤销</button></div>');
}

async function submitRevoke(id) {
  try {
    const j = await api('therapy_revoke', { order_id: id, note: document.getElementById('fNote').value });
    closeDlg();
    msg('已撤销第 ' + j.order.revoked_seq + ' 次，已用回到 ' + j.order.used_times + '/' + j.order.total_times, true);
    await boot();
    await openOrderDetail(id);
  } catch (e) { msg(e.message, false); }
}

function doVoid(id) {
  showDlg('<h4>作废执行单 · #' + esc(id) + '</h4>'
    + '<div class="hint">已执行过次数的单不能直接作废（次数已经用掉了），需先撤销。作废要写原因。</div>'
    + '<div class="row"><label>原因</label><input id="fNote" style="flex:1" placeholder="如：开错项目，重开"></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn danger" onclick="submitVoid(' + id + ')">确认作废</button></div>');
}

async function submitVoid(id) {
  try {
    await api('therapy_void', { order_id: id, note: document.getElementById('fNote').value });
    closeDlg();
    msg('已作废', true);
    await boot();
    await openOrderDetail(id);
  } catch (e) { msg(e.message, false); }
}

/* ---------- 事件委托：按钮一律走 data-act，不拼内联字符串 ---------- */
document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  const act = b.dataset.act, id = b.dataset.id;
  try {
    if (act === 'ast') {
      const j = await api('therapy_appt_set_status', { id: id, status: b.dataset.to });
      msg('预约状态改为' + (ST[b.dataset.to] || b.dataset.to), true);
      await boot();
    } else if (act === 'aedit') {
      openApptDlg(id);
    } else if (act === 'oget') {
      await openOrderDetail(id);
    } else if (act === 'oexec') {
      await doExecute(id);
    } else if (act === 'orevoke') {
      doRevoke(id);
    } else if (act === 'ovoid') {
      doVoid(id);
    }
  } catch (e) { msg(e.message, false); }
});
document.querySelectorAll('#tabs a').forEach(a => a.onclick = () => switchTab(a.dataset.tab));
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });

/* 支持 ?tab=order 直达执行单、?order=ID 直达详情（给分享链接与截图一个落点） */
const QS = new URLSearchParams(location.search);
if (QS.get('tab') === 'order' || QS.get('order')) switchTab('order');
/* ?day=YYYY-MM-DD 指定查看日期：翻昨天的爽约记录、或给截图一个固定落点，
 * 不必每次都去点日期选择器。日期格式不对就当没传，不把页面搞成空白。 */
const qd = QS.get('day');
if (qd && /^\d{4}-\d{2}-\d{2}$/.test(qd)) document.getElementById('day').value = qd;
boot().then(() => { trcCheck(); if (QS.get('order')) openOrderDetail(QS.get('order')); });
</script>
</body>
</html>
