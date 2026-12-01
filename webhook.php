<?php
/* 有医帮 - 业务事件回调与开放 API
 * 页面三块：订阅方（webhook）、投递留痕（失败可重试）、开放 API 密钥（只存哈希）。
 * 口径：回调是旁路，投递失败不影响业务；密钥明文只在创建时返回一次。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/webhook.php';
need_login();
if (!can('webhook_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('webhook_edit');
$pdo = db();
$NAV_CURRENT = 'webhook.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>事件回调与开放 API - 有医帮</title>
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
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .ops button{white-space:nowrap}
/* 单按钮格（吊销/重试）不在 .ops 里，同样不许折行，否则「吊销」竖排成两行 */
.utable td button{white-space:nowrap}
.pill{display:inline-block;border-radius:3px;padding:2px 8px;font-size:12px}
.pill.ok{background:#e8f5ec;color:#1f6f43}
.pill.failed{background:#fdecea;color:#c0392b}
.pill.retry{background:#fff7e6;color:#a86b00}
.pill.pending{background:#eef1f5;color:#66707a}
.code{font-family:ui-monospace,Menlo,monospace;font-size:12px;background:#f7f9fb;border-radius:4px;padding:2px 6px;word-break:break-all}
.msg{position:fixed;top:14px;left:50%;transform:translateX(-50%);padding:8px 16px;border-radius:6px;font-size:13px;opacity:0;pointer-events:none;transition:.2s;z-index:200}
.msg.ok{background:#1f6f43;color:#fff;opacity:1}
.msg.err{background:#c0392b;color:#fff;opacity:1}
.empty{color:#99a1ad;font-size:13px;padding:10px 0}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.35);display:none;align-items:center;justify-content:center;z-index:100}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px;width:560px;max-width:92vw;max-height:88vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;align-items:center;margin-bottom:8px}
.modal .row label{min-width:80px;font-size:13px;color:#66707a}
.modal .row input,.modal .row select{flex:1;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
.modal .hint{font-size:12px;color:#8a939b;margin:0 0 8px}
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<div class="wrap">
  <div class="hd">
    <h2>🔗 事件回调与开放 API</h2>
    <span class="sub">业务结果推给第三方（webhook）；第三方用密钥只读拉数据（openapi.php）</span>
    <span class="sp"></span>
    <?php if ($canEdit): ?>
      <button class="btn ghost" onclick="openSub()">＋ 订阅回调</button>
      <button class="btn" onclick="openKey()">＋ 新建密钥</button>
    <?php endif; ?>
  </div>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card">
    <h3>事件订阅<span class="sp"></span><span class="dim" style="font-size:12px">签名头 X-YYB-Signature: sha256=HMAC(secret, body)</span></h3>
    <div id="subBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>投递留痕<span class="sp"></span>
      <?php if ($canEdit): ?><button class="btn ghost sm" onclick="drain()">重试待投递</button><?php endif; ?>
    </h3>
    <div id="logBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>开放 API 密钥<span class="sp"></span><span class="dim" style="font-size:12px">只存哈希：明文只在创建时显示一次</span></h3>
    <div id="keyBox"><div class="empty">加载中…</div></div>
    <div class="dim" style="font-size:12px;margin-top:8px">
      调用示例：<span class="code">curl -H "Authorization: Bearer yyb_xxxx_xxxx" "https://youyibang.com/openapi.php?r=patients.list&amp;limit=20"</span>
    </div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>
<div class="msg" id="msg"></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const ESC = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
let EVENTS = {}, SUBS = [], KEYS = [], LOGS = [], STATS = {}, SCOPES = ['patients','visits','drugs','stock','charges','stats'];
function msg(t, ok) { const m = document.getElementById('msg'); m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err'); setTimeout(() => { m.className = 'msg'; }, 4500); }
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
const statPill = s => '<span class="pill ' + ESC(s) + '">' + ({ok:'已投递',failed:'失败',retry:'待重试',pending:'待投递'}[s] || s) + '</span>';

async function boot() {
  try {
    const j = await api('webhook_stats');
    EVENTS = j.events || {}; SUBS = j.subs || []; KEYS = j.keys || []; LOGS = j.logs || []; STATS = j.stats || {};
    const s = STATS;
    document.getElementById('kpis').innerHTML = [
      ['订阅', s.active_sub || 0], ['投递总量', s.cnt || 0], ['成功', s.ok_cnt || 0],
      ['失败', s.fail_cnt || 0, 'hot'], ['待投递', s.pend_cnt || 0], ['有效密钥', s.key_cnt || 0],
    ].map(([t, v, cls]) => '<div class="kpi ' + (cls || '') + '"><b>' + ESC(v) + '</b><span>' + ESC(t) + '</span></div>').join('');
    renderSubs(); renderLogs(); renderKeys();
  } catch (e) { msg(e.message, false); }
}

function renderSubs() {
  const box = document.getElementById('subBox');
  if (!SUBS.length) { box.innerHTML = '<div class="empty">还没有订阅（新建后，业务事件会按订阅推送）</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>事件</th><th>回调地址</th><th>状态</th><th>投递</th><th>成功</th><th>说明</th><th>操作</th></tr></thead><tbody>'
    + SUBS.map(s => '<tr><td>' + ESC(EVENTS[s.event] || (s.event === '*' ? '全部事件' : s.event)) + '<div class="dim">' + ESC(s.event) + '</div></td>'
      + '<td><span class="code">' + ESC(s.url) + '</span></td>'
      + '<td>' + (s.active ? '<span class="pill ok">启用</span>' : '<span class="pill pending">停用</span>') + '</td>'
      + '<td>' + (s.sent_cnt || 0) + '</td><td>' + (s.ok_cnt || 0) + '</td><td class="dim">' + ESC(s.note || '—') + '</td>'
      + '<td><div class="ops">' + (CAN_EDIT
        ? '<button class="btn ghost sm" data-act="editsub" data-id="' + s.id + '">编辑</button><button class="btn ghost sm" data-act="delsub" data-id="' + s.id + '">删除</button>'
        : '') + '</div></td></tr>').join('') + '</tbody></table>';
}

function renderLogs() {
  const box = document.getElementById('logBox');
  if (!LOGS.length) { box.innerHTML = '<div class="empty">暂无投递记录</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>事件</th><th>状态</th><th>HTTP</th><th>次数</th><th>时间</th><th>下次重试</th><th>响应</th><th>操作</th></tr></thead><tbody>'
    + LOGS.map(d => '<tr><td>' + ESC(d.event) + '</td><td>' + statPill(d.status) + '</td><td>' + (d.http_code || '—') + '</td>'
      + '<td>' + (d.attempts || 0) + '</td><td class="dim">' + ESC(d.created_at) + '</td><td class="dim">' + ESC(d.next_retry_at || '—') + '</td>'
      + '<td class="dim" style="max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + ESC((d.resp || '').slice(0, 120)) + '</td>'
      + '<td>' + (CAN_EDIT && d.status !== 'ok' ? '<button class="btn ghost sm" data-act="retry" data-id="' + d.id + '">重试</button>' : '') + '</td></tr>').join('')
    + '</tbody></table>';
}

function renderKeys() {
  const box = document.getElementById('keyBox');
  if (!KEYS.length) { box.innerHTML = '<div class="empty">还没有密钥（新建后明文只显示一次，务必当场保存）</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>名称</th><th>前缀</th><th>范围</th><th>状态</th><th>调用</th><th>最近使用</th><th>操作</th></tr></thead><tbody>'
    + KEYS.map(k => '<tr><td>' + ESC(k.name) + '</td><td><span class="code">' + ESC(k.prefix) + '</span></td>'
      + '<td class="dim">' + ESC(k.scopes) + '</td>'
      + '<td>' + (k.active ? '<span class="pill ok">有效</span>' : '<span class="pill pending">已吊销</span>') + '</td>'
      + '<td>' + (k.call_cnt || 0) + '</td><td class="dim">' + ESC(k.last_used_at || '—') + '</td>'
      + '<td>' + (CAN_EDIT && k.active ? '<button class="btn ghost sm" data-act="revoke" data-id="' + k.id + '">吊销</button>' : '') + '</td></tr>').join('')
    + '</tbody></table>';
}

function openSub(pre) {
  pre = pre || {};
  const evOpts = '<option value="*"' + (pre.event === '*' ? ' selected' : '') + '>全部事件</option>'
    + Object.entries(EVENTS).map(([k, v]) => '<option value="' + ESC(k) + '"' + (pre.event === k ? ' selected' : '') + '>' + ESC(v) + '</option>').join('');
  document.getElementById('dlgBody').innerHTML = '<h4>' + (pre.id ? '编辑订阅' : '新建订阅') + '</h4>'
    + '<p class="hint">回调地址必须是 http(s)://；签名密钥用于对方验签，留空则自动生成。</p>'
    + '<div class="row"><label>事件</label><select id="fEvent">' + evOpts + '</select></div>'
    + '<div class="row"><label>地址</label><input id="fUrl" value="' + ESC(pre.url || '') + '" placeholder="https://example.com/hook"></div>'
    + '<div class="row"><label>密钥</label><input id="fSecret" value="' + ESC(pre.secret || '') + '" placeholder="留空自动生成"></div>'
    + '<div class="row"><label>说明</label><input id="fNote" value="' + ESC(pre.note || '') + '"></div>'
    + '<div class="row"><label>启用</label><select id="fActive"><option value="1"' + (pre.active !== 0 ? ' selected' : '') + '>启用</option><option value="0"' + (pre.active === 0 ? ' selected' : '') + '>停用</option></select></div>'
    + '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px"><input type="hidden" id="fId" value="' + (pre.id || 0) + '">'
    + '<button class="btn ghost sm" onclick="closeDlg()">取消</button><button class="btn sm" onclick="saveSub()">保存</button></div>';
  document.getElementById('dlg').className = 'modal show';
}

async function saveSub() {
  const g = id => document.getElementById(id).value;
  try {
    await api('webhook_sub_save', { id: g('fId'), event: g('fEvent'), url: g('fUrl'), secret: g('fSecret'), note: g('fNote'), active: g('fActive') });
    closeDlg(); await boot(); msg('订阅已保存', true);
  } catch (e) { msg(e.message, false); }
}

function openKey() {
  document.getElementById('dlgBody').innerHTML = '<h4>新建开放 API 密钥</h4>'
    + '<p class="hint">范围决定能拉哪些数据；明文密钥只显示一次。</p>'
    + '<div class="row"><label>名称</label><input id="kName" placeholder="如 ERP 对账"></div>'
    + '<div class="row"><label>范围</label><div style="flex:1;display:flex;gap:10px;flex-wrap:wrap">'
    + SCOPES.map(s => '<label style="min-width:auto"><input type="checkbox" value="' + s + '" class="ksc"' + (s === 'patients' ? ' checked' : '') + '> ' + s + '</label>').join('')
    + '</div></div>'
    + '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px"><button class="btn ghost sm" onclick="closeDlg()">取消</button>'
    + '<button class="btn sm" onclick="createKey()">创建</button></div>';
  document.getElementById('dlg').className = 'modal show';
}

async function createKey() {
  const name = document.getElementById('kName').value;
  const scopes = [...document.querySelectorAll('.ksc')].filter(c => c.checked).map(c => c.value);
  try {
    const j = await api('webhook_key_create', { name: name, scopes: scopes.join(',') });
    document.getElementById('dlgBody').innerHTML = '<h4>密钥已创建（只显示这一次）</h4>'
      + '<p class="hint">关掉后只能看到前缀，丢了只能吊销重建。</p>'
      + '<div class="row"><label>密钥</label><span class="code" style="flex:1">' + ESC(j.key.key) + '</span></div>'
      + '<div class="row"><label>范围</label><span class="dim">' + ESC(j.key.scopes.join(',')) + '</span></div>'
      + '<div style="display:flex;gap:8px;justify-content:flex-end;margin-top:10px"><button class="btn sm" onclick="closeDlg();boot()">我已保存</button></div>';
  } catch (e) { msg(e.message, false); }
}

async function drain() {
  try {
    const j = await api('webhook_drain');
    await boot(); msg('重试完成：成功 ' + j.ok + '，失败 ' + j.bad, j.bad === 0);
  } catch (e) { msg(e.message, false); }
}

function closeDlg() { document.getElementById('dlg').className = 'modal'; }

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  try {
    const act = b.dataset.act, id = b.dataset.id;
    if (act === 'editsub') openSub(SUBS.find(s => String(s.id) === String(id)) || {});
    else if (act === 'delsub') { if (!confirm('删除该订阅？已有投递记录会一并消失。')) return; await api('webhook_sub_delete', { id: id }); await boot(); msg('订阅已删除', true); }
    else if (act === 'retry') { const j = await api('webhook_deliver', { id: id }); await boot(); msg(j.ok ? '已投递成功' : ('投递失败：' + (j.msg || '')), j.ok); }
    else if (act === 'revoke') { await api('webhook_key_revoke', { id: id }); await boot(); msg('密钥已吊销', true); }
  } catch (e) { msg(e.message, false); }
});
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });
boot();
</script>
</body>
</html>
