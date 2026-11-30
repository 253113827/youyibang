<?php
/* 有医帮 - 药房发药台（阶段一第 3 项）
 * 流程：已收款就诊 → 应发清单（含库存可用性）→ 发药扣库存 → 发药单 → 退药回库。
 * 规则：未收费不可发药；库存不足或缺药品字典时阻断，不允许半截发药。 */
require __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。药房发药台需要发药能力 */
if (!(can('dispense'))) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 药房发药</title>
<link rel="stylesheet" href="assets/style.css?v=2">
<style>
:root { --nav-blue:#33538f; --primary:#2b7de1; --green:#00b578; --warn:#d48806; --danger:#c0392b; --line:#e8e8e8; }
* { box-sizing:border-box; }
body { margin:0; font:13px/1.6 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif; background:#eef1f6; color:#333; }
button { font-family:inherit; }
.navbar { display:flex; gap:2px; align-items:center; background:var(--nav-blue); color:#fff; padding:0 14px; height:46px; position:sticky; top:0; z-index:50; box-shadow:0 1px 4px rgba(0,0,0,.15); }
.navbar .logo { display:inline-flex; align-items:center; justify-content:center; min-width:34px; height:26px; background:#fff; color:var(--nav-blue); border-radius:6px; font-weight:800; font-size:13px; margin-right:10px; padding:0 6px; }
.navbar .clinic { font-weight:700; font-size:14px; margin-right:18px; }
.navbar a, .navbar span.mod { color:#c9d8ef; text-decoration:none; padding:5px 11px; border-radius:4px; font-size:13px; }
.navbar a:hover { color:#fff; }
.navbar a.act { background:rgba(255,255,255,.18); color:#fff; font-weight:600; }
.navbar .mod.dis { opacity:.55; }
.navbar .right { margin-left:auto; display:flex; align-items:center; gap:10px; }
.navbar .right .ritem { color:#c9d8ef; font-size:12px; cursor:pointer; }
.navbar .avatar-mini { width:26px; height:26px; border-radius:50%; background:#5b8bd0; display:inline-flex; align-items:center; justify-content:center; font-size:12px; }
.subbar { display:flex; align-items:center; gap:10px; background:#fff; padding:8px 14px; border-bottom:1px solid var(--line); position:sticky; top:46px; z-index:40; }
.subbar input[type=date] { padding:5px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
.workspace { display:grid; grid-template-columns:280px 1fr 300px; height:calc(100vh - 88px); }
.col { overflow-y:auto; background:#fff; }
.col.left { border-right:1px solid var(--line); }
.col.mid { padding:14px 16px 40px; }
.col.right { border-left:1px solid var(--line); padding:12px; }
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.green { background:var(--green); color:#fff; }
.btn.red { background:var(--danger); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.btn.sm { padding:3px 10px; font-size:12px; }
.btn[disabled] { opacity:.5; cursor:not-allowed; }
.qitem { padding:9px 12px; border-bottom:1px solid #f2f2f2; cursor:pointer; }
.qitem:hover { background:#f7faff; }
.qitem.on { background:#eaf2fd; border-left:3px solid var(--primary); padding-left:9px; }
.qitem .n { font-weight:600; font-size:13px; }
.qitem .m { font-size:11px; color:#999; margin-top:2px; }
.tag { font-size:10px; border-radius:3px; padding:1px 5px; margin-left:4px; }
.tag.wait { background:#fff2e8; color:#d4380d; }
.tag.done { background:#e8f8ef; color:#00875a; }
.tag.ret { background:#f0f0f0; color:#888; }
.empty { padding:30px; text-align:center; color:#aaa; font-size:13px; }
.card { background:#fff; border:1px solid var(--line); border-radius:6px; margin-bottom:12px; }
.card h3 { margin:0; padding:10px 14px; font-size:13px; font-weight:600; border-bottom:1px solid var(--line); background:#fafbfc; border-radius:6px 6px 0 0; }
.card .body { padding:12px 14px; }
.kv { display:flex; gap:16px; font-size:13px; flex-wrap:wrap; }
.kv div { color:#666; }
.kv b { color:#333; }
table.t { width:100%; border-collapse:collapse; font-size:12px; }
table.t th { text-align:left; padding:7px 8px; background:#f7f8fa; border-bottom:1px solid var(--line); font-weight:600; color:#555; }
table.t td { padding:7px 8px; border-bottom:1px solid #f4f4f4; }
table.t td.r, table.t th.r { text-align:right; }
.warnline { background:#fffbe6; border:1px solid #ffe58f; color:#ad6800; padding:8px 12px; border-radius:4px; font-size:12px; margin-top:8px; }
.okline { background:#f6fdf9; border:1px solid #b7e0c9; color:#00875a; padding:8px 12px; border-radius:4px; font-size:12px; margin-top:8px; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=1">
<link rel="stylesheet" href="assets/mobile-3col.css?v=1">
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
  <a class="act" href="dispense.php">药房</a>
  <?php if (can('decoction_view')): ?><a href="decoction.php">代煎快递</a><?php endif; ?>
  <?php if (can('therapy_view')): ?><a href="therapy.php">理疗执行</a><?php endif; ?>
  <?php if (can('trace_view')): ?><a href="trace.php">追溯码</a><?php endif; ?>
  <a href="stock.php">库存</a>
  <a href="reconcile.php">核销</a>
  <span class="right"><span class="ritem" onclick="location.href='account.php'">我的账号</span><span class="ritem" onclick="location.href='logout.php'">退出</span><span class="avatar-mini">医</span></span>
</nav>

<div class="subbar">
  <input type="date" id="fdate" onchange="switchDate(this.value)">
  <span style="font-size:12px;color:#888">只列已收款就诊；未收费不可发药。</span>
</div>

<div class="workspace">
  <div class="col left" id="queue"><div class="empty">加载中…</div></div>
  <div class="col mid" id="mid"><div class="empty">← 从左侧选择已收款就诊开始发药</div></div>
  <div class="col right">
    <div class="card"><h3>今日发药</h3><div class="body" id="stat"><div class="empty">加载中…</div></div></div>
  </div>
</div>

<script>
var S={date:'',vid:0,preview:null};
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];});}
function num(n){n=parseFloat(n)||0;return (Math.round(n*100)/100).toString();}
function money(n){return '¥'+(Math.round((parseFloat(n)||0)*100)/100).toFixed(2);}
function today(){var d=new Date();return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');}
function api(act,q){return fetch('api.php?act='+act+(q?'&'+q:''),{credentials:'same-origin'}).then(function(r){return r.json();});}
function apiPost(act,body){var f=new FormData();f.append('act',act);for(var k in body)f.append(k,body[k]);return fetch('api.php',{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json();});}
function toast(m,e){var d=document.createElement('div');d.textContent=m;d.style.cssText='position:fixed;left:50%;top:60px;transform:translateX(-50%);z-index:99;padding:8px 16px;border-radius:4px;font-size:13px;color:#fff;background:'+(e?'#c0392b':'#00b578');document.body.appendChild(d);setTimeout(function(){d.remove();},2400);}
function switchDate(d){S.date=d;S.vid=0;loadQueue();loadStat();}

function loadQueue(){
  api('dispense_queue','date='+encodeURIComponent(S.date)).then(function(r){
    if(r.error){toast(r.error,1);return;}
    var rows=r.rows||[];
    var h='';
    if(!rows.length) h='<div class="empty">当日暂无已收款就诊</div>';
    rows.forEach(function(x){
      var st=x.disp_status;
      var tag=st==='issued'?'<span class="tag done">已发药</span>':(st==='returned'?'<span class="tag ret">已退药</span>':'<span class="tag wait">待发药</span>');
      h+='<div class="qitem'+(x.id===S.vid?' on':'')+'" onclick="selectVisit('+x.id+')">'+
        '<div class="n">'+esc(x.name)+' <span style="font-weight:400;color:#888;font-size:11px">'+esc(x.gender)+' '+esc(x.age)+'</span>'+tag+'</div>'+
        '<div class="m">'+esc(x.phone||'无手机')+' · 收费 '+esc(x.charge_no||'—')+' '+money(x.charge_total)+' · 处方 '+x.rx_cnt+' 张</div></div>';
    });
    document.getElementById('queue').innerHTML=h;
    if(S.vid===0 && rows.length) selectVisit(rows[0].id);
  });
}
function selectVisit(vid){
  S.vid=vid;
  document.querySelectorAll('.qitem').forEach(function(el){el.classList.remove('on');});
  api('dispense_preview','visit_id='+vid).then(function(r){
    if(r.error){toast(r.error,1);return;}
    S.preview=r;renderMid();
  });
}
function renderMid(){
  var p=S.preview, dp=p.dispense, ch=p.charge;
  var issued=dp&&dp.status==='issued', returned=dp&&dp.status==='returned';
  var h='<div class="card"><h3>就诊信息</h3><div class="body"><div class="kv">'+
    '<div>患者 <b>'+esc(p.patient.name)+'</b> '+esc(p.patient.gender)+' '+esc(p.patient.age)+'</div>'+
    '<div>手机 <b>'+esc(p.patient.phone||'—')+'</b></div>'+
    '<div>就诊#<b>'+p.visit_id+'</b></div>'+
    '<div>收费 <b>'+(ch?esc(ch.order_no)+' '+money(ch.total)+'（'+esc(ch.status)+'）':'无')+'</b></div>'+
    '</div></div></div>';

  h+='<div class="card"><h3>应发清单</h3><div class="body">';
  if(!p.items.length) h+='<div class="empty">该就诊没有处方药品</div>';
  else{
    h+='<table class="t"><thead><tr><th>药品</th><th>规格</th><th class="r">应发量</th><th class="r">当前库存</th><th>状态</th></tr></thead><tbody>';
    var allOk=true;
    p.items.forEach(function(it){
      var st=!it.matched?'<span style="color:#c0392b">药品字典缺建档</span>':(it.enough?'<span style="color:#00875a">可发</span>':'<span style="color:#c0392b">库存不足</span>');
      if(!it.matched||!it.enough) allOk=false;
      h+='<tr><td>'+esc(it.name)+'</td><td>'+esc(it.spec||'—')+'</td><td class="r">'+num(it.qty)+' '+esc(it.unit)+'</td>'+
         '<td class="r">'+(it.stock==null?'—':num(it.stock))+'</td><td>'+st+'</td></tr>';
    });
    h+='</tbody></table>';
    if(!allOk) h+='<div class="warnline">存在不可发项：药品未建档或库存不足，请先处理后再发药。</div>';
    if(!issued&&!returned){
      h+='<div style="margin-top:12px"><button class="btn green" '+(allOk?'':'disabled')+' onclick="doIssue()">确认发药</button></div>';
    }
  }
  h+='</div></div>';

  if(issued){
    h+='<div class="card"><h3>发药单</h3><div class="body"><div class="okline">已发药 · 发药时间 '+esc(dp.issued_at||'')+' · 操作人 '+esc(dp.operator||'—')+'</div>'+
      '<div style="margin-top:10px"><button class="btn red sm" onclick="doReturn()">整单退药回库</button></div></div></div>';
  } else if(returned){
    h+='<div class="card"><h3>发药单</h3><div class="body"><div class="okline" style="background:#fafafa;border-color:#ddd;color:#888">已退药 · 退药时间 '+esc(dp.returned_at||'')+'</div></div></div>';
  }
  document.getElementById('mid').innerHTML=h;
}
function doIssue(){
  if(!confirm('确认发药？将按效期先到期先出扣减库存。'))return;
  apiPost('dispense_issue',{visit_id:S.vid}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast('发药完成，共 '+r.items+' 项');selectVisit(S.vid);loadQueue();loadStat();
  });
}
function doReturn(){
  var reason=prompt('退药原因（可留空）：','');
  if(reason===null)return;
  apiPost('dispense_return',{order_id:S.preview.dispense.id,reason:reason}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast('已退药回库');selectVisit(S.vid);loadQueue();loadStat();
  });
}
function loadStat(){
  api('dispense_list','date='+encodeURIComponent(S.date)).then(function(r){
    if(r.error)return;
    var rows=r.rows||[];
    var issued=rows.filter(function(x){return x.status==='issued';}).length;
    var ret=rows.filter(function(x){return x.status==='returned';}).length;
    document.getElementById('stat').innerHTML=
      '<div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px dashed #f0f0f0"><span>已发药</span><b style="color:#00875a">'+issued+' 单</b></div>'+
      '<div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px dashed #f0f0f0"><span>已退药</span><b style="color:#888">'+ret+' 单</b></div>'+
      '<div style="display:flex;justify-content:space-between;padding:6px 0"><span>发药单总数</span><b>'+rows.length+'</b></div>';
  });
}
(function(){S.date=today();document.getElementById('fdate').value=S.date;loadQueue();loadStat();})();
</script>
<script src="assets/mobile-3col.js?v=1"></script>
</body>
</html>
