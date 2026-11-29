<?php
require __DIR__ . '/config.php';
$pdo = db();
$err = '';
/* 被踢下线的会话会带上 off=1：账号停用或已被删除，说明白比只说「请登录」有用 */
if (($_GET['off'] ?? '') === '1') $err = '账号已停用或已失效，请重新登录';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = trim((string)($_POST['username'] ?? ''));
    $p = (string)($_POST['password'] ?? '');
    /* 1) 内置管理员：保留常量账号，避免改库后把自己锁在外面 */
    if ($u === ADMIN_USER && $p === ADMIN_PASS) {
        $_SESSION['login'] = true;
        $_SESSION['uid'] = 1;
        $_SESSION['uname'] = ADMIN_USER;
        $_SESSION['role'] = 'admin';
        header('Location: index.php'); exit;
    }
    /* 2) users 表账号：支持多角色（医生/收费/药房/前台），密码兼容 hash 与明文 */
    $st = $pdo->prepare('SELECT id, username, password, role, active, real_name FROM users WHERE username=? LIMIT 1');
    $st->execute([$u]);
    $row = $st->fetch();
    $okPass = false;
    if ($row) {
        $hash = (string)$row['password'];
        if ($hash !== '' && (password_verify($p, $hash) || $hash === $p)) $okPass = true;
    }
    if ($row && $okPass && (int)$row['active'] === 1) {
        $_SESSION['login'] = true;
        $_SESSION['uid'] = (int)$row['id'];
        $_SESSION['uname'] = (string)$row['username'];
        $_SESSION['role'] = (string)$row['role'];
        $_SESSION['real_name'] = (string)($row['real_name'] ?? '');
        $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([(int)$row['id']]);
        header('Location: index.php'); exit;
    }
    $err = '账号或密码错误';
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>登录 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<link rel="stylesheet" href="assets/mobile.css?v=1">
</head>
<body class="login-body">
<div class="login-card">
  <h1>有医帮</h1>
  <p class="sub">医生 AI 助理</p>
  <?php if ($err): ?><p class="err"><?= $err ?></p><?php endif; ?>
  <form method="post">
    <input name="username" placeholder="账号" required autofocus>
    <input name="password" type="password" placeholder="密码" required>
    <button type="submit">登 录</button>
  </form>
  <div style="margin-top:14px;padding-top:12px;border-top:1px dashed #e5e5e5;text-align:center">
    <span style="font-size:12px;color:#99a1ad">我是患者：</span>
    <a href="patient_query.php" style="font-size:14px;color:#00b578;font-weight:600;text-decoration:none">🔎 查询我的就诊记录 →</a>
    <p style="font-size:11px;color:#bbb;margin-top:4px">凭 姓名+电话+身份证号 查询，仅显示最近 7 日</p>
  </div>
</div>
<p class="footer">本系统输出仅供参考，不构成医疗建议。</p>
</body>
</html>
