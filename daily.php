<?php
/* 有医帮 - 经营日报
 * 页面三块：日报留档（可回看/补发）、生成与推送、定时配置。
 * 口径：所有数字来自 lib/report.php（与业绩报表同一份实现），页面不重算金额。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/dailyreport.php';
need_login();
if (!can('daily_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canPush = can('daily_push');
$pdo = db();
$NAV_CURRENT = 'daily.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>经营日报 - 有医帮</title>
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
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:20px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable td.num{text-align:right;font-variant-numeric:tabular-nums}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .ops button,.utable td button{white-space:nowrap}
.pill{display:inline-block;border-radius:3px;padding:2px 8px;font-size:12px}
.pill.ok{background:#e8f5ec;color:#1f6f43}
.pill.failed{background:#fdecea;color:#c0392b}
.pill.pending{background:#eef1f5;color:#66707a}
.code{font-family:ui-monospace,Menlo,monospace;font-size:12px;background:#f7f9fb;border-radius:4px;padding:2px 6px;word-break:break-all}
.msg{position:fixed;top:14px;left:50%;transform:translateX(-50%);padding:8px 16px;border-radius:6px;font-size:13px;opacity:0;pointer-events:none;transition:.2s;z-index:200}
.msg.ok{background:#1f6f43;color:#fff;opacity:1}
.msg.err{background:#c0392b;color:#fff;opacity:1}
.empty{color:#99a1ad;font-size:13px;padding:10px 0}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.35);display:none;align-items:center;justify-content:center;z-index:100}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px;width:620px;max-width:92vw;max-height:88vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;align-items:center;margin-bottom:8px}
.modal .row label{min-width:80px;font-size:13px;color:#66707a}
.modal .row input,.modal .row select{flex:1;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
.modal .hint{font-size:12px;color:#8a939b;margin:0 0 8px}
/* 日报正文：等宽字体 + 保留换行，管理层要能一眼看清每一行 */
.pre{white-space:pre-wrap;font-family:ui-monospace,Menlo,monospace;font-size:12.5px;line-height:1.7;background:#f7f9fb;border-radius:6px;padding:10px 12px;border:1px solid #eef1f5}
.cfg{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;align-items:end}
.cfg label{display:block;font-size:12px;color:#66707a;margin-bottom:4px}
.cfg input{width:100%;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<div class="wrap">
  <div class="hd">
    <h2>📮 经营日报</h2>
    <span class="sub">每日经营结果留档 + 定时推送到第三方（事件 report.daily）</span>
    <span class="sp"></span>
    <?php if ($canPush): ?>
      <button class="btn ghost" onclick="buildDay()">生成昨日日报</button>
      <button class="btn" onclick="pushDay()">立即推送</button>
    <?php endif; ?>
  </div>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card">
    <h3>日报留档<span class="sp"></span><span class="dim" style="font-size:12px">同日重生成覆盖同一份，不堆重复</span></h3>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>定时推送<span class="sp"></span><span class="dim" style="font-size:12px">cron 每 10 分钟探一次，到点且未推才动作</span></h3>
    <div class="cfg">
      <div><label>开启推送</label><select id="cOn"><option value="0">关闭</option><option value="1">开启</option></select></div>
      <div><label>推送时间（每天）</label><input id="cTime" placeholder="08:30"></div>
      <div><label>接收说明（备注）</label><input id="cNote" placeholder="如：店长群 / 老板微信"></div>
      <?php if ($canPush): ?><div><button class="btn" onclick="saveCfg()">保存配置</button></div><?php endif; ?>
    </div>
    <div class="dim" style="font-size:12px;margin-top:10px">
      推送走「对接」页的订阅：事件选 <span class="code">report.daily</span>（或全部事件）的启用订阅才会收到日报正文。
    </div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>
<div class="msg" id="msg"></div>

<script>
const CAN_PUSH = <?= $canPush ? 'true' : 'false' ?>;
const ESC = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = v => '¥' + Number(v || 0).toFixed(2);
let ROWS = [], CFG = {}, STATS = {};
function msg(t, ok) { const m = document.getElementById('msg'); m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err'); setTimeout(() => { m.className = 'msg'; }, 4500); }
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}

async function boot() {
  try {
    const j = await api('daily_list');
    ROWS = j.rows || []; CFG = j.settings || {};
    document.getElementById('cOn').value = String(CFG.on || 0);
    document.getElementById('cTime').value = CFG.time || '08:30';
    document.getElementById('cNote').value = CFG.note || '';
    const st = await api('daily_stats');
    STATS = st.stats || {};
    const due = st.due || {};
    document.getElementById('kpis').innerHTML = [
      ['日报留档', STATS.cnt || 0], ['已推送', STATS.pushed || 0],
      ['最近日期', STATS.last_date || '—'], ['推送时间', CFG.on ? CFG.time : '已关闭'],
      ['定时状态', due.due ? '待推（' + due.date + '）' : '空闲', due.due ? 'hot' : ''],
    ].map(([t, v, cls]) => '<div class="kpi ' + (cls || '') + '"><b>' + ESC(v) + '</b><span>' + ESC(t) + '</span></div>').join('');
    renderList();
  } catch (e) { msg(e.message, false); }
}

function renderList() {
  const box = document.getElementById('listBox');
  if (!ROWS.length) { box.innerHTML = '<div class="empty">还没有日报（点「生成昨日日报」开始留档）</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>日期</th><th>接诊</th><th>收入</th><th>净收入</th><th>新增</th><th>推送</th><th>生成</th><th>操作</th></tr></thead><tbody>'
    + ROWS.map(r => '<tr><td>' + ESC(r.date) + '</td>'
      + '<td class="num">' + (r.visits || 0) + '</td>'
      + '<td class="num">' + money(r.revenue) + '</td>'
      + '<td class="num">' + money(r.net_revenue) + '</td>'
      + '<td class="num">' + (r.new_patients || 0) + '</td>'
      + '<td>' + (r.pushed_at ? '<span class="pill ' + (r.push_ok ? 'ok' : 'failed') + '">' + (r.push_ok ? '已推送' : '推送失败') + '</span><div class="dim">' + ESC(r.push_msg || '') + '</div>' : '<span class="pill pending">未推送</span>') + '</td>'
      + '<td class="dim">' + ESC(r.created_at || '') + '<div>' + ESC(r.uname || '') + '</div></td>'
      + '<td><div class="ops"><button class="btn ghost sm" data-act="view" data-date="' + ESC(r.date) + '">查看</button>'
      + (CAN_PUSH ? '<button class="btn ghost sm" data-act="push" data-date="' + ESC(r.date) + '">重发</button>' : '') + '</div></td></tr>').join('')
    + '</tbody></table>';
}

async function viewDay(date) {
  const j = await api('daily_get&date=' + encodeURIComponent(date));
  const r = j.row, d = r.data || {}, m = d.metrics || {}, t = d.todo || {};
  document.getElementById('dlgBody').innerHTML = '<h4>经营日报 · ' + ESC(date) + '</h4>'
    + '<p class="hint">留档时间 ' + ESC(r.created_at) + '，生成人 ' + ESC(r.uname || '—')
    + (r.pushed_at ? '；最近推送 ' + ESC(r.pushed_at) + '（' + ESC(r.push_msg || '') + '）' : '；尚未推送') + '</p>'
    + '<div class="pre">' + ESC(r.text) + '</div>'
    + '<div class="dim" style="font-size:12px;margin-top:8px">待办：待收费单 ' + (t.pend_charge || 0) + ' 张 / 待随访 ' + (t.pend_followup || 0) + ' 人 / 回调失败 ' + (t.fail_hook || 0) + ' 条；'
    + '人均 ' + money(m.avg_fee) + '，复诊率 ' + (m.revisit_rate || 0) + '%</div>'
    + '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px"><button class="btn sm" onclick="closeDlg()">关闭</button></div>';
  document.getElementById('dlg').className = 'modal show';
}

async function buildDay(date) {
  try {
    const j = await api('daily_build', { date: date || '' });
    await boot(); msg('已生成 ' + j.row.date + '（接诊 ' + (j.data.metrics.visits || 0) + ' 人次）', true);
    return j;
  } catch (e) { msg(e.message, false); throw e; }
}

async function pushDay(date) {
  try {
    const j = await api('daily_push', { date: date || '' });
    await boot(); msg(j.ok ? ('已推送：' + j.msg) : ('未成功：' + j.msg), j.ok);
  } catch (e) { msg(e.message, false); }
}

async function saveCfg() {
  try {
    await api('daily_setting_save', {
      on: document.getElementById('cOn').value,
      time: document.getElementById('cTime').value,
      note: document.getElementById('cNote').value,
    });
    await boot(); msg('配置已保存', true);
  } catch (e) { msg(e.message, false); }
}

function closeDlg() { document.getElementById('dlg').className = 'modal'; }

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  try {
    const act = b.dataset.act;
    if (act === 'view') await viewDay(b.dataset.date);
    else if (act === 'push') await pushDay(b.dataset.date);
  } catch (e) { msg(e.message, false); }
});
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });

/* 深链 ?date=YYYY-MM-DD 直接开详情（验收用深链而不是延时打开，避免截图抓不到弹层） */
boot().then(() => {
  const qp = new URLSearchParams(location.search);
  if (qp.get('date')) viewDay(qp.get('date')).catch(() => {});
});
</script>
</body>
</html>
