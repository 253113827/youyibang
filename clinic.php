<?php
/* 有医帮 - 连锁多门店（门店档案 / 当前门店 / 跨店汇总）
 * 定位：总部看各店数据、各店接诊收费互不串、人员归属门店。
 * 口径：门店编码唯一；切换门店受人员归属限制（admin 例外）；收入按 done 就诊的 total_fee 求和，
 *   与业绩报表同口径，不按收费单求和（两套口径会打架）。
 * 权限：查看与切换 clinic_view；档案与人员归属 clinic_edit（管理员）。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/chain.php';
need_login();
if (!can('clinic_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('clinic_edit');
$NAV_CURRENT = 'clinic.php';
$pdo = db(); /* 页面自身要取当前门店，连接按需取（config 的 db() 是单例） */
$cur = chain_current($pdo);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>连锁门店 - 有医帮</title>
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
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.now{background:#eef7f1;border:1px solid #cfe3d7;color:#1f6f43;border-radius:6px;padding:4px 10px;font-size:12px}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle;white-space:nowrap}
.utable th{background:#fafbfc;color:#66707a;font-weight:600}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .ops button{white-space:nowrap}
.utable td.ops-cell{min-width:160px}
.tblwrap{overflow-x:auto}
.scrollhint{font-size:12px;color:#8a939b;margin:6px 0 0}
.pill{display:inline-block;border-radius:3px;padding:2px 8px;font-size:12px}
.pill.active{background:#e8f5ec;color:#1f6f43}
.pill.suspended{background:#fff7e6;color:#a86b00}
.pill.closed{background:#f2f4f7;color:#8a939b}
.pill.direct{background:#e8f1fd;color:#1a5fb4}
.pill.franchise{background:#f5eafc;color:#7b3fa0}
.msg{position:fixed;top:14px;left:50%;transform:translateX(-50%);padding:8px 16px;border-radius:6px;font-size:13px;opacity:0;pointer-events:none;transition:.2s;z-index:200}
.msg.ok{background:#1f6f43;color:#fff;opacity:1}
.msg.err{background:#c0392b;color:#fff;opacity:1}
.empty{color:#99a1ad;font-size:13px;padding:10px 0}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.35);display:none;align-items:center;justify-content:center;z-index:100}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px;width:520px;max-width:92vw;max-height:88vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;align-items:center;margin-bottom:8px}
.modal .row label{min-width:86px;font-size:13px;color:#66707a}
.modal .row input,.modal .row select,.modal .row textarea{flex:1;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
.modal .hint{font-size:12px;color:#8a939b;margin:0 0 8px}
.filters{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.filters input{padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
.filters input[type=date]{width:150px}
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<div class="wrap">
  <div class="hd">
    <h2>🏬 连锁门店</h2>
    <span class="sub">门店档案与人员归属；当前门店决定接诊队列与患者查询范围</span>
    <span class="now" id="curBadge">当前门店：<?= htmlspecialchars($cur['name'], ENT_QUOTES, 'UTF-8') ?></span>
    <span class="sp"></span>
    <?php if ($canEdit): ?><button class="btn" onclick="openEdit()">＋ 新增门店</button><?php endif; ?>
  </div>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card">
    <h3>门店档案<span class="sp"></span><span class="sub" style="font-size:12px;color:#8a939b">编码唯一：监管上报与医保按编码区分门店</span></h3>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>跨门店对比</h3>
    <div class="filters">
      <input type="date" id="from"> <span class="dim">至</span> <input type="date" id="to">
      <button class="btn ghost sm" onclick="loadOverview()">对比</button>
      <span class="dim" style="font-size:12px">新增患者按建档门店归属（不是就诊门店）</span>
    </div>
    <div id="ovBox" style="margin-top:10px"><div class="empty">选择区间后点「对比」</div></div>
  </div>

  <div class="card">
    <h3>人员归属<span class="sp"></span><span class="sub" style="font-size:12px;color:#8a939b">一个人只能属于一家店；非管理员只能切到自己归属的门店</span></h3>
    <div id="userBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>
<div class="msg" id="msg"></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const ESC = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
let CLINICS = [], STATUSES = {}, KINDS = {}, USERS = [], CUR = null;
function msg(t, ok) {
  const m = document.getElementById('msg');
  m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err');
  setTimeout(() => { m.className = 'msg'; }, 4500);
}
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
const money = n => '¥' + (+n || 0).toFixed(2);

async function boot() {
  try {
    const j = await api('clinic_list');
    CLINICS = j.rows || []; STATUSES = j.statuses || {}; KINDS = j.kinds || {}; USERS = j.users || []; CUR = j.current || null;
    const s = (j.stats || {}).total || {};
    document.getElementById('kpis').innerHTML = [
      ['门店', s.clinic_cnt || 0, ''],
      ['患者（建档）', s.patient_cnt || 0, ''],
      ['今日接诊', s.today_visits || 0, ''],
      ['本月接诊', s.month_visits || 0, ''],
      ['本月收入', money(s.month_fee), ''],
      ['上月接诊', s.prev_visits || 0, ''],
      ['上月收入', money(s.prev_fee), ''],
    ].map(([t, v]) => '<div class="kpi"><b>' + ESC(v) + '</b><span>' + ESC(t) + '</span></div>').join('');
    if (CUR) document.getElementById('curBadge').textContent = '当前门店：' + CUR.name + '（' + CUR.code + '）';
    renderList(j.stats || {});
    renderUsers();
  } catch (e) { msg(e.message, false); }
}

function renderList(stats) {
  const st = {};
  (stats.rows || []).forEach(r => st[r.id] = r);
  const box = document.getElementById('listBox');
  if (!CLINICS.length) { box.innerHTML = '<div class="empty">还没有门店档案</div>'; return; }
  box.innerHTML = '<div class="scrollhint">列多，窄屏可横向滚动查看全部字段</div><div class="tblwrap"><table class="utable"><thead><tr><th>编码</th><th>门店</th><th>类型</th><th>状态</th><th>负责人</th>'
    + '<th>人员</th><th>患者</th><th>今日接诊</th><th>本月接诊</th><th>本月收入</th><th>上月接诊</th><th>上月收入</th><th>最近就诊</th><th>操作</th></tr></thead><tbody>'
    + CLINICS.map(c => {
        const s = st[c.id] || {};
        const isCur = CUR && +CUR.id === +c.id;
        return '<tr><td>' + ESC(c.code) + '</td>'
          + '<td><b>' + ESC(c.name) + '</b><div class="dim">' + ESC(c.short_name || '') + (c.address ? ' · ' + ESC(c.address) : '') + '</div></td>'
          + '<td><span class="pill ' + ESC(c.kind) + '">' + ESC(c.kind_cn) + '</span></td>'
          + '<td><span class="pill ' + ESC(c.status) + '">' + ESC(c.status_cn) + '</span></td>'
          + '<td>' + ESC(c.manager || '—') + '<div class="dim">' + ESC(c.phone || '') + '</div></td>'
          + '<td>' + (c.user_cnt || 0) + '</td><td>' + (s.patient_cnt ?? c.patient_cnt ?? 0) + '</td>'
          + '<td>' + (s.today_visits ?? 0) + '</td><td>' + (s.month_visits ?? 0) + '</td>'
          + '<td>' + money(s.month_fee ?? 0) + '</td><td>' + (s.prev_visits ?? 0) + '</td><td>' + money(s.prev_fee ?? 0) + '</td><td class="dim">' + ESC((s.last_visit || '').slice(0, 10) || '—') + '</td>'
          + '<td class="ops-cell"><div class="ops">'
          + (isCur ? '<span class="pill active">当前</span>' : '<button class="btn ghost sm" data-act="switch" data-id="' + c.id + '">切到此店</button>')
          + (CAN_EDIT ? '<button class="btn ghost sm" data-act="edit" data-id="' + c.id + '">编辑</button>' : '')
          + '</div></td></tr>';
      }).join('') + '</tbody></table></div>';
}

function renderUsers() {
  const box = document.getElementById('userBox');
  if (!USERS.length) { box.innerHTML = '<div class="empty">没有账号</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>账号</th><th>角色</th><th>归属门店</th><th>操作</th></tr></thead><tbody>'
    + USERS.map(u => '<tr><td>' + ESC(u.username) + '</td><td>' + ESC(u.role) + '</td>'
      + '<td>' + (u.clinic_name ? ESC(u.clinic_name) + ' <span class="dim">(' + ESC(u.clinic_code) + ')</span>' : '<span class="dim">未归属</span>') + '</td>'
      + '<td>' + (CAN_EDIT
        ? '<select data-uid="' + u.id + '" onchange="assign(this)">' + CLINICS.map(c => '<option value="' + c.id + '"' + (+u.clinic_id === +c.id ? ' selected' : '') + '>' + ESC(c.name) + '</option>').join('') + '</select>'
        : '<span class="dim">—</span>') + '</td></tr>').join('') + '</tbody></table>';
}

async function assign(sel) {
  try {
    const j = await api('clinic_assign', { uid: sel.dataset.uid, clinic_id: sel.value });
    USERS = j.users || USERS;
    msg('归属已更新', true);
  } catch (e) { msg(e.message, false); }
}

async function switchTo(id) {
  try {
    const j = await api('clinic_switch', { id: id });
    CUR = j.current;
    document.getElementById('curBadge').textContent = '当前门店：' + CUR.name + '（' + CUR.code + '）';
    await boot();
    msg('已切到「' + CUR.name + '」，接诊队列与患者查询范围随之变化', true);
  } catch (e) { msg(e.message, false); }
}

async function loadOverview() {
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  if (!from || !to) return msg('先选开始与结束日期', false);
  try {
    const j = await api('clinic_overview&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to));
    const t = j.total || {};
    document.getElementById('ovBox').innerHTML = '<table class="utable"><thead><tr><th>门店</th><th>状态</th>'
      + '<th>新增患者</th><th>接诊人次</th><th>收入</th></tr></thead><tbody>'
      + (j.rows || []).map(r => '<tr><td><b>' + ESC(r.name) + '</b> <span class="dim">' + ESC(r.code) + '</span></td>'
        + '<td>' + ESC(r.status_cn) + '</td><td>' + r.new_patients + '</td><td>' + r.visits + '</td><td>' + money(r.fee) + '</td></tr>').join('')
      + '<tr style="background:#f8fbfa"><td><b>合计</b></td><td></td><td><b>' + (t.new_patients || 0) + '</b></td><td><b>' + (t.visits || 0) + '</b></td><td><b>' + money(t.fee) + '</b></td></tr>'
      + '</tbody></table><div class="dim" style="font-size:12px;margin-top:6px">区间 ' + ESC(j.from) + ' ~ ' + ESC(j.to) + '；收入按就诊 total_fee 求和（与业绩报表同口径）</div>';
  } catch (e) { msg(e.message, false); }
}

function openEdit(pre) {
  pre = pre || {};
  const stat = Object.entries(STATUSES).map(([k, v]) => '<option value="' + k + '"' + ((pre.status || 'active') === k ? ' selected' : '') + '>' + ESC(v) + '</option>').join('');
  const kind = Object.entries(KINDS).map(([k, v]) => '<option value="' + k + '"' + ((pre.kind || 'direct') === k ? ' selected' : '') + '>' + ESC(v) + '</option>').join('');
  document.getElementById('dlgBody').innerHTML =
    '<h4>' + (pre.id ? '编辑门店' : '新增门店') + '</h4>'
    + '<p class="hint">编码唯一（监管上报与医保按编码区分门店）；关店的门店不能切过去。</p>'
    + '<div class="row"><label>编码</label><input id="fCode" value="' + ESC(pre.code || '') + '" placeholder="如 YYB-002"></div>'
    + '<div class="row"><label>全称</label><input id="fName" value="' + ESC(pre.name || '') + '"></div>'
    + '<div class="row"><label>简称</label><input id="fShort" value="' + ESC(pre.short_name || '') + '" placeholder="单据抬头用"></div>'
    + '<div class="row"><label>类型</label><select id="fKind">' + kind + '</select>'
    + '<label style="min-width:auto">状态</label><select id="fStatus">' + stat + '</select></div>'
    + '<div class="row"><label>许可证号</label><input id="fLic" value="' + ESC(pre.license_no || '') + '"></div>'
    + '<div class="row"><label>机构代码</label><input id="fOrg" value="' + ESC(pre.org_code || '') + '" placeholder="医保/监管机构代码"></div>'
    + '<div class="row"><label>地址</label><input id="fAddr" value="' + ESC(pre.address || '') + '"></div>'
    + '<div class="row"><label>电话</label><input id="fPhone" value="' + ESC(pre.phone || '') + '"></div>'
    + '<div class="row"><label>负责人</label><input id="fMgr" value="' + ESC(pre.manager || '') + '"></div>'
    + '<div class="row"><label>开业日期</label><input id="fOpen" type="date" value="' + ESC((pre.open_date || '').slice(0, 10)) + '"></div>'
    + '<div class="row"><label>备注</label><input id="fNote" value="' + ESC(pre.note || '') + '"></div>'
    + '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px">'
    + '<input type="hidden" id="fId" value="' + (pre.id || 0) + '">'
    + '<button class="btn ghost sm" onclick="closeDlg()">取消</button>'
    + '<button class="btn sm" onclick="saveClinic()">保存</button></div>';
  document.getElementById('dlg').className = 'modal show';
}
function closeDlg() { document.getElementById('dlg').className = 'modal'; }

async function saveClinic() {
  const g = id => document.getElementById(id).value;
  try {
    const j = await api('clinic_save', { id: g('fId'), code: g('fCode'), name: g('fName'), short_name: g('fShort'),
      kind: g('fKind'), status: g('fStatus'), license_no: g('fLic'), org_code: g('fOrg'), address: g('fAddr'),
      phone: g('fPhone'), manager: g('fMgr'), open_date: g('fOpen'), note: g('fNote') });
    closeDlg(); await boot(); msg('门店已保存（' + j.row.code + '）', true);
  } catch (e) { msg(e.message, false); }
}

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  try {
    if (b.dataset.act === 'switch') await switchTo(b.dataset.id);
    else if (b.dataset.act === 'edit') {
      const j = await api('clinic_get&id=' + b.dataset.id);
      STATUSES = j.statuses || STATUSES; KINDS = j.kinds || KINDS;
      openEdit(j.row);
    }
  } catch (e) { msg(e.message, false); }
});
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });

/* 默认对比区间：上一个自然月（月报/业绩都是看上月；本月第一天打开时本月一片 0，容易被当成没生意） */
(function () {
  const d = new Date(), p = n => String(n).padStart(2, '0');
  const y = d.getMonth() === 0 ? d.getFullYear() - 1 : d.getFullYear();
  const m = d.getMonth() === 0 ? 12 : d.getMonth();
  const last = new Date(y, m, 0).getDate();
  document.getElementById('from').value = y + '-' + p(m) + '-01';
  document.getElementById('to').value = y + '-' + p(m) + '-' + p(last);
})();
boot().then(() => loadOverview());
</script>
</body>
</html>
