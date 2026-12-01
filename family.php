<?php
/* 有医帮 - 家庭档案（阶段二第 4 项）
 * 以一位患者为中心，看同一家庭的就诊与消费合计、成员标签，并可直接跳转成员档案。
 * 关系口径：一条 patient_family 记录表示「甲 的 某关系 是 乙」，反向由服务端映射（family_get）。
 * 权限：patient_edit（admin/assistant），与患者档案维护同一套能力。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。家庭档案需要患者档案能力 */
if (!(can('patient_edit'))) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>家庭档案 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
body { background:#f4f6f8; }
.wrap { max-width:1180px; margin:0 auto; padding:14px 16px 40px; }
.bar { display:flex; gap:8px; align-items:center; flex-wrap:wrap; background:#fff; border:1px solid #e6e9ee; border-radius:10px; padding:12px; }
.bar input[type=text] { flex:1; min-width:200px; padding:8px 10px; border:1px solid #d9d9d9; border-radius:6px; font:inherit; }
.card { background:#fff; border:1px solid #e6e9ee; border-radius:10px; padding:14px; margin-top:12px; }
.card h3 { margin:0 0 10px; font-size:15px; }
.grid2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
.selfbox { display:flex; gap:14px; align-items:flex-start; }
.avatar { width:56px; height:56px; border-radius:50%; background:#e8f4ee; color:#00b578; font-size:20px; font-weight:700; display:flex; align-items:center; justify-content:center; }
.kv { font-size:13px; color:#44505c; line-height:1.9; }
.kv b { color:#1a2430; }
.chip { display:inline-block; font-size:11px; padding:2px 8px; border-radius:10px; background:#eef3f8; color:#3a6ea5; margin-right:4px; }
.chip.red { background:#fdecec; color:#a53c3c; }
.mlist { display:grid; grid-template-columns:repeat(auto-fill,minmax(320px,1fr)); gap:10px; }
.mcard { border:1px solid #e6e9ee; border-radius:8px; padding:10px 12px; background:#fcfdfe; }
.mcard .hd { display:flex; align-items:center; gap:8px; }
.mcard .rel { font-size:11px; padding:1px 7px; border-radius:9px; background:#e8f4ee; color:#0a7a52; font-weight:600; }
.mcard .nm { font-weight:600; font-size:14px; }
.mcard .meta { font-size:12px; color:#66707a; margin-top:4px; line-height:1.7; }
.mcard .ops { margin-top:8px; display:flex; gap:6px; }
.btn { display:inline-block; padding:5px 10px; border-radius:6px; font-size:12px; border:1px solid #d9d9d9; background:#fff; color:#44505c; cursor:pointer; text-decoration:none; }
.btn.primary { background:#00b578; color:#fff; border-color:#00b578; }
.btn.gray { background:#f4f6f8; }
.btn.sm { padding:3px 8px; font-size:11px; }
.stats { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; }
.stat { background:#f7fafc; border:1px solid #e9eef3; border-radius:8px; padding:12px; text-align:center; }
.stat b { display:block; font-size:22px; color:#1a2430; }
.stat span { font-size:11px; color:#66707a; }
.modal { position:fixed; inset:0; background:rgba(20,26,34,.45); display:none; align-items:center; justify-content:center; z-index:50; }
.modal.show { display:flex; }
.modal .box { background:#fff; border-radius:10px; padding:16px; width:520px; max-width:94vw; max-height:86vh; overflow:auto; }
.modal h4 { margin:0 0 10px; font-size:14px; }
.row { display:flex; gap:8px; align-items:center; margin-bottom:8px; }
.row input[type=text], .row select { flex:1; padding:7px 9px; border:1px solid #d9d9d9; border-radius:6px; font:inherit; }
.pick { border:1px solid #e6e9ee; border-radius:8px; max-height:220px; overflow:auto; }
.pick .it { padding:8px 10px; border-bottom:1px solid #f2f4f7; cursor:pointer; font-size:13px; }
.pick .it:hover { background:#f7fafc; }
.pick .it .sub { font-size:11px; color:#99a1ad; }
.empty { padding:16px; text-align:center; color:#99a1ad; font-size:13px; }
.tabs { display:flex; gap:6px; margin-top:12px; }
.tabs .t { padding:6px 12px; border-radius:6px; font-size:13px; cursor:pointer; color:#66707a; background:#fff; border:1px solid #e6e9ee; }
.tabs .t.on { background:#00b578; color:#fff; border-color:#00b578; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<div class="wrap">
  <div class="bar">
    <input type="text" id="q" placeholder="搜索患者：姓名 / 手机号 / 病历号 / 身份证" onkeydown="if(event.key==='Enter')search()">
    <button class="btn primary" onclick="search()">🔎 查找</button>
    <a class="btn gray" href="patients.php">患者列表 ›</a>
    <a class="btn gray" href="reception.php">返回接诊 ›</a>
  </div>
  <div id="pickBox" class="card" style="display:none">
    <h3>选择患者</h3>
    <div class="pick" id="pickList"></div>
  </div>
  <div id="main"></div>
</div>

<div class="modal" id="mLink">
  <div class="box">
    <h4>添加家庭成员</h4>
    <div class="row">
      <input type="text" id="lq" placeholder="搜索成员：姓名 / 手机号" onkeydown="if(event.key==='Enter')linkSearch()">
      <button class="btn primary" onclick="linkSearch()">搜索</button>
    </div>
    <div class="pick" id="lPick" style="max-height:180px"><div class="empty">输入关键字查找患者</div></div>
    <div class="row" style="margin-top:10px">
      <select id="rel">
        <option>配偶</option><option>父</option><option>母</option><option>子</option><option>女</option>
        <option>兄弟姐妹</option><option>其他</option>
      </select>
      <input type="text" id="lnote" placeholder="备注（可选，如「同住」「共用联系人」）">
    </div>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
      <button class="btn gray" onclick="closeModal()">取消</button>
      <button class="btn primary" onclick="doLink()">确认添加</button>
    </div>
  </div>
</div>

<script>
var A = 'api.php?act=';
var $ = id => document.getElementById(id);
var esc = s => (s == null ? '' : String(s)).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
var CUR = { pid: 0, name: '', picked: 0 };
var money = v => '¥' + (Number(v) || 0).toFixed(2);

function search() {
  var q = $('q').value.trim();
  if (!q) { $('pickBox').style.display = 'none'; return; }
  fetch(A + 'patient_list&q=' + encodeURIComponent(q)).then(r => r.json()).then(j => {
    if (!j.ok) { $('main').innerHTML = '<div class="card empty">' + esc(j.error || '查询失败') + '</div>'; return; }
    var rows = j.rows || j.list || [];
    if (!rows.length) { $('pickBox').style.display = 'none'; $('main').innerHTML = '<div class="card empty">没有匹配的患者</div>'; return; }
    if (rows.length === 1) { $('q').value = rows[0].name; loadFamily(rows[0].id); return; }
    $('pickBox').style.display = 'block';
    $('pickList').innerHTML = rows.slice(0, 40).map(p =>
      '<div class="it" onclick="loadFamily(' + p.id + ')">' + esc(p.name) +
      ' <span class="sub">' + esc(p.gender || '') + ' · ' + esc(p.age || '') + ' · ' + esc(p.phone || '') +
      ' · 病历号 ' + esc(p.archive_no || '—') + '</span></div>').join('');
  }).catch(() => { $('main').innerHTML = '<div class="card empty">查询失败</div>'; });
}

function loadFamily(pid) {
  $('pickBox').style.display = 'none';
  fetch(A + 'family_get&patient_id=' + pid).then(r => r.json()).then(j => {
    if (!j.ok) { $('main').innerHTML = '<div class="card empty">' + esc(j.error || '加载失败') + '</div>'; return; }
    CUR.pid = pid;
    render(j);
  }).catch(() => { $('main').innerHTML = '<div class="card empty">加载失败</div>'; });
}

function tagChips(s) {
  var arr = String(s || '').split(',').filter(Boolean);
  return arr.map(t => '<span class="chip' + (/过敏/.test(t) ? ' red' : '') + '">' + esc(t) + '</span>').join('') || '<span style="font-size:12px;color:#99a1ad">无标签</span>';
}

function render(j) {
  var s = j.self || {}, st = j.family_stats || {};
  var head = '<div class="card"><h3>👨‍👩‍👧 家庭档案 · ' + esc(s.name) + '</h3>' +
    '<div class="grid2"><div><div class="selfbox"><div class="avatar">' + esc((s.name || '?').slice(0, 1)) + '</div>' +
    '<div class="kv"><div><b>' + esc(s.name) + '</b> <span class="chip">本人</span></div>' +
    '<div>性别 <b>' + esc(s.gender || '—') + '</b> · 年龄 <b>' + esc(s.age || '—') + '</b> · 电话 <b>' + esc(s.phone || '—') + '</b></div>' +
    '<div>标签 ' + tagChips(s.tags) + '</div>' +
    '<div>就诊 <b>' + (s.visit_cnt || 0) + '</b> 次 · 消费 <b>' + money(s.total_fee) + '</b></div></div></div></div>' +
    '<div class="stats"><div class="stat"><b>' + (st.member_cnt || 0) + '</b><span>家庭成员</span></div>' +
    '<div class="stat"><b>' + (st.visit_cnt || 0) + '</b><span>家庭就诊合计</span></div>' +
    '<div class="stat"><b>' + money(st.total_fee) + '</b><span>家庭消费合计</span></div></div></div></div>';

  var members = j.members || [];
  var list = '<div class="card"><h3>家庭成员（' + members.length + '）</h3>' +
    '<div style="margin-bottom:10px"><button class="btn primary sm" onclick="openLink()">＋ 添加成员</button>' +
    '<span style="font-size:11px;color:#99a1ad;margin-left:8px">关系按「本人 的 某关系 是 成员」记录，成员视角会自动显示反向关系</span></div>' +
    (members.length ? '<div class="mlist">' + members.map(m =>
      '<div class="mcard"><div class="hd"><span class="rel">' + esc(m.relation) + '</span>' +
      '<span class="nm">' + esc(m.name) + '</span>' +
      (m.is_primary ? '<span class="chip">主要联系人</span>' : '') + '</div>' +
      '<div class="meta">性别 ' + esc(m.gender || '—') + ' · 年龄 ' + esc(m.age || '—') + ' · 电话 ' + esc(m.phone || '—') + '<br>' +
      '就诊 ' + (m.visit_cnt || 0) + ' 次 · 消费 ' + money(m.total_fee) + ' · 最近就诊 ' + esc(m.last_visit_at || '—') + '<br>' +
      '标签 ' + tagChips(m.tags) + (m.note ? '<br>备注 ' + esc(m.note) : '') + '</div>' +
      '<div class="ops"><a class="btn sm" href="patient_profile.php?id=' + m.patient_id + '">查看档案 ›</a>' +
      '<button class="btn sm gray" onclick="loadFamily(' + m.patient_id + ')">以此为家庭中心</button>' +
      '<button class="btn sm gray" onclick="unlink(' + m.patient_id + ',&#39;' + esc(m.name) + '&#39;)">解除</button></div></div>').join('') + '</div>'
      : '<div class="empty">暂无家庭成员。可添加配偶、父母、子女等，家庭合计会自动汇总。</div>') + '</div>';

  $('main').innerHTML = head + list;
}

/* 添加成员：先按关键字找患者，选中后确认关系 */
function openLink() { $('mLink').classList.add('show'); CUR.picked = 0; $('lq').value = ''; $('lPick').innerHTML = '<div class="empty">输入关键字查找患者</div>'; }
function closeModal() { $('mLink').classList.remove('show'); }
function linkSearch() {
  var q = $('lq').value.trim();
  if (!q) return;
  fetch(A + 'patient_list&q=' + encodeURIComponent(q)).then(r => r.json()).then(j => {
    var rows = (j.rows || j.list || []).filter(p => p.id != CUR.pid).slice(0, 30);
    $('lPick').innerHTML = rows.length ? rows.map(p =>
      '<div class="it" onclick="pickMember(' + p.id + ',&#39;' + esc(p.name) + '&#39;)">' + esc(p.name) +
      ' <span class="sub">' + esc(p.gender || '') + ' · ' + esc(p.age || '') + ' · ' + esc(p.phone || '') + '</span></div>').join('')
      : '<div class="empty">没有匹配的患者</div>';
  }).catch(() => {});
}
function pickMember(id, name) {
  CUR.picked = id;
  $('lPick').innerHTML = '<div class="it" style="background:#e8f4ee">已选：<b>' + esc(name) + '</b>（# ' + id + '）</div>';
  $('rel').focus();
}
function doLink() {
  if (!CUR.picked) { alert('请先选择成员'); return; }
  var fd = new FormData();
  fd.append('patient_id', CUR.pid);
  fd.append('member_id', CUR.picked);
  fd.append('relation', $('rel').value);
  fd.append('note', $('lnote').value);
  fetch(A + 'family_link', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    if (!j.ok) { alert('❌ ' + (j.error || '建立关系失败')); return; }
    closeModal(); loadFamily(CUR.pid);
  }).catch(() => alert('❌ 建立关系失败'));
}
function unlink(mid, name) {
  if (!confirm('解除与「' + name + '」的家庭关系？')) return;
  var fd = new FormData(); fd.append('patient_id', CUR.pid); fd.append('member_id', mid);
  fetch(A + 'family_unlink', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    if (!j.ok) { alert('❌ ' + (j.error || '解除失败')); return; }
    loadFamily(CUR.pid);
  }).catch(() => alert('❌ 解除失败'));
}
/* 支持从患者档案跳进来（?id=） */
(function () {
  var id = Number(new URLSearchParams(location.search).get('id') || 0);
  if (id) loadFamily(id);
})();
</script>
</body>
</html>
