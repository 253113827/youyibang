<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/sec.php';
$pdo = db();
$err = '';
/* 被踢下线的会话会带上 off=1/2：停用或删除、密码被改，两种原因分开说——
 * 只说「请登录」会让人以为是掉线，实际是被踢。 */
/* 原因可能来自查询串，也可能来自会话复核留下的一次性 cookie（yyb_off）——
 * 会话被销毁后下一次请求的会话是空的，need_login() 在进入复核前就跳登录页了，
 * 参数根本带不上，只能靠 cookie 把原因递过来。读完即清，避免下次误显示。 */
$off = (string)($_GET['off'] ?? ($_COOKIE['yyb_off'] ?? ''));
if ($off !== '') @setcookie('yyb_off', '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
if ($off === '1') $err = '账号已停用或已失效，请重新登录';
if ($off === '2') $err = '账号密码已变更，请重新登录';
if ($off === '3') $err = '长时间未操作，会话已退出，请重新登录';
/* 登录后的落地页：只接受站内相对路径，避免开放重定向。
   带 next 的场景：脚本/截图工具直接登录到指定页面、外部链接把人送进具体工作台。 */
$next = (string)($_GET['next'] ?? '');
if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//')) $next = '/index.php';
/* 凭据来源：表单 POST 为主；同时带 username+password 的 GET 也受理（同一套校验），
   供脚本/截图工具与快捷链接使用，不必先渲染表单再提交。 */
$cred = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $cred = [trim((string)($_POST['username'] ?? '')), (string)($_POST['password'] ?? '')];
} elseif (isset($_GET['username'], $_GET['password']) && trim((string)$_GET['username']) !== '') {
    $cred = [trim((string)$_GET['username']), (string)$_GET['password']];
}
if ($cred !== null) {
    [$u, $p] = $cred;
    /* 0) 失败锁定（等保：登录失败处理）。窗口内失败次数达阈值即拒绝，且锁定期间的尝试
     * 不再计数——否则被锁的人每试一次都把窗口往后推，永远解不开。 */
    $blk = sec_login_blocked($pdo, $u);
    $ipBlk = sec_login_ip_blocked($pdo);
    if ($blk['blocked']) {
        $mins = (int)ceil($blk['left_sec'] / 60);
        $err = "登录失败次数过多，请 {$mins} 分钟后再试";
    } elseif ($ipBlk['blocked']) {
        /* 来源维度：同一出口 IP 换个账号继续猜也不放行。文案要说明"不是你一个人的问题"，
         * 否则 NAT 后面被连坐的人会以为自己的账号出了问题。 */
        $mins = (int)ceil($ipBlk['left_sec'] / 60);
        $err = "同一来源尝试次数过多（{$ipBlk['fails']} 次失败），请 {$mins} 分钟后再试";
    } elseif ($u === ADMIN_USER && $p === ADMIN_PASS) {
        /* 1) 内置管理员：保留常量账号，避免改库后把自己锁在外面 */
        $_SESSION['login'] = true;
        $_SESSION['uid'] = 1;
        $_SESSION['uname'] = ADMIN_USER;
        $_SESSION['role'] = 'admin';
        $_SESSION['sver'] = 0; /* 内置管理员不在 users 表，会话版本号恒 0，不受改密踢人影响 */
        $_SESSION['last_touch'] = time();
        sec_login_record($pdo, $u, true, '', 1, 'admin');
        header('Location: ' . $next); exit;
    } else {
        /* 2) users 表账号：支持多角色（医生/收费/药房/前台），密码兼容 hash 与明文 */
        $st = $pdo->prepare('SELECT id, username, password, role, active, real_name, session_ver FROM users WHERE username=? LIMIT 1');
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
            /* 会话版本号：与库同步。之后库里该值一旦递增（改密/重置/强制下线），
             * 本次会话在复核时就会被判过期——见 config.php 的 session_revalidate()。 */
            $_SESSION['sver'] = (int)($row['session_ver'] ?? 0);
            $_SESSION['last_touch'] = time();
            $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([(int)$row['id']]);
            sec_login_record($pdo, $u, true, '', (int)$row['id'], (string)$row['role']);
            /* 口令过期不阻断登录，但把状态带进去，让账号页提示"已用 N 天建议更换"——
             * 等保要的是"定期更换"，不是"过期就登不进"（门诊突然登不进比弱口令更麻烦）。 */
            $exp = sec_pw_expired($pdo, (int)$row['id']);
            if ($exp['expired']) $_SESSION['pw_expired_days'] = $exp['days'];
            header('Location: ' . $next); exit;
        }
        /* 失败分因记录：账号不存在也照记用户名，否则猜账号的扫描器在日志里留不下痕迹。
         * 内置管理员不在 users 表，密码输错时不能记成"账号不存在"——那会让审计里的人以为
         * 账号被删了，实际只是密码不对。 */
        if (!$row && defined('ADMIN_USER') && $u === (string)ADMIN_USER) { $why = '密码错误'; $uid = 1; $role = 'admin'; }
        elseif (!$row) { $why = '账号不存在'; $uid = 0; $role = ''; }
        elseif (!$okPass) { $why = '密码错误'; $uid = (int)$row['id']; $role = (string)$row['role']; }
        else { $why = '账号已停用'; $uid = (int)$row['id']; $role = (string)$row['role']; }
        sec_login_record($pdo, $u, false, $why, $uid, $role);
        $err = '账号或密码错误';
        if ($why === '账号已停用') $err = '账号已停用，请联系管理员';
    }
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>登录 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<link rel="stylesheet" href="assets/mobile.css?v=2">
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
