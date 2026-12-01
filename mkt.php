<?php
/* 有医帮 - 营销触达工作台
 * 定位：把「该维护的人」变成「批量发出去的消息」，并且能看到发出去之后有没有人回来。
 *       人群筛选 → 预览（发之前先看发给谁、长什么样）→ 执行（逐人渲染留痕）→
 *       导出/推送网关 → 到店归因。口径全部在 lib/mkt.php，页面不重复实现判定逻辑。
 * 渠道边界（页面明写，不假装直连网关）：站内信立即送达；短信/微信落待发队列，
 *       出口是导出 CSV 交服务商或走 webhook 推给网关订阅方。
 * 权限：查看 mkt_view；建活动/执行/导出/推送 mkt_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
if (!can('mkt_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('mkt_edit');
$NAV_CURRENT = 'mkt.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>营销触达 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<script src="assets/localdate.js"></script>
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
.frow label{font-size:13px;color:#66707a;min-width:auto}
.frow input,.frow select,.frow textarea{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff;font-family:inherit}
.frow input{width:auto;min-width:90px}
.frow select{width:auto;min-width:120px;max-width:190px}
.frow textarea{width:100%;min-height:64px}
.hint{font-size:12px;color:#8a939b;line-height:1.6}
.fgrid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:8px 12px;margin-top:10px}
.fcell{display:flex;flex-direction:column;gap:3px}
.fcell label{font-size:12px;color:#66707a}
.fcell input,.fcell select{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff;width:100%}
.rng{display:flex;align-items:center;gap:5px}
.rng input{flex:1;min-width:0}
.rng span{color:#8a939b;font-size:12px}
.fcell label.cb{display:flex;align-items:center;gap:5px;font-size:13px;color:#333;padding-top:6px}
.fcell label.cb input{width:auto}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:top}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable td button{white-space:nowrap}
.num{text-align:right;font-variant-numeric:tabular-nums}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.st-draft{background:#f2f4f7;color:#66707a}
.st-running{background:#fff7e6;color:#d48806}
.st-sent{background:#e8f1fd;color:#1f6f43}
.st-done{background:#e6f9ef;color:#00b578}
.st-canceled{background:#fdecec;color:#e5484d}
.st-queued{background:#fff7e6;color:#d48806}
.st-arrived{background:#e6f9ef;color:#00b578}
.st-skipped{background:#f2f4f7;color:#66707a}
.st-failed{background:#fdecec;color:#e5484d}
.ops{display:flex;gap:5px;flex-wrap:nowrap}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:860px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th:nth-child(7),.utable td:nth-child(7),.utable th:nth-child(8),.utable td:nth-child(8){display:none}
}
</style>
</head>
<body>
<?php include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>📣 营销触达</h2>
    <span class="sub">按就诊记录筛人群 → 预览发给谁 → 批量触达并逐人留痕 → 看触达后的到店转化。</span>
    <span class="sp"></span>
    <?php if ($canEdit): ?><button class="btn" id="autoBtn" onclick="runAuto()">🤖 立即跑自动关怀</button><?php endif; ?>
    <button class="btn ghost" onclick="loadAll()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="kpis" id="kpis"></div>

  <div class="card">
    <h3>➕ 新建触达活动<span class="sp"></span>
      <span class="hint" style="font-weight:400">人群按真实就诊记录聚合筛选，不是人工打标</span></h3>
    <div class="frow">
      <label>活动名称</label><input id="fName" placeholder="如：秋季调理回访" style="min-width:220px">
      <label>渠道</label><select id="fChannel"></select>
      <label>触达成本(元)</label><input id="fCost" type="number" min="0" step="0.01" value="0" style="min-width:90px">
    </div>
    <div class="frow">
      <label>文案模板</label>
    </div>
    <div class="frow"><textarea id="fTpl" placeholder="{姓名}您好，距上次来诊已 {间隔天数} 天……"><?= htmlspecialchars('{姓名}您好，距上次来诊已 {间隔天数} 天，{机构} 为您预留了一次复诊，随时可以回来看看。', ENT_QUOTES, 'UTF-8') ?></textarea></div>
    <div class="hint">可用变量：<b>{姓名}</b> <b>{末次就诊}</b> <b>{间隔天数}</b> <b>{会员等级}</b> <b>{累计消费}</b> <b>{机构}</b>（逐人渲染，发出去前先预览）</div>
    <div class="fgrid">
      <div class="fcell"><label>性别</label><select id="aGender"><option value="">不限</option><option>男</option><option>女</option></select></div>
      <div class="fcell"><label>年龄</label><div class="rng"><input id="aAgeMin" type="number" min="0" max="120" placeholder="最小"><span>—</span><input id="aAgeMax" type="number" min="0" max="120" placeholder="最大"></div></div>
      <div class="fcell"><label>会员等级</label><select id="aLevel"><option value="">不限</option><option>普通</option><option>银卡</option><option>金卡</option><option>钻石卡</option></select></div>
      <div class="fcell"><label>标签</label><input id="aTag" placeholder="如 失眠"></div>
      <div class="fcell"><label>就诊次数</label><div class="rng"><input id="aCntMin" type="number" min="0" placeholder="最少"><span>—</span><input id="aCntMax" type="number" min="0" placeholder="最多"></div></div>
      <div class="fcell"><label>累计消费(元)</label><div class="rng"><input id="aFeeMin" type="number" min="0" placeholder="最少"><span>—</span><input id="aFeeMax" type="number" min="0" placeholder="最多"></div></div>
      <div class="fcell"><label>未就诊天数</label><div class="rng"><input id="aGapMin" type="number" min="0" placeholder="最少"><span>—</span><input id="aGapMax" type="number" min="0" placeholder="最多"></div></div>
      <div class="fcell"><label>&nbsp;</label><label class="cb"><input type="checkbox" id="aPhone"> 仅限有手机号</label></div>
    </div>
    <div class="frow" style="margin-top:10px">
      <button class="btn ghost" onclick="preview()">👁 预览人群</button>
      <?php if ($canEdit): ?><button class="btn" onclick="saveCampaign()">💾 保存草稿</button><?php endif; ?>
      <span class="hint" id="pvHint"></span>
    </div>
    <div id="pvBox"></div>
  </div>

  <div class="card">
    <h3>📋 触达活动<span class="sp"></span>
      <span class="hint" style="font-weight:400">站内信立即送达（患者自助查询可读）；短信/微信落待发队列，可导出 CSV 或推送网关</span></h3>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>🤖 自动关怀规则<span class="sp"></span>
      <span class="hint" style="font-weight:400">按规则自动建活动并发消息；同一天同一规则不重复生成</span></h3>
    <div id="rulesBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<div class="modal" id="mdl"><div class="box">
  <h4 id="mdlTitle">活动详情</h4>
  <div id="mdlBody"></div>
  <div class="foot"><button class="btn ghost" onclick="closeMdl()">关闭</button></div>
</div></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let STATS = {}, CAMPS = [], RULES = [], CHANNELS = {};
/* 状态中文映射：页面上不该出现 running/canceled 这种英文枚举 */
const ST_CN = {draft:'草稿', running:'执行中', sent:'已发', done:'已完成', canceled:'已取消',
               queued:'待发', arrived:'已到店', skipped:'跳过', failed:'失败'};
const stCn = s => ST_CN[s] || s;
function ESC(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
function money(v){ return '¥' + Number(v || 0).toFixed(2); }
function msg(t, ok){ const m = document.getElementById('msg'); m.className = 'msg ' + (ok ? 'ok' : 'err'); m.textContent = t; }
async function api(act, data){
  const q = new URLSearchParams(Object.assign({act}, data || {}));
  const r = await fetch('api.php?' + q.toString(), {method: 'GET'});
  const j = await r.json();
  if (!j.ok) throw new Error(j.msg || '请求失败');
  return j;
}
async function post(act, data){
  const body = new URLSearchParams(Object.assign({act}, data || {}));
  const r = await fetch('api.php', {method: 'POST', body});
  const j = await r.json();
  if (!j.ok) throw new Error(j.msg || '请求失败');
  return j;
}

function renderKpis(){
  document.getElementById('kpis').innerHTML = [
    ['活动数', STATS.camp_cnt || 0],
    ['已发消息', STATS.target_sent || 0],
    ['待发队列', STATS.target_queued || 0, 'warn'],
    ['到店转化', (STATS.arrive_rate || 0) + '%'],
    ['触达后消费', money(STATS.revenue)],
    ['近30天触达', STATS.month_targets || 0],
  ].map(([t, v, cls]) => '<div class="kpi ' + (cls || '') + '"><b>' + ESC(v) + '</b><span>' + ESC(t) + '</span></div>').join('');
}

function aud(){
  const o = {};
  const put = (k, el) => { const v = document.getElementById(el).value; if (v !== '') o[k] = v; };
  put('gender', 'aGender'); put('level', 'aLevel'); put('tag', 'aTag');
  put('age_min', 'aAgeMin'); put('age_max', 'aAgeMax');
  put('cnt_min', 'aCntMin'); put('cnt_max', 'aCntMax');
  put('fee_min', 'aFeeMin'); put('fee_max', 'aFeeMax');
  put('gap_min', 'aGapMin'); put('gap_max', 'aGapMax');
  if (document.getElementById('aPhone').checked) o.has_phone = 1;
  return o;
}

async function preview(){
  try {
    const j = await post('mkt_preview', {audience: JSON.stringify(aud()), template: document.getElementById('fTpl').value});
    document.getElementById('pvHint').textContent = '命中 ' + j.count + ' 人';
    if (!j.count) { document.getElementById('pvBox').innerHTML = '<div class="empty">当前条件没有筛到人，放宽一点试试</div>'; return; }
    document.getElementById('pvBox').innerHTML = '<div class="hint">前 ' + j.sample.length + ' 人预览（正文按模板逐人渲染）：</div>'
      + '<table class="utable"><thead><tr><th>姓名</th><th>手机</th><th class="num">就诊次数</th><th class="num">累计消费</th><th class="num">未就诊天数</th><th>渲染正文</th></tr></thead><tbody>'
      + j.sample.map(s => '<tr><td>' + ESC(s.name) + '</td><td class="dim">' + ESC(s.phone || '—') + '</td><td class="num">' + s.cnt + '</td>'
        + '<td class="num">' + money(s.fee) + '</td><td class="num">' + (s.gap == null ? '—' : s.gap) + '</td><td>' + ESC(s.content) + '</td></tr>').join('')
      + '</tbody></table>';
  } catch (e) { msg(e.message, false); }
}

async function saveCampaign(){
  try {
    const j = await post('mkt_save', {name: document.getElementById('fName').value, channel: document.getElementById('fChannel').value,
      template: document.getElementById('fTpl').value, cost: document.getElementById('fCost').value, audience: JSON.stringify(aud())});
    STATS = j.stats; CAMPS = j.campaigns; renderKpis(); renderList();
    msg('已保存草稿「' + j.campaign.name + '」，命中 ' + j.planned + ' 人；在下面列表点「执行」才会真正生成名单', true);
  } catch (e) { msg(e.message, false); }
}

async function runCampaign(id){
  try {
    const j = await post('mkt_run', {id});
    STATS = j.stats; CAMPS = j.campaigns; renderKpis(); renderList();
    msg('已生成名单：新生成 ' + j.made + ' 条，重复跳过 ' + j.skipped_dup + ' 条' + (j.no_phone ? '，无手机号跳过 ' + j.no_phone + ' 条' : '') + '，即时送达 ' + j.sent + ' 条', true);
  } catch (e) { msg(e.message, false); }
}

async function cancelCampaign(id){
  if (!confirm('取消这个活动？待发的消息会一并作废（已发出的不动）')) return;
  try { const j = await post('mkt_cancel', {id}); STATS = j.stats; CAMPS = j.campaigns; renderKpis(); renderList(); msg('已取消，作废待发 ' + j.canceled_targets + ' 条', true); }
  catch (e) { msg(e.message, false); }
}

async function pushCampaign(id){
  try { const j = await post('mkt_push', {id}); STATS = j.stats; CAMPS = j.campaigns; renderKpis(); renderList();
    msg(j.subs > 0 ? ('已推送网关订阅方，标记已发 ' + j.pushed + ' 条') : '没有启用中的订阅方（事件 mkt.batch），消息仍在待发队列——可以导出 CSV 交服务商', j.subs > 0); }
  catch (e) { msg(e.message, false); }
}

async function attrCampaign(id){
  try { const j = await post('mkt_attr', {id}); STATS = j.stats; CAMPS = j.campaigns; renderKpis(); renderList();
    msg('归因完成：核查 ' + j.checked + ' 条已发消息，触达后 30 天内到店 ' + j.arrived + ' 人，消费合计 ' + money(j.revenue), true); }
  catch (e) { msg(e.message, false); }
}

async function openDetail(id){
  try {
    const j = await api('mkt_get', {id});
    const c = j.campaign;
    document.getElementById('mdlTitle').textContent = '活动详情 · ' + c.name + '（' + (CHANNELS[c.channel] || c.channel) + '）';
    document.getElementById('mdlBody').innerHTML =
      '<div class="hint" style="margin-bottom:8px">状态 ' + ESC(stCn(c.status)) + '；计划 ' + c.planned_cnt + ' 人，生成 ' + c.rendered_cnt + ' 条，已发 ' + c.sent_cnt + ' 条，到店 ' + c.arrived_cnt + ' 人，触达后消费 ' + money(c.revenue) + '；成本 ' + money(c.cost) + '</div>'
      + '<div class="hint" style="margin-bottom:8px">模板：' + ESC(c.template) + '</div>'
      + '<table class="utable"><thead><tr><th>姓名</th><th>手机</th><th>状态</th><th>发送时间</th><th>到店</th><th>正文</th></tr></thead><tbody>'
      + (j.targets.length ? j.targets.map(t => '<tr><td>' + ESC(t.name) + '</td><td class="dim">' + ESC(t.phone || '—') + '</td>'
        + '<td><span class="pill st-' + ESC(t.status) + '">' + ESC(stCn(t.status)) + '</span>' + (t.error ? '<div class="dim">' + ESC(t.error) + '</div>' : '') + '</td>'
        + '<td class="dim">' + ESC(t.sent_at || '—') + '</td>'
        + '<td class="dim">' + (t.arrived_at ? ESC(t.arrived_at) + ' · ' + money(t.arrived_fee) : '—') + '</td>'
        + '<td>' + ESC(t.content) + '</td></tr>').join('') : '<tr><td colspan="6" class="empty">还没有名单，先点「执行」</td></tr>')
      + '</tbody></table>';
    document.getElementById('mdl').classList.add('show');
  } catch (e) { msg(e.message, false); }
}
function closeMdl(){ document.getElementById('mdl').classList.remove('show'); }

function renderList(){
  const box = document.getElementById('listBox');
  if (!CAMPS.length) { box.innerHTML = '<div class="empty">还没有活动，上面新建一个</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>ID</th><th>活动</th><th>渠道</th><th>状态</th><th class="num">计划</th><th class="num">已发</th><th class="num">到店</th><th class="num">触达后消费</th><th>创建人</th><th>操作</th></tr></thead><tbody>'
    + CAMPS.map(c => '<tr><td class="dim">' + c.id + '</td><td>' + ESC(c.name) + (Number(c.auto) ? '<div class="dim">自动 · ' + ESC(c.rule_kind) + '</div>' : '') + '</td>'
      + '<td>' + ESC(CHANNELS[c.channel] || c.channel) + '</td>'
      + '<td><span class="pill st-' + ESC(c.status) + '">' + ESC(stCn(c.status)) + '</span>' + (Number(c.queued_cnt) ? '<div class="dim">待发 ' + c.queued_cnt + '</div>' : '') + '</td>'
      + '<td class="num">' + c.planned_cnt + '</td><td class="num">' + c.sent_cnt + '</td>'
      + '<td class="num">' + c.arrived_cnt + '</td><td class="num">' + money(c.revenue) + '</td>'
      + '<td class="dim">' + ESC(c.uname || '—') + '</td>'
      + '<td><div class="ops">'
      + '<button class="btn sm ghost" onclick="openDetail(' + c.id + ')">详情</button>'
      + (CAN_EDIT && (c.status === 'draft' || c.status === 'running') ? '<button class="btn sm" onclick="runCampaign(' + c.id + ')">执行</button>' : '')
      + (CAN_EDIT && Number(c.queued_cnt) > 0 ? '<a class="btn sm ghost" href="api.php?act=mkt_export&id=' + c.id + '">导出CSV</a>' : '')
      + (CAN_EDIT && Number(c.queued_cnt) > 0 ? '<button class="btn sm ghost" onclick="pushCampaign(' + c.id + ')">推网关</button>' : '')
      + (CAN_EDIT && c.sent_cnt > 0 ? '<button class="btn sm ghost" onclick="attrCampaign(' + c.id + ')">归因</button>' : '')
      + (CAN_EDIT && c.status !== 'canceled' ? '<button class="btn sm ghost" onclick="cancelCampaign(' + c.id + ')">取消</button>' : '')
      + '</div></td></tr>').join('')
    + '</tbody></table>';
}

function renderRules(){
  const box = document.getElementById('rulesBox');
  if (!RULES.length) { box.innerHTML = '<div class="empty">没有规则</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>规则</th><th>启用</th><th>天数</th><th>渠道</th><th>文案</th><th></th></tr></thead><tbody>'
    + RULES.map(r => '<tr>'
      + '<td>' + ({birthday:'生日关怀', sleep_wake:'沉睡唤醒', lost_winback:'流失挽回'}[r.kind] || r.kind) + '<div class="dim">' + ESC(r.note) + '</div></td>'
      + '<td><input type="checkbox" id="r_on_' + ESC(r.kind) + '"' + (Number(r.on) ? ' checked' : '') + (CAN_EDIT ? '' : ' disabled') + '></td>'
      + '<td><input type="number" id="r_d_' + ESC(r.kind) + '" value="' + r.days_before + '" min="0" max="720" style="width:80px"' + (CAN_EDIT ? '' : ' disabled') + '></td>'
      + '<td><select id="r_c_' + ESC(r.kind) + '"' + (CAN_EDIT ? '' : ' disabled') + '>'
        + Object.keys(CHANNELS).map(k => '<option value="' + k + '"' + (k === r.channel ? ' selected' : '') + '>' + CHANNELS[k] + '</option>').join('') + '</select></td>'
      + '<td><textarea id="r_t_' + ESC(r.kind) + '" style="width:100%;min-height:70px;font-size:12px"' + (CAN_EDIT ? '' : ' disabled') + '>' + ESC(r.template) + '</textarea></td>'
      + '<td>' + (CAN_EDIT ? '<button class="btn sm" onclick="saveRule(\'' + ESC(r.kind) + '\')">保存</button>' : '') + '</td>'
      + '</tr>').join('')
    + '</tbody></table>';
}

async function saveRule(kind){
  try {
    const j = await post('mkt_rule_save', {kind, on: document.getElementById('r_on_' + kind).checked ? 1 : 0,
      days_before: document.getElementById('r_d_' + kind).value, channel: document.getElementById('r_c_' + kind).value,
      template: document.getElementById('r_t_' + kind).value});
    RULES = j.rules; renderRules(); msg('规则「' + kind + '」已保存', true);
  } catch (e) { msg(e.message, false); }
}

async function runAuto(){
  try {
    const j = await post('mkt_auto', {});
    STATS = j.stats; CAMPS = j.campaigns; renderKpis(); renderList();
    const parts = Object.keys(j.result).map(k => {
      const r = j.result[k];
      if (r.note) return ({birthday:'生日关怀', sleep_wake:'沉睡唤醒', lost_winback:'流失挽回'}[k] || k) + '：' + r.note;
      return ({birthday:'生日关怀', sleep_wake:'沉睡唤醒', lost_winback:'流失挽回'}[k] || k) + '：命中 ' + r.rows + ' 人，生成 ' + r.made + ' 条，即时送达 ' + r.sent + ' 条';
    });
    msg('自动关怀结果 —— ' + parts.join('；'), true);
  } catch (e) { msg(e.message, false); }
}

async function loadAll(){
  try {
    const j = await api('mkt_stats');
    STATS = j.stats; CAMPS = j.campaigns; RULES = j.rules; CHANNELS = j.channels;
    const sel = document.getElementById('fChannel');
    if (!sel.options.length) sel.innerHTML = Object.keys(CHANNELS).map(k => '<option value="' + k + '">' + CHANNELS[k] + '</option>').join('');
    renderKpis(); renderList(); renderRules();
  } catch (e) { msg(e.message, false); }
}
loadAll();
</script>
</body>
</html>
