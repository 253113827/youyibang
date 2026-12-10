<?php
/* 有医帮 - 叫号屏显（阶段二第 3 项）
 * 挂在诊室外电视/平板上：只显示号位、脱敏姓名、时段与状态，不含任何病情信息。
 * 数据源 api.php?act=appt_queue_board（公开接口，姓名已脱敏）；页面本身无需登录。
 * 播报：浏览器需一次用户交互才允许发声，故提供「开启播报」按钮；开启后当叫号变化时自动念号。 */
$REFRESH = 8; /* 轮询秒数：屏显不需要更快，避免空转 */
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>叫号屏显 - 有医帮</title>
<style>
* { box-sizing:border-box; margin:0; padding:0; }
body { background:#0d1b2a; color:#e8eef5; font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif; min-height:100vh; }
.top { display:flex; align-items:center; gap:14px; padding:14px 26px; background:#12263a; border-bottom:1px solid #1d3a56; }
.top .logo { width:34px; height:34px; border-radius:8px; background:#00b578; color:#fff; font-weight:700; display:flex; align-items:center; justify-content:center; font-size:18px; }
.top h1 { font-size:19px; font-weight:600; letter-spacing:1px; }
.top .sub { font-size:12px; color:#8fa6bd; margin-left:6px; }
.top .right { margin-left:auto; display:flex; align-items:center; gap:14px; }
.top .clock { font-size:15px; font-variant-numeric:tabular-nums; color:#b9cde0; }
.btnsp { background:#1d3a56; color:#cfe2f3; border:1px solid #2a5480; border-radius:6px; padding:6px 12px; font-size:12px; cursor:pointer; }
.btnsp.on { background:#00b578; color:#fff; border-color:#00b578; }
.wrap { display:grid; grid-template-columns:1.15fr .85fr; gap:18px; padding:18px 26px 26px; }
.card { background:#12263a; border:1px solid #1d3a56; border-radius:12px; padding:18px; }
.card h2 { font-size:13px; font-weight:600; color:#8fa6bd; letter-spacing:2px; margin-bottom:12px; }
.now { text-align:center; padding:10px 0 4px; }
.now .lab { font-size:13px; color:#8fa6bd; letter-spacing:3px; }
.now .num { font-size:132px; font-weight:800; line-height:1.02; color:#fff; font-variant-numeric:tabular-nums; letter-spacing:2px; }
.now .num.idle { font-size:52px; color:#4b6b8a; }
.now .who { font-size:34px; font-weight:600; margin-top:6px; color:#e8eef5; }
.now .st { display:inline-block; margin-top:10px; font-size:14px; padding:4px 14px; border-radius:14px; background:#1d3a56; color:#b9cde0; }
.now .st.called { background:#7a1f1f; color:#ffd9d9; }
.now .st.in_visit { background:#144a7a; color:#d6e9ff; }
.nextbox { margin-top:14px; border-top:1px dashed #234a6e; padding-top:12px; display:flex; align-items:center; gap:12px; }
.nextbox .k { font-size:12px; color:#8fa6bd; letter-spacing:2px; }
.nextbox .v { font-size:30px; font-weight:700; color:#ffd166; font-variant-numeric:tabular-nums; }
.nextbox .n { font-size:18px; color:#cfe2f3; }
.queue { display:flex; flex-direction:column; gap:8px; max-height:62vh; overflow:auto; }
.qrow { display:flex; align-items:center; gap:12px; background:#0f2136; border:1px solid #1d3a56; border-radius:8px; padding:9px 12px; }
.qrow .no { font-size:26px; font-weight:700; color:#fff; font-variant-numeric:tabular-nums; min-width:62px; }
.qrow .nm { font-size:16px; color:#cfe2f3; }
.qrow .tp { font-size:12px; color:#8fa6bd; margin-left:auto; }
.qrow .badge { font-size:11px; padding:2px 8px; border-radius:10px; background:#1d3a56; color:#b9cde0; }
.qrow.called { border-color:#7a1f1f; background:#2a1414; }
.qrow.in_visit { border-color:#144a7a; background:#0e2038; }
.qrow.noshow { opacity:.55; }
.qrow .badge.urg { background:#7a5c1f; color:#ffe9b0; }
.stats { display:grid; grid-template-columns:repeat(4,1fr); gap:10px; margin-top:14px; }
.stat { background:#0f2136; border:1px solid #1d3a56; border-radius:8px; padding:10px; text-align:center; }
.stat b { display:block; font-size:26px; color:#fff; font-variant-numeric:tabular-nums; }
.stat span { font-size:11px; color:#8fa6bd; }
.foot { padding:0 26px 18px; font-size:11px; color:#4b6b8a; display:flex; gap:16px; }
.foot .live { color:#00b578; }
.tip { font-size:12px; color:#8fa6bd; padding:2px 0 0; }
@media (max-width:1100px) { .wrap { grid-template-columns:1fr; } .now .num { font-size:96px; } }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<div class="top">
  <div class="logo">医</div>
  <h1>叫号屏显</h1>
  <span class="sub">请留意屏幕号位，听到播报后到诊室就诊</span>
  <div class="right">
    <span class="clock" id="clock">--:--:--</span>
    <button class="btnsp" id="btnSpeak" onclick="toggleSpeak()">开启播报</button>
  </div>
</div>
<div class="wrap">
  <div class="card">
    <h2>当前叫号</h2>
    <div class="now" id="nowBox"><div class="lab">暂无叫号</div><div class="num idle">—</div></div>
    <div class="nextbox" id="nextBox" style="display:none"></div>
    <div class="stats" id="stats"></div>
    <p class="tip">过号后请到前台重新排队；本屏仅显示号位与姓名，不含病情信息。</p>
  </div>
  <div class="card">
    <h2>候诊队列</h2>
    <div class="queue" id="queue"><div class="tip">加载中…</div></div>
  </div>
</div>
<div class="foot">
  <span class="live" id="live">● 实时</span>
  <span id="upd">—</span>
  <span>数据每 <?= (int)$REFRESH ?> 秒刷新</span>
</div>
<script>
var A = 'api.php?act=';
var REFRESH = <?= (int)$REFRESH ?>;
var ST_CN = { pending:'候诊', called:'叫号中', in_visit:'就诊中', noshow:'过号', done:'已完成' };
var lastNow = '';
var speakEnabled = false;

function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];}); }
function clock(){
  var d = new Date();
  var p = n => String(n).padStart(2,'0');
  document.getElementById('clock').textContent = p(d.getHours())+':'+p(d.getMinutes())+':'+p(d.getSeconds());
}

/* 播报：只在「当前叫号」发生变化时念一次，避免每次轮询重复念同一号 */
function toggleSpeak(){
  speakEnabled = !speakEnabled;
  var b = document.getElementById('btnSpeak');
  b.textContent = speakEnabled ? '播报已开' : '开启播报';
  b.className = 'btnsp' + (speakEnabled ? ' on' : '');
  if (speakEnabled) speak('播报已开启');
}
function speak(t){
  if (!speakEnabled || !t) return;
  if (!('speechSynthesis' in window)) return;
  try {
    window.speechSynthesis.cancel();
    var u = new SpeechSynthesisUtterance(t);
    u.lang = 'zh-CN'; u.rate = 0.95;
    var vs = window.speechSynthesis.getVoices() || [];
    var zh = vs.filter(function(v){ return /zh|Chinese|中文/i.test(v.lang + v.name); });
    if (zh.length) u.voice = zh[0];
    window.speechSynthesis.speak(u);
  } catch (e) {}
}

function render(j){
  var now = j.now, nx = j.next;
  var nb = document.getElementById('nowBox');
  if (now) {
    var st = now.status === 'in_visit' ? '就诊中' : '请到诊室';
    nb.innerHTML = '<div class="lab">当前叫号</div><div class="num">' + esc(now.queue_no) + '</div>' +
      '<div class="who">' + esc(now.name) + '</div>' +
      '<span class="st ' + esc(now.status) + '">' + esc(st) + '</span>';
    var key = now.queue_no + '|' + now.name + '|' + now.status;
    if (key !== lastNow) {
      lastNow = key;
      /* 姓名已脱敏（张●●），播报念脱敏名会让患者听不出，故念「X 号」+ 脱敏姓名 */
      speak('请 ' + now.queue_no + ' 号 ' + now.name + ' 到诊室就诊');
    }
  } else {
    nb.innerHTML = '<div class="lab">当前叫号</div><div class="num idle">—</div><div class="tip">暂无叫号，请稍候</div>';
    lastNow = '';
  }
  var nxb = document.getElementById('nextBox');
  if (nx) {
    nxb.style.display = 'flex';
    nxb.innerHTML = '<span class="k">下一位</span><span class="v">' + esc(nx.queue_no) + '</span><span class="n">' + esc(nx.name) + '</span>';
  } else { nxb.style.display = 'none'; }

  var s = j.stats || {};
  document.getElementById('stats').innerHTML =
    '<div class="stat"><b>' + (s.waiting||0) + '</b><span>候诊</span></div>' +
    '<div class="stat"><b>' + (s.called||0) + '</b><span>叫号中</span></div>' +
    '<div class="stat"><b>' + (s.in_visit||0) + '</b><span>就诊中</span></div>' +
    '<div class="stat"><b>' + (s.done||0) + '</b><span>已完成</span></div>';

  var q = j.queue || [];
  document.getElementById('queue').innerHTML = q.length ? q.map(function(r){
    var cls = r.status === 'called' ? ' called' : (r.status === 'in_visit' ? ' in_visit' : (r.status === 'noshow' ? ' noshow' : ''));
    var badge = r.priority ? '<span class="badge urg">加急</span>' : '';
    return '<div class="qrow' + cls + '"><span class="no">' + esc(r.queue_no) + '</span>' +
      '<span class="nm">' + esc(r.name) + '</span>' + badge +
      '<span class="tp">' + esc(r.time_period) + ' · ' + esc(ST_CN[r.status] || r.status) + '</span></div>';
  }).join('') : '<div class="tip">今日队列为空</div>';

  document.getElementById('upd').textContent = '更新于 ' + (j.updated_at || '');
}

function load(){
  fetch(A + 'appt_queue_board', { cache:'no-store' })
    .then(function(r){ return r.json(); })
    .then(function(j){ if (j && j.ok) render(j); })
    .catch(function(){ document.getElementById('live').textContent = '● 连接中断，重试中'; });
}
setInterval(clock, 1000); clock();
load();
setInterval(load, REFRESH * 1000);
/* 语音列表在部分浏览器异步加载，加载后不主动念，等下一次叫号变化 */
if ('speechSynthesis' in window) { window.speechSynthesis.onvoiceschanged = function(){}; }
</script>
</body>
</html>
