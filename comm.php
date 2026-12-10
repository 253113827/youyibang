<?php
/* 有医帮 - 业绩提成工作台
 * 定位：ABC 的「业绩提成」是按项目/人员设比例（含阶梯），按月核算到人、审核后发放。
 *       本页负责：设规则 → 月度核算 → 审核 → 发放 → 导出明细给财务。
 * 口径：基数来自已完成就诊的费用构成（与业绩报表同一来源，可逐项对账），退费冲减，
 *       已发放不允许重算。全部在 lib/comm.php，页面不重复实现判定。
 * 权限：查看/导出 comm_view；规则维护与核算/审核/发放 comm_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/comm.php';
require_once __DIR__ . '/lib/labels.php';
need_login();
if (!can('comm_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('comm_edit');
$NAV_CURRENT = 'comm.php';
$curPeriod = date('Y-m');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>业绩提成 - 有医帮</title>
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
.btn:disabled{opacity:.45;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.warn b{color:#e5484d}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.frow{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:9px}
.frow label{font-size:13px;color:#66707a}
.frow input,.frow select{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff;font-family:inherit}
.frow input[type=month]{width:auto}
.hint{font-size:12px;color:#8a939b;line-height:1.6}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:top}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable td button{white-space:nowrap}
.num{text-align:right;font-variant-numeric:tabular-nums}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.st-draft{background:#fff7e6;color:#d48806}
.st-reviewed{background:#e8f1fd;color:#1f6f43}
.st-paid{background:#e6f9ef;color:#00b578}
.st-void{background:#f2f4f7;color:#66707a}
.ops{display:flex;gap:5px;flex-wrap:nowrap}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:880px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th:nth-child(4),.utable td:nth-child(4),.utable th:nth-child(5),.utable td:nth-child(5){display:none}
}
</style>
</head>
<body>
<?php include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>💰 业绩提成</h2>
    <span class="sub">按项目设比例与阶梯 → 月度核算到人 → 审核 → 发放；基数与业绩报表同一来源，可逐项对账。</span>
    <span class="sp"></span>
    <button class="btn ghost" onclick="loadAll()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="kpis" id="kpis"></div>

  <div class="card">
    <h3>🧮 月度核算<span class="sp"></span>
      <span class="hint" style="font-weight:400">基数＝已完成就诊的费用构成（挂号/中药/西药/治疗）＋收费单实收；退费按同比例冲减</span></h3>
    <div class="frow">
      <label>核算期间</label><input type="month" id="fPeriod" value="<?= htmlspecialchars($curPeriod, ENT_QUOTES, 'UTF-8') ?>">
      <?php if ($canEdit): ?>
      <button class="btn" onclick="calc()">核算 / 重算</button>
      <label style="display:flex;align-items:center;gap:4px"><input type="checkbox" id="fForce"> 已发放也重算</label>
      <?php endif; ?>
      <span class="hint" id="calcHint"></span>
    </div>
    <div class="hint">重算会先删掉该期间明细再重建（同一期间只有一份结算单，不堆重复）；已发放的期间默认拒绝重算，勾选上面的复选框才允许。</div>
  </div>

  <div class="card">
    <h3>📑 结算单<span class="sp"></span>
      <span class="hint" style="font-weight:400">待审核 → 已审核 → 已发放（不允许跳步：没审核不能发放）</span></h3>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>🧾 结算单合计核对<span class="sp"></span>
      <span class="hint" style="font-weight:400">合计必须由明细算出：明细被删改之后合计不会自己跟着变，而合计是发放依据</span></h3>
    <div class="hint" id="chkSum">加载中…</div>
    <div class="frow">
      <button class="btn ghost" onclick="commCheck()">先看要修哪些</button>
      <?php if ($canEdit): ?>
      <button class="btn" onclick="commFix(false)">按明细重算合计</button>
      <?php endif; ?>
      <span class="hint">只重算未发放的单子；已发放的合计是既成事实，只报不动（钱已经按那个数发出去了）。</span>
    </div>
  </div>

  <div class="card">
    <h3>⚙️ 提成规则<span class="sp"></span>
      <span class="hint" style="font-weight:400">同一项目同一角色只有一条规则；配了阶梯则按阶梯取档（按毛额业绩取档）</span></h3>
    <div id="rulesBox"><div class="empty">加载中…</div></div>
    <?php if ($canEdit): ?>
    <div class="frow" style="margin-top:10px">
      <label>新增规则</label>
      <select id="nKind" style="width:120px"></select>
      <select id="nRole" style="width:110px"><option value="doctor"><?= labels_role('doctor') ?></option><option value="cashier"><?= labels_role('cashier') ?></option></select>
      <input id="nRate" type="number" min="0" max="100" step="0.001" placeholder="比例%" style="width:90px">
      <input id="nTier" placeholder='阶梯 JSON，如 [{"from":0,"rate":8}]' style="width:280px">
      <input id="nNote" placeholder="说明" style="width:200px">
      <button class="btn" onclick="addRule()">＋ 保存规则</button>
    </div>
    <?php endif; ?>
  </div>
</div>

<div class="modal" id="mdl"><div class="box">
  <h4 id="mdlTitle">提成明细</h4>
  <div id="mdlBody"></div>
  <div class="foot"><button class="btn ghost" onclick="closeMdl()">关闭</button></div>
</div></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const ROLE_CN = <?= labels_js(labels_role_map()) ?>;
let STATS = {}, SETTLE = [], RULES = [], KINDS = {};
function ESC(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function money(v){ return '¥' + Number(v || 0).toFixed(2); }
function msg(t, ok){ const m = document.getElementById('msg'); m.className = 'msg ' + (ok ? 'ok' : 'err'); m.textContent = t; }
const ST_CN = <?= labels_js(labels_comm_map()) ?>;
async function api(act, data){
  const q = new URLSearchParams(Object.assign({act}, data || {}));
  const r = await fetch('api.php?' + q.toString(), {method:'GET'});
  const j = await r.json();
  if (!j.ok) throw new Error(j.msg || '请求失败');
  return j;
}
async function post(act, data){
  const body = new URLSearchParams(Object.assign({act}, data || {}));
  const r = await fetch('api.php', {method:'POST', body});
  const j = await r.json();
  if (!j.ok) throw new Error(j.msg || '请求失败');
  return j;
}

function renderKpis(){
  document.getElementById('kpis').innerHTML = [
    ['结算单', STATS.cnt || 0],
    ['待审核', STATS.draft || 0, (STATS.draft ? 'warn' : '')],
    ['已审核', STATS.reviewed || 0],
    ['已发放', STATS.paid || 0],
    ['累计提成', money(STATS.amount)],
    ['启用规则', STATS.rule_cnt || 0],
  ].map(([t, v, cls]) => '<div class="kpi ' + (cls || '') + '"><b>' + ESC(v) + '</b><span>' + ESC(t) + '</span></div>').join('');
}

async function calc(){
  try {
    const j = await post('comm_calc', {period: document.getElementById('fPeriod').value, force: document.getElementById('fForce').checked ? 1 : 0});
    STATS = j.stats; SETTLE = j.settlements; renderKpis(); renderList();
    document.getElementById('calcHint').textContent = '核算完成：' + j.person_cnt + ' 人 / ' + j.detail_cnt + ' 条明细，提成合计 ' + money(j.amount_total);
    msg('已' + (j.recalc ? '重算' : '核算') + j.period + '：基数 ' + money(j.basis_total) + '（退费冲减 ' + money(j.refund_total) + '），提成 ' + money(j.amount_total), true);
  } catch (e) { msg(e.message, false); }
}

async function openDetail(period){
  try {
    const j = await api('comm_get', {period});
    const s = j.settlement;
    document.getElementById('mdlTitle').textContent = '提成明细 · ' + period + '（' + ST_CN[s.status] + '）';
    let html = '<div class="hint" style="margin-bottom:8px">基数 ' + money(s.basis_total) + '，退费冲减 ' + money(s.refund_total) + '，提成合计 ' + money(s.amount_total) + '，涉及 ' + s.person_cnt + ' 人</div>';
    for (const p of j.persons) {
      html += '<div style="margin:10px 0 4px;font-weight:600;font-size:14px">' + (p.role === 'doctor' ? '🩺 医生' : '💵 收费员') + '：' + ESC(p.person_name)
        + '　<span class="dim" style="font-weight:400;font-size:12px">基数 ' + money(p.basis) + (p.refund > 0 ? '（退费冲减 ' + money(p.refund) + '）' : '') + ' → 提成 ' + money(p.amount) + '</span></div>';
      html += '<table class="utable"><thead><tr><th>项目</th><th class="num">基数</th><th class="num">退费冲减</th><th class="num">比例%</th><th class="num">提成金额</th><th class="num">笔数</th><th>说明</th></tr></thead><tbody>'
        + p.items.map(x => '<tr><td>' + ESC(KINDS[x.kind] || x.kind) + '</td><td class="num">' + money(x.basis) + '</td><td class="num">' + money(x.refund) + '</td>'
          + '<td class="num">' + x.rate + '</td><td class="num">' + money(x.amount) + '</td><td class="num">' + x.cnt + '</td><td class="dim">' + ESC(x.note) + '</td></tr>').join('')
        + '</tbody></table>';
    }
    document.getElementById('mdlBody').innerHTML = html;
    document.getElementById('mdl').classList.add('show');
  } catch (e) { msg(e.message, false); }
}
function closeMdl(){ document.getElementById('mdl').classList.remove('show'); }

async function setStatus(period, to){
  try {
    const j = await post('comm_status', {period, to});
    STATS = j.stats; SETTLE = j.settlements; renderKpis(); renderList();
    msg(period + '：' + ST_CN[j.from] + ' → ' + ST_CN[j.to], true);
  } catch (e) { msg(e.message, false); }
}

function renderList(){
  const box = document.getElementById('listBox');
  if (!SETTLE.length) { box.innerHTML = '<div class="empty">还没有结算单，先在上面选期间点「核算」</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>期间</th><th>状态</th><th class="num">基数</th><th class="num">退费冲减</th><th class="num">提成金额</th><th class="num">人数</th><th>核算人</th><th>操作</th></tr></thead><tbody>'
    + SETTLE.map(s => '<tr><td>' + ESC(s.period) + '</td>'
      + '<td><span class="pill st-' + ESC(s.status) + '">' + ESC(ST_CN[s.status] || s.status) + '</span></td>'
      + '<td class="num">' + money(s.basis_total) + '</td><td class="num">' + money(s.refund_total) + '</td>'
      + '<td class="num">' + money(s.amount_total) + '</td><td class="num">' + s.person_cnt + '</td>'
      + '<td class="dim">' + ESC(s.uname || '—') + '</td>'
      + '<td><div class="ops"><button class="btn sm ghost" onclick="openDetail(\'' + ESC(s.period) + '\')">明细</button>'
      + '<a class="btn sm ghost" href="api.php?act=comm_export&period=' + encodeURIComponent(s.period) + '">导出CSV</a>'
      + (CAN_EDIT && s.status === 'draft' ? '<button class="btn sm" onclick="setStatus(\'' + ESC(s.period) + '\',\'reviewed\')">审核</button>' : '')
      + (CAN_EDIT && s.status === 'reviewed' ? '<button class="btn sm" onclick="setStatus(\'' + ESC(s.period) + '\',\'paid\')">发放</button>' : '')
      + (CAN_EDIT && s.status !== 'void' && s.status !== 'paid' ? '<button class="btn sm ghost" onclick="setStatus(\'' + ESC(s.period) + '\',\'void\')">作废</button>' : '')
      + '</div></td></tr>').join('')
    + '</tbody></table>';
}

function renderRules(){
  const box = document.getElementById('rulesBox');
  if (!RULES.length) { box.innerHTML = '<div class="empty">没有规则，下面新增一条</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>项目</th><th>角色</th><th class="num">固定比例%</th><th>阶梯</th><th>启用</th><th>说明</th><th></th></tr></thead><tbody>'
    + RULES.map(r => '<tr><td>' + ESC(KINDS[r.kind] || r.kind) + '</td>'
      + '<td>' + (ROLE_CN[r.role] || r.role) + '</td>'
      + '<td><input type="number" min="0" max="100" step="0.001" id="rr_' + r.id + '" value="' + r.rate + '" style="width:80px"' + (CAN_EDIT ? '' : ' disabled') + '></td>'
      + '<td><input id="rt_' + r.id + '" value="' + ESC(r.tier_json) + '" placeholder="空=用固定比例" style="width:340px;font-size:12px"' + (CAN_EDIT ? '' : ' disabled') + '></td>'
      + '<td><input type="checkbox" id="ra_' + r.id + '"' + (Number(r.active) ? ' checked' : '') + (CAN_EDIT ? '' : ' disabled') + '></td>'
      + '<td><input id="rn_' + r.id + '" value="' + ESC(r.note) + '" title="' + ESC(r.note) + '" style="width:320px;font-size:12px"' + (CAN_EDIT ? '' : ' disabled') + '></td>'
      + '<td>' + (CAN_EDIT ? '<button class="btn sm" onclick="saveRule(' + r.id + ')">保存</button>' : '') + '</td></tr>').join('')
    + '</tbody></table>';
}

async function saveRule(id){
  try {
    const r = RULES.find(x => Number(x.id) === Number(id));
    const j = await post('comm_rule_save', {id, kind: r.kind, role: r.role, rate: document.getElementById('rr_' + id).value,
      tier_json: document.getElementById('rt_' + id).value, active: document.getElementById('ra_' + id).checked ? 1 : 0,
      note: document.getElementById('rn_' + id).value});
    RULES = j.rules; renderRules(); msg('规则已保存', true);
  } catch (e) { msg(e.message, false); }
}

async function addRule(){
  try {
    const j = await post('comm_rule_save', {kind: document.getElementById('nKind').value, role: document.getElementById('nRole').value,
      rate: document.getElementById('nRate').value || 0, tier_json: document.getElementById('nTier').value,
      note: document.getElementById('nNote').value, active: 1});
    RULES = j.rules; renderRules(); msg('规则已保存', true);
  } catch (e) { msg(e.message, false); }
}

async function loadAll(){
  try {
    const j = await api('comm_stats');
    STATS = j.stats; SETTLE = j.settlements; RULES = j.rules; KINDS = j.kinds;
    const sel = document.getElementById('nKind');
    if (sel && !sel.options.length) sel.innerHTML = Object.keys(KINDS).map(k => '<option value="' + k + '">' + KINDS[k] + '</option>').join('');
    renderKpis(); renderList(); renderRules();
    commCheck();
    /* 深链：comm.php?period=2026-11 直接打开该期间明细（便于分享/核对） */
    const qp = new URLSearchParams(location.search).get('period');
    if (qp) openDetail(qp);
  } catch (e) { msg(e.message, false); }
}
/* 结算单合计核对：合计是明细的汇总结果，明细被删改之后合计不会自己跟着变。
   为什么放在提成页：合计是发放依据，说错了就是发错钱，而"对不对"只有对着明细逐条加才知道。 */
async function commCheck(){
  try {
    const j = await api('comm_selfcheck');
    const box = document.getElementById('chkSum');
    if (!box) return;
    const bad = (j.open_bad || 0) + (j.paid_bad || 0) + (j.detail_bad || 0);
    let h = bad ? ('<span style="color:#c0392b">有 ' + bad + ' 项不符</span>') : '<span style="color:#00b578">合计与明细一致</span>';
    h += ' 结算单 ' + (j.settlements || 0) + ' 张；未发放不符 ' + (j.open_bad || 0) + ' · 已发放不符 ' + (j.paid_bad || 0) + ' · 明细金额错 ' + (j.detail_bad || 0);
    (j.rows || []).slice(0, 6).forEach(function (x) {
      h += '<br>' + ESC(x.period) + '（' + ESC(x.status) + '）：明细算出合计 ' + x.calc.amount + ' 元 / 明细 ' + x.calc.detail + ' 条，单上记 '
        + x.stored.amount + ' 元 / ' + x.stored.detail + ' 条';
    });
    (j.detail_rows || []).slice(0, 4).forEach(function (x) {
      h += '<br>明细 #' + x.detail_id + '（' + ESC(x.person_name) + ' ' + ESC(x.kind) + '）：基数 ' + x.basis + ' × ' + x.rate + '% 应得 ' + x.calc + ' 元，记 ' + x.stored + ' 元';
    });
    box.innerHTML = h;
  } catch (e) { msg(e.message, false); }
}
async function commFix(dry){
  try {
    if (!dry && !confirm('按明细重算未发放结算单的合计？（已发放的不动，只报数）')) return;
    const j = await api('comm_recon_fix', { dry: dry ? 1 : 0 });
    msg((dry ? '将重算 ' : '已重算 ') + (j.fixed || 0) + ' 张结算单合计（已发放的 ' + (j.skipped || 0) + ' 张只报不动）', true);
    commCheck(); loadAll();
  } catch (e) { msg(e.message, false); }
}
loadAll();
</script>
</body>
</html>
