<?php
/* 有医帮 - 会员储值 / 积分 / 卡项工作台
 * 定位：把老客户的钱管起来——开卡、充值、储值消费、消费返积分、积分兑换、卡项购买与核销。
 * 口径：余额与积分的变动规则、等级判定、积分折算全部在 lib/member.php（含行锁与账本），
 *       页面不重复实现任何金额计算，也不直接改余额。
 * 权限：查看 member_view；开卡/充值/消费/兑换/卡项 member_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/member.php';
require_once __DIR__ . '/lib/pay.php';
need_login();
if (!can('member_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('member_edit');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>会员储值 - 有医帮</title>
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
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer;white-space:nowrap}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.btn.sm{padding:4px 10px;font-size:12px}
.btn.warn{background:#d48806}
.btn.danger{background:#c0392b}
.btn:disabled{opacity:.45;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.money b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters select,.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
/* 全局样式给 input/select 设了 width:100%，筛选条里的控件会各占一整行——
 * 这里收回宽度，让筛选条保持一行排布（窄屏再折行）。 */
.filters select{width:auto;min-width:104px;margin:0}
.filters input{width:auto;margin:0}
.filters input#kw{width:260px;max-width:100%}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
/* .tag 是沉睡名单里标「从未消费 / N 天 / 有余额」这类判定结果用的。
 * 它原先没有样式定义，落在页面上就是一段裸文字，跟旁边的日期分不开。 */
.tag{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap;background:#f2f4f7;color:#66707a}
.lv-normal{background:#f2f4f7;color:#66707a}
.lv-silver{background:#eef2f7;color:#4a6fa5}
.lv-gold{background:#fff7e6;color:#d48806}
.lv-diamond{background:#f3e8fd;color:#7c3aed}
.st-active{background:#e6f9ef;color:#00a05a}
.st-frozen{background:#fff2e8;color:#d4380d}
.st-closed{background:#f2f4f7;color:#a0a8b0}
.kind-recharge{color:#00a05a}
.kind-consume{color:#c0392b}
.kind-points_earn{color:#1f6f43}
.kind-points_redeem{color:#7c3aed}
.kind-adjust{color:#d48806}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:560px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
/* 卡项设置是表格弹窗，560 宽度会把「365 天」折成两行、编辑按钮竖排，单独放宽 */
.modal .box.wide{width:760px}
#dlg .utable td{white-space:nowrap}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;margin-bottom:9px;align-items:center;flex-wrap:wrap}
.modal label{font-size:13px;color:#66707a;min-width:80px}
.modal select,.modal input,.modal textarea{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;font-family:inherit}
.modal textarea{width:100%;min-height:60px}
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
}
</style>
</head>
<body>
<?php $NAV_CURRENT='member.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>💳 会员储值与卡项</h2>
    <span class="sub">储值余额、消费返积分、积分兑换、卡项次数核销。所有金额变动逐笔留痕，可复算。</span>
    <span class="sp"></span>
    <button class="btn ghost" onclick="loadStats()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="kpis" id="kpis"></div>

  <div class="card">
    <h3>📈 会员经营分析<span class="sp"></span>
      <span class="sub" style="font-size:12px;color:#8a939b;font-weight:400">储值进来多少、消费出去多少（按月看走势）；卡里还有钱、或者还有没做完的次数却长期不动的名单——两种都是已付未取，也都是流失前兆</span></h3>
    <div class="body" id="trendBox"><div class="empty">加载中…</div></div>
    <div class="filters" style="margin-top:8px">
      <span class="sub" style="font-size:12px;color:#66707a">沉睡口径：</span>
      <select id="dDays" onchange="loadDormant()">
        <option value="90">90 天没消费</option>
        <option value="180">180 天没消费</option>
        <option value="365">365 天没消费</option>
      </select>
      <button class="btn sm ghost" onclick="loadDormant()">刷新名单</button>
      <span class="sub" style="font-size:12px;color:#8a939b">只看「卡正常」且「还有已付未取」（余额 &gt; 0 或卡项还有未核销次数），冻结/注销不算沉睡（那是已处置）；从未消费的也算——开卡后一直没动，正是最该唤醒的一批</span>
    </div>
    <div id="dormantBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>🎫 卡项未核销负债<span class="sp"></span>
      <span class="sub" style="font-size:12px;color:#8a939b;font-weight:400">卡项的钱在购买时已从余额扣走，未做完的次数是另一本账上的负债——余额表看着干净，不代表不欠服务</span></h3>
    <div class="body" id="pkgBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>🔍 会员台账<span class="sp"></span>
      <span class="sub" style="font-size:12px;color:#8a939b;font-weight:400">按等级/状态/余额筛选，可排序分页；未开卡的患者也在台账里，可直接开卡</span></h3>
    <div class="filters">
      <input id="kw" placeholder="姓名 / 电话 / 卡号" onkeydown="if(event.key==='Enter')doSearch(1)">
      <select id="fLevel">
        <option value="">全部等级</option>
        <option value="normal">普通会员</option><option value="silver">银卡会员</option>
        <option value="gold">金卡会员</option><option value="diamond">钻石会员</option>
      </select>
      <select id="fStatus">
        <option value="">全部状态</option>
        <option value="active">正常</option><option value="frozen">冻结</option>
        <option value="closed">注销</option><option value="none">未开卡</option>
      </select>
      <input id="fBmin" type="number" step="0.01" placeholder="余额≥" style="width:90px">
      <input id="fBmax" type="number" step="0.01" placeholder="余额≤" style="width:90px">
      <select id="fSort">
        <option value="balance">余额高→低</option><option value="points">积分高→低</option>
        <option value="recharge">累计充值高→低</option><option value="consume">累计消费高→低</option>
        <option value="recent">最近开卡</option><option value="id">编号</option>
      </select>
      <button class="btn sm" onclick="doSearch(1)">查询</button>
      <button class="btn sm ghost" onclick="resetFilters()">重置</button>
      <?php if ($canEdit): ?><button class="btn sm ghost" data-act="setting">积分规则</button><?php endif; ?>
      <a class="btn sm ghost" href="api.php?act=member_export">导出全部流水</a>
    </div>
    <div id="searchBox"><div class="empty">加载中…</div></div>
    <div id="pager" class="filters" style="margin:8px 0 0"></div>
  </div>

  <div class="card" id="detailCard" style="display:none">
    <h3 id="detailTitle">会员详情</h3>
    <div id="detailBox"></div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>

<script>
const A = 'api.php';
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let CUR = null;        /* 当前查看的患者ID */
let CARD = null;       /* 当前会员卡 */
let PKGS = [];         /* 卡项字典 */
let PKG_ORDERS = [];   /* 该会员持有的卡项 */
let LEVELS = [];
let SETTINGS = { points_rate: 1, points_value: 100 };  /* 积分规则，页面只读，改在弹窗里 */
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = n => Number(n || 0).toFixed(2);
const LV = { normal: '普通会员', silver: '银卡会员', gold: '金卡会员', diamond: '钻石会员' };
const KIND = { open: '开卡', recharge: '充值', consume: '消费', points_earn: '积分入账',
  points_redeem: '积分兑换', adjust: '手工调整', freeze: '冻结', unfreeze: '解冻', close: '注销',
  refund: '余额退款', pkg_refund: '卡项退款', pkg_extend: '卡项延期', reissue: '挂失补卡' };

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
function lvPill(lv) { return '<span class="pill lv-' + esc(lv) + '">' + esc(LV[lv] || lv) + '</span>'; }
function stPill(s) { return '<span class="pill st-' + esc(s) + '">' + esc(s === 'active' ? '正常' : s === 'frozen' ? '冻结' : '注销') + '</span>'; }

async function loadStats() {
  try {
    const j = await api('member_stats');
    const s = j.stats || {};
    LEVELS = j.levels || [];
    SETTINGS.points_rate = s.points_rate != null ? s.points_rate : 1;
    SETTINGS.points_value = s.points_value != null ? s.points_value : 100;
    document.getElementById('kpis').innerHTML = [
      ['会员卡数', s.cards || 0, ''],
      ['储值余额合计（元）', money(s.balance_sum), 'money'],
      ['积分合计', s.points_sum || 0, ''],
      ['今日充值（元）', money(s.recharge_today), 'money'],
      ['今日储值消费（元）', money(s.consume_today), 'money'],
      ['生效卡项', s.pkg_active || 0, ''],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    const pk = await api('member_pkg_list');
    PKGS = (pk.rows || []).filter(x => Number(x.active) === 1);
  } catch (e) { msg(e.message, false); }
}

function filters() {
  return { kw: document.getElementById('kw').value.trim(), level: document.getElementById('fLevel').value,
    status: document.getElementById('fStatus').value, sort: document.getElementById('fSort').value,
    bmin: document.getElementById('fBmin').value, bmax: document.getElementById('fBmax').value };
}
function resetFilters() {
  ['kw', 'fBmin', 'fBmax'].forEach(id => document.getElementById(id).value = '');
  document.getElementById('fLevel').value = '';
  document.getElementById('fStatus').value = '';
  document.getElementById('fSort').value = 'balance';
  doSearch(1);
}
/* 台账查询：筛选与分页都在服务端做（前端筛会把"第 2 页"算错），
   合计余额/积分只统计当前筛选结果，不是全库——口径写在页面上。 */
async function doSearch(page) {
  const box = document.getElementById('searchBox');
  const f = filters();
  const q = new URLSearchParams({ kw: f.kw, level: f.level, status: f.status, sort: f.sort,
    bmin: f.bmin, bmax: f.bmax, page: String(page || 1), size: '20' });
  try {
    const j = await api('member_list&' + q.toString());
    const rows = j.rows || [];
    document.getElementById('pager').innerHTML =
      '<span class="sub" style="font-size:12px;color:#8a939b">共 ' + esc(j.total) + ' 人 · 筛选结果余额合计 '
      + money(j.sum_balance) + ' 元 · 积分合计 ' + esc(j.sum_points) + ' 分</span>'
      + '<span class="sp" style="margin-left:auto"></span>'
      + (j.page > 1 ? '<button class="btn sm ghost" data-act="page" data-id="' + (j.page - 1) + '">上一页</button>' : '')
      + '<span class="sub" style="font-size:12px;color:#66707a">第 ' + esc(j.page) + ' / ' + esc(j.pages || 1) + ' 页</span>'
      + (j.page < (j.pages || 1) ? '<button class="btn sm ghost" data-act="page" data-id="' + (j.page + 1) + '">下一页</button>' : '');
    if (!rows.length) { box.innerHTML = '<div class="empty">没有匹配的会员</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>患者</th><th>电话</th><th class="hide">卡号</th>'
      + '<th>等级</th><th>余额/积分</th><th>状态</th><th>操作</th></tr></thead><tbody>'
      + rows.map(r => {
        const has = r.card_id != null;
        const ops = [];
        /* 档案是独立页面（就诊历史/费用/诊断/影像），不是会员卡面板：
         * 之前未开卡的人点「查看档案」只看到一句「还没有会员卡」，等于把入口做成了死胡同。 */
        ops.push('<a class="btn sm ghost" href="patient_profile.php?id=' + esc(r.patient_id) + '" target="_blank" rel="noopener">档案</a>');
        ops.push('<button class="btn sm ghost" data-act="view" data-id="' + esc(r.patient_id) + '">' + (has ? '会员卡' : '详情') + '</button>');
        if (CAN_EDIT && !has) ops.push('<button class="btn sm" data-act="open" data-id="' + esc(r.patient_id) + '">开会员卡</button>');
        return '<tr><td>' + esc(r.name) + '</td><td class="dim">' + esc(r.phone) + '</td>'
          + '<td class="hide dim">' + esc(r.card_no || '—') + '</td>'
          + '<td>' + (has ? lvPill(r.level) : '<span class="dim">未开卡</span>') + '</td>'
          + '<td>' + (has ? money(r.balance) + ' 元 / ' + esc(r.points) + ' 分' : '<span class="dim">—</span>') + '</td>'
          + '<td>' + (has ? stPill(r.card_status) : '<span class="dim">—</span>') + '</td>'
          + '<td><div class="ops">' + ops.join('') + '</div></td></tr>';
      }).join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function openMember(pid) {
  CUR = pid;
  const j = await api('member_get&patient_id=' + pid);
  CARD = j.card; PKG_ORDERS = j.packages || [];
  const p = j.patient || {};
  const s = j.settings || {};
  document.getElementById('detailCard').style.display = '';
  document.getElementById('detailTitle').innerHTML = esc(p.name || '') + ' · ' + esc(p.phone || '')
    + (CARD ? ' ' + lvPill(CARD.level) + ' ' + stPill(CARD.status) : ' <span class="pill lv-normal">未开卡</span>')
    + ' <a class="btn sm ghost" style="font-weight:400" href="patient_profile.php?id=' + esc(pid) + '" target="_blank" rel="noopener">📂 完整档案</a>';

  if (!CARD) {
    document.getElementById('detailBox').innerHTML = '<div class="empty">该患者还没有会员卡。'
      + (CAN_EDIT ? ' <button class="btn sm" data-act="open" data-id="' + esc(pid) + '">立即开卡</button>' : '') + '</div>';
    return;
  }
  /* 冻结/注销状态下余额与积分不能动（member_lock 会拒），所以只留能用的按钮：
   * 把会报错的按钮摆在眼前，等于让柜台点一次错一次。 */
  const acts = CAN_EDIT ? (CARD.status === 'closed'
    ? ['<button class="btn sm" data-act="unfreeze">恢复启用</button>'].join('')
    : CARD.status === 'frozen'
      ? ['<button class="btn sm" data-act="unfreeze">解冻</button>',
         '<button class="btn sm ghost" data-act="reissue">挂失补卡</button>',
         '<button class="btn sm warn" data-act="close">注销</button>'].join('')
      : [
        '<button class="btn sm" data-act="recharge">充值</button>',
        '<button class="btn sm ghost" data-act="consume">储值消费</button>',
        '<button class="btn sm ghost" data-act="refund">余额退款</button>',
        '<button class="btn sm ghost" data-act="redeem">积分兑换</button>',
        '<button class="btn sm ghost" data-act="adjust">手工调整</button>',
        '<button class="btn sm ghost" data-act="level">调整等级</button>',
        '<button class="btn sm ghost" data-act="reissue">挂失补卡</button>',
        '<button class="btn sm warn" data-act="freeze">冻结</button>',
        '<button class="btn sm warn" data-act="close">注销</button>',
      ].join('')) : '';
  const pkgRows = PKG_ORDERS.length
    ? '<table class="utable"><thead><tr><th>卡项</th><th>次数</th><th class="hide">有效期</th><th>状态</th><th>操作</th></tr></thead><tbody>'
      + PKG_ORDERS.map(o => {
        const st = o.status === 'active' ? '<span class="pill st-active">生效</span>'
          : o.status === 'used' ? '<span class="pill st-closed">已用完</span>'
            : '<span class="pill st-frozen">' + esc(o.status === 'expired' ? '已过期' : '已退') + '</span>';
        const remain = Number(o.times_total) - Number(o.times_used);
        let btn = '';
        if (CAN_EDIT) {
          if (o.status === 'active') {
            btn += '<button class="btn sm" data-act="pkguse" data-id="' + esc(o.id) + '">核销一次</button>'
              + '<button class="btn sm ghost" data-act="pkgrefund" data-id="' + esc(o.id) + '">退卡退款</button>';
          }
          /* 过期但还有剩余次数的卡允许延期复活；已用完/已退的延期无意义，按钮不出现 */
          if (o.status === 'active' || (o.status === 'expired' && remain > 0))
            btn += '<button class="btn sm ghost" data-act="pkgextend" data-id="' + esc(o.id) + '">延期</button>';
        }
        /* 明细对任何状态都开放：已用完/已退的卡，历史核销记录才是对账依据 */
        btn += '<button class="btn sm ghost" data-act="pkguses" data-id="' + esc(o.id) + '">明细</button>';
        return '<tr><td>' + esc(o.name) + '<div class="dim">' + money(o.price) + ' 元</div></td>'
          + '<td>' + esc(o.times_used) + ' / ' + esc(o.times_total) + '</td>'
          + '<td class="hide dim">' + esc(o.valid_until || '') + '</td><td>' + st + '</td>'
          + '<td><div class="ops">' + btn + '</div></td></tr>';
      }).join('') + '</tbody></table>'
    : '<div class="empty">还没有卡项</div>';
  const pkgBuy = CAN_EDIT && PKGS.length
    ? '<div class="filters" style="margin-top:8px"><select id="pkgSel">'
      + PKGS.map(k => '<option value="' + esc(k.id) + '">' + esc(k.name) + ' · ' + money(k.price) + ' 元 / ' + esc(k.times) + ' 次</option>').join('')
      + '</select><button class="btn sm" data-act="pkgbuy">购买卡项（从余额扣）</button></div>'
    : '';
  const logs = j.logs || [];
  const logRows = logs.length
    ? '<table class="utable"><thead><tr><th>时间</th><th>类型</th><th>金额变动</th><th>积分变动</th>'
      + '<th class="hide">变动后余额/积分</th><th class="hide">操作人</th><th>备注</th></tr></thead><tbody>'
      + logs.map(l => '<tr><td class="dim">' + esc((l.created_at || '').slice(5, 16)) + '</td>'
        + '<td class="kind-' + esc(l.kind) + '">' + esc(KIND[l.kind] || l.kind) + '</td>'
        + '<td>' + (Number(l.amount) ? (Number(l.amount) > 0 ? '+' : '') + money(l.amount) : '—') + '</td>'
        + '<td>' + (Number(l.points_delta) ? (Number(l.points_delta) > 0 ? '+' : '') + esc(l.points_delta) : '—') + '</td>'
        + '<td class="hide dim">' + money(l.balance_after) + ' 元 / ' + esc(l.points_after) + ' 分</td>'
        + '<td class="hide dim">' + esc(l.username || '') + '</td>'
        + '<td class="dim">' + esc(l.note || '') + (l.method ? '（' + esc(l.method) + '）' : '') + '</td></tr>').join('')
      + '</tbody></table>'
    : '<div class="empty">暂无流水</div>';

  document.getElementById('detailBox').innerHTML =
    '<div class="kpis" style="margin-bottom:10px">'
    + '<div class="kpi money"><b>' + money(CARD.balance) + '</b><span>储值余额（元）</span></div>'
    + '<div class="kpi"><b>' + esc(CARD.points) + '</b><span>积分</span></div>'
    + '<div class="kpi"><b>' + money(CARD.total_recharge) + '</b><span>累计充值（元）</span></div>'
    + '<div class="kpi"><b>' + money(CARD.total_consume) + '</b><span>累计消费（元）</span></div>'
    + '<div class="kpi"><b>' + esc(CARD.card_no) + '</b><span>卡号</span></div>'
    + '</div>'
    + '<div class="filters">' + acts + '</div>'
    + '<div class="hint" style="font-size:12px;color:#8a939b;line-height:1.6">积分规则：每消费 1 元返 '
    + esc(s.points_rate) + ' 分；' + esc(s.points_value) + ' 分可抵 1 元（兑换后直接存入余额）。</div>'
    + '<div class="hint" style="font-size:12px;color:#66707a;margin-top:4px">备注：'
    + (CARD.remark ? esc(CARD.remark) : '<span class="dim">（无）</span>')
    + (CAN_EDIT ? ' <button class="btn sm ghost" data-act="remark">编辑备注</button>' : '') + '</div>'
    + '<h3 style="font-size:13px;color:#1f6f43;margin:12px 0 6px;display:flex;align-items:center">卡项（套餐）'
    + (CAN_EDIT ? '<span style="margin-left:auto;font-weight:400"><button class="btn sm ghost" data-act="pkgmanage">卡项设置</button></span>' : '')
    + '</h3>' + pkgRows + pkgBuy
    + '<h3 style="font-size:13px;color:#1f6f43;margin:12px 0 6px;display:flex;align-items:center">储值/积分流水（' + logs.length + ' 条）'
    + '<span style="margin-left:auto;font-weight:400"><a class="btn sm ghost" href="api.php?act=member_export&patient_id=' + esc(pid) + '">导出 CSV</a></span>'
    + '</h3>' + logRows;
}

/* ---- 弹窗 ---- */
function closeDlg() { document.getElementById('dlg').classList.remove('show'); }
function openDlg(html) {
  document.getElementById('dlgBody').innerHTML = html;
  document.getElementById('dlg').classList.add('show');
  document.querySelector('#dlg .box').classList.remove('wide');
}
function row(label, inner) { return '<div class="row"><label>' + esc(label) + '</label>' + inner + '</div>'; }
function paySel(id) {
  return '<select id="' + id + '">' + Object.entries({cash: '现金', wechat: '微信', alipay: '支付宝', card: '银行卡', other: '其他'})
    .map(([k, v]) => '<option value="' + k + '">' + v + '</option>').join('') + '</select>';
}

function dlgRecharge() {
  openDlg('<h4>会员充值</h4>'
    + '<div class="hint">当前余额 ' + money(CARD.balance) + ' 元。充值后累计充值达 1000/5000/20000 元会自动升为银/金/钻石会员。</div>'
    + row('充值金额', '<input id="fAmt" type="number" step="0.01" min="0.01" value="500" style="width:120px"> 元')
    + row('支付方式', paySel('fMethod'))
    + row('备注', '<input id="fNote" style="width:300px" placeholder="如：双十一充值活动">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doRecharge()">确认充值</button></div>');
}
async function doRecharge() {
  const d = { patient_id: CUR, amount: document.getElementById('fAmt').value,
    method: document.getElementById('fMethod').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_recharge', d); closeDlg(); msg('充值成功，余额 ' + money(j.card.balance) + ' 元', true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}
function dlgConsume() {
  openDlg('<h4>储值消费</h4>'
    + '<div class="hint">当前余额 ' + money(CARD.balance) + ' 元。余额不足会被拒，不允许透支。</div>'
    + row('消费金额', '<input id="fAmt" type="number" step="0.01" min="0.01" value="" style="width:120px"> 元')
    + row('备注', '<input id="fNote" style="width:300px" placeholder="如：针灸调理 1 次">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doConsume()">确认扣款</button></div>');
}
async function doConsume() {
  const d = { patient_id: CUR, amount: document.getElementById('fAmt').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_consume', d); closeDlg(); msg('扣款成功，余额 ' + money(j.card.balance) + ' 元，积分 ' + j.card.points, true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}
function dlgRedeem() {
  openDlg('<h4>积分兑换</h4>'
    + '<div class="hint">当前积分 ' + esc(CARD.points) + ' 分。兑换按「多少积分抵 1 元」折算成储值余额，兑换后可直接用于消费。</div>'
    + row('兑换积分', '<input id="fPts" type="number" min="1" value="' + esc(CARD.points) + '" style="width:120px"> 分')
    + row('备注', '<input id="fNote" style="width:300px" placeholder="可选">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doRedeem()">确认兑换</button></div>');
}
async function doRedeem() {
  const d = { patient_id: CUR, points: document.getElementById('fPts').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_redeem', d); closeDlg(); msg('兑换成功，余额 ' + money(j.card.balance) + ' 元，积分 ' + j.card.points, true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}
function dlgAdjust() {
  openDlg('<h4>手工调整（对账纠错用）</h4>'
    + '<div class="hint">当前余额 ' + money(CARD.balance) + ' 元、积分 ' + esc(CARD.points) + ' 分。填增减量（负数为减），必须写原因，否则不予通过。</div>'
    + row('余额增减', '<input id="fAmt" type="number" step="0.01" value="0" style="width:120px"> 元')
    + row('积分增减', '<input id="fPd" type="number" value="0" style="width:120px"> 分')
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：上次多扣 20 元，冲正">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doAdjust()">确认调整</button></div>');
}
async function doAdjust() {
  const d = { patient_id: CUR, amount: document.getElementById('fAmt').value,
    points_delta: document.getElementById('fPd').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_adjust', d); closeDlg(); msg('已调整，余额 ' + money(j.card.balance) + ' 元', true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}
function dlgStatus(to) {
  const t = to === 'frozen' ? '冻结' : '解冻';
  openDlg('<h4>' + t + '会员卡</h4>'
    + '<div class="hint">冻结后不能充值/消费/兑换，余额与积分保留；解冻后恢复。</div>'
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：客户要求暂停使用">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doStatus(\'' + to + '\')">确认' + t + '</button></div>');
}
async function doStatus(to) {
  const d = { patient_id: CUR, status: to, note: document.getElementById('fNote').value };
  try { await api('member_status', d); closeDlg(); msg('状态已改为' + (to === 'frozen' ? '冻结' : '正常'), true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

/* 余额退款：钱从卡里退出去，必须选支付方式（现金/微信/原路），否则对账时分不清钱的去向 */
function dlgRefund() {
  openDlg('<h4>余额退款</h4>'
    + '<div class="hint">当前余额 ' + money(CARD.balance) + ' 元。退款只减余额，不改累计充值（等级看历史贡献）与累计消费。</div>'
    + row('退款金额', '<input id="fAmt" type="number" step="0.01" min="0.01" max="' + money(CARD.balance) + '" value="' + money(CARD.balance) + '" style="width:120px"> 元')
    + row('退款方式', paySel('fMethod'))
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：客户退卡离店">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doRefund()">确认退款</button></div>');
}
async function doRefund() {
  const d = { patient_id: CUR, amount: document.getElementById('fAmt').value,
    method: document.getElementById('fMethod').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_refund', d); closeDlg(); msg('已退款，余额 ' + money(j.card.balance) + ' 元', true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

/* 退卡退款：金额由服务端按剩余次数算；这里只做预估展示，不把预估当准数 */
function dlgPkgRefund(oid) {
  const o = PKG_ORDERS.find(x => Number(x.id) === Number(oid));
  if (!o) return;
  const remain = Number(o.times_total) - Number(o.times_used);
  const est = Math.floor(Number(o.price) * remain / Number(o.times_total) * 100) / 100;
  openDlg('<h4>退卡退款</h4>'
    + '<div class="hint">' + esc(o.name) + '：已用 ' + esc(o.times_used) + ' 次，剩余 ' + remain + ' 次。'
    + '按剩余次数比例退款，约 <b>' + money(est) + ' 元</b>（向下取整到分，以服务端结算为准）。退款直接退回储值余额。</div>'
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：客户改做别的疗程">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn warn" onclick="doPkgRefund(' + esc(o.id) + ')">确认退卡</button></div>');
}
async function doPkgRefund(oid) {
  const d = { order_id: oid, note: document.getElementById('fNote').value };
  try { const j = await api('member_pkg_refund', d); closeDlg(); msg('已退卡，余额 ' + money(j.card.balance) + ' 元', true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

function dlgPkgExtend(oid) {
  const o = PKG_ORDERS.find(x => Number(x.id) === Number(oid));
  if (!o) return;
  openDlg('<h4>卡项延期</h4>'
    + '<div class="hint">' + esc(o.name) + ' 当前有效期至 ' + esc(o.valid_until || '—') + '。'
    + '延期不改金额；已过期的卡延期后恢复生效（前提是还有剩余次数）。</div>'
    + row('延期天数', '<input id="fDays" type="number" min="1" max="365" value="30" style="width:120px"> 天')
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：客户出差两个月">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doPkgExtend(' + esc(o.id) + ')">确认延期</button></div>');
}
async function doPkgExtend(oid) {
  const d = { order_id: oid, days: document.getElementById('fDays').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_pkg_extend', d); closeDlg(); msg('已延期至 ' + j.order.valid_until, true); await openMember(CUR); }
  catch (e) { msg(e.message, false); }
}

/* 注销：余额必须为 0、不能有生效卡项（服务端也会拒），这里先把话讲清楚 */
function dlgClose() {
  openDlg('<h4>注销会员卡</h4>'
    + '<div class="hint">注销后卡号作废、积分清零，不能再充值/消费。<br>'
    + '要求：余额为 0（当前 ' + money(CARD.balance) + ' 元）、无生效中的卡项。不满足请先退款/退卡。</div>'
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：客户离店退会">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn warn" onclick="doClose()">确认注销</button></div>');
}
async function doClose() {
  const d = { patient_id: CUR, status: 'closed', note: document.getElementById('fNote').value };
  try { await api('member_status', d); closeDlg(); msg('会员卡已注销', true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

/* 卡项字典维护：新增/改价/上下架。改价只影响之后购买（已购记录是快照价） */
let PKG_ALL = [];
async function dlgPkgManage() {
  try {
    const j = await api('member_pkg_list');
    PKG_ALL = j.rows || [];
    const rows = PKG_ALL.map(k => '<tr><td>' + esc(k.name) + '<div class="dim">' + esc(k.items || '') + '</div></td>'
      + '<td>' + money(k.price) + ' 元</td><td>' + esc(k.times) + ' 次</td><td>' + esc(k.valid_days) + ' 天</td>'
      + '<td>' + (Number(k.active) ? '<span class="pill st-active">上架</span>' : '<span class="pill st-frozen">下架</span>') + '</td>'
      + '<td><button class="btn sm" onclick="dlgPkgEdit(' + esc(k.id) + ')">编辑</button></td></tr>').join('');
    openDlg('<h4>卡项设置</h4>'
      + '<div class="hint">改价/改名只影响之后购买的卡项；已购卡项存的是购买时的名称与价格快照。</div>'
      + '<table class="utable"><thead><tr><th>卡项</th><th>价格</th><th>次数</th><th>有效期</th><th>状态</th><th>操作</th></tr></thead>'
      + '<tbody>' + rows + '</tbody></table>'
      + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">关闭</button>'
      + '<button class="btn" onclick="dlgPkgEdit(0)">新增卡项</button></div>');
    document.querySelector('#dlg .box').classList.add('wide');
  } catch (e) { msg(e.message, false); }
}
function dlgPkgEdit(id) {
  let k = { name: '', price: '0', items: '', times: 10, valid_days: 365, active: 1 };
  if (id) k = PKG_ALL.find(x => Number(x.id) === Number(id)) || k;
  openDlg('<h4>' + (id ? '编辑卡项' : '新增卡项') + '</h4>'
    + row('名称', '<input id="pkName" value="' + esc(k.name) + '" style="width:300px" placeholder="如：针灸调理 10 次卡">')
    + row('价格（元）', '<input id="pkPrice" type="number" step="0.01" min="0" value="' + esc(k.price) + '" style="width:120px">')
    + row('次数', '<input id="pkTimes" type="number" min="1" max="999" value="' + esc(k.times) + '" style="width:120px">')
    + row('有效期（天）', '<input id="pkDays" type="number" min="1" max="3650" value="' + esc(k.valid_days) + '" style="width:120px">')
    + row('包含内容', '<textarea id="pkItems" rows="2" style="width:300px">' + esc(k.items || '') + '</textarea>')
    + row('上架', '<select id="pkActive"><option value="1"' + (Number(k.active) ? ' selected' : '') + '>上架（可购买）</option>'
      + '<option value="0"' + (!Number(k.active) ? ' selected' : '') + '>下架</option></select>')
    + '<div class="foot"><button class="btn ghost" onclick="dlgPkgManage()">返回列表</button>'
    + '<button class="btn" onclick="doPkgSave(' + (id || 0) + ')">保存</button></div>');
}
async function doPkgSave(id) {
  const d = { id: id, name: document.getElementById('pkName').value,
    price: document.getElementById('pkPrice').value, times: document.getElementById('pkTimes').value,
    valid_days: document.getElementById('pkDays').value, items: document.getElementById('pkItems').value,
    active: document.getElementById('pkActive').value };
  try { await api('member_pkg_save', d); msg('卡项已保存', true); await dlgPkgManage(); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

/* 积分规则：改比例只影响之后的消费，改折算只影响之后的兑换；已发出的积分不重算 */
function dlgSetting() {
  openDlg('<h4>积分规则</h4>'
    + '<div class="hint">改规则只影响之后发生的消费与兑换，<b>已经发出去的积分不按新规则重算</b>——'
    + '否则改一次规则就等于改写历史账，客户攒的分凭空变多变少。</div>'
    + row('每消费 1 元返', '<input id="fRate" type="number" step="0.01" min="0" max="100" value="'
      + esc(SETTINGS.points_rate) + '" style="width:100px"> 分')
    + row('多少积分抵 1 元', '<input id="fValue" type="number" step="0.01" min="1" max="100000" value="'
      + esc(SETTINGS.points_value) + '" style="width:120px"> 分')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doSetting()">保存规则</button></div>');
}
async function doSetting() {
  const d = { points_rate: document.getElementById('fRate').value, points_value: document.getElementById('fValue').value };
  try { const j = await api('member_setting_save', d); SETTINGS.points_rate = j.settings.points_rate; SETTINGS.points_value = j.settings.points_value;
    closeDlg(); msg('积分规则已更新', true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

function dlgRemark() {
  openDlg('<h4>会员备注</h4>'
    + '<div class="hint">记柜台需要知道的事（如"只收现金""家属代付"），最多 200 字。</div>'
    + row('备注', '<input id="fRemark" value="' + esc(CARD.remark || '') + '" style="width:340px">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doRemark()">保存</button></div>');
}
async function doRemark() {
  const d = { patient_id: CUR, remark: document.getElementById('fRemark').value };
  try { await api('member_remark', d); closeDlg(); msg('备注已保存', true); await openMember(CUR); }
  catch (e) { msg(e.message, false); }
}

/* 等级调整：充值自动判定只升不降，人工调高的等级不会被下一次充值降回去 */
function dlgLevel() {
  const opts = Object.entries(LV).map(([k, v]) => '<option value="' + k + '"' + (CARD.level === k ? ' selected' : '') + '>' + v + '</option>').join('');
  openDlg('<h4>调整会员等级</h4>'
    + '<div class="hint">当前等级：' + esc(LV[CARD.level] || CARD.level) + '。等级影响的是服务规格（折扣/优先），'
    + '不动余额与积分；<b>人工调高的等级不会被之后的充值按累计充值算回去</b>。</div>'
    + row('目标等级', '<select id="fLevel">' + opts + '</select>')
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：老客户回馈">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doLevel()">确认调整</button></div>');
}
async function doLevel() {
  const d = { patient_id: CUR, level: document.getElementById('fLevel').value, note: document.getElementById('fNote').value };
  try { const j = await api('member_level_set', d); closeDlg(); msg('等级已改为 ' + (LV[j.card.level] || j.card.level), true); await openMember(CUR); await loadStats(); }
  catch (e) { msg(e.message, false); }
}

/* 挂失补卡：卡号是印在实体卡上的，丢了必须换号；沿用旧号说不清"卡在谁手里" */
function dlgReissue() {
  openDlg('<h4>挂失补卡</h4>'
    + '<div class="hint">当前卡号 ' + esc(CARD.card_no) + '。补卡会作废旧卡号、生成新卡号（形如 ' + esc(CARD.card_no) + 'R1），'
    + '余额、积分、卡项次数全部保留，不做任何金额变动。</div>'
    + row('原因', '<input id="fNote" style="width:300px" placeholder="如：卡片丢失 / 磁条损坏">')
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button>'
    + '<button class="btn" onclick="doReissue()">确认补卡</button></div>');
}
async function doReissue() {
  const d = { patient_id: CUR, note: document.getElementById('fNote').value };
  try { const j = await api('member_reissue', d); closeDlg(); msg('已补卡，新卡号 ' + j.card.card_no, true); await openMember(CUR); }
  catch (e) { msg(e.message, false); }
}

/* 卡项核销明细：谁在哪天核销了几次 */
async function dlgPkgUses(oid) {
  try {
    const j = await api('member_pkg_uses&order_id=' + oid);
    const rows = j.rows || [];
    const o = PKG_ORDERS.find(x => Number(x.id) === Number(oid)) || {};
    const body = rows.length
      ? '<table class="utable"><thead><tr><th>时间</th><th>核销后已用</th><th>操作人</th><th>备注</th></tr></thead><tbody>'
        + rows.map(r => '<tr><td class="dim">' + esc((r.created_at || '').slice(0, 16)) + '</td>'
          + '<td>' + esc(r.times_after) + ' 次</td><td class="dim">' + esc(r.username || '') + '</td>'
          + '<td class="dim">' + esc(r.note || '') + '</td></tr>').join('') + '</tbody></table>'
      : '<div class="empty">还没有核销记录</div>';
    openDlg('<h4>核销明细</h4>'
      + '<div class="hint">' + esc(o.name || '卡项') + ' · 已用 ' + esc(o.times_used) + ' / ' + esc(o.times_total) + ' 次。'
      + '这里记的是客户视角的消费记录，与审计日志（谁改了什么）分开。</div>'
      + body
      + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">关闭</button></div>');
    document.querySelector('#dlg .box').classList.add('wide');
  } catch (e) { msg(e.message, false); }
}

/* 事件委托：表格与面板按钮都从这里走，不在内联 onclick 里拼字符串 */
document.addEventListener('click', async ev => {
  const b = ev.target.closest('[data-act]');
  if (!b) return;
  const act = b.getAttribute('data-act');
  const id = b.getAttribute('data-id');
  try {
    if (act === 'view') await openMember(Number(id));
    else if (act === 'open') {
      await api('member_open', { patient_id: id });
      msg('会员卡已开', true);
      await openMember(Number(id)); await loadStats();
    }
    else if (act === 'recharge') dlgRecharge();
    else if (act === 'consume') dlgConsume();
    else if (act === 'refund') dlgRefund();
    else if (act === 'redeem') dlgRedeem();
    else if (act === 'adjust') dlgAdjust();
    else if (act === 'freeze') dlgStatus('frozen');
    else if (act === 'unfreeze') dlgStatus('active');
    else if (act === 'close') dlgClose();
    else if (act === 'setting') dlgSetting();
    else if (act === 'remark') dlgRemark();
    else if (act === 'level') dlgLevel();
    else if (act === 'reissue') dlgReissue();
    else if (act === 'pkguses') await dlgPkgUses(id);
    else if (act === 'page') await doSearch(Number(id));
    else if (act === 'pkgmanage') await dlgPkgManage();
    else if (act === 'pkgrefund') dlgPkgRefund(id);
    else if (act === 'pkgextend') dlgPkgExtend(id);
    else if (act === 'pkgbuy') {
      const pid = document.getElementById('pkgSel').value;
      const j = await api('member_pkg_buy', { patient_id: CUR, package_id: pid });
      msg('已购买卡项：' + j.order.name + '（' + j.order.times_total + ' 次，有效期至 ' + j.order.valid_until + '）', true);
      await openMember(CUR); await loadStats();
    }
    else if (act === 'pkguse') {
      const j = await api('member_pkg_use', { order_id: id });
      msg('已核销：' + j.order.name + ' ' + j.order.times_used + '/' + j.order.times_total + ' 次', true);
      await openMember(CUR);
    }
  } catch (e) { msg(e.message, false); }
});
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });

/* 进页即加载：空关键词返回全部患者（有卡的排前面），
   这样会员工作台一打开就有名单，不用先点一次查询。
   带 ?patient_id=N 时直接打开该会员详情——从收费/接诊页跳过来要能落到人身上，
   否则跳过来还得再搜一次名字。 */
/* 会员经营分析：按月趋势 + 沉睡名单。
   为什么按月：储值是低频动作（一个人一年充几次），按日看全是锯齿，按月才看得出
   "这个月收进来多少、消费出去多少"。缺月补 0 由后端骨架保证，前端不补——
   前端补会把"没有数据"和"数据为 0"混成一件事。
   为什么沉睡只算"有余额 + 卡正常"：冻结/注销不是沉睡而是已处置，混进来会让名单虚高；
   余额是预收款负债，积分沉淀不构成负债，故只看 balance。 */
async function loadTrend() {
  const box = document.getElementById('trendBox');
  try {
    const j = await api('member_trend&months=12');
    const ms = j.months || [];
    const W = 720, H = 220, padL = 34, padB = 26;
    const bw = (W - padL - 10) / Math.max(1, ms.length);
    let max = 1;
    ms.forEach(m => { max = Math.max(max, Number(m.recharge) || 0, Number(m.consume) || 0); });
    const base = H - padB;
    /* 纵轴刻度：柱子高度不标数值的话，看图只能看出"哪个月高"，看不出"高多少" */
    let bars = '', ticks = '', axes = '';
    const nice = max <= 50 ? 5 : (max <= 100 ? 10 : (max <= 1000 ? 100 : (max <= 10000 ? 1000 : 5000)));
    const top = Math.ceil(max / nice) * nice;
    for (let v = 0; v <= top; v += nice) {
      const y = base - (v / top) * (base - 12);
      axes += '<line x1="' + padL + '" y1="' + y + '" x2="' + (W - 6) + '" y2="' + y + '" stroke="#eef1f4"/>';
      axes += '<text x="' + (padL - 4) + '" y="' + (y + 3) + '" font-size="9" text-anchor="end" fill="#8a939b">' + (v >= 10000 ? (v / 10000) + '万' : v) + '</text>';
    }
    ms.forEach((m, i) => {
      const x = padL + i * bw;
      const r = Number(m.recharge) || 0, c = Number(m.consume) || 0;
      const hR = r > 0 ? Math.max(2, (r / max) * (base - 12)) : 0;
      const hC = c > 0 ? Math.max(2, (c / max) * (base - 12)) : 0;
      bars += '<rect x="' + (x + bw * 0.10) + '" y="' + (base - hR) + '" width="' + (bw * 0.36) + '" height="' + hR + '" fill="#1565c0" opacity="0.85"><title>' + esc(m.month) + ' 充值 ' + money(r) + ' 元 / ' + esc(m.recharge_cnt) + ' 笔</title></rect>';
      bars += '<rect x="' + (x + bw * 0.52) + '" y="' + (base - hC) + '" width="' + (bw * 0.36) + '" height="' + hC + '" fill="#e65100" opacity="0.75"><title>' + esc(m.month) + ' 消费 ' + money(c) + ' 元 / ' + esc(m.consume_cnt) + ' 笔</title></rect>';
      ticks += '<text x="' + (x + bw * 0.5) + '" y="' + (H - 8) + '" font-size="10" text-anchor="middle" fill="#66707a">' + esc(String(m.month).slice(2)) + '</text>';
    });
    const ratio = Number(j.ratio) || 0;
    box.innerHTML = '<div class="row" style="gap:14px;align-items:center;flex-wrap:wrap">'
      + '<span class="tag">近 12 个月充值 ' + money(j.sum_recharge) + ' 元</span>'
      + '<span class="tag">消费 ' + money(j.sum_consume) + ' 元</span>'
      + '<span class="tag">消费/充值 ' + (ratio * 100).toFixed(1) + '%</span>'
      + '</div>'
      + '<div class="sub" style="font-size:12px;color:#8a939b;margin-top:4px">蓝=充值　橙=消费。比值低于 100% 说明预收款在沉淀（钱进来了、还没花出去），高于 100% 说明在消耗存量；两种都不是错，但要看得出方向。</div>'
      + '<svg class="chart" viewBox="0 0 ' + W + ' ' + H + '" style="width:100%;height:220px;margin-top:6px">'
      + axes
      + '<line x1="' + padL + '" y1="' + base + '" x2="' + (W - 6) + '" y2="' + base + '" stroke="#d8dee4"/>'
      + bars + ticks + '</svg>'
      + ((Number(j.sum_recharge) || 0) === 0 && (Number(j.sum_consume) || 0) === 0
        ? '<div class="sub" style="font-size:12px;color:#8a939b">近 12 个月还没有会员充值与消费流水，图上的空白是"没有发生"，不是加载失败。</div>' : '');
  } catch (e) { box.innerHTML = '<div class="empty">' + esc(e.message) + '</div>'; }
}

async function loadDormant() {
  const box = document.getElementById('dormantBox');
  const days = document.getElementById('dDays').value;
  try {
    const j = await api('member_dormant&days=' + days);
    const rows = j.rows || [];
    const head = '<div class="sub" style="font-size:12px;color:#66707a;margin-bottom:6px">' + esc(j.cnt) + ' 人 · 沉淀余额 '
      + money(j.balance) + ' 元（占正常卡余额 ' + ((Number(j.share) || 0) * 100).toFixed(1)
      + '%，正常卡余额合计 ' + money(j.all_balance) + ' 元）· 未核销 ' + esc(j.pkg_times || 0) + ' 次（折 ' + money(j.pkg_value || 0) + ' 元）</div>';
    if (!rows.length) { box.innerHTML = head + '<div class="empty">没有超过 ' + esc(days) + ' 天没消费、且还有已付未取（余额或未核销次数）的会员</div>'; return; }
    box.innerHTML = head + '<table class="utable"><thead><tr><th>患者</th><th>电话</th><th class="hide">卡号</th><th>等级</th><th>余额</th><th>未核销次数</th><th>最近消费</th><th>沉睡</th><th>为何在名单</th><th>操作</th></tr></thead><tbody>'
      + rows.map(r => '<tr>'
        + '<td>' + esc(r.patient_name || '—') + '</td>'
        + '<td>' + esc(r.patient_phone || '—') + '</td>'
        + '<td class="hide">' + esc(r.card_no) + '</td>'
        + '<td>' + lvPill(r.level) + '</td>'
        + '<td>' + money(r.balance) + '</td>'
        + '<td>' + ((Number(r.pkg_left) || 0) > 0 ? esc(r.pkg_left) + ' 次（折 ' + money(r.pkg_value) + ' 元）' : '<span class="dim">—</span>') + '</td>'
        + '<td>' + (r.last_consume ? esc(String(r.last_consume).slice(0, 10)) : '<span class="dim">从未消费</span>') + '</td>'
        + '<td>' + (r.days_gap == null ? '<span class="dim">—</span>' : '<span class="tag">' + esc(r.days_gap) + ' 天</span>') + '</td>'
        + '<td>' + ({balance: '<span class="tag">有余额</span>', pkg: '<span class="tag">有次数</span>', both: '<span class="tag">余额+次数</span>'}[r.reason] || '—') + '</td>'
        + '<td><button class="btn sm ghost" data-act="view" data-id="' + esc(r.patient_id) + '">打开会员</button></td>'
        + '</tr>').join('')
      + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">' + esc(e.message) + '</div>'; }
}

/* 卡项未核销负债：余额表干净不代表不欠服务——卡项的钱在购买时就扣走了，
   未做完的次数记在另一本账上。三个数字分开说：可用的、30 天内到期的（该提前提醒）、
   已过期未用完的（次数作废，解释客诉也提示提醒机制缺位）。 */
async function loadPkgExposure() {
  const box = document.getElementById('pkgBox');
  try {
    const j = await api('member_pkg_exposure&soon_days=30');
    const rows = j.list || [];
    /* 四个数字用页面既有的 .kpis/.kpi 规格：.row/.tag 是弹窗作用域里的东西，
     * 用在这里会让四个标签挤成一行、没有间距，读起来像一串连写的字。 */
    const head = '<div class="kpis">'
      + '<div class="kpi"><b>' + esc(j.times) + ' 次</b><span>未核销次数（已付未取）</span></div>'
      + '<div class="kpi money"><b>' + money(j.value) + '</b><span>折算金额（元，估值）</span></div>'
      + '<div class="kpi"><b>' + esc(j.expiring_times) + ' 次</b><span>' + esc(j.soon_days) + ' 天内到期（' + esc(j.expiring) + ' 单）</span></div>'
      + '<div class="kpi money"><b>' + esc(j.expired_times) + ' 次</b><span>已过期未用完（折 ' + money(j.expired_value) + ' 元）</span></div>'
      + '</div>'
      + '<div class="sub" style="font-size:12px;color:#8a939b">折算金额按原价均摊到次数（估值，不是退款承诺）。过期未用完的次数已作废，列出来是为了知道浪费了多少、以及提醒机制该提前几天。</div>';
    if (!rows.length) { box.innerHTML = head + '<div class="empty">30 天内没有到期且还有次数的卡项</div>'; return; }
    box.innerHTML = head + '<table class="utable"><thead><tr><th>患者</th><th>电话</th><th>卡项</th><th>剩余次数</th><th>到期日</th><th>操作</th></tr></thead><tbody>'
      + rows.map(r => '<tr>'
        + '<td>' + esc(r.patient_name || '—') + '</td>'
        + '<td>' + esc(r.patient_phone || '—') + '</td>'
        + '<td>' + esc(r.package_name || '—') + '</td>'
        + '<td>' + esc(r.times_total - r.times_used) + ' / ' + esc(r.times_total) + '</td>'
        + '<td>' + esc(String(r.valid_until).slice(0, 10)) + '</td>'
        + '<td><button class="btn sm ghost" data-act="view" data-id="' + esc(r.patient_id) + '">打开会员</button></td>'
        + '</tr>').join('')
      + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">' + esc(e.message) + '</div>'; }
}

loadStats();
doSearch();
loadTrend();
loadDormant();
loadPkgExposure();
const QS = new URLSearchParams(location.search);
if (QS.get('patient_id')) openMember(Number(QS.get('patient_id')));
if (QS.get('pkg')) dlgPkgManage();
if (QS.get('setting')) dlgSetting();
</script>
</body>
</html>
