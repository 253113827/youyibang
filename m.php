<?php
/* 有医帮 - 移动端工作台（按角色）
 * 定位：ABC 移动端是按角色给"手机上最常干的那几件事"。本项目此前只有接诊页做了手机自适应，
 * 收费/药房/前台在手机上要自己翻入口。本页进来就看到今天该干的活有几件、一键直达，
 * 底部固定 tab（工作台/我的）。待办与模块全部在 lib/mobile.php 单点算，页面不重复统计。
 * 权限：登录即可进；模块入口按 can() 过滤，没权限的不显示。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/mobile.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
$u = current_user();
$role = $u['role'];
$roleCn = m_role_cn($role);
$todo = m_todo($db ?? db(), $role, (int)$u['uid']);
$mods = m_modules($role);
$today = date('Y-m-d');
$weekCn = ['日', '一', '二', '三', '四', '五', '六'][(int)date('w')];
$uname = $u['username'] !== '' ? $u['username'] : $roleCn;
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="format-detection" content="telephone=no">
<meta name="apple-mobile-web-app-capable" content="yes">
<title>工作台 - 有医帮</title>
<!-- 设计令牌：全站唯一颜色来源 -->
<link rel="stylesheet" href="assets/design-tokens.css">
<style>
:root { --primary:#1f6f43; --bg:#f5f6f7; --card:#fff; --line:#eef1f4; --txt:#26303a; --sub:#8a929b; --warn:#e5484d; --amber:#b76e00; }
* { box-sizing:border-box; margin:0; padding:0; -webkit-tap-highlight-color:transparent; }
body { font:15px/1.6 -apple-system,BlinkMacSystemFont,"PingFang SC","Helvetica Neue",sans-serif; background:var(--bg); color:var(--txt); min-height:100vh; padding-bottom:64px; }
.top { background:linear-gradient(135deg,#1f6f43,#2a8a55); color:#fff; padding:16px 16px 22px; }
.top .who { display:flex; align-items:center; gap:10px; }
.top .av { width:40px; height:40px; border-radius:50%; background:rgba(255,255,255,.22); display:flex; align-items:center; justify-content:center; font-weight:700; font-size:16px; flex:none; }
.top .nm { font-size:16px; font-weight:600; }
.top .rl { font-size:12px; opacity:.9; margin-top:2px; }
.top .dt { margin-top:12px; font-size:12px; opacity:.85; }
.wrap { padding:0 14px; margin-top:-12px; }
.card { background:var(--card); border-radius:12px; padding:14px; box-shadow:0 2px 8px rgba(0,0,0,.06); margin-bottom:12px; }
.card h3 { font-size:14px; color:#1f2d3d; margin-bottom:10px; }
.todo { display:grid; grid-template-columns:1fr; gap:8px; }
.titem { display:flex; align-items:center; justify-content:space-between; padding:12px; border-radius:10px; background:#f8fafb; text-decoration:none; color:var(--txt); border:1px solid #eef1f4; }
.titem.hot { background:#fff6f6; border-color:#ffe0e0; }
.titem.hot b { color:var(--warn); }
.titem b { font-size:22px; font-weight:700; color:var(--primary); line-height:1.1; }
.titem .lb { font-size:14px; font-weight:600; }
.titem .sb { font-size:11px; color:var(--sub); margin-top:2px; }
.titem .amt { font-size:11px; color:var(--amber); }
.grid { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; }
.mod { display:flex; flex-direction:column; align-items:center; gap:6px; padding:12px 4px; border-radius:10px; background:#f8fafb; text-decoration:none; color:var(--txt); font-size:12px; border:1px solid #eef1f4; }
.mod .ic { font-size:22px; }
.empty { color:var(--sub); font-size:13px; padding:10px 0; text-align:center; }
.zeroBox { margin-top:8px; }
.zeroBox summary { font-size:12px; color:var(--sub); cursor:pointer; padding:7px 2px; list-style:none; }
.zeroBox summary::-webkit-details-marker { display:none; }
.zeroBox summary::before { content:'▸ '; }
.zeroBox[open] summary::before { content:'▾ '; }
.zitem { display:flex; justify-content:space-between; align-items:center; padding:8px 10px; font-size:12px; color:#7a828b; text-decoration:none; border-bottom:1px dashed var(--line); }
.zitem:last-child { border-bottom:0; }
.zitem b { font-size:13px; color:#b9c0c7; font-weight:600; }
.bar { position:fixed; left:0; right:0; bottom:0; background:#fff; border-top:1px solid #e6e9ee; display:flex; padding-bottom:env(safe-area-inset-bottom); }
.bar a { flex:1; text-align:center; padding:9px 0 7px; font-size:11px; color:var(--sub); text-decoration:none; }
.bar a.on { color:var(--primary); font-weight:600; }
.bar a .bi { display:block; font-size:19px; margin-bottom:2px; }
.mine { display:none; }
.mine.on { display:block; }
.pane { display:none; }
.pane.on { display:block; }
.mrow { display:flex; justify-content:space-between; padding:11px 0; border-bottom:1px solid var(--line); font-size:14px; }
.mrow:last-child { border-bottom:0; }
.mrow span { color:var(--sub); }
.btnline { display:block; text-align:center; margin-top:12px; padding:11px; border-radius:9px; border:1px solid #dfe3e8; background:#fff; color:#44505c; text-decoration:none; font-size:14px; }
.btnline.danger { color:var(--warn); border-color:#f3d6d6; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>

<div class="top">
  <div class="who">
    <div class="av"><?= htmlspecialchars(mb_substr($uname, 0, 1), ENT_QUOTES, 'UTF-8') ?></div>
    <div>
      <div class="nm"><?= htmlspecialchars($uname, ENT_QUOTES, 'UTF-8') ?></div>
      <div class="rl"><?= htmlspecialchars($roleCn, ENT_QUOTES, 'UTF-8') ?> · 福俭堂国医馆</div>
    </div>
  </div>
  <div class="dt"><?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?> 星期<?= $weekCn ?></div>
</div>

<div class="wrap">
  <div class="pane on" id="p-work">
    <div class="card">
      <h3>📌 今天的活</h3>
      <?php if (!$todo): ?>
        <div class="empty">这个角色没有待办统计</div>
      <?php else: ?>
        <?php
        /* 只把"有数"的项铺开；全是 0 的项收进折叠区。
         * 为什么改：管理员有 10 项待办，全 0 时 10 张大卡把"常用功能"推到屏外，
         * 手机上第一屏看到的全是 0，等于没信息。有数才铺开，0 值仍可展开核对（不藏信息）。 */
        $hot = array_values(array_filter($todo, fn($t) => (int)$t['cnt'] > 0));
        $zero = array_values(array_filter($todo, fn($t) => (int)$t['cnt'] <= 0));
        ?>
        <?php if ($hot): ?>
          <div class="todo">
            <?php foreach ($hot as $t): ?>
              <a class="titem hot" href="<?= htmlspecialchars($t['link'], ENT_QUOTES, 'UTF-8') ?>">
                <div>
                  <div class="lb"><?= htmlspecialchars($t['label'], ENT_QUOTES, 'UTF-8') ?></div>
                  <div class="sb"><?= htmlspecialchars($t['sub'], ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <div style="text-align:right">
                  <b><?= (int)$t['cnt'] ?></b>
                  <?php if (!empty($t['amount'])): ?><div class="amt">¥<?= number_format((float)$t['amount'], 2) ?></div><?php endif; ?>
                </div>
              </a>
            <?php endforeach; ?>
          </div>
        <?php else: ?>
          <div class="empty">今天暂时没有要处理的</div>
        <?php endif; ?>
        <?php if ($zero): ?>
          <details class="zeroBox">
            <summary>暂无待办的项目（<?= count($zero) ?>）</summary>
            <?php foreach ($zero as $t): ?>
              <a class="zitem" href="<?= htmlspecialchars($t['link'], ENT_QUOTES, 'UTF-8') ?>">
                <span><?= htmlspecialchars($t['label'], ENT_QUOTES, 'UTF-8') ?></span><b>0</b>
              </a>
            <?php endforeach; ?>
          </details>
        <?php endif; ?>
      <?php endif; ?>
    </div>

    <div class="card">
      <h3>⚡ 常用功能</h3>
      <?php if (!$mods): ?>
        <div class="empty">没有可用模块</div>
      <?php else: ?>
        <div class="grid">
          <?php foreach ($mods as $m): ?>
            <a class="mod" href="<?= htmlspecialchars($m['link'], ENT_QUOTES, 'UTF-8') ?>">
              <span class="ic"><?= $m['icon'] ?></span><span><?= htmlspecialchars($m['label'], ENT_QUOTES, 'UTF-8') ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="pane mine" id="p-mine">
    <div class="card">
      <h3>👤 我的</h3>
      <div class="mrow"><span>账号</span><b><?= htmlspecialchars($uname, ENT_QUOTES, 'UTF-8') ?></b></div>
      <div class="mrow"><span>角色</span><b><?= htmlspecialchars($roleCn, ENT_QUOTES, 'UTF-8') ?></b></div>
      <div class="mrow"><span>机构</span><b>福俭堂国医馆</b></div>
      <div class="mrow"><span>今天</span><b><?= htmlspecialchars($today, ENT_QUOTES, 'UTF-8') ?></b></div>
      <a class="btnline" href="index.php">🖥 切到桌面版</a>
      <a class="btnline danger" href="logout.php">退出登录</a>
    </div>
  </div>
</div>

<div class="bar">
  <a href="javascript:void(0)" class="on" onclick="go('work',this)"><span class="bi">🏠</span>工作台</a>
  <a href="javascript:void(0)" onclick="go('mine',this)"><span class="bi">👤</span>我的</a>
</div>

<script>
/* 深链 ?tab=mine：便于直接打开"我的"（也方便分享/收藏到手机桌面） */
(function initTab(){
  const t = new URLSearchParams(location.search).get('tab');
  if (t === 'mine') {
    document.getElementById('p-work').classList.remove('on');
    document.getElementById('p-mine').classList.add('on');
    document.querySelectorAll('.bar a')[0].classList.remove('on');
    document.querySelectorAll('.bar a')[1].classList.add('on');
  }
})();
function go(name, el) {
  document.querySelectorAll('.pane').forEach(p => p.classList.toggle('on', p.id === 'p-' + name));
  document.querySelectorAll('.bar a').forEach(a => a.classList.remove('on'));
  el.classList.add('on');
  window.scrollTo(0, 0);
}
</script>
</body>
</html>
