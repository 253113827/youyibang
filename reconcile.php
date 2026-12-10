<?php
/* 有医帮 - 三单联动核销（阶段一第 4 项）
 * 核对 处方 / 收费单 / 发药单 一致性：未收费、已收费未发药、金额不一致、无处方却发药。
 * 只读核对，不改数据；发现问题跳转到收费台或药房处理。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。三单核销需要日结或报表能力 */
if (!(can('cashier_close') || can('report_view'))) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 三单核销</title>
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
.subbar { display:flex; align-items:center; gap:10px; background:#fff; padding:8px 14px; border-bottom:1px solid var(--line); position:sticky; top:var(--navh,46px); z-index:40; }
.subbar input[type=date] { padding:5px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
.wrap { padding:14px 16px 40px; }
.card { background:#fff; border:1px solid var(--line); border-radius:6px; margin-bottom:12px; }
.card h3 { margin:0; padding:10px 14px; font-size:13px; font-weight:600; border-bottom:1px solid var(--line); background:#fafbfc; border-radius:6px 6px 0 0; }
.card .body { padding:12px 14px; }
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.sm { padding:3px 10px; font-size:12px; }
/* 小按钮原先只有内边距没有底色与边框，在白卡片上看起来就是一行普通文字——
   点了才知道是按钮。补底色边框，另补 .green（费用合计卡片用了它却没定义，
   真修按钮因此丢了绿色，与「预检」按钮分不出来）。 */
.btn.sm { background:#f5f5f5; border-color:#d9d9d9; color:#333; }
.btn.green { background:var(--green); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.stats { display:grid; grid-template-columns:repeat(5,1fr); gap:12px; }
.stats div { background:#fff; border:1px solid var(--line); border-radius:6px; padding:12px; }
.stats .l { font-size:12px; color:#888; }
.stats .n { font-size:22px; font-weight:700; }
table.t { width:100%; border-collapse:collapse; font-size:12px; }
table.t th { text-align:left; padding:8px; background:#f7f8fa; border-bottom:1px solid var(--line); font-weight:600; color:#555; }
table.t td { padding:8px; border-bottom:1px solid #f4f4f4; }
table.t td.r, table.t th.r { text-align:right; }
table.t tr.clickable { cursor:pointer; }
table.t tr.clickable:hover { background:#f7faff; }
.tag { font-size:10px; border-radius:3px; padding:1px 6px; margin-right:4px; display:inline-block; }
.tag.red { background:#ffecec; color:#c0392b; }
.tag.amber { background:#fffbe6; color:#ad6800; }
.tag.gray { background:#f0f0f0; color:#777; }
.tag.green { background:#e8f8ef; color:#00875a; }
.empty { padding:30px; text-align:center; color:#aaa; font-size:13px; }
.modal { position:fixed; inset:0; background:rgba(0,0,0,.35); display:none; align-items:center; justify-content:center; z-index:80; }
.modal.on { display:flex; }
.modal .box { background:#fff; border-radius:8px; width:720px; max-height:80vh; overflow:auto; padding:16px 18px; }
.modal h3 { margin:0 0 12px; font-size:14px; }
.modal h4 { margin:14px 0 6px; font-size:12px; color:#555; }
.modal .row { display:flex; gap:20px; font-size:12px; color:#666; margin-bottom:8px; }
.modal .row b { color:#333; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<?php $NAV_CURRENT='reconcile.php'; include __DIR__.'/nav.php'; ?>

<div class="subbar">
  <input type="date" id="fdate" onchange="load()">
  <span style="font-size:12px;color:#888">核对处方、收费单、发药单三者是否一致；自检只读，合计修复需手动点一次。</span>
</div>

<div class="wrap">
  <div class="stats" id="stats"></div>
  <!-- 费用合计自检：合计不是可以单独填的字段，它由构成算出来。三处建就诊原先都不写 total_fee，
       于是挂号费在合计里消失，出现「合计比挂号费还小」这种物理上不可能的行；而自检原先把
       「只有挂号费」排除在外，正好把这类行挡在门外。四类分开报，修复通道只补不削。 -->
  <div class="card" id="feeCard" style="margin-top:12px">
    <h3>费用合计自检（合计必须由构成算出）</h3>
    <div class="body">
      <div id="feeSum" class="hint">加载中…</div>
      <div style="margin-top:8px">
        <button class="btn sm" onclick="feeFix(true)">先看要修哪些</button>
        <button class="btn green sm" onclick="feeFix(false)">按构成重算合计</button>
      </div>
    </div>
  </div>
  <div class="card" id="memCard" style="margin-top:12px">
    <h3>会员两本账（余额/积分/卡项次数 对 流水与核销明细）</h3>
    <div class="body">
      <div id="memSum" class="hint">加载中…</div>
      <div style="margin-top:8px">
        <button class="btn sm" onclick="memFix(true)">先看要修哪些</button>
        <button class="btn green sm" onclick="memFix(false)">按明细补记</button>
      </div>
      <div class="hint" style="margin-top:6px">只补不削：明细比卡上的数多才补（补的是客户的钱/次数）；明细比卡上的数少只报不动。补记也走流水，不许绕过账本。</div>
    </div>
  </div>
  <div class="card" style="margin-top:12px">
    <h3>差异清单</h3>
    <div class="body" id="list"><div class="empty">加载中…</div></div>
  </div>
</div>

<div class="modal" id="mDetail">
  <div class="box" id="mBody"></div>
</div>

<script>
var S={date:'',rows:[]};
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];});}
function money(n){return '¥'+(Math.round((parseFloat(n)||0)*100)/100).toFixed(2);}
function today(){var d=new Date();return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');}
function api(act,q){return fetch('api.php?act='+act+(q?'&'+q:''),{credentials:'same-origin'}).then(function(r){return r.json();});}
function diffTag(d){
  var cls=d==='未收费'?'red':(d.indexOf('金额不一致')===0?'amber':(d==='已收费未发药'?'amber':'gray'));
  return '<span class="tag '+cls+'">'+esc(d)+'</span>';
}
/* 费用合计自检：四类分开报——构成不符（有商品费）、合计小于挂号费、处方金额重算不符、修复待办。
   为什么单列「合计小于挂号费」：原口径把「只有挂号费」排除在外，于是「挂号费 200、合计 10」
   这类行永远查不出来。自检的豁免正好盖住了缺陷本身。 */
function loadFee(){
  var box=document.getElementById('feeSum');
  api('fee_selfcheck').then(function(r){
    if(r.error){box.innerHTML='<span style="color:#c0392b">'+esc(r.error)+'</span>';return;}
    var bad=(r.visit_mismatch||0)+(r.reg_gt_total||0)+(r.rx_mismatch||0);
    var h=(bad?'<span style="color:#c0392b">有 '+bad+' 项不符</span>':'<span style="color:#00b578">合计与构成一致</span>');
    h+=' 构成不符 '+(r.visit_mismatch||0)+' · 合计小于挂号费 '+(r.reg_gt_total||0)+' · 处方金额重算不符 '+(r.rx_mismatch||0);
    var det=[];
    (r.reg_rows||[]).slice(0,6).forEach(function(x){det.push('就诊 #'+x.id+'：挂号费 '+x.reg_fee+' > 合计 '+x.total_fee+'（差 '+x.gap+'）');});
    (r.visit_rows||[]).slice(0,6).forEach(function(x){det.push('就诊 #'+x.id+'：合计与构成差 '+x.diff);});
    if(det.length) h+='<br>'+det.map(esc).join('<br>');
    box.innerHTML=h;
  });
}
function feeFix(dry){
  if(!dry && !confirm('把「合计小于构成和」的就诊按构成重算合计？（只补不削，写审计）')) return;
  var fd=new FormData(); fd.append('act','fee_total_fix'); fd.append('dry',dry?'1':'0');
  fetch('api.php',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(r){
    if(r.error){alert(r.error);return;}
    var msg=dry?('将重算 '+r.cnt+' 条（合计 '+r.before_sum+' → '+r.after_sum+'，增加 '+r.delta+'）'):('已重算 '+r.cnt+' 条，合计增加 '+r.delta+' 元');
    alert(msg); if(!dry){loadFee();load();}
  });
}
/* 会员两本账：余额/积分/卡项次数 对 流水与核销明细。
   为什么放在对账页：这三对数都属于"钱/次数对不上"这一类，跟当日单据核对是同一件事的不同侧面。
   为什么只补不削：补的是客户的钱与次数（安全方向）；削等于把客户手里的东西拿走，减之前要有人看过。 */
function loadMem(){
  var box=document.getElementById('memSum');
  api('member_selfcheck').then(function(r){
    if(r.error){box.innerHTML='<span style="color:#c0392b">'+esc(r.error)+'</span>';return;}
    var bad=(r.mismatch||0)+(r.snap_diff||0);
    var h=(bad?'<span style="color:#c0392b">有 '+bad+' 项不符</span>':'<span style="color:#00b578">两本账一致</span>');
    h+=' 卡 '+r.cards+' 张 / 卡项单 '+r.pkg_orders+' 张';
    h+='<br>余额少记 '+(r.bal_lt_ledger||0)+'（差 '+r.bal_delta+' 元）· 余额多记 '+(r.bal_gt_ledger||0);
    h+=' · 积分少记 '+(r.pts_lt_ledger||0)+'（差 '+r.pts_delta+' 分）· 积分多记 '+(r.pts_gt_ledger||0);
    h+=' · 次数少记 '+(r.pkg_lt_uses||0)+'（差 '+r.pkg_delta+' 次）· 次数多记 '+(r.pkg_gt_uses||0);
    h+='<br>累计充值少记 '+(r.rec_lt_ledger||0)+'（差 '+r.rec_delta+' 元）· 累计充值多记 '+(r.rec_gt_ledger||0);
    h+=' · 累计消费少记 '+(r.cons_lt_ledger||0)+'（差 '+r.cons_delta+' 元）· 累计消费多记 '+(r.cons_gt_ledger||0);
    /* 等级差异单列「提示」：等级允许人工调整（可升可降），代码判不了是漏升还是人工降级，
       所以它不进「不符」计数，只提示人看一眼。 */
    h+=' · 等级与累计充值不符 '+(r.lvl_diff||0)+'（提示，人工调整也算在内）';
    h+=' · 快照不符 '+(r.snap_diff||0);
    var det=[];
    (r.rows||[]).slice(0,6).forEach(function(x){det.push('卡 '+x.card_no+'：流水累计 '+x.calc+' 元 / '+x.pts_calc+' 分，卡上 '+x.stored+' 元 / '+x.pts_stored+' 分');});
    (r.pkg_rows||[]).slice(0,6).forEach(function(x){det.push('卡项 #'+x.order_id+'：核销明细 '+x.uses+' 条，次数记 '+x.times_used+'/'+x.times_total);});
    (r.acc_rows||[]).slice(0,6).forEach(function(x){det.push('卡 '+x.card_no+'：账本累计充值 '+x.rec_calc+' / 累计消费 '+x.cons_calc+'，卡上 '+x.rec_stored+' / '+x.cons_stored+'，等级 '+x.level+'（按累计应为 '+x.lvl_calc+'）');});
    (r.snap_rows||[]).slice(0,6).forEach(function(x){det.push('卡 '+x.card_no+'：最后一条流水记余额 '+x.snap+'，卡上是 '+x.balance+'（有写路径绕过流水）');});
    if(det.length) h+='<br>'+det.map(esc).join('<br>');
    box.innerHTML=h;
  });
}
function memFix(dry){
  if(!dry && !confirm('按流水/核销明细给会员卡补记？（只补不削，补记走流水并写审计）')) return;
  var fd=new FormData(); fd.append('act','member_recon_fix'); fd.append('dry',dry?'1':'0');
  fetch('api.php',{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(r){
    if(r.error){alert(r.error);return;}
    var f=r.fixed||{}, d=r.delta||{};
    var msg=dry
      ? ('将补记：余额 '+f.bal+' 张卡 +'+d.bal+' 元、积分 '+f.pts+' 张卡 +'+d.pts+' 分、卡项次数 '+f.pkg+' 单 +'+d.pkg+' 次、累计充值 '+f.rec+' 张卡 +'+d.rec+' 元、累计消费 '+f.cons+' 张卡 +'+d.cons+' 元；另有 '+r.skipped+' 项只报不动')
      : ('已补记：余额 '+f.bal+' 张卡 +'+d.bal+' 元、积分 '+f.pts+' 张卡 +'+d.pts+' 分、卡项次数 '+f.pkg+' 单 +'+d.pkg+' 次、累计充值 '+f.rec+' 张卡 +'+d.rec+' 元、累计消费 '+f.cons+' 张卡 +'+d.cons+' 元；另有 '+r.skipped+' 项只报不动');
    alert(msg); if(!dry){loadMem();}
  });
}
function load(){
  S.date=document.getElementById('fdate').value||today();
  api('reconcile_day','date='+encodeURIComponent(S.date)).then(function(r){
    if(r.error){document.getElementById('list').innerHTML='<div class="empty">'+esc(r.error)+'</div>';return;}
    S.rows=r.rows||[];
    var c=r.cnt||{};
    document.getElementById('stats').innerHTML=
      '<div><div class="l">当日就诊（有单据）</div><div class="n">'+(c.visits||0)+'</div></div>'+
      '<div><div class="l">存在差异</div><div class="n" style="color:#c0392b">'+(c.diff||0)+'</div></div>'+
      '<div><div class="l">已收费未发药</div><div class="n" style="color:#ad6800">'+(c.paid_no_dispense||0)+'</div></div>'+
      '<div><div class="l">金额不一致</div><div class="n" style="color:#ad6800">'+(c.amount_mismatch||0)+'</div></div>'+
      '<div><div class="l">未收费</div><div class="n" style="color:#888">'+(c.unpaid||0)+'</div></div>';
    if(!S.rows.length){document.getElementById('list').innerHTML='<div class="empty">当日无差异，三单一致</div>';return;}
    var h='<table class="t"><thead><tr><th>就诊</th><th>患者</th><th>收费单</th><th class="r">已收金额</th><th class="r">当前应收</th><th>发药</th><th>差异</th><th></th></tr></thead><tbody>';
    S.rows.forEach(function(r,i){
      var ch=r.charge, dp=r.dispense;
      h+='<tr class="clickable" onclick="showDetail('+i+')">'+
        '<td>#'+r.visit.id+'</td><td>'+esc(r.visit.name)+'</td>'+
        '<td>'+esc(ch?ch.order_no:'—')+'</td>'+
        '<td class="r">'+(ch?money(ch.total):'—')+'</td>'+
        '<td class="r">'+money(r.should)+'</td>'+
        '<td>'+(dp?(dp.status==='issued'?'<span class="tag green">已发药</span>':'<span class="tag gray">已退药</span>'):'<span class="tag gray">未发药</span>')+'</td>'+
        '<td>'+r.diff.map(diffTag).join('')+'</td>'+
        '<td style="color:#2b7de1">明细 ›</td></tr>';
    });
    h+='</tbody></table>';
    document.getElementById('list').innerHTML=h;
  });
}
function showDetail(i){
  var r=S.rows[i];
  api('reconcile_visit','visit_id='+r.visit.id).then(function(d){
    if(d.error){alert(d.error);return;}
    var rc=d.reconcile, ch=rc.charge, dp=rc.dispense;
    var h='<h3>就诊 #'+rc.visit.id+' · '+esc(rc.visit.name)+' · 三单对照</h3>'+
      '<div class="row"><span>收费单 <b>'+esc(ch?ch.order_no+'（'+ch.status+'，'+money(ch.total)+'）':'无')+'</b></span>'+
      '<span>发药单 <b>'+(dp?('#'+dp.id+' '+dp.status):'无')+'</b></span>'+
      '<span>当前应收 <b>'+money(rc.should)+'</b></span></div>'+
      '<div class="row"><span>差异 <b style="color:#c0392b">'+(rc.diff.length?rc.diff.join(' / '):'无')+'</b></span></div>';
    h+='<h4>收费明细</h4>';
    if(!d.charge_items.length) h+='<div style="font-size:12px;color:#999">无</div>';
    else{
      h+='<table class="t"><thead><tr><th>项目</th><th>规格</th><th class="r">数量</th><th class="r">单价</th><th class="r">金额</th></tr></thead><tbody>';
      d.charge_items.forEach(function(x){h+='<tr><td>'+esc(x.name)+'</td><td>'+esc(x.spec)+'</td><td class="r">'+x.qty+'</td><td class="r">'+money(x.unit_price)+'</td><td class="r">'+money(x.amount)+'</td></tr>';});
      h+='</tbody></table>';
    }
    h+='<h4>发药明细</h4>';
    if(!d.dispense_items.length) h+='<div style="font-size:12px;color:#999">无</div>';
    else{
      h+='<table class="t"><thead><tr><th>药品</th><th>规格</th><th class="r">发药量</th><th class="r">已退</th></tr></thead><tbody>';
      d.dispense_items.forEach(function(x){h+='<tr><td>'+esc(x.name)+'</td><td>'+esc(x.spec)+'</td><td class="r">'+x.qty+' '+esc(x.unit)+'</td><td class="r">'+x.returned_qty+'</td></tr>';});
      h+='</tbody></table>';
    }
    h+='<div style="margin-top:14px;display:flex;gap:8px">'+
       '<button class="btn primary sm" onclick="location.href=\'charge.php\'">去收费台处理</button>'+
       '<button class="btn gray sm" onclick="closeModal()">关闭</button></div>';
    document.getElementById('mBody').innerHTML=h;
    document.getElementById('mDetail').classList.add('on');
  });
}
function closeModal(){document.getElementById('mDetail').classList.remove('on');}
document.getElementById('mDetail').addEventListener('click',function(e){if(e.target===this)closeModal();});
(function(){document.getElementById('fdate').value=today();load();loadFee();loadMem();})();
</script>
</body>
</html>
