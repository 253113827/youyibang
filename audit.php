<?php
/* 有医帮 - 操作审计（阶段二第 5 项）
 * 只读页面：按时间/操作人/动作/对象检索留痕，详情展示改动前后值与差异。
 * 权限：audit_view（admin/doctor/cashier/pharmacy 有，assistant 无）。 */
require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。审计页需要审计查看能力 */
if (!(can('audit_view'))) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 操作审计</title>
<style>
:root { --nav-blue:#33538f; --primary:#2b7de1; --green:#00b578; --warn:#d48806; --danger:#c0392b; --line:#e8e8e8; }
* { box-sizing:border-box; }
body { margin:0; font:13px/1.6 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif; background:#eef1f6; color:#333; }
button { font-family:inherit; }
.navbar { display:flex; gap:2px; align-items:center; background:var(--nav-blue); color:#fff; padding:0 14px; height:46px; position:sticky; top:0; z-index:50; box-shadow:0 1px 4px rgba(0,0,0,.15); }
.navbar .logo { display:inline-flex; align-items:center; justify-content:center; min-width:34px; height:26px; background:#fff; color:var(--nav-blue); border-radius:6px; font-weight:800; font-size:13px; margin-right:10px; padding:0 6px; }
.navbar .clinic { font-weight:700; font-size:14px; margin-right:18px; }
.navbar a { color:#c9d8ef; text-decoration:none; padding:5px 11px; border-radius:4px; font-size:13px; }
.navbar a:hover { color:#fff; }
.navbar a.act { background:rgba(255,255,255,.18); color:#fff; font-weight:600; }
.navbar .right { margin-left:auto; display:flex; align-items:center; gap:10px; }
.navbar .right .ritem { color:#c9d8ef; font-size:12px; cursor:pointer; }
.navbar .avatar-mini { width:26px; height:26px; border-radius:50%; background:#5b8bd0; display:inline-flex; align-items:center; justify-content:center; font-size:12px; }
.subbar { display:flex; align-items:center; gap:8px; background:#fff; padding:8px 14px; border-bottom:1px solid var(--line); position:sticky; top:46px; z-index:40; flex-wrap:wrap; }
.subbar input, .subbar select { padding:5px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.wrap { padding:14px; }
.card { background:#fff; border:1px solid var(--line); border-radius:6px; margin-bottom:12px; }
.card h3 { margin:0; padding:10px 14px; font-size:13px; font-weight:600; border-bottom:1px solid var(--line); background:#fafbfc; border-radius:6px 6px 0 0; display:flex; align-items:center; gap:8px; }
.card h3 .n { margin-left:auto; font-weight:400; font-size:12px; color:#888; }
.card .body { padding:0; }
table.t { width:100%; border-collapse:collapse; font-size:12px; }
table.t th { text-align:left; padding:7px 8px; background:#f7f8fa; border-bottom:1px solid var(--line); font-weight:600; color:#555; white-space:nowrap; }
table.t td { padding:7px 8px; border-bottom:1px solid #f4f4f4; vertical-align:top; }
table.t tr.row:hover { background:#f7faff; cursor:pointer; }
.tag { font-size:10px; border-radius:3px; padding:1px 5px; white-space:nowrap; }
.tag.a { background:#eaf2fd; color:#2b6cb0; }
.tag.r { background:#fde8e8; color:#c0392b; }
.tag.g { background:#e8f8ef; color:#00875a; }
.tag.y { background:#fff4e0; color:#ad6800; }
.tag.d { background:#f0f0f0; color:#777; }
.mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:11px; color:#666; }
.empty { padding:30px; text-align:center; color:#aaa; }
.modal { position:fixed; inset:0; background:rgba(0,0,0,.4); display:none; align-items:center; justify-content:center; z-index:100; }
.modal.show { display:flex; }
.modal .box { background:#fff; border-radius:10px; padding:16px; width:760px; max-width:94vw; max-height:88vh; overflow:auto; }
.modal h3 { margin:0 0 10px; font-size:15px; }
.difft { width:100%; border-collapse:collapse; font-size:12px; margin-top:6px; }
.difft th { background:#f7f8fa; padding:6px; text-align:left; border:1px solid #eee; font-weight:600; }
.difft td { padding:6px; border:1px solid #eee; vertical-align:top; }
.difft td.b { background:#fdf2f2; color:#8e2f2f; }
.difft td.a { background:#f2fbf5; color:#1e6b3f; }
.difft .fraw { font-size:10px; color:#aab; font-family:ui-monospace,Menlo,monospace; margin-top:2px; }
.kadd,.kdel,.kmod { font-size:10px; padding:1px 5px; border-radius:3px; font-weight:600; }
.kadd { background:#e8f7ee; color:#1e6b3f; }
.kdel { background:#fdecec; color:#a53c3c; }
.kmod { background:#fff5e6; color:#8a5a12; }
.kv { display:flex; gap:18px; flex-wrap:wrap; font-size:12px; color:#555; margin-bottom:8px; }
.kv b { color:#222; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=1">
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <span class="clinic">福俭堂国医馆</span>
  <a href="reception.php">门诊</a>
  <a href="index.php">医案问诊</a>
  <a href="patients.php">患者管理</a>
  <a href="appointment_admin.php">预约管理</a>
  <a href="charge.php">收费</a>
  <a href="dispense.php">药房</a>
  <a href="stock.php">库存</a>
  <a href="reconcile.php">核销</a>
  <a class="act" href="audit.php">审计</a>
  <span class="right"><span class="ritem" onclick="location.href='account.php'">我的账号</span><span class="ritem" onclick="location.href='logout.php'">退出</span><span class="avatar-mini">医</span></span>
</nav>

<div class="subbar">
  <input type="date" id="f_from" onchange="loadList()">
  <span style="font-size:12px;color:#999">至</span>
  <input type="date" id="f_to" onchange="loadList()">
  <select id="f_uid" onchange="loadList()"><option value="0">全部操作人</option></select>
  <select id="f_action" onchange="loadList()"><option value="">全部动作</option></select>
  <input id="f_kw" placeholder="关键字（摘要/账号/对象ID）" oninput="debounceList()" style="width:190px">
  <button class="btn primary" onclick="loadList()">查询</button>
  <button class="btn gray" onclick="resetFilter()">重置</button>
  <span id="roleChip" style="margin-left:auto;font-size:12px;color:#888"></span>
</div>

<div class="wrap">
  <div class="card">
    <h3>操作留痕 <span class="n" id="cnt">—</span></h3>
    <div class="body" id="list"><div class="empty">加载中…</div></div>
  </div>
</div>

<div class="modal" id="mDetail">
  <div class="box">
    <h3 id="dTitle">操作详情</h3>
    <div class="kv" id="dMeta"></div>
    <div id="dDiff"></div>
    <div style="margin-top:14px;text-align:right"><button class="btn gray" onclick="document.getElementById('mDetail').classList.remove('show')">关闭</button></div>
  </div>
</div>

<script>
var A = 'api.php?act=';
var S = { from:'', to:'', uid:0, action:'', kw:'', timer:null };
function $(id){ return document.getElementById(id); }
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];}); }
function today(){ var d=new Date(); return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); }
function daysAgo(n){ var d=new Date(Date.now()-n*86400000); return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); }
var ROLE_CN = { admin:'管理员', doctor:'医生', cashier:'收费', pharmacy:'药房', assistant:'前台' };
var ACT_CN = { opd_save:'保存病历处方', charge_pay:'收款', charge_refund:'退费', charge_void:'作废',
  cashier_close:'日结关账', dispense_issue:'发药', dispense_return:'退药', stock_in:'入库',
  stock_out:'出库', stock_adjust:'盘点', tpl_save:'存模板', tpl_del:'删模板',
  appt_call:'叫号', appt_reorder:'调序', appt_requeue:'重新排队' };
/* 病历字段中文名：审计详情里把 record.xxx 显示成「病历 · 注意事项」，原始键名留小字备查 */
var FIELD_CN = { chief_complaint:'主诉', present_illness:'现病史', allergy_history:'过敏史',
  physical_exam:'体格检查', diagnosis:'诊断', notes:'注意事项', inspection:'望诊', tcm_checklist:'四诊勾选' };
var PFX_CN = { record:'病历', rx:'处方' };
function fieldLabel(f){
  var p=String(f||'').split('.');
  if(p.length<2) return p[0];
  var pre=PFX_CN[p[0]]||p[0];
  var tail=p.slice(1).join('.');
  if(p[0]==='record') return pre+' · '+(FIELD_CN[tail]||tail);
  if(p[0]==='rx') return pre+' · '+tail;
  return pre+' · '+tail;
}

function debounceList(){ if(S.timer) clearTimeout(S.timer); S.timer=setTimeout(loadList,400); }
function resetFilter(){
  $('f_from').value = daysAgo(7); $('f_to').value = today();
  $('f_uid').value='0'; $('f_action').value=''; $('f_kw').value='';
  loadList();
}
function loadMeta(){
  fetch(A+'audit_meta').then(function(r){return r.json();}).then(function(j){
    if(!j.ok) return;
    (j.users||[]).forEach(function(u){
      var o=document.createElement('option'); o.value=u.uid;
      o.textContent=(u.username||('uid'+u.uid))+'（'+(ROLE_CN[u.role]||u.role)+'）'+u.c;
      $('f_uid').appendChild(o);
    });
    (j.actions||[]).forEach(function(a){
      var o=document.createElement('option'); o.value=a.action;
      o.textContent=(ACT_CN[a.action]||a.action)+'（'+a.c+'）';
      $('f_action').appendChild(o);
    });
  }).catch(function(){});
}
function loadList(){
  S.from=$('f_from').value; S.to=$('f_to').value;
  S.uid=+$('f_uid').value||0; S.action=$('f_action').value; S.kw=$('f_kw').value.trim();
  var q='audit_list&from='+encodeURIComponent(S.from)+'&to='+encodeURIComponent(S.to)
    +'&uid='+S.uid+'&action='+encodeURIComponent(S.action)+'&kw='+encodeURIComponent(S.kw)+'&limit=200';
  fetch(A+q).then(function(r){return r.json();}).then(function(j){
    if(j.error){ $('list').innerHTML='<div class="empty">'+esc(j.error)+'</div>'; return; }
    $('cnt').textContent = '共 '+j.cnt+' 条（显示最近 '+j.rows.length+' 条）';
    if(!j.rows.length){ $('list').innerHTML='<div class="empty">该条件下没有操作记录</div>'; return; }
    var h='<table class="t"><thead><tr><th>时间</th><th>操作人</th><th>动作</th><th>对象</th><th>摘要</th><th>差异</th><th>IP</th></tr></thead><tbody>';
    j.rows.forEach(function(r){
      var diff = r.has_diff? '<span class="tag y">有前后值</span>' : '<span class="tag d">—</span>';
      var tgt = (r.target_type||'')+'#'+(r.target_id||'')+(r.patient_name?(' · '+esc(r.patient_name)):'');
      h+='<tr class="row" onclick="openDetail('+r.id+')">'
        +'<td class="mono">'+esc(r.created_at)+'</td>'
        +'<td>'+esc(r.username||('uid'+r.uid))+' <span class="tag a">'+esc(ROLE_CN[r.role]||r.role)+'</span></td>'
        +'<td>'+esc(ACT_CN[r.action]||r.action)+'</td>'
        +'<td>'+tgt+'</td>'
        +'<td>'+esc(r.summary||'—')+'</td>'
        +'<td>'+diff+'</td>'
        +'<td class="mono">'+esc(r.ip||'')+'</td></tr>';
    });
    h+='</tbody></table>';
    $('list').innerHTML=h;
  }).catch(function(){ $('list').innerHTML='<div class="empty">加载失败</div>'; });
}
function fmtVal(v){
  if(v===null||v===undefined) return '（空）';
  if(typeof v==='object') return JSON.stringify(v);
  var s=String(v); return s===''?'（空）':s;
}
function openDetail(id){
  fetch(A+'audit_get&id='+id).then(function(r){return r.json();}).then(function(j){
    if(!j.ok) return;
    var L=j.log;
    $('dTitle').textContent = '操作详情 #'+L.id;
    $('dMeta').innerHTML = '<div>时间 <b>'+esc(L.created_at)+'</b></div>'
      +'<div>操作人 <b>'+esc(L.username||('uid'+L.uid))+'</b> <span class="tag a">'+esc(ROLE_CN[L.role]||L.role)+'</span></div>'
      +'<div>动作 <b>'+esc(ACT_CN[L.action]||L.action)+'</b></div>'
      +'<div>对象 <b>'+esc(L.target_type)+'#'+esc(L.target_id)+'</b></div>'
      +'<div>患者 <b>'+esc(L.patient_name||'—')+'</b> 就诊 <b>#'+L.visit_id+'</b></div>'
      +'<div>IP <b class="mono">'+esc(L.ip||'—')+'</b></div>';
    var d=L.diff_json||[];
    if(!d.length){
      $('dDiff').innerHTML = '<p style="font-size:12px;color:#888">该操作无字段级差异（或属单据类动作，前后值见摘要）。</p>';
      return;
    }
    var h='<div style="font-size:12px;color:#555;margin-top:6px">字段级差异（'+d.length+' 处）</div>';
    h+='<table class="difft"><thead><tr><th style="width:150px">字段</th><th style="width:56px">类型</th><th>改动前</th><th>改动后</th></tr></thead><tbody>';
    d.forEach(function(x){
      var k=x.kind||'mod';
      var kb = k==='add' ? '<span class="kadd">新增</span>' : (k==='del' ? '<span class="kdel">删除</span>' : '<span class="kmod">修改</span>');
      h+='<tr><td>'+esc(fieldLabel(x.field))+'<div class="fraw">'+esc(x.field)+'</div></td><td>'+kb+'</td><td class="b">'+esc(fmtVal(x.before))+'</td><td class="a">'+esc(fmtVal(x.after))+'</td></tr>';
    });
    h+='</tbody></table>';
    $('dDiff').innerHTML=h;
    $('mDetail').classList.add('show');
  }).catch(function(){});
}
(function(){
  resetFilter();
  loadMeta();
  fetch(A+'perm_info').then(function(r){return r.json();}).then(function(j){
    if(j.ok && j.user) $('roleChip').textContent='当前账号 '+(j.user.username||'—')+' · '+(ROLE_CN[j.user.role]||j.user.role);
  }).catch(function(){});
})();
</script>
</body>
</html>
