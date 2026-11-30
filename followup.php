<?php
/* 客户自动分析与随访（客户维护工作台）
 * 定位：把「谁该维护」变成「今天该打哪个电话」。六层自动分层 → 生成随访任务 →
 *       记录触达结果 → 患者到诊自动闭环。分层口径全部在 lib/followup.php，
 *       页面不重复实现任何判定逻辑，只负责呈现与动作。
 * 权限：查看 followup_view；生成任务与记录触达 followup_edit。
 */
require __DIR__ . '/config.php';
require __DIR__ . '/lib/perm.php';
need_login();
if (!can('followup_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('followup_edit');
$meName = (string)($_SESSION['uname'] ?? '');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>客户维护与随访 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px;overflow-x:auto;-webkit-overflow-scrolling:touch}
.navbar .logo{font-weight:700;margin-right:14px;white-space:nowrap}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px;white-space:nowrap}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto;white-space:nowrap}
.wrap{max-width:1180px;margin:18px auto 40px;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sub{color:#66707a;font-size:12px}
.hd .sp{margin-left:auto}
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.btn.sm{padding:4px 10px;font-size:12px}
.btn:disabled{opacity:.45;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.warn b{color:#e5484d}
.layers{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:10px;margin-bottom:16px}
.layer{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05);border-left:4px solid #ccc}
.layer h4{margin:0 0 4px;font-size:14px;display:flex;align-items:center;gap:8px}
.layer h4 .n{font-size:20px;font-weight:700}
.layer .desc{font-size:12px;color:#66707a;line-height:1.5;min-height:32px}
.layer .acts{display:flex;gap:6px;margin-top:8px}
.layer .sample{font-size:12px;color:#8a939b;margin-top:6px;line-height:1.6}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters select,.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff;flex:0 0 auto}
.filters select{width:auto;min-width:120px;max-width:190px}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:top}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.st-pending{background:#fff7e6;color:#d48806}
.st-contacted{background:#e8f1fd;color:#1f6f43}
.st-booked{background:#eefaf4;color:#00a05a}
.st-arrived{background:#e6f9ef;color:#00b578}
.st-lost{background:#fdecec;color:#e5484d}
.st-closed{background:#f2f4f7;color:#66707a}
.od{color:#e5484d;font-weight:600}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:760px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal .box.narrow{width:460px}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;margin-bottom:9px;align-items:center;flex-wrap:wrap}
.modal label{font-size:13px;color:#66707a;min-width:70px}
.modal select,.modal input,.modal textarea{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;font-family:inherit}
.modal textarea{width:100%;min-height:64px}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th:nth-child(4),.utable td:nth-child(4){display:none}
}
</style>
</head>
<body>
<div class="navbar">
  <span class="logo">有医帮</span>
  <a href="index.php">工作台</a>
  <a href="reception.php">接诊</a>
  <a href="patients.php">患者</a>
  <a href="analytics.php">数据分析</a>
  <a href="report.php">业绩报表</a>
  <a href="member.php">会员储值</a>
  <a href="therapy.php">理疗执行</a>
  <a href="trace.php">追溯码</a>
  <a href="decoction.php">代煎快递</a>
  <a href="followup.php" class="act">客户维护</a>
  <a href="board.php">叫号屏</a>
  <span class="right"><a href="logout.php">退出</a></span>
</div>

<div class="wrap">
  <div class="hd">
    <h2>🤝 客户维护与随访</h2>
    <span class="sub">系统按就诊记录自动分层，找出该维护的人；生成任务后逐条触达并留痕，患者到诊自动闭环。</span>
    <span class="sp"></span>
    <?php if ($canEdit): ?>
    <button class="btn" id="scanAll" onclick="scanAll()">⚡ 一键生成全部任务</button>
    <?php endif; ?>
    <button class="btn ghost" onclick="loadAll()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="kpis" id="kpis"></div>

  <div class="card">
    <h3>🔍 客户自动分析（六层）<span class="sp"></span>
      <span class="sub" style="font-size:12px;color:#8a939b;font-weight:400">口径说明：分层依据患者真实就诊记录与标签，不是人工打标</span></h3>
    <div class="layers" id="layers"><div class="empty">分析中…</div></div>
  </div>

  <div class="card">
    <h3>📋 随访任务<span class="sp"></span></h3>
    <div class="filters">
      <select id="fStatus">
        <option value="open">未关闭</option>
        <option value="overdue">已逾期</option>
        <option value="pending">待随访</option>
        <option value="contacted">已联系</option>
        <option value="booked">已预约</option>
        <option value="arrived">已到诊</option>
        <option value="lost">失联</option>
        <option value="closed">已关闭</option>
        <option value="all">全部</option>
      </select>
      <select id="fKind"><option value="">全部分层</option></select>
      <input id="fKw" placeholder="姓名/电话/档案号" style="width:160px">
      <button class="btn sm" onclick="loadTasks()">筛选</button>
    </div>
    <div id="taskBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<!-- 分层名单 -->
<div class="modal" id="mRows">
  <div class="box">
    <h4 id="mRowsTitle">名单</h4>
    <div id="mRowsBody"></div>
    <div class="foot"><button class="btn ghost" onclick="closeModal('mRows')">关闭</button></div>
  </div>
</div>

<!-- 记录触达 -->
<div class="modal" id="mLog">
  <div class="box narrow">
    <h4 id="mLogTitle">记录触达</h4>
    <div id="mLogInfo" class="dim" style="font-size:12px;color:#8a939b;margin-bottom:10px"></div>
    <div class="row"><label>方式</label>
      <select id="lgMethod"><option>电话</option><option>微信</option><option>短信</option><option>到店</option><option>其他</option></select>
      <label style="min-width:44px">结果</label>
      <select id="lgResult"><option>已联系</option><option>未接</option><option>空号</option><option>已预约</option><option>已到诊</option><option>拒绝</option><option>其他</option></select>
    </div>
    <div class="row"><label>下次约定</label><input type="date" id="lgNext"></div>
    <div class="row"><label style="align-self:flex-start">备注</label><textarea id="lgNote" placeholder="沟通要点、患者反馈、约定事项"></textarea></div>
    <div class="foot">
      <button class="btn ghost" onclick="closeModal('mLog')">取消</button>
      <button class="btn" onclick="submitLog()">保存记录</button>
    </div>
  </div>
</div>

<!-- 患者随访历史 -->
<div class="modal" id="mHis">
  <div class="box">
    <h4 id="mHisTitle">随访历史</h4>
    <div id="mHisBody"></div>
    <div class="foot"><button class="btn ghost" onclick="closeModal('mHis')">关闭</button></div>
  </div>
</div>

<script>
const A = 'api.php?act=';
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
/* 内联 onclick 里的字符串参数要单独转义：HTML 属性解码会把 &#39; 还原成 '，
   于是 JS 字符串又被截断。这里把反斜杠与单引号转成 JS 字面量安全形式。 */
const jsq = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
const money = v => '¥' + Number(v || 0).toLocaleString('zh-CN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let LAYERS = [];

function msg(t, ok) { const m = $('msg'); m.className = 'msg ' + (ok ? 'ok' : 'err'); m.textContent = t; setTimeout(() => { m.className = 'msg'; }, 4000); }
function closeModal(id) { $(id).classList.remove('show'); }
function openModal(id) { $(id).classList.add('show'); }

async function loadAll() { await Promise.all([loadStats(), loadLayers()]); loadTasks(); }

async function loadStats() {
  const r = await fetch(A + 'followup_stats'); const j = await r.json();
  if (!j.ok) { msg(j.error || '加载失败', false); return; }
  const s = j.stats;
  $('kpis').innerHTML = [
    ['未关闭任务', s.open, ''], ['已逾期', s.overdue, 'warn'], ['近 7 日触达', s.week_logs, ''],
    ['到诊转化率', s.arrive_rate + '%', ''], ['触达覆盖率', s.contact_rate + '%', ''],
  ].map(([k, v, c]) => `<div class="kpi ${c}"><b>${v}</b><span>${k}</span></div>`).join('');
}

async function loadLayers() {
  const r = await fetch(A + 'followup_layers&sample=6'); const j = await r.json();
  if (!j.ok) { $('layers').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  LAYERS = j.layers || [];
  if (!LAYERS.length) { $('layers').innerHTML = '<div class="empty">暂无分层数据</div>'; return; }
  $('layers').innerHTML = LAYERS.map(L => {
    const sample = (L.sample || []).slice(0, 4).map(r =>
      esc(r.name) + '（' + r.days_gap + '天）').join('、');
    return `<div class="layer" style="border-left-color:${esc(L.color)}">
      <h4><span class="n" style="color:${esc(L.color)}">${L.count}</span>${esc(L.label)}</h4>
      <div class="desc">${esc(L.desc)}</div>
      ${sample ? `<div class="sample">示例：${sample}${L.count > 4 ? ' 等' : ''}</div>` : '<div class="sample">该层暂无患者</div>'}
      <div class="acts">
        <button class="btn ghost sm" onclick="showRows('${esc(L.kind)}')" ${L.count ? '' : 'disabled'}>查看名单</button>
        ${CAN_EDIT ? `<button class="btn sm" onclick="scanOne('${esc(L.kind)}')" ${L.count ? '' : 'disabled'}>生成任务</button>` : ''}
      </div>
    </div>`;
  }).join('');
  const kd = $('fKind');
  const cur = kd.value;
  kd.innerHTML = '<option value="">全部分层</option>' + LAYERS.map(L => `<option value="${esc(L.kind)}">${esc(L.label)}（${L.count}）</option>`).join('');
  kd.value = cur;
}

async function showRows(kind) {
  $('mRowsTitle').textContent = '名单加载中…';
  $('mRowsBody').innerHTML = '<div class="empty">加载中…</div>';
  openModal('mRows');
  const r = await fetch(A + 'followup_rows&kind=' + encodeURIComponent(kind) + '&limit=300');
  const j = await r.json();
  if (!j.ok) { $('mRowsBody').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  $('mRowsTitle').textContent = j.label + ' · ' + j.rows.length + ' 人';
  if (!j.rows.length) { $('mRowsBody').innerHTML = '<div class="empty">该层暂无患者</div>'; return; }
  $('mRowsBody').innerHTML = `<table class="utable"><thead><tr>
    <th>患者</th><th>档案号</th><th>电话</th><th>末次就诊</th><th>距今</th><th>累计消费</th><th>任务</th><th>操作</th>
    </tr></thead><tbody>` + j.rows.map(x => {
      const t = x.task;
      const st = t ? `<span class="pill st-${esc(t.status)}">${esc(t.status === 'pending' ? '待随访' : t.status === 'contacted' ? '已联系' : t.status === 'booked' ? '已预约' : t.status)}</span>` : '<span class="dim">未生成</span>';
      const extra = x.overdue > 0 ? `<span class="od">逾期 ${x.overdue} 天</span>` : `${x.days_gap} 天`;
      return `<tr>
        <td>${esc(x.name)} <span class="dim">${esc(x.gender || '')} ${esc(x.age || '')}</span></td>
        <td>${esc(x.archive_no || '-')}</td>
        <td>${esc(x.phone || '-')}</td>
        <td class="dim">${esc(String(x.last_at || '').slice(0, 10))}</td>
        <td>${extra}</td>
        <td>${money(x.total_fee)}</td>
        <td>${st}</td>
        <td>${t && CAN_EDIT ? `<a href="javascript:;" onclick="openLog(${t.id}, '${jsq(x.name)}', '${esc(t.status)}', ${x.pid})" style="color:#1f6f43">记录触达</a>` : '<span class="dim">—</span>'}</td>
      </tr>`;
    }).join('') + '</tbody></table>';
}

async function scanOne(kind) {
  if (!confirm('为「' + (LAYERS.find(l => l.kind === kind) || {}).label + '」这一层生成随访任务？已存在的未关闭任务会跳过，不会重复。')) return;
  await doScan(kind);
}

async function scanAll() {
  if (!confirm('按全部六个分层生成随访任务？已存在的未关闭任务会跳过，不会重复。')) return;
  await doScan('');
}

async function doScan(kinds) {
  const fd = new FormData();
  fd.append('kinds', kinds);
  fd.append('cap', 500);
  const r = await fetch(A + 'followup_scan', {method: 'POST', body: fd});
  const j = await r.json();
  if (!j.ok) { msg(j.error || '生成失败', false); return; }
  msg('批次 ' + j.batch + '：新增 ' + j.created + ' 条，已存在跳过 ' + j.skipped + ' 条', true);
  await loadAll();
}

async function loadTasks() {
  const q = '&status=' + encodeURIComponent($('fStatus').value) +
            '&kind=' + encodeURIComponent($('fKind').value) +
            '&kw=' + encodeURIComponent($('fKw').value) +
            '&limit=200';
  const r = await fetch(A + 'followup_list' + q); const j = await r.json();
  if (!j.ok) { $('taskBox').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  if (!j.rows.length) { $('taskBox').innerHTML = '<div class="empty">该筛选条件下暂无任务。先在上方「客户自动分析」里生成。</div>'; return; }
  $('taskBox').innerHTML = `<table class="utable"><thead><tr>
    <th>患者</th><th>分层</th><th>触发原因</th><th>应随访日</th><th>状态</th><th>触达</th><th>操作</th>
    </tr></thead><tbody>` + j.rows.map(x => {
      const od = x.is_open && x.overdue_days > 0 ? ` <span class="od">逾期${x.overdue_days}天</span>` : '';
      const ops = x.is_open && CAN_EDIT
        ? `<a href="javascript:;" onclick="openLog(${x.id}, '${jsq(x.name)}', '${esc(x.status)}', ${x.patient_id})" style="color:#1f6f43">记录</a>
           <a href="javascript:;" onclick="closeTask(${x.id}, '${jsq(x.name)}')" style="color:#8a939b;margin-left:8px">关闭</a>`
        : `<a href="javascript:;" onclick="showHis(${x.patient_id}, '${jsq(x.name)}')" style="color:#1f6f43">历史</a>`;
      return `<tr>
        <td>${esc(x.name)} <span class="dim">${esc(x.phone || '-')}</span></td>
        <td><span class="pill" style="background:#f6f7f9;color:${esc(x.kind_color)}">${esc(x.kind_label)}</span></td>
        <td class="dim">${esc(x.reason)}</td>
        <td>${esc(String(x.due_date || '').slice(0, 10))}${od}</td>
        <td><span class="pill st-${esc(x.status)}">${esc(x.status_label)}</span></td>
        <td class="dim">${x.log_cnt} 条${x.last_log_at ? '<br>' + esc(String(x.last_log_at).slice(0, 16)) : ''}</td>
        <td>${ops}</td>
      </tr>`;
    }).join('') + '</tbody></table>';
}

let CUR = {tid: 0, pid: 0};
function openLog(tid, name, status, pid) {
  CUR = {tid, pid};
  $('mLogTitle').textContent = '记录触达 · ' + name;
  $('mLogInfo').textContent = '当前状态：' + ({pending: '待随访', contacted: '已联系', booked: '已预约'}[status] || status) +
    '｜结果选「已到诊」「拒绝」「空号」会直接关闭该任务';
  $('lgMethod').value = '电话'; $('lgResult').value = '已联系'; $('lgNext').value = ''; $('lgNote').value = '';
  openModal('mLog');
}

async function submitLog() {
  const fd = new FormData();
  fd.append('task_id', CUR.tid);
  fd.append('method', $('lgMethod').value);
  fd.append('result', $('lgResult').value);
  fd.append('note', $('lgNote').value);
  fd.append('next_date', $('lgNext').value);
  const r = await fetch(A + 'followup_log', {method: 'POST', body: fd});
  const j = await r.json();
  if (!j.ok) { msg(j.error || '保存失败', false); return; }
  closeModal('mLog');
  msg('已记录：' + $('lgResult').value + (j.closed ? '（任务已关闭）' : ''), true);
  await loadAll();
}

async function closeTask(tid, name) {
  if (!confirm('关闭「' + name + '」的随访任务？')) return;
  const fd = new FormData(); fd.append('task_id', tid); fd.append('to', 'closed');
  const r = await fetch(A + 'followup_close', {method: 'POST', body: fd}); const j = await r.json();
  if (!j.ok) { msg(j.error || '操作失败', false); return; }
  msg('任务已关闭', true); await loadAll();
}

async function showHis(pid, name) {
  $('mHisTitle').textContent = '随访历史 · ' + name;
  $('mHisBody').innerHTML = '<div class="empty">加载中…</div>';
  openModal('mHis');
  const r = await fetch(A + 'followup_patient&patient_id=' + pid); const j = await r.json();
  if (!j.ok) { $('mHisBody').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  const T = j.tasks || [], LG = j.logs || [];
  const STL = {pending: '待随访', contacted: '已联系', booked: '已预约', arrived: '已到诊', lost: '失联', closed: '已关闭'};
  $('mHisBody').innerHTML =
    '<h4 style="margin:12px 0 6px;font-size:13px;color:#66707a">任务记录（' + T.length + '）</h4>' +
    (T.length ? `<table class="utable"><thead><tr><th>分层</th><th>原因</th><th>应随访</th><th>状态</th><th>创建</th></tr></thead><tbody>` +
      T.map(t => `<tr><td>${esc(t.kind_label)}</td><td class="dim">${esc(t.reason)}</td>
        <td class="dim">${esc(String(t.due_date || '').slice(0, 10))}</td>
        <td><span class="pill st-${esc(t.status)}">${esc(STL[t.status] || t.status)}</span></td>
        <td class="dim">${esc(String(t.created_at || '').slice(0, 16))}</td></tr>`).join('') + '</tbody></table>'
      : '<div class="empty">暂无任务</div>') +
    '<h4 style="margin:12px 0 6px;font-size:13px;color:#66707a">触达记录（' + LG.length + '）</h4>' +
    (LG.length ? `<table class="utable"><thead><tr><th>时间</th><th>方式</th><th>结果</th><th>备注</th><th>操作人</th></tr></thead><tbody>` +
      LG.map(l => `<tr><td class="dim">${esc(String(l.created_at || '').slice(0, 16))}</td>
        <td>${esc(l.method)}</td><td>${esc(l.result)}${l.auto ? ' <span class="dim">自动</span>' : ''}</td>
        <td class="dim">${esc(l.note || '-')}</td><td class="dim">${esc(l.username || '-')}</td></tr>`).join('') + '</tbody></table>'
      : '<div class="empty">暂无触达记录</div>');
}

loadAll();
</script>
</body>
</html>
