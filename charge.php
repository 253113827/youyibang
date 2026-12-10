<?php
/* 有医帮 - 收费台（阶段一第 1 项：收费结算基础）
 * 流程：就诊处方/检查/治疗 → 应收明细 → 待收费单 → 收款（多支付方式）→ 凭证 → 退费/作废 → 日结关账
 * 口径：金额全部由服务端重算（charge_preview / charge_create），页面只负责展示与录入实收。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。收费台需要收款或报表查看能力 */
if (!(can('charge_pay') || can('report_view'))) { header('Location: index.php'); exit; }
$uid = (int)($_SESSION['uid'] ?? 1);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 收费台</title>
<link rel="stylesheet" href="assets/style.css?v=2">
<style>
:root { --nav-blue:#33538f; --primary:#2b7de1; --green:#00b578; --warn:#d48806; --danger:#c0392b; --line:#e8e8e8; }
* { box-sizing:border-box; }
body { margin:0; font:13px/1.6 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif; background:#eef1f6; color:#333; }
button { font-family:inherit; }
.navbar { display:flex; gap:2px; align-items:center; background:var(--nav-blue); color:#fff; padding:0 14px; height:46px; position:sticky; top:0; z-index:50; box-shadow:0 1px 4px rgba(0,0,0,.15); }
.navbar .logo { display:inline-flex; align-items:center; justify-content:center; min-width:34px; height:26px; background:#fff; color:var(--nav-blue); border-radius:6px; font-weight:800; font-size:13px; margin-right:10px; padding:0 6px; }
.navbar .clinic { font-weight:700; font-size:14px; margin-right:18px; }
.navbar a, .navbar span.mod { color:#c9d8ef; text-decoration:none; padding:5px 11px; border-radius:4px; font-size:13px; }
.navbar a:hover { color:#fff; }
.navbar a.act { background:rgba(255,255,255,.18); color:#fff; font-weight:600; }
.navbar .mod.dis { opacity:.55; }
.navbar .right { margin-left:auto; display:flex; align-items:center; gap:10px; }
.navbar .right .ritem { color:#c9d8ef; font-size:12px; cursor:pointer; }
.navbar .avatar-mini { width:26px; height:26px; border-radius:50%; background:#5b8bd0; display:inline-flex; align-items:center; justify-content:center; font-size:12px; }
.subbar { display:flex; align-items:center; gap:10px; background:#fff; padding:8px 14px; border-bottom:1px solid var(--line); position:sticky; top:var(--navh,46px); z-index:40; }
.subbar input[type=date] { padding:5px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
.subbar .tabs { display:flex; gap:2px; }
.subbar .tabs span { font-size:12px; color:#666; padding:5px 12px; cursor:pointer; border-radius:4px; }
.subbar .tabs span.on { color:#fff; background:var(--primary); font-weight:600; }
.subbar .search { margin-left:auto; display:flex; }
.subbar .search input { width:200px; padding:6px 10px; border:1px solid #d9d9d9; border-radius:4px 0 0 4px; font:inherit; outline:none; }
.subbar .search button { border:1px solid var(--primary); background:var(--primary); color:#fff; border-radius:0 4px 4px 0; padding:0 12px; cursor:pointer; }
.workspace { display:grid; grid-template-columns:280px 1fr 300px; height:calc(100vh - 88px); }
.col { overflow-y:auto; background:#fff; }
.col.left { border-right:1px solid var(--line); }
.col.mid { padding:14px 16px 40px; }
.col.right { border-left:1px solid var(--line); padding:12px; }
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.green { background:var(--green); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.btn.red { background:var(--danger); color:#fff; }
.btn.sm { padding:3px 10px; font-size:12px; }
.btn[disabled] { opacity:.5; cursor:not-allowed; }
.qitem { padding:9px 12px; border-bottom:1px solid #f2f2f2; cursor:pointer; }
.qitem:hover { background:#f7faff; }
.qitem.on { background:#eaf2fd; border-left:3px solid var(--primary); padding-left:9px; }
.qitem .n { font-weight:600; font-size:13px; }
.qitem .m { font-size:11px; color:#999; margin-top:2px; }
.qitem .f { float:right; font-weight:600; color:#c0392b; }
.tag { font-size:10px; border-radius:3px; padding:1px 5px; margin-left:4px; }
.tag.unpaid { background:#fff2e8; color:#d4380d; }
.tag.paid { background:#e8f8ef; color:#00875a; }
.tag.refunded { background:#f0f0f0; color:#888; }
.tag.void { background:#f3e8fd; color:#7c3aed; }
.empty { padding:30px; text-align:center; color:#aaa; font-size:13px; }
.card { background:#fff; border:1px solid var(--line); border-radius:6px; margin-bottom:12px; }
.card h3 { margin:0; padding:10px 14px; font-size:13px; font-weight:600; border-bottom:1px solid var(--line); background:#fafbfc; border-radius:6px 6px 0 0; }
.card .body { padding:12px 14px; }
.pt { display:flex; gap:14px; font-size:13px; }
.pt div { color:#666; }
.pt b { color:#333; }
table.items { width:100%; border-collapse:collapse; font-size:12px; }
table.items th { text-align:left; padding:7px 8px; background:#f7f8fa; border-bottom:1px solid var(--line); font-weight:600; color:#555; }
table.items td { padding:7px 8px; border-bottom:1px solid #f4f4f4; }
table.items td.r, table.items th.r { text-align:right; }
.sumline { display:flex; justify-content:space-between; align-items:center; padding:12px 0 0; font-size:13px; }
.sumline .amt { font-size:26px; font-weight:700; color:#c0392b; }
.paybox { display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-top:10px; }
.paybox label { font-size:12px; color:#666; display:block; margin-bottom:3px; }
.paybox select, .paybox input { width:100%; padding:7px 9px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; outline:none; }
.paybox input:focus, .paybox select:focus { border-color:var(--primary); }
.changeline { grid-column:1/-1; font-size:13px; color:#666; }
.changeline b { color:var(--warn); font-size:16px; }
.receipt { border:1px dashed #b7e0c9; background:#f6fdf9; border-radius:6px; padding:12px 14px; font-size:13px; }
.receipt .ok { color:var(--green); font-weight:600; font-size:14px; }
.daybox .row { display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px dashed #f0f0f0; font-size:12px; }
.daybox .big { font-size:22px; font-weight:700; color:#c0392b; }
.daybox .method { font-size:12px; color:#555; }
.daybox .closed { margin-top:8px; font-size:11px; color:#999; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
<link rel="stylesheet" href="assets/mobile-3col.css?v=1">
</head>
<body>
<?php $NAV_CURRENT='charge.php'; include __DIR__.'/nav.php'; ?>

<div class="subbar">
  <input type="date" id="fdate" onchange="switchDate(this.value)">
  <div class="tabs">
    <span class="on" data-tab="unpaid" onclick="setTab('unpaid')">待收费</span>
    <span data-tab="paid" onclick="setTab('paid')">已收费</span>
    <span data-tab="refunded" onclick="setTab('refunded')">已退费</span>
    <span data-tab="all" onclick="setTab('all')">全部</span>
  </div>
  <div class="search">
    <input id="fkw" placeholder="患者姓名 / 手机 / 单号" oninput="loadQueue()">
    <button onclick="loadQueue()">查询</button>
  </div>
</div>

<div class="workspace">
  <div class="col left" id="queue"><div class="empty">加载中…</div></div>

  <div class="col mid" id="mid"><div class="empty">← 从左侧选择一位就诊患者开始收费</div></div>

  <div class="col right">
    <div class="card daybox">
      <h3>日结 <span id="dayDate" style="font-weight:400;color:#999"></span></h3>
      <div class="body" id="dayBody"><div class="empty">加载中…</div></div>
    </div>
    <div class="card daybox" style="margin-top:12px">
      <h3>🧾 收费单自检 <span style="font-weight:400;color:#999;font-size:12px">应收/明细/实收/时间戳</span></h3>
      <div class="body">
        <div id="chkSum" class="closed">加载中…</div>
        <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
          <button class="btn sm" onclick="chkCheck()">先看要修哪些</button>
          <?php if (can('charge_void')): ?><button class="btn primary sm" onclick="chkFix(false)">按明细重算未收款单</button><?php endif; ?>
        </div>
        <div class="closed" style="margin-top:6px">只重算未收款单的应收；已收款/已退费的应收是收款凭据、明细金额是凭据、缺时间戳不能猜——三类只报不动。</div>
      </div>
    </div>
  </div>
</div>

<script>
var API = 'api.php';
var S = { date: '', tab: 'unpaid', vid: 0, preview: null, order: null, queue: [] };

function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]; }); }
function money(n) { return '¥' + (Math.round((parseFloat(n) || 0) * 100) / 100).toFixed(2); }
function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
function api(act, q) {
  var qs = 'act=' + act + (q ? '&' + q : '');
  return fetch(API + '?' + qs, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
}
function apiPost(act, body) {
  var f = new FormData(); f.append('act', act);
  for (var k in body) f.append(k, body[k]);
  return fetch(API, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); });
}
function toast(msg, isErr) {
  var d = document.createElement('div');
  d.textContent = msg;
  d.style.cssText = 'position:fixed;left:50%;top:60px;transform:translateX(-50%);z-index:99;padding:8px 16px;border-radius:4px;font-size:13px;color:#fff;background:' + (isErr ? '#c0392b' : '#00b578') + ';box-shadow:0 2px 8px rgba(0,0,0,.2)';
  document.body.appendChild(d);
  setTimeout(function () { d.remove(); }, 2200);
}

function setTab(t) {
  S.tab = t;
  document.querySelectorAll('.subbar .tabs span').forEach(function (s) { s.classList.toggle('on', s.dataset.tab === t); });
  loadQueue();
}
function switchDate(d) { S.date = d; S.vid = 0; loadQueue(); loadDay(); }
function loadQueue() {
  var kw = (document.getElementById('fkw').value || '').trim().toLowerCase();
  api('charge_queue', 'date=' + encodeURIComponent(S.date)).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    S.queue = r.rows || [];
    var rows = S.queue.filter(function (x) {
      if (S.tab !== 'all' && (x.pay_status || 'unpaid') !== S.tab) return false;
      if (kw) {
        /* 简拼也参与本地过滤：lcx → 李晨曦 */
        var s = (x.name + x.phone + (x.py_abbr || '') + '').toLowerCase();
        if (s.indexOf(kw) < 0) return false;
      }
      return true;
    });
    var h = '';
    if (!rows.length) h = '<div class="empty">该筛选下暂无就诊</div>';
    rows.forEach(function (x) {
      var st = x.pay_status || 'unpaid';
      var tag = st === 'paid' ? '<span class="tag paid">已收费</span>'
        : (st === 'refunded' ? '<span class="tag refunded">已退费</span>'
        : (st === 'void' ? '<span class="tag void">已作废</span>' : '<span class="tag unpaid">待收费</span>'));
      h += '<div class="qitem' + (x.id === S.vid ? ' on' : '') + '" onclick="selectVisit(' + x.id + ')">' +
        '<div class="f">' + money(x.total_fee) + '</div>' +
        '<div class="n">' + esc(x.name) + ' <span style="font-weight:400;color:#888;font-size:11px">' + esc(x.gender) + ' ' + esc(x.age) + '</span>' + tag + '</div>' +
        '<div class="m">' + esc(x.phone || '无手机') + ' · 就诊#' + x.id + ' · ' + (x.status === 'done' ? '已完诊' : '就诊中') + '</div></div>';
    });
    document.getElementById('queue').innerHTML = h;
    /* 首次进入自动选中第一条待收费就诊，省一次点击；用户已选时不打断 */
    if (S.vid === 0 && rows.length) selectVisit(rows[0].id);
  });
}

function selectVisit(vid) {
  S.vid = vid;
  document.querySelectorAll('.qitem').forEach(function (el) { el.classList.remove('on'); });
  api('charge_preview', 'visit_id=' + vid).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    S.preview = r;
    renderMid();
  });
}

function renderMid() {
  var p = S.preview, o = p.order;
  var paid = o && o.status === 'paid';
  var refunded = o && o.status === 'refunded';
  var h = '<div class="card"><h3>就诊信息</h3><div class="body"><div class="pt">' +
    '<div>患者 <b>' + esc(p.patient.name) + '</b> ' + esc(p.patient.gender) + ' ' + esc(p.patient.age) + '</div>' +
    '<div>手机 <b>' + esc(p.patient.phone || '—') + '</b></div>' +
    '<div>建档号 <b>' + esc(p.patient.archive_no || '—') + '</b></div>' +
    '<div>就诊#<b>' + p.visit_id + '</b> ' + esc((p.patient.registered_at || '').slice(0, 16)) + '</div>' +
    '</div></div></div>';

  h += '<div class="card"><h3>应收明细' + (o ? ' <span style="font-weight:400;color:#999;font-size:11px">单号 ' + esc(o.order_no) + '</span>' : '') + '</h3><div class="body">';
  if (!p.items.length) {
    h += '<div class="empty">该就诊没有可收费项目</div>';
  } else {
    h += '<table class="items"><thead><tr><th>项目</th><th>规格</th><th class="r">数量</th><th class="r">单价</th><th class="r">金额</th></tr></thead><tbody>';
    p.items.forEach(function (it) {
      h += '<tr><td>' + esc(it.name) + '</td><td style="color:#888">' + esc(it.spec) + '</td><td class="r">' + it.qty + '</td><td class="r">' + money(it.unit_price) + '</td><td class="r">' + money(it.amount) + '</td></tr>';
    });
    h += '</tbody></table>';
    h += '<div class="sumline"><span>应收合计</span><span class="amt">' + money(p.total) + '</span></div>';
  }
  h += '</div></div>';

  if (paid) {
    h += '<div class="card"><h3>收款凭证</h3><div class="body"><div class="receipt">' +
      '<div class="ok">已收款 ' + money(o.total) + '</div>' +
      '<div style="color:#666;margin-top:4px">支付方式：' + esc(methodCn(o.pay_method)) + ' · 收款时间：' + esc(o.paid_at || '') + '</div>' +
      '<div style="margin-top:10px"><button class="btn red sm" onclick="doRefund()">整单退费</button></div>' +
      '</div></div></div>';
  } else if (refunded) {
    h += '<div class="card"><h3>单据状态</h3><div class="body"><div class="receipt" style="border-color:#ddd;background:#fafafa">' +
      '<div class="ok" style="color:#888">已退费 ' + money(o.total) + '</div>' +
      '<div style="color:#666;margin-top:4px">原收款时间：' + esc(o.paid_at || '') + '</div>' +
      '<div style="color:#666">退费时间：' + esc(o.refund_at || '') + (o.refund_reason ? ' · 原因：' + esc(o.refund_reason) : '') + '</div>' +
      '</div></div></div>';
  } else if (p.items.length) {
    h += '<div class="card"><h3>收款</h3><div class="body">' +
      '<div class="paybox">' +
      '<div><label>支付方式</label><select id="pm">' +
      '<option value="cash">现金</option><option value="wechat">微信</option><option value="alipay">支付宝</option>' +
      '<option value="card">银行卡</option><option value="insurance">医保</option><option value="other">其他</option></select></div>' +
      '<div><label>实收金额</label><input id="paidin" type="number" step="0.01" min="0" value="' + p.total + '" oninput="calcChange()"></div>' +
      '<div class="changeline">找零：<b id="chg">¥0.00</b></div>' +
      '</div>' +
      '<div style="margin-top:12px;display:flex;gap:8px">' +
      '<button class="btn green" id="payBtn" onclick="doCharge()">确认收款 ' + money(p.total) + '</button>' +
      (o && o.status === 'pending' ? '<button class="btn gray sm" onclick="doVoid()">作废单据</button>' : '') +
      '</div></div></div>';
  }
  document.getElementById('mid').innerHTML = h;
  /* 必须在写入 DOM 之后再算找零，否则 #paidin 还不存在 */
  if (!paid && !refunded && p.items.length) calcChange();
}

function methodCn(m) { return ({ cash: '现金', wechat: '微信', alipay: '支付宝', card: '银行卡', insurance: '医保', other: '其他' })[m] || '—'; }
function calcChange() {
  var total = S.preview ? S.preview.total : 0;
  var v = parseFloat(document.getElementById('paidin').value || 0);
  var c = Math.round((v - total) * 100) / 100;
  document.getElementById('chg').textContent = money(c > 0 ? c : 0);
  var btn = document.getElementById('payBtn');
  btn.disabled = v < total;
}

function doCharge() {
  var method = document.getElementById('pm').value;
  var paid = parseFloat(document.getElementById('paidin').value || 0);
  if (paid < S.preview.total) { toast('实收金额少于应收', 1); return; }
  apiPost('charge_create', { visit_id: S.vid }).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    apiPost('charge_pay', { order_id: r.order_id, pay_method: method, paid: paid }).then(function (r2) {
      if (r2.error) { toast(r2.error, 1); return; }
      toast('收款成功 ' + r2.order_no + '，找零 ' + money(r2.change));
      selectVisit(S.vid); loadQueue(); loadDay();
    });
  });
}
function doRefund() {
  var reason = prompt('退费原因（可留空）：', '');
  if (reason === null) return;
  apiPost('charge_refund', { order_id: S.preview.order.id, reason: reason }).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    toast('已退费 ' + money(r.refund_amount));
    selectVisit(S.vid); loadQueue(); loadDay();
  });
}
function doVoid() {
  if (!confirm('作废该待收费单？作废后可按最新处方重新建单。')) return;
  apiPost('charge_void', { order_id: S.preview.order.id }).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    toast('已作废'); selectVisit(S.vid); loadQueue();
  });
}

function loadDay() {
  document.getElementById('dayDate').textContent = S.date;
  api('cashier_day', 'date=' + encodeURIComponent(S.date)).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    var by = r.by_method || {};
    var h = '<div class="row"><span>收款笔数</span><b>' + r.orders_cnt + '</b></div>' +
      '<div class="row"><span>收款金额</span><span class="big">' + money(r.amount) + '</span></div>';
    var names = { cash: '现金', wechat: '微信', alipay: '支付宝', card: '银行卡', insurance: '医保', other: '其他' };
    for (var k in by) {
      h += '<div class="row"><span class="method">' + (names[k] || k) + '</span><span>' + by[k].cnt + ' 笔 · ' + money(by[k].amount) + '</span></div>';
    }
    if (!Object.keys(by).length) h += '<div class="row"><span class="method">尚无收款</span><span>—</span></div>';
    h += '<div class="row"><span>退费</span><span style="color:#c0392b">' + r.refund_cnt + ' 笔 · ' + money(r.refund_amount) + '</span></div>' +
      '<div class="row"><span>净额（收款−退费）</span><b style="color:#00b578">' + money(r.net_amount) + '</b></div>' +
      '<div class="row"><span>待收费</span><span>' + r.pending_cnt + ' 笔 · ' + money(r.pending_amount) + '</span></div>' +
      '<div style="font-size:11px;color:#aaa;margin-top:6px">收款笔数含当日已退费的单据（发生过即记），净额已扣除退费。</div>';
    h += '<div style="margin-top:10px"><button class="btn primary sm" onclick="closeDay()">关账</button></div>';
    if (r.closed) h += '<div class="closed">已于 ' + esc(r.closed.closed_at || '') + ' 关账，操作人 ' + esc(r.closed.operator || '—') + '</div>';
    document.getElementById('dayBody').innerHTML = h;
  });
}
function closeDay() {
  if (!confirm('确认关账 ' + S.date + '？关账后仍可补收款并重新关账。')) return;
  apiPost('cashier_close', { date: S.date }).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    toast('已关账：' + r.orders_cnt + ' 笔 ' + money(r.amount));
    loadDay();
  });
}

function chkCheck() {
  var box = document.getElementById('chkSum');
  api('charge_check').then(function (r) {
    if (r.error) { box.textContent = '自检失败：' + r.error; return; }
    var n = (r.order_mismatch || 0) + (r.item_mismatch || 0) + (r.paid_mismatch || 0) + (r.stamp_mismatch || 0) + (r.refund_stamp_mismatch || 0);
    if (!n) { box.textContent = '五项一致：应收=明细、明细=单价×数量、实收−找零=应收、收款与退费时间戳齐'; box.style.color = '#00b578'; return; }
    var parts = [];
    if (r.order_mismatch) parts.push('应收≠明细 ' + r.order_mismatch + ' 张');
    if (r.item_mismatch) parts.push('明细金额≠单价×数量 ' + r.item_mismatch + ' 条');
    if (r.paid_mismatch) parts.push('实收−找零≠应收 ' + r.paid_mismatch + ' 张');
    if (r.stamp_mismatch) parts.push('缺收款时间 ' + r.stamp_mismatch + ' 张');
    if (r.refund_stamp_mismatch) parts.push('缺退费时间 ' + r.refund_stamp_mismatch + ' 张');
    box.textContent = parts.join(' · ');
    box.style.color = '#c0392b';
  });
}
function chkFix(dry) {
  if (!dry && !confirm('按明细重算未收款单的应收？（已收款/已退费、明细金额错、缺时间戳只报不动）')) return;
  apiPost('charge_recon_fix', { dry: dry ? 1 : 0 }).then(function (r) {
    if (r.error) { toast(r.error, 1); return; }
    toast((dry ? '将重算 ' : '已重算 ') + (r.fixed || 0) + ' 张应收（差额 ' + money(r.delta || 0) + '；' + (r.skipped || 0) + ' 项只报不动）', false);
    chkCheck();
    loadQueue();
  });
}
(function init() {
  S.date = today();
  document.getElementById('fdate').value = S.date;
  loadQueue();
  loadDay();
  chkCheck();
})();
</script>
<script src="assets/mobile-3col.js?v=1"></script>
</body>
</html>
