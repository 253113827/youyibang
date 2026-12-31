<?php
/* 微诊所微信端（患者自助门户，公开无需诊所登录）
 * 与 patient_query.php 的差别：这里"绑定一次就不用再填三要素"——
 * 诊所给患者一条带 token 的链接（wx_tokens，只存哈希），患者点一次即长期可用；
 * 没有链接的人也能就地用三要素绑定（wx_login 当场发 token）。
 * 页面本身纯静态，数据走 api.php 的 wx_login / wx_my（两个都在公开白名单内）。 */
header('Content-Type: text/html; charset=utf-8');
require_once __DIR__ . '/lib/labels.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="format-detection" content="telephone=no">
<title>我的就诊记录 - 福俭堂国医馆</title>
<!-- 设计令牌：全站唯一颜色来源 -->
<link rel="stylesheet" href="assets/design-tokens.css">
<style>
:root { --primary:#00b578; --bg:#f5f6f7; --card:#fff; --line:#eee; --txt:#26303a; --sub:#99a1ad; --warn:#e5484d; }
* { box-sizing:border-box; margin:0; padding:0; -webkit-tap-highlight-color:transparent; }
body { font:15px/1.6 -apple-system,BlinkMacSystemFont,"PingFang SC","Helvetica Neue",sans-serif; background:var(--bg); color:var(--txt); min-height:100vh; }
.wrap { max-width:480px; margin:0 auto; padding:14px 14px 40px; }
header { text-align:center; padding:18px 0 12px; }
header .logo { display:inline-block; background:var(--primary); color:#fff; font-weight:800; padding:8px 18px; border-radius:10px; font-size:18px; letter-spacing:2px; }
header p { color:var(--sub); font-size:12px; margin-top:8px; }
.card { background:var(--card); border-radius:12px; padding:16px; box-shadow:0 1px 4px rgba(0,0,0,.05); margin-bottom:12px; }
.card h2 { font-size:15px; margin-bottom:10px; color:var(--primary); }
label { display:block; font-size:13px; color:#555; margin:10px 0 4px; }
input { width:100%; padding:11px 12px; border:1px solid #ddd; border-radius:8px; font:inherit; font-size:16px; }
input:focus { outline:none; border-color:var(--primary); }
button { width:100%; margin-top:14px; padding:12px; border:0; border-radius:8px; background:var(--primary); color:#fff; font-size:16px; font-weight:600; cursor:pointer; }
button:disabled { opacity:.6; }
button.ghost { background:#fff; color:var(--sub); border:1px solid #e3e6e9; font-weight:400; font-size:13px; padding:9px; margin-top:8px; }
.err { color:var(--warn); font-size:13px; margin-top:10px; display:none; }
.note { font-size:12px; color:var(--sub); line-height:1.7; margin-top:10px; }
.who { display:flex; align-items:center; gap:12px; }
.who .av { width:52px; height:52px; border-radius:50%; background:#e6f7f0; color:var(--primary); display:flex; align-items:center; justify-content:center; font-size:20px; font-weight:700; flex:none; }
.who .nm { font-size:17px; font-weight:600; }
.who .meta { font-size:12px; color:var(--sub); margin-top:3px; }
.kpi { display:grid; grid-template-columns:repeat(3,1fr); gap:8px; margin-top:12px; }
.kpi div { background:#f7f9fa; border-radius:8px; padding:9px; text-align:center; }
.kpi b { display:block; font-size:16px; color:var(--primary); }
.kpi span { font-size:11px; color:var(--sub); }
.tabs { display:flex; gap:6px; margin-bottom:12px; overflow-x:auto; }
.tabs a { flex:none; padding:8px 14px; border-radius:20px; background:#fff; color:var(--sub); font-size:13px; text-decoration:none; border:1px solid var(--line); }
.tabs a.on { background:var(--primary); color:#fff; border-color:var(--primary); }
.visit { border-bottom:1px solid var(--line); padding:12px 0; }
.visit:last-child { border-bottom:0; }
.visit .vt { display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; }
.visit .vt b { font-size:14px; }
.visit .vt .st { font-size:11px; color:var(--primary); background:#e6f7f0; padding:2px 8px; border-radius:10px; }
.visit .vt .st.done { color:var(--sub); background:#f0f1f2; }
.visit dl { font-size:13px; line-height:1.8; }
.visit dt { color:var(--sub); font-size:12px; margin-top:6px; }
.visit dd { white-space:pre-wrap; word-break:break-word; }
.visit .rx { margin-top:8px; border-top:1px dashed var(--line); padding-top:6px; font-size:13px; }
.visit .rx b { color:#8a6d1a; font-size:12px; }
.msg { border-left:3px solid var(--primary); padding:8px 10px; background:#fafcfb; border-radius:6px; margin-bottom:8px; font-size:13px; }
.msg .mt { font-size:11px; color:var(--sub); margin-bottom:4px; }
.appt { padding:10px 0; border-bottom:1px solid var(--line); font-size:13px; }
.appt:last-child { border-bottom:0; }
.empty { text-align:center; color:var(--sub); font-size:13px; padding:18px 0; }
.hint { text-align:center; color:var(--sub); font-size:12px; margin-top:18px; line-height:1.7; }
.wxtip { display:none; background:#fff9e6; border:1px solid #ffe58f; color:#8a6d1a; font-size:12px; padding:8px 10px; border-radius:8px; margin-bottom:12px; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<div class="wrap">
  <header>
    <div class="logo">福俭堂国医馆</div>
    <p>我的就诊记录 · 处方 · 诊所消息</p>
  </header>

  <div class="wxtip" id="wxtip">在微信里打开本页，可保存到「收藏」或发给家人，下次直接点开就能看。</div>

  <!-- 绑定卡：没有可用凭证时显示 -->
  <div class="card" id="bindCard">
    <h2>🔗 绑定我的就诊记录</h2>
    <div class="note" id="bindIntro">绑定一次，以后打开这个链接就能直接看自己的记录，不用再反复填姓名、电话、身份证。</div>
    <label>姓名 *</label>
    <input id="b_name" placeholder="就诊时登记的姓名" autocomplete="name">
    <label>电话 *</label>
    <input id="b_phone" inputmode="tel" placeholder="就诊时登记的电话" autocomplete="tel">
    <label>身份证号 *</label>
    <input id="b_idc" placeholder="就诊时登记的身份证号" autocomplete="off">
    <button id="bbtn" onclick="doBind()">绑定并查看</button>
    <div class="err" id="berr"></div>
    <div class="note">信息只用于核对本人身份，不会展示给其他人。</div>
  </div>

  <!-- 我的：凭证校验通过后显示 -->
  <div id="myBox" style="display:none">
    <div class="card">
      <div class="who">
        <div class="av" id="av">患</div>
        <div>
          <div class="nm" id="nm">—</div>
          <div class="meta" id="meta">—</div>
        </div>
      </div>
      <div class="kpi">
        <div><b id="k1">0</b><span>就诊次数</span></div>
        <div><b id="k2">0</b><span>诊所消息</span></div>
        <div><b id="k3">0</b><span>我的预约</span></div>
      </div>
      <div class="note" id="tkInfo"></div>
      <button class="ghost" onclick="unbind()">这不是我 / 换个身份</button>
    </div>

    <div class="tabs" id="tabs">
      <a href="javascript:void(0)" class="on" data-t="visit" onclick="switchTab('visit',this)">就诊记录</a>
      <a href="javascript:void(0)" data-t="msg" onclick="switchTab('msg',this)">诊所消息</a>
      <a href="javascript:void(0)" data-t="appt" onclick="switchTab('appt',this)">我的预约</a>
    </div>

    <div class="card" id="paneVisit"><div class="empty">加载中…</div></div>
    <div class="card" id="paneMsg" style="display:none"></div>
    <div class="card" id="paneAppt" style="display:none"></div>
  </div>

  <p class="hint">仅显示本人记录 · 福俭堂国医馆 · youyibang.com<br>
    <a href="appointment.php" style="color:#00b578;text-decoration:none">📅 我要预约挂号</a>
  </p>
</div>

<script>
/* 患者端口径文案（内部「已诊」换成「已完成」）：单点在 lib/labels.php */
const VST = <?= labels_js(labels_visit_patient_map()) ?>;
const KEY = 'yyb_wx_token';
const $ = id => document.getElementById(id);
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])); }
function show(el, on) { el.style.display = on ? '' : 'none'; }

/* 微信内置浏览器（MicroMessenger）给一条收藏提示；不是微信就不打扰 */
if (/MicroMessenger/i.test(navigator.userAgent)) show($('wxtip'), true);

function getToken() {
  /* URL 里的 t 优先（诊所发的链接），随后落到 localStorage，避免地址栏被转发时带着凭证到处跑 */
  const q = new URLSearchParams(location.search);
  const t = q.get('t');
  if (t) {
    try { localStorage.setItem(KEY, t); } catch (e) { }
    q.delete('t');
    const clean = location.pathname + (q.toString() ? '?' + q.toString() : '');
    history.replaceState(null, '', clean);
    return t;
  }
  try { return localStorage.getItem(KEY) || ''; } catch (e) { return ''; }
}
function setToken(t) { try { localStorage.setItem(KEY, t); } catch (e) { } }
function clearToken() { try { localStorage.removeItem(KEY); } catch (e) { } }

async function api(data) {
  const body = new URLSearchParams(data);
  const r = await fetch('api.php', { method: 'POST', body });
  let j;
  try { j = await r.json(); } catch (e) { throw new Error('服务暂时不可用（' + r.status + '）'); }
  if (j.error) throw new Error(j.error);
  return j;
}

/* 三要素绑定：服务端验证通过当场发一条凭证，之后就不用再填 */
async function doBind() {
  const name = $('b_name').value.trim(), phone = $('b_phone').value.trim(), idc = $('b_idc').value.trim();
  const err = $('berr'); err.style.display = 'none';
  if (!name || !phone || !idc) { err.textContent = '请填写姓名、电话和身份证号'; err.style.display = 'block'; return; }
  $('bbtn').disabled = true; $('bbtn').textContent = '核对中…';
  try {
    const j = await api({ act: 'wx_login', name, phone, id_card: idc });
    setToken(j.token);
    await loadMy();
  } catch (e) {
    err.textContent = e.message; err.style.display = 'block';
  } finally {
    $('bbtn').disabled = false; $('bbtn').textContent = '绑定并查看';
  }
}

function unbind() {
  clearToken();
  show($('myBox'), false); show($('bindCard'), true);
  $('bindIntro').textContent = '已切换身份。填一次三要素即可重新绑定。';
}

async function loadMy() {
  const t = getToken();
  if (!t) { show($('bindCard'), true); show($('myBox'), false); return; }
  try {
    const j = await api({ act: 'wx_my', token: t });
    renderMy(j);
    show($('bindCard'), false); show($('myBox'), true);
    /* 深链 ?tab=msg|appt：诊所发消息时可以直接把患者送到消息页 */
    const tb = new URLSearchParams(location.search).get('tab');
    if (tb) {
      const el = document.querySelector('#tabs a[data-t="' + tb + '"]');
      if (el) switchTab(tb, el);
    }
  } catch (e) {
    /* 凭证失效（过期/撤销/无效）→ 回绑定表单，并把原因说清楚 */
    clearToken();
    show($('myBox'), false); show($('bindCard'), true);
    $('bindIntro').textContent = e.message + '。填一次三要素即可重新绑定。';
    $('bindIntro').style.color = '#e5484d';
  }
}

function renderMy(j) {
  const p = j.patient || {};
  $('av').textContent = (p.name || '患').slice(0, 1);
  $('nm').textContent = (p.name || '') + (p.gender ? ' · ' + p.gender : '') + (p.age != null ? ' · ' + p.age + ' 岁' + (p.age_estimated ? '（估）' : '') : '');
  $('meta').textContent = p.phone_masked + (p.member_level ? ' · ' + p.member_level : '') + (p.last_visit ? ' · 最近就诊 ' + p.last_visit : '');
  $('k1').textContent = p.visit_cnt || 0;
  $('k2').textContent = (j.messages || []).length;
  $('k3').textContent = (j.appointments || []).length;
  const tk = j.token || {};
  $('tkInfo').textContent = '本链接有效期至 ' + (tk.expires_at || '—') + (tk.label ? '（' + tk.label + '）' : '') + '；过期后可向诊所索取新链接。';

  /* 就诊记录 */
  const vs = j.visits || [];
  if (!vs.length) $('paneVisit').innerHTML = '<div class="empty">暂无就诊记录</div>';
  else $('paneVisit').innerHTML = vs.map(v => {
    const st = v.status === 'done' ? '<span class="st done">' + esc(VST.done) + '</span>' : '<span class="st">' + esc(VST[v.status] || v.status) + '</span>';
    let dl = '';
    if (v.diagnosis) dl += '<dt>诊断</dt><dd>' + esc(v.diagnosis) + '</dd>';
    if (v.chief_complaint) dl += '<dt>主诉</dt><dd>' + esc(v.chief_complaint) + '</dd>';
    if (v.present_illness) dl += '<dt>现病史</dt><dd>' + esc(v.present_illness) + '</dd>';
    if (v.physical_exam) dl += '<dt>体格检查</dt><dd>' + esc(v.physical_exam) + '</dd>';
    if (v.notes) dl += '<dt>医嘱</dt><dd>' + esc(v.notes) + '</dd>';
    let rx = '';
    (v.prescriptions || []).forEach(r => {
      rx += '<div class="rx"><b>' + esc(r.label) + '</b><div>' + r.items.map(esc).join('；') + '</div></div>';
    });
    let ph = '';
    if ((v.photos || []).length) {
      ph = '<div class="rx"><b>影像资料</b><div>' + v.photos.map(x =>
        '<div style="margin:4px 0"><a href="' + esc(x.path) + '" target="_blank" style="color:#00b578">查看图片</a>' + (x.ai ? '<div style="color:#99a1ad;font-size:12px">' + esc(x.ai) + '</div>' : '') + '</div>').join('') + '</div></div>';
    }
    return '<div class="visit"><div class="vt"><b>' + esc(v.date) + '</b>' + st + '</div><dl>' + dl + '</dl>' + rx + ph + '</div>';
  }).join('');

  /* 诊所消息 */
  const ms = j.messages || [];
  $('paneMsg').innerHTML = ms.length
    ? ms.map(m => '<div class="msg"><div class="mt">' + esc(m.sent_at) + (m.read ? ' · 已读' : ' · 未读') + '</div>' + esc(m.content) + '</div>').join('')
    : '<div class="empty">暂无诊所消息</div>';

  /* 我的预约 */
  const ap = j.appointments || [];
  $('paneAppt').innerHTML = ap.length
    ? ap.map(a => {
      const cn = { booked: '已预约', called: '已叫号', in_visit: '就诊中', finished: '已完成', noshow: '过号' }[a.status] || a.status;
      return '<div class="appt"><b>' + esc(a.visit_date) + ' ' + esc(a.time_period || '') + ' ' + esc(a.time_slot || '') + '</b> · ' + esc(cn)
        + (a.queue_no ? ' · 号 ' + esc(a.queue_no) : '') + (a.doctor ? '<div style="color:#99a1ad;font-size:12px">' + esc(a.doctor) + (a.dept ? ' · ' + esc(a.dept) : '') + '</div>' : '') + '</div>';
    }).join('')
    : '<div class="empty">暂无预约</div>';
}

function switchTab(name, el) {
  ['Visit', 'Msg', 'Appt'].forEach(x => show($('pane' + x), x.toLowerCase() === name));
  document.querySelectorAll('#tabs a').forEach(a => a.classList.remove('on'));
  el.classList.add('on');
}

loadMy();
</script>
</body>
</html>
