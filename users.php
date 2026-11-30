<?php
/* 账号管理（仅管理员）：新增/编辑/停用账号，重置密码
 * 取舍：只停用不删除——audit_logs 记录 uid+username，删账号会让历史审计失去归属。 */
require __DIR__ . '/config.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
$role = (string)($_SESSION['role'] ?? 'admin');
$isAdmin = ($role === 'admin');
$meUid = (int)($_SESSION['uid'] ?? 1);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>账号管理 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
.wrap{max-width:980px;margin:20px auto;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:14px}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sp{margin-left:auto}
.utable{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.utable th,.utable td{padding:9px 10px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;white-space:nowrap}
.utable th{background:#fafbfc;color:#66707a;font-weight:600}
.utable tr:hover td{background:#f8fbfa}
.utable .off{opacity:.5}
.pill{display:inline-block;padding:1px 8px;border-radius:3px;font-size:12px}
.pill.adm{background:#e8f1fd;color:#1f6f43}
.pill.doc{background:#eefaf4;color:#00a05a}
.pill.cas{background:#fff7e6;color:#d48806}
.pill.pha{background:#f4ecfd;color:#7c3aed}
.pill.ast{background:#f2f4f7;color:#66707a}
.pill.on{background:#e6f9ef;color:#00b578}
.pill.no{background:#fdecec;color:#e5484d}
.ops a{color:#1f6f43;cursor:pointer;text-decoration:none;font-size:12px;margin-right:8px}
.ops a.danger{color:#e5484d}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:18px 20px;width:420px;max-width:calc(100vw - 24px)}
.modal h3{margin:0 0 14px;font-size:16px}
.modal label{display:block;font-size:12px;color:#66707a;margin:10px 0 4px}
.modal input,.modal select{width:100%;box-sizing:border-box;padding:7px 9px;border:1px solid #d3dce6;border-radius:4px;font-size:14px}
.modal .btns{display:flex;gap:8px;margin-top:16px;justify-content:flex-end}
.hint{font-size:12px;color:#99a1ad}
.err{color:#e5484d;font-size:12px;margin-top:8px}
/* 移动端：表格转卡片。横向滚动会把「操作」列挤出视口，编辑入口看不见；
 * 卡片化后每行自带字段标签，操作按钮始终在首屏内。 */
@media (max-width:760px){
  .navbar{overflow-x:auto}
  .navbar .logo,.navbar a,.navbar .right{white-space:nowrap;flex:none}
  .wrap{padding:0 10px}
  .hd{flex-wrap:wrap}
  .hd .sp{display:none}
  .utable{display:block;background:transparent;box-shadow:none;overflow:visible}
  .utable thead{display:none}
  .utable tbody{display:block;width:auto}
  .utable tr{display:block;background:#fff;border-radius:10px;margin-bottom:10px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
  .utable tr:hover td{background:transparent}
  .utable td{display:flex;justify-content:space-between;align-items:baseline;white-space:normal;border:0;padding:7px 12px;font-size:13px}
  .utable td::before{content:attr(data-l);color:#99a1ad;font-size:12px;flex:none;margin-right:10px}
  .utable td.ops{justify-content:flex-end;gap:16px;padding-top:9px;padding-bottom:9px;border-top:1px solid #f4f6f8}
  .utable td.ops::before{content:'';margin:0}
}
</style>
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <a href="reception.php">门诊</a>
  <a href="index.php">医案问诊</a>
  <a href="patients.php">患者管理</a>
  <a href="analytics.php">数据分析</a>
  <a href="report.php">业绩报表</a>
  <a href="upload.php">数据导入</a>
  <a class="act" href="users.php">账号管理</a>
  <span class="right"><a href="logout.php">退出</a></span>
</nav>

<div class="wrap">
<?php if (!$isAdmin): ?>
  <div class="card" style="padding:24px;text-align:center;color:#66707a">
    当前角色为「<?= htmlspecialchars($role) ?>」，仅管理员可管理账号。<br>
    <a href="analytics.php" style="color:#1f6f43">← 返回数据分析</a>
  </div>
<?php else: ?>
  <div class="hd">
    <h2>🔑 账号管理</h2>
    <span class="hint" id="summary"></span>
    <span class="sp"></span>
    <button class="btn primary" onclick="openEdit(0)">＋ 新增账号</button>
  </div>
  <table class="utable">
    <thead><tr><th>ID</th><th>账号</th><th>姓名</th><th>角色</th><th>状态</th><th>创建时间</th><th>最后登录</th><th>操作</th></tr></thead>
    <tbody id="tbody"><tr><td colspan="8" class="hint">加载中…</td></tr></tbody>
  </table>
  <p class="hint" style="margin-top:10px">
    内置管理员（config.php 常量账号）不在此列表，密码由配置文件控制，避免改库后把自己锁在外面。<br>
    账号只停用不删除：审计日志记录的是账号 ID 与名称，删除会让历史操作失去归属。
  </p>
<?php endif; ?>
</div>

<div class="modal" id="mEdit">
  <div class="box">
    <h3 id="mTitle">新增账号</h3>
    <label>账号（登录名）</label>
    <input id="f_uname" placeholder="3-50 位字母、数字或 _ . -" autocomplete="off">
    <label>姓名</label>
    <input id="f_real" placeholder="显示名称，如 张医生" autocomplete="off">
    <label>角色</label>
    <select id="f_role">
      <option value="doctor">医生</option>
      <option value="cashier">收费员</option>
      <option value="pharmacy">药房</option>
      <option value="assistant">前台</option>
      <option value="admin">管理员</option>
    </select>
    <label>状态</label>
    <select id="f_active"><option value="1">启用</option><option value="0">停用</option></select>
    <label id="pwLabel">初始密码（至少 8 位）</label>
    <input id="f_pw" type="password" placeholder="至少 8 位" autocomplete="new-password">
    <div class="err" id="mErr"></div>
    <div class="btns">
      <button class="btn outline" onclick="closeEdit()">取消</button>
      <button class="btn primary" onclick="save()">保存</button>
    </div>
  </div>
</div>

<script>
const A = 'api.php?act=';
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const jsq = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
const ROLE_CN = { admin:'管理员', doctor:'医生', cashier:'收费员', pharmacy:'药房', assistant:'前台' };
const ROLE_CLS = { admin:'adm', doctor:'doc', cashier:'cas', pharmacy:'pha', assistant:'ast' };
const ME_UID = <?= json_encode($meUid) ?>;
let USERS = [];

async function load() {
  const r = await fetch(A + 'user_list'); const j = await r.json();
  if (!j.ok) { $('tbody').innerHTML = '<tr><td colspan="8" class="hint">' + esc(j.error || '加载失败') + '</td></tr>'; return; }
  USERS = j.users || [];
  const on = USERS.filter(u => u.active == 1).length;
  $('summary').textContent = '共 ' + USERS.length + ' 个账号，启用中 ' + on + ' 个';
  $('tbody').innerHTML = USERS.map(u => `<tr class="${u.active == 1 ? '' : 'off'}">
    <td data-l="ID">${u.id}</td>
    <td data-l="账号"><b>${esc(u.username)}</b>${u.id == ME_UID ? ' <span class="pill on">当前登录</span>' : ''}</td>
    <td data-l="姓名">${esc(u.real_name || '-')}</td>
    <td data-l="角色"><span class="pill ${ROLE_CLS[u.role] || 'ast'}">${esc(ROLE_CN[u.role] || u.role)}</span></td>
    <td data-l="状态"><span class="pill ${u.active == 1 ? 'on' : 'no'}">${u.active == 1 ? '启用' : '停用'}</span></td>
    <td data-l="创建时间">${esc((u.created_at || '').slice(0, 16))}</td>
    <td data-l="最后登录">${esc((u.last_login_at || '-').slice(0, 16))}</td>
    <td class="ops">
      <a onclick="openEdit(${u.id})">编辑</a>
      <a onclick="resetPw(${u.id}, '${jsq(u.username)}')">重置密码</a>
      <a class="danger" onclick="kick(${u.id}, '${jsq(u.username)}')">强制下线</a>
    </td></tr>`).join('') || '<tr><td colspan="8" class="hint">暂无账号</td></tr>';
}

function openEdit(id) {
  window._editId = id || 0;
  $('mErr').textContent = '';
  $('mTitle').textContent = id ? ('编辑账号 #' + id) : '新增账号';
  $('pwLabel').textContent = id ? '新密码（留空则不修改）' : '初始密码（至少 8 位）';
  $('f_pw').value = '';
  if (id) {
    const u = USERS.find(x => x.id == id); if (!u) return;
    $('f_uname').value = u.username; $('f_real').value = u.real_name || '';
    $('f_role').value = u.role; $('f_active').value = String(u.active);
  } else {
    $('f_uname').value = ''; $('f_real').value = ''; $('f_role').value = 'doctor'; $('f_active').value = '1';
  }
  $('mEdit').classList.add('show');
}
function closeEdit() { $('mEdit').classList.remove('show'); }

async function save() {
  const fd = new FormData();
  fd.append('id', window._editId || 0);
  fd.append('username', $('f_uname').value.trim());
  fd.append('real_name', $('f_real').value.trim());
  fd.append('role', $('f_role').value);
  fd.append('active', $('f_active').value);
  fd.append('password', $('f_pw').value);
  const r = await fetch(A + 'user_save', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { closeEdit(); load(); } else $('mErr').textContent = j.error || '保存失败';
}

/* 强制下线：递增会话版本号，该账号所有既有会话作废（含自己——若踢的是自己，
   下次请求会被送回登录页，等同「退出所有设备」）。不改密码，适合收回权限。 */
async function kick(id, uname) {
  if (!confirm('强制下线「' + uname + '」？该账号所有设备上的登录状态将立即失效。')) return;
  const fd = new FormData(); fd.append('id', id);
  const r = await fetch(A + 'user_kick', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { alert('已强制下线「' + uname + '」'); load(); } else alert(j.error || '操作失败');
}

async function resetPw(id, uname) {
  const p = prompt('为「' + uname + '」设置新密码（至少 8 位）', '');
  if (p === null) return;
  if (p.length < 8) return alert('密码至少 8 位');
  const fd = new FormData(); fd.append('id', id); fd.append('password', p);
  const r = await fetch(A + 'user_reset_pw', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) alert('密码已重置'); else alert(j.error || '重置失败');
}

load();
</script>
</body>
</html>
