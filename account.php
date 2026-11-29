<?php
/* 我的账号（自助改密）：任何登录角色都可修改自己的密码
 * 取舍：必须验证当前密码——只凭会话就能改密码，会话被劫持时原主会被直接挡在门外。
 * 内置管理员不在 users 表，密码由 config.php 常量控制，此页只提示不改库。 */
require __DIR__ . '/config.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
/* current_user() 定义在 api.php（页面里不该引 api），这里直接从会话取；
 * need_login() 内的会话复核已按库刷新过 role/uname，所以这里拿到的是最新值。 */
$uname = (string)($_SESSION['uname'] ?? '');
$role = (string)($_SESSION['role'] ?? '');
$isBuiltin = (defined('ADMIN_USER') && $uname === (string)ADMIN_USER);
$ROLE_CN = ['admin' => '管理员', 'doctor' => '医生', 'cashier' => '收费员', 'pharmacy' => '药房', 'assistant' => '前台'];
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>我的账号 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
.wrap{max-width:560px;margin:26px auto;padding:0 14px}
.card{background:#fff;border-radius:10px;box-shadow:0 1px 4px rgba(0,0,0,.05);padding:20px}
h2{font-size:17px;color:#1f6f43;margin:0 0 4px}
.meta{font-size:13px;color:#66707a;margin-bottom:16px}
.meta b{color:#1f2937}
label{display:block;font-size:12px;color:#66707a;margin:12px 0 4px}
input{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #d3dce6;border-radius:4px;font-size:14px}
.btn{margin-top:18px}
.msg{font-size:13px;margin-top:12px}
.msg.ok{color:#00a05a}
.msg.err{color:#e5484d}
.note{font-size:12px;color:#99a1ad;margin-top:14px;line-height:1.7}
</style>
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <a href="reception.php">门诊</a>
  <a href="patients.php">患者管理</a>
  <a href="analytics.php">数据分析</a>
  <a class="act" href="account.php">我的账号</a>
  <span class="right"><a href="logout.php">退出</a></span>
</nav>

<div class="wrap">
  <div class="card">
    <h2>🔑 我的账号</h2>
    <div class="meta">当前账号 <b><?= htmlspecialchars($uname !== '' ? $uname : '（未知）') ?></b>
      · 角色 <b><?= htmlspecialchars($ROLE_CN[$role] ?? $role) ?></b></div>

<?php if ($isBuiltin): ?>
    <div class="note">
      内置管理员的密码由 <code>config.php</code> 中的 <code>ADMIN_PASS</code> 常量控制，不在数据库里，
      因此本页不能修改。改配置文件后无需重启，下次请求即生效。
    </div>
<?php else: ?>
    <label>当前密码</label>
    <input id="cur" type="password" autocomplete="current-password" placeholder="用于确认是本人操作">
    <label>新密码（至少 8 位）</label>
    <input id="np" type="password" autocomplete="new-password" placeholder="至少 8 位">
    <label>确认新密码</label>
    <input id="np2" type="password" autocomplete="new-password" placeholder="再输入一次">
    <button class="btn primary" onclick="submitPw()">保存新密码</button>
    <div class="msg" id="msg"></div>
    <div class="note">
      改密只影响数据库中的密码，已登录的其他设备会话仍然有效（会话里存的是角色快照，不回存密码）。<br>
      忘记密码时找管理员重置：管理员可在「账号管理」页直接重置，无需知道旧密码。
    </div>
<?php endif; ?>
  </div>
</div>

<script>
const A = 'api.php?act=';
const $ = id => document.getElementById(id);
function say(t, cls) { const m = $('msg'); if (!m) return; m.textContent = t; m.className = 'msg ' + (cls || ''); }

async function submitPw() {
  const cur = $('cur').value, np = $('np').value, np2 = $('np2').value;
  if (!cur) return say('请输入当前密码', 'err');
  if (np.length < 8) return say('新密码至少 8 位', 'err');
  if (np !== np2) return say('两次输入的新密码不一致', 'err');
  if (np === cur) return say('新密码不能与当前密码相同', 'err');
  const fd = new FormData();
  fd.append('current_password', cur);
  fd.append('new_password', np);
  const r = await fetch(A + 'user_change_pw', { method: 'POST', body: fd });
  const j = await r.json();
  if (j.ok) { $('cur').value = ''; $('np').value = ''; $('np2').value = ''; say('密码已修改，下次登录请使用新密码', 'ok'); }
  else say(j.error || '修改失败', 'err');
}
</script>
</body>
</html>
