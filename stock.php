<?php
/* 有医帮 - 药品库存台账（阶段一第 2 项）
 * 能力：药品台账、批次与效期、入库/出库/盘点、流水追溯、低库存与近效期预警。
 * 原则：库存只能由流水驱动，页面不直接改 stock。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。库存台账需要库存或药品主数据能力 */
if (!(can('stock_edit') || can('drug_master'))) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 药品库存</title>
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
.subbar .search { display:flex; }
.subbar .search input { width:240px; padding:6px 10px; border:1px solid #d9d9d9; border-radius:4px 0 0 4px; font:inherit; outline:none; }
.subbar .search button { border:1px solid var(--primary); background:var(--primary); color:#fff; border-radius:0 4px 4px 0; padding:0 12px; cursor:pointer; }
.subbar label.chk { font-size:12px; color:#666; display:flex; align-items:center; gap:4px; }
.workspace { display:grid; grid-template-columns:300px 1fr 280px; height:calc(100vh - 88px); }
.col { overflow-y:auto; background:#fff; }
.col.left { border-right:1px solid var(--line); }
.col.mid { padding:14px 16px 40px; }
.col.right { border-left:1px solid var(--line); padding:12px; }
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.green { background:var(--green); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.btn.red { background:var(--danger); color:#fff; }
.btn.sm { padding:3px 10px; font-size:12px; }
.ditem { padding:8px 12px; border-bottom:1px solid #f2f2f2; cursor:pointer; }
.ditem:hover { background:#f7faff; }
.ditem.on { background:#eaf2fd; border-left:3px solid var(--primary); padding-left:9px; }
.ditem .n { font-weight:600; font-size:13px; }
.ditem .m { font-size:11px; color:#999; margin-top:2px; }
.ditem .s { float:right; font-weight:600; }
.tag { font-size:10px; border-radius:3px; padding:1px 5px; margin-left:4px; }
.tag.low { background:#fff2e8; color:#d4380d; }
.tag.out { background:#ffecec; color:#c0392b; }
.tag.near { background:#fffbe6; color:#ad6800; }
.tag.exp { background:#f0f0f0; color:#888; }
.tag.unp { background:#e6f4ff; color:#0958d9; border:1px solid #91caff; }
.empty { padding:30px; text-align:center; color:#aaa; font-size:13px; }
.card { background:#fff; border:1px solid var(--line); border-radius:6px; margin-bottom:12px; }
.card h3 { margin:0; padding:10px 14px; font-size:13px; font-weight:600; border-bottom:1px solid var(--line); background:#fafbfc; border-radius:6px 6px 0 0; }
.card .body { padding:12px 14px; }
.kv { display:flex; gap:18px; font-size:13px; flex-wrap:wrap; }
.kv div { color:#666; }
.kv b { color:#333; }
table.t { width:100%; border-collapse:collapse; font-size:12px; }
table.t th { text-align:left; padding:6px 8px; background:#f7f8fa; border-bottom:1px solid var(--line); font-weight:600; color:#555; }
table.t td { padding:6px 8px; border-bottom:1px solid #f4f4f4; }
table.t td.r, table.t th.r { text-align:right; }
.opbox { display:grid; grid-template-columns:repeat(3,1fr); gap:10px; }
.opbox .grp { border:1px solid #eee; border-radius:6px; padding:10px; }
.opbox h4 { margin:0 0 8px; font-size:12px; font-weight:600; color:#444; }
.opbox label { font-size:11px; color:#888; display:block; margin:6px 0 2px; }
.opbox input, .opbox select { width:100%; padding:5px 7px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; font-size:12px; outline:none; }
.opbox input:focus, .opbox select:focus { border-color:var(--primary); }
.opbox .btn { width:100%; margin-top:8px; }
.albox .row { display:flex; justify-content:space-between; padding:6px 0; border-bottom:1px dashed #f0f0f0; font-size:12px; }
.albox .n { font-size:20px; font-weight:700; }
.modal { position:fixed; inset:0; background:rgba(0,0,0,.35); display:none; align-items:center; justify-content:center; z-index:80; }
.modal.on { display:flex; }
.modal .box { background:#fff; border-radius:8px; width:420px; padding:16px 18px; }
.modal h3 { margin:0 0 12px; font-size:14px; }
.modal .f { margin-bottom:10px; }
.modal .f label { font-size:12px; color:#666; display:block; margin-bottom:3px; }
.modal .f input, .modal .f select { width:100%; padding:6px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<?php $NAV_CURRENT='stock.php'; include __DIR__.'/nav.php'; ?>

<div class="subbar">
  <div class="search">
    <input id="fkw" placeholder="药品名称 / 规格 / 厂家" oninput="loadList()">
    <button onclick="loadList()">查询</button>
  </div>
  <label class="chk"><input type="checkbox" id="falert" onchange="loadList()"> 只看预警</label>
  <label class="chk"><input type="checkbox" id="funp" onchange="loadList()"> 只看未定价</label>
  <button class="btn sm" style="margin-left:auto" onclick="openHerbPrices()">药材报价</button>
  <button class="btn primary sm" onclick="openDrugModal(0)">＋ 新增药品</button>
</div>

<div class="workspace">
  <div class="col left" id="list"><div class="empty">加载中…</div></div>
  <div class="col mid" id="mid"><div class="empty">← 从左侧选择药品查看库存与批次</div></div>
  <div class="col right">
    <div class="card albox">
      <h3>库存预警</h3>
      <div class="body" id="alerts"><div class="empty">加载中…</div></div>
      <!-- 勾稽自检：库存是「只能由流水驱动」的设计，得有个东西证明它没被绕过。
           总账/流水连续性/批次/负数四类分开报，口径在结果里照抄，不让人猜。 -->
      <div class="body" style="border-top:1px solid #f0f0f0">
        <button class="btn sm" onclick="stockChk()">勾稽自检</button>
        <div id="chkOut" class="hint" style="margin-top:6px"></div>
      </div>
    </div>
  </div>
</div>

<!-- 药材报价与饮片档案：报价表原先只有一个批量取价接口，548 味药在页面上根本看不见，
     于是「有价无药 527 味」「91 条中药条目全部无档案」这种结构性问题只能靠连库查才发现。
     这里把两本账并排放：报价表每行标出「是否已建档」，改价/补档都在这一处做。 -->
<div class="modal" id="herbModal">
  <div class="box" style="width:860px;max-width:96vw">
    <h3>药材报价与饮片档案</h3>
    <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px;flex-wrap:wrap">
      <input id="hbKw" placeholder="药名 / 供应商" style="padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;width:200px" oninput="loadHerbPrices(1)">
      <select id="hbSup" style="padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;width:180px" onchange="loadHerbPrices(1)"></select>
      <button class="btn gray sm" onclick="loadHerbPrices(1)">查询</button>
      <button class="btn green sm" onclick="herbArchiveSync(false)">补建饮片档案（方上用药）</button>
      <button class="btn outline sm" onclick="herbArchiveSync(true)">先看要建哪些</button>
    </div>
    <div id="hbLedger" class="hint" style="margin-bottom:8px"></div>
    <div style="max-height:52vh;overflow:auto;border:1px solid var(--line);border-radius:4px">
      <table class="t"><thead><tr><th>药名</th><th>供应商</th><th class="r">报价(元/克)</th><th>单位</th><th>档案</th><th>更新时间</th><th></th></tr></thead>
        <tbody id="hbRows"><tr><td colspan="7" class="empty">加载中…</td></tr></tbody></table>
    </div>
    <div style="display:flex;gap:8px;align-items:center;margin-top:8px">
      <span id="hbPager" class="hint"></span>
      <button class="btn gray" style="margin-left:auto" onclick="closeHerbPrices()">关闭</button>
    </div>
  </div>
</div>

<div class="modal" id="drugModal">
  <div class="box">
    <h3 id="dmTitle">新增药品</h3>
    <input type="hidden" id="dmId" value="0">
    <div class="f"><label>药品名称 *</label><input id="dmName"></div>
    <div class="f"><label>规格</label><input id="dmSpec"></div>
    <div class="f"><label>厂家</label><input id="dmManu"></div>
    <div class="f"><label>类型</label><select id="dmType"><option value="western">西药</option><option value="chinese">中药</option></select></div>
    <div class="f"><label>单位</label><input id="dmUnit" placeholder="盒 / 瓶 / g"></div>
    <div class="f"><label>售价（元）</label><input id="dmPrice" type="number" step="0.01" min="0"></div>
    <div class="f"><label>低库存阈值（0 = 不预警）</label><input id="dmMin" type="number" step="0.01" min="0"></div>
    <div style="display:flex;gap:8px;margin-top:12px">
      <button class="btn primary" onclick="saveDrug()">保存</button>
      <button class="btn gray" onclick="closeDrugModal()">取消</button>
    </div>
  </div>
</div>

<script>
var S = { kw:'', alert:false, drugId:0, list:[], detail:null };
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];});}
function num(n){n=parseFloat(n)||0;return (Math.round(n*100)/100).toString();}
function today(){var d=new Date();return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0');}
function api(act,q){return fetch('api.php?act='+act+(q?'&'+q:''),{credentials:'same-origin'}).then(function(r){return r.json();});}
function apiPost(act,body){var f=new FormData();f.append('act',act);for(var k in body)f.append(k,body[k]);return fetch('api.php',{method:'POST',body:f,credentials:'same-origin'}).then(function(r){return r.json();});}
function toast(m,e){var d=document.createElement('div');d.textContent=m;d.style.cssText='position:fixed;left:50%;top:60px;transform:translateX(-50%);z-index:99;padding:8px 16px;border-radius:4px;font-size:13px;color:#fff;background:'+(e?'#c0392b':'#00b578');document.body.appendChild(d);setTimeout(function(){d.remove();},2200);}
function tagOf(a){var m={'低库存':'low','缺货':'out','已过期':'exp'};var cls=m[a]||(a.indexOf('近效期')===0?'near':'low');return '<span class="tag '+cls+'">'+esc(a)+'</span>';}

function loadList(){
  S.kw=(document.getElementById('fkw').value||'').trim();
  S.alert=document.getElementById('falert').checked;
  S.unp=document.getElementById('funp').checked;
  var q='limit=300'+(S.kw?'&kw='+encodeURIComponent(S.kw):'')+(S.alert?'&alert=1':'')+(S.unp?'&unpriced=1':'');
  api('stock_list',q).then(function(r){
    if(r.error){toast(r.error,1);return;}
    S.list=r.rows||[];
    var h='';
    if(!S.list.length) h='<div class="empty">无匹配药品</div>';
    S.list.forEach(function(d){
      var tg=(d.alerts||[]).map(tagOf).join('')+(d.unpriced?'<span class="tag unp">未定价</span>':'');
      /* 显示可发量（未过期批次）而不是总账：判据与扣减同一本账，两栏不一致时把总账标出来，
       * 免得药房看到「0」以为没药（线上柴胡总账 0、实物 300）。 */
      var av=parseFloat(d.avail)||0, st=parseFloat(d.stock)||0;
      var sTxt=num(av)+' '+esc(d.unit||'')+(Math.abs(st-av)>0.005?'<span style="font-size:10px;color:#999;font-weight:400"> 总账 '+num(st)+'</span>':'');
      h+='<div class="ditem'+(d.id===S.drugId?' on':'')+'" onclick="selectDrug('+d.id+')">'+
         '<div class="s" style="color:'+(av<=0?'#c0392b':'#333')+'">'+sTxt+'</div>'+
         '<div class="n">'+esc(d.name)+tg+'</div>'+
         '<div class="m">'+esc(d.spec||'—')+' · '+esc(d.manufacturer||'—')+'</div></div>';
    });
    document.getElementById('list').innerHTML=h;
    var c=r.cnt||{};
    document.getElementById('alerts').innerHTML=
      '<div class="row"><span>缺货</span><b class="n" style="color:#c0392b">'+(c.out||0)+'</b></div>'+
      '<div class="row"><span>低库存</span><b class="n" style="color:#d4380d">'+(c.low||0)+'</b></div>'+
      '<div class="row"><span>近效期</span><b class="n" style="color:#ad6800">'+(c.near||0)+'</b></div>'+
      '<div class="row"><span>已过期</span><b class="n" style="color:#888">'+(c.expired||0)+'</b></div>'+
      '<div class="row"><span>未定价</span><b class="n" style="color:#0958d9">'+(c.unpriced||0)+'</b></div>'+
      '<div class="row"><span>药品总数</span><b>'+(c.total||0)+'</b></div>';
    if(S.drugId===0 && S.list.length) selectDrug(S.list[0].id);
  });
}

function selectDrug(id){
  S.drugId=id;
  document.querySelectorAll('.ditem').forEach(function(el){el.classList.remove('on');});
  Promise.all([api('stock_batches','drug_id='+id), api('stock_moves','drug_id='+id+'&limit=30')]).then(function(res){
    var b=res[0].rows||[], mv=res[1].rows||[];
    var d=S.list.filter(function(x){return x.id===id;})[0]||{};
    S.detail=d;
    renderMid(d,b,mv);
    loadList();
  });
}

function renderMid(d,b,mv){
  /* 批次可用量在页面上自己算一遍：可发=未过期且有剩余，已过期=过期仍有剩余。
   * 这两栏必须跟发药判据一致，否则页面看着有药、发药却被拒（或反过来）。 */
  var t0=today();
  var avail=0, expq=0;
  (b||[]).forEach(function(x){
    var r=parseFloat(x.remain)||0; if(r<=0) return;
    var e=x.expire_date||'';
    if(e===''||e>=t0) avail+=r; else expq+=r;
  });
  var st=parseFloat(d.stock)||0;
  var h='<div class="card"><h3>库存概览 <span style="font-weight:400;color:#999;font-size:11px">'+esc(d.name)+'</span>'+
        '<button class="btn gray sm" style="float:right;margin-top:-2px" onclick="openDrugModal('+d.id+')">编辑药品</button></h3><div class="body">'+
        '<div class="kv"><div>可发量 <b style="font-size:18px;color:'+(avail<=0?'#c0392b':'#333')+'">'+num(avail)+' '+esc(d.unit||'')+'</b></div>'+
        '<div>总账库存 <b>'+num(st)+' '+esc(d.unit||'')+'</b></div>'+
        '<div>已过期 <b style="color:'+(expq>0?'#c0392b':'#999')+'">'+num(expq)+' '+esc(d.unit||'')+'</b></div>'+
        '<div>低库存阈值 <b>'+num(d.min_stock)+'</b></div>'+
        '<div>售价 <b>¥'+num(d.price)+'</b></div>'+
        '<div>批次 <b>'+b.length+'</b></div>'+
        '<div>类型 <b>'+(d.type==='chinese'?'中药':'西药')+'</b></div></div>'+
        (d.alerts&&d.alerts.length?'<div style="margin-top:8px">'+d.alerts.map(tagOf).join('')+'</div>':'')+
        '</div></div>';

  h+='<div class="card"><h3>出入库操作</h3><div class="body"><div class="opbox">'+
     '<div class="grp"><h4>入库</h4>'+
     '<label>数量</label><input id="inQty" type="number" step="0.01" min="0">'+
     '<label>批次号</label><input id="inBatch">'+
     '<label>效期</label><input id="inExp" type="date">'+
     '<label>进价</label><input id="inCost" type="number" step="0.0001" min="0">'+
     '<label>供应商</label><input id="inSup">'+
     '<button class="btn green sm" onclick="doStockIn()">确认入库</button></div>'+
     '<div class="grp"><h4>出库</h4>'+
     '<label>数量</label><input id="outQty" type="number" step="0.01" min="0">'+
     '<label>类型</label><select id="outType"><option value="use">领用</option><option value="loss">报损</option><option value="return_supplier">退供应商</option></select>'+
     '<label>备注</label><input id="outNote">'+
     '<button class="btn primary sm" onclick="doStockOut()">确认出库</button></div>'+
     '<div class="grp"><h4>盘点</h4>'+
     '<label>实盘数量</label><input id="adjQty" type="number" step="0.01" min="0">'+
     '<label>备注</label><input id="adjNote">'+
     '<button class="btn gray sm" onclick="doAdjust()">确认盘点</button></div>'+
     '</div></div></div>';

  h+='<div class="card"><h3>批次与效期</h3><div class="body">';
  if(!b.length) h+='<div class="empty">暂无批次</div>';
  else{
    h+='<table class="t"><thead><tr><th>批次号</th><th>供应商</th><th class="r">入库量</th><th class="r">可用</th><th class="r">进价</th><th>效期</th><th>入库时间</th></tr></thead><tbody>';
    b.forEach(function(x){
      var exp=x.expire_date||'—';
      var cls='';
      if(x.expire_date){var left=Math.floor((new Date(x.expire_date)-new Date())/86400000);cls=left<0?'color:#888':(left<=90?'color:#ad6800':'');}
      h+='<tr><td>'+esc(x.batch_no||'—')+'</td><td>'+esc(x.supplier||'—')+'</td><td class="r">'+num(x.qty)+'</td><td class="r" style="font-weight:600">'+num(x.remain)+'</td><td class="r">¥'+num(x.cost_price)+'</td><td style="'+cls+'">'+esc(exp)+'</td><td style="color:#999">'+esc((x.in_at||'').slice(0,16))+'</td></tr>';
    });
    h+='</tbody></table>';
  }
  h+='</div></div>';

  h+='<div class="card"><h3>出入库流水（最近 30 条）</h3><div class="body">';
  if(!mv.length) h+='<div class="empty">暂无流水</div>';
  else{
    var tn={in:'入库',dispense:'发药',dispense_return:'退药',use:'领用',loss:'报损',adjust:'盘点',return_supplier:'退供应商'};
    h+='<table class="t"><thead><tr><th>时间</th><th>类型</th><th class="r">变动</th><th class="r">变动前</th><th class="r">变动后</th><th>备注</th><th>操作人</th></tr></thead><tbody>';
    mv.forEach(function(m){
      var q=parseFloat(m.qty)||0;
      h+='<tr><td style="color:#999">'+esc((m.created_at||'').slice(0,16))+'</td><td>'+(tn[m.type]||m.type)+'</td>'+
         '<td class="r" style="color:'+(q<0?'#c0392b':'#00875a')+';font-weight:600">'+(q>0?'+':'')+num(q)+'</td>'+
         '<td class="r">'+num(m.before_stock)+'</td><td class="r">'+num(m.after_stock)+'</td>'+
         '<td>'+esc(m.note||'—')+'</td><td>'+esc(m.operator||'—')+'</td></tr>';
    });
    h+='</tbody></table>';
  }
  h+='</div></div>';
  document.getElementById('mid').innerHTML=h;
}

function doStockIn(){
  var q=parseFloat(document.getElementById('inQty').value||0);
  if(!(q>0)){toast('入库数量必须大于 0',1);return;}
  apiPost('stock_in',{drug_id:S.drugId,qty:q,batch_no:document.getElementById('inBatch').value,
    expire_date:document.getElementById('inExp').value,cost_price:parseFloat(document.getElementById('inCost').value||0),
    supplier:document.getElementById('inSup').value,note:'入库'}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast('入库成功，当前库存 '+num(r.stock));selectDrug(S.drugId);
  });
}
function doStockOut(){
  var q=parseFloat(document.getElementById('outQty').value||0);
  if(!(q>0)){toast('出库数量必须大于 0',1);return;}
  apiPost('stock_out',{drug_id:S.drugId,qty:q,type:document.getElementById('outType').value,note:document.getElementById('outNote').value}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast('出库成功，当前库存 '+num(r.stock));selectDrug(S.drugId);
  });
}
function doAdjust(){
  var q=parseFloat(document.getElementById('adjQty').value);
  if(isNaN(q)||q<0){toast('请填写实盘数量',1);return;}
  apiPost('stock_adjust',{drug_id:S.drugId,qty_actual:q,note:document.getElementById('adjNote').value}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast(r.delta===0?'账实一致，无需调整':'盘点调整 '+num(r.delta)+'，当前库存 '+num(r.after));selectDrug(S.drugId);
  });
}

function openDrugModal(id){
  var d=S.list.filter(function(x){return x.id===id;})[0]||{};
  document.getElementById('dmId').value=id||0;
  document.getElementById('dmTitle').textContent=id?'编辑药品':'新增药品';
  document.getElementById('dmName').value=d.name||'';
  document.getElementById('dmSpec').value=d.spec||'';
  document.getElementById('dmManu').value=d.manufacturer||'';
  document.getElementById('dmType').value=d.type||'western';
  document.getElementById('dmUnit').value=d.unit||'';
  document.getElementById('dmPrice').value=d.price!=null?d.price:'';
  document.getElementById('dmMin').value=d.min_stock!=null?d.min_stock:'';
  document.getElementById('drugModal').classList.add('on');
}
function closeDrugModal(){document.getElementById('drugModal').classList.remove('on');}
function saveDrug(){
  var id=parseInt(document.getElementById('dmId').value||0);
  var name=document.getElementById('dmName').value.trim();
  if(!name){toast('药品名称必填',1);return;}
  apiPost('stock_drug_save',{id:id,name:name,spec:document.getElementById('dmSpec').value,
    manufacturer:document.getElementById('dmManu').value,type:document.getElementById('dmType').value,
    unit:document.getElementById('dmUnit').value,price:parseFloat(document.getElementById('dmPrice').value||0),
    min_stock:parseFloat(document.getElementById('dmMin').value||0)}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast(id?'已保存':'已新增');closeDrugModal();
    S.drugId=id||r.id;loadList();
  });
}

/* 勾稽自检：四类分开报，异常就点名。不合并成一句「库存正常」——合并之后没人知道查了什么。 */
function stockChk(){
  var box=document.getElementById('chkOut');
  box.innerHTML='<span class="mono">检查中…</span>';
  api('stock_check').then(function(r){
    if(r.error){box.innerHTML='<span style="color:#c0392b">'+esc(r.error)+'</span>';return;}
    var c=r.cnt||{};
    var h=r.ok?'<span class="tag g">勾稽通过</span>':'<span class="tag r">有异常</span>';
    h+=' 总账 '+c.ledger+' · 流水断档 '+c.chain+' · 批次 '+c.batch+' · 负数 '+c.neg;
    var det=[];
    (r.ledger||[]).forEach(function(x){det.push('总账 '+esc(x.name)+'：库存 '+x.stock+' ≠ 流水合计 '+x.move_sum);});
    (r.chain||[]).forEach(function(x){det.push('断档 '+esc(x.name)+' 第'+x.id+'条：before '+x.before_stock+' ≠ 上一条 after '+x.prev_after);});
    (r.batch||[]).forEach(function(x){det.push('批次 '+esc(x.name)+'：库存 '+x.stock+' ≠ 批次余量 '+x.batch_remain);});
    (r.neg||[]).forEach(function(x){det.push('负数 '+esc(x.name)+'：'+x.stock);});
    if(det.length) h+='<br>'+det.slice(0,8).map(esc).join('<br>');
    h+='<br><span style="color:#888">'+esc(r.scope||'')+'</span>';
    box.innerHTML=h;
  });
}

/* ---------- 药材报价与饮片档案 ----------
   报价表（herb_prices）与饮片字典（drug_dict）是两本账，同一味药差价能到 3 倍。
   这一屏把两本账并排：报价逐行标「已建档/未建档」，改价与补档都在这里做，
   不再靠连库改数据。口径说明见 lib/herb.php。 */
var HB = { page:1, total:0, per:50 };
function openHerbPrices(){
  document.getElementById('herbModal').classList.add('on');
  loadHerbPrices(1); loadHerbLedger();
}
function closeHerbPrices(){document.getElementById('herbModal').classList.remove('on');}
function loadHerbLedger(){
  var box=document.getElementById('hbLedger');
  box.innerHTML='<span class="mono">自检中…</span>';
  api('herb_ledger&sample=3').then(function(r){
    if(r.error){box.innerHTML='<span style="color:#c0392b">'+esc(r.error)+'</span>';return;}
    var h=r.ok?'<span style="color:#00b578">计价与建档全覆盖</span>':'<span style="color:#c0392b">有未定价/未建档条目</span>';
    h+=' 中药处方 '+r.rx_cnt+' · 条目 '+r.line+' · 0 元 '+r.zero+' · 无档案 '+r.no_archive+' · 条目未挂档案列 '+r.stored_null+' · 空名 '+r.blank+' · 缺剂数 '+r.no_doses;
    h+='<br>报价表 '+r.quote_names+' 味 · 饮片字典 '+r.dict_names+' 味 · 有价无药 '+r.only_quote+' 味 · 有药无价 '+r.only_dict+' 味';
    var zs=(r.zero_sample||[]).map(function(x){return '就诊'+x.visit_id+' '+x.name;});
    if(zs.length) h+='<br><span style="color:#888">0 元样本：'+esc(zs.join('、'))+'</span>';
    box.innerHTML=h;
  });
}
function loadHerbPrices(page){
  HB.page=page||1;
  var kw=(document.getElementById('hbKw').value||'').trim();
  var sup=document.getElementById('hbSup').value||'';
  api('herb_price_list&kw='+encodeURIComponent(kw)+'&supplier='+encodeURIComponent(sup)+'&page='+HB.page+'&per='+HB.per).then(function(r){
    var tb=document.getElementById('hbRows');
    if(r.error){tb.innerHTML='<tr><td colspan="7" class="empty">'+esc(r.error)+'</td></tr>';return;}
    var sel=document.getElementById('hbSup');
    if(!sel.options.length){
      sel.innerHTML='<option value="">全部供应商</option>'+(r.suppliers||[]).map(function(s){return '<option>'+esc(s)+'</option>';}).join('');
    }
    HB.total=r.total||0;
    var rows=r.rows||[];
    tb.innerHTML=rows.length?rows.map(function(x){
      var arc=x.archived?'<span class="tag unp">已建档</span>':'<span class="tag low">未建档</span>';
      var sp=esc(x.supplier).replace(/'/g,"\\'"), nm=esc(x.name).replace(/'/g,"\\'");
      return '<tr><td>'+esc(x.name)+'</td><td>'+esc(x.supplier)+'</td><td class="r">'+(+x.price).toFixed(4)+'</td><td>'+esc(x.unit)+'</td>'
        +'<td>'+arc+'</td><td>'+esc(x.updated_at||'')+'</td>'
        +'<td><button class="btn sm gray" onclick="editHerbPrice(\''+sp+'\',\''+nm+'\','+x.price+')">改价</button></td></tr>';
    }).join(''):'<tr><td colspan="7" class="empty">没有匹配的报价</td></tr>';
    var pgs=Math.max(1,Math.ceil(HB.total/HB.per));
    document.getElementById('hbPager').innerHTML='共 '+HB.total+' 条 · 第 '+HB.page+'/'+pgs+' 页'
      +(HB.page>1?' <a href="javascript:loadHerbPrices('+(HB.page-1)+')">上一页</a>':'')
      +(HB.page<pgs?' <a href="javascript:loadHerbPrices('+(HB.page+1)+')">下一页</a>':'');
  });
}
function editHerbPrice(sup,name,cur){
  var v=prompt('「'+name+'」（'+sup+'）报价（元/克）',(+cur).toFixed(4));
  if(v===null) return;
  var p=parseFloat(v);
  if(isNaN(p)||p<0){toast('价格必须是非负数字',1);return;}
  apiPost('herb_price_save',{supplier:sup,name:name,price:p,unit:'克'}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    toast('已改价 '+p.toFixed(4)+' 元/克');loadHerbPrices(HB.page);loadHerbLedger();
  });
}
function herbArchiveSync(dry){
  if(!dry && !confirm('把处方里用过、但字典里没有档案的饮片批量建档？（库存从 0 起，建完可在左侧逐味入库）')) return;
  apiPost('herb_archive_sync',{dry:dry?'1':'0',scope:'rx'}).then(function(r){
    if(r.error){toast(r.error,1);return;}
    var n=(r.will_create||[]).length;
    if(dry){toast('将补建 '+n+' 味饮片档案（已建档 '+r.exist+' 味，价差 '+r.diff_cnt+' 味）');}
    else {toast('已补建 '+(r.created||[]).length+' 味饮片档案');loadHerbPrices(1);loadHerbLedger();loadList();}
    document.getElementById('hbLedger').insertAdjacentHTML('beforeend',
      '<br><span style="color:#888">补建范围：报价表有、字典无 '+n+' 味；已建档 '+r.exist+' 味；靠降级匹配已有档案 '+r.covered+' 味（不再另建空档案）；两本账价差 '+r.diff_cnt+' 味（价差不自动覆盖字典价，避免偷偷涨价）</span>');
  });
}

loadList();
</script>
</body>
</html>
