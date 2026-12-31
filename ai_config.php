<?php
/* 有医帮 - AI 模型配置（阶段八十二：AI 端点从 config.php 搬到库，页面可管可切换）
 *
 * 为什么做这个：AI 端点原先写死在 config.php 的 $LLM_ENDPOINTS 数组里，换模型/换 key
 * 要登服务器改文件、重启 fpm；「备用线路」也只是注释里的一句话，看不出谁在生效。
 * 现在端点进 ai_endpoints 表（sort 排序决定切换顺序、enabled 停用不删行），
 * 管理员在页面上增删改、一键测试连通性，llm_chat 读表按序切换。
 *
 * 兼容口径：config.php 的 $LLM_ENDPOINTS 仍在（表为空时回退用它），升级零断档；
 * 表里有数据则以表为准。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
/* 页面守卫：AI 配置属于系统管理，与账号管理同闸门 */
if (!can('user_manage')) { header('Location: index.php'); exit; }
$uid = (int)($_SESSION['uid'] ?? 1);
$NAV_CURRENT = 'ai_config.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AI 模型配置 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
body { background:var(--bg,#f5f5f7); }
.wrap { max-width:900px; margin:0 auto; padding:14px; }
.card { background:var(--card,#fff); border-radius:var(--radius,12px); padding:16px; margin-bottom:14px; box-shadow:var(--shadow-card,0 1px 3px rgba(0,0,0,.06)); }
.card h3 { margin:0 0 12px; font-size:var(--fz-h3,16px); color:var(--primary,#1f7a52); display:flex; align-items:center; gap:6px; }
table.tbl { width:100%; border-collapse:collapse; }
.tbl th, .tbl td { padding:8px 9px; border-bottom:1px solid var(--line,#e8e8ed); font-size:13px; text-align:left; vertical-align:middle; }
.tbl th { background:#fafbfc; color:var(--sub,#6e6e73); font-weight:600; white-space:nowrap; }
.tbl td input { margin:0; padding:6px 8px; font-size:13px; }
.tbl .ops { display:flex; gap:5px; flex-wrap:wrap; }
.tag-on { color:var(--primary,#1f7a52); background:var(--primary-light,#e7f3ec); padding:1px 8px; border-radius:8px; font-size:12px; font-weight:600; }
.tag-off { color:var(--sub,#6e6e73); background:#f0f0f3; padding:1px 8px; border-radius:8px; font-size:12px; }
.tag-cur { color:var(--info,#007aff); background:#e8f2ff; padding:1px 8px; border-radius:8px; font-size:12px; font-weight:600; }
.hint { font-size:12px; color:var(--sub,#6e6e73); margin-top:8px; line-height:1.6; }
.toolbar { display:flex; gap:8px; flex-wrap:wrap; margin-top:12px; align-items:center; }
#testOut { font-size:13px; padding:8px 10px; border-radius:8px; display:none; margin-top:10px; line-height:1.6; }
#testOut.ok { display:block; background:var(--primary-light,#e7f3ec); color:var(--primary-dark,#175c3f); }
#testOut.err { display:block; background:#fdecec; color:var(--danger,#ff3b30); }
.modal { position:fixed; inset:0; background:rgba(0,0,0,.4); display:none; align-items:center; justify-content:center; z-index:50; }
.modal.show { display:flex; }
.mbox { background:var(--card,#fff); border-radius:12px; width:min(560px,94vw); max-height:90vh; overflow:auto; padding:18px; }
.mbox h3 { margin:0 0 12px; font-size:15px; }
.mbox label { display:block; font-size:12px; color:var(--sub,#6e6e73); margin-top:10px; }
.mbox input { width:100%; margin:3px 0 0; }
.mrow { display:flex; gap:8px; justify-content:flex-end; margin-top:14px; }
</style>
</head>
<body>
<?php include __DIR__.'/nav.php'; ?>
<div class="wrap">
  <div class="card">
    <h3>🤖 AI 模型端点</h3>
    <div id="list"></div>
    <div class="toolbar">
      <button class="btn sm" onclick="openEdit(0)">＋ 添加端点</button>
      <button class="btn sm ghost" onclick="testAll()">测试连通性</button>
      <span id="busy" class="hint" style="display:none">测试中，最长 90 秒（按超时最长的端点算）…</span>
    </div>
    <div id="testOut"></div>
    <div class="hint">
      按排序从小到大依次尝试；某个端点失败自动切下一个，全部失败才报「AI 服务暂不可用」。<br>
      「测试连通性」会向每个启用的端点发一条 5 token 的真实请求（消耗极少），显示耗时与返回首行。<br>
      表里没有数据时回退到 config.php 的 $LLM_ENDPOINTS（兼容口径）；表里有的话以表为准。
    </div>
  </div>
</div>

<!-- 编辑弹窗 -->
<div class="modal" id="mEdit">
  <div class="mbox">
    <h3 id="mTitle">添加端点</h3>
    <input type="hidden" id="e_id">
    <label>排序（小者先用）</label><input id="e_sort" type="number" value="10">
    <label>端点地址（OpenAI 兼容 /v1）</label><input id="e_base" placeholder="http://127.0.0.1:18771/v1">
    <label>API-Key</label><input id="e_key" placeholder="ollama / sk-...">
    <label>模型名</label><input id="e_model" placeholder="DeepSeek-V4.1-Flash-1017-TensorFold-Zig">
    <label>备注</label><input id="e_note" placeholder="如：SSH 反向隧道→局域网网关">
    <label><input id="e_enabled" type="checkbox" checked style="width:auto;margin-right:5px">启用</label>
    <div class="mrow">
      <button class="btn ghost sm" onclick="closeEdit()">取消</button>
      <button class="btn sm" onclick="save()">保存</button>
    </div>
  </div>
</div>

<script>
var API = 'api.php';
function esc(s){return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]});}
function api(act,f){ var fd=f||new FormData(); return fetch(API+'?act='+act,{method:'POST',body:fd,credentials:'same-origin'}).then(r=>r.json()); }
function apiGet(act,q){ return fetch(API+'?act='+act+(q?('&'+q):''),{credentials:'same-origin'}).then(r=>r.json()); }

function load(){
  apiGet('ai_endpoint_list').then(function(j){
    if(j.error){ alert(j.error); return; }
    var h = '<table class="tbl"><tr><th>顺序</th><th>端点</th><th>模型</th><th>备注</th><th>状态</th><th>操作</th></tr>';
    (j.rows||[]).forEach(function(r){
      h += '<tr>'
        + '<td>' + r.sort + '</td>'
        + '<td>' + esc(r.base) + '</td>'
        + '<td>' + esc(r.model) + '</td>'
        + '<td>' + esc(r.note) + '</td>'
        + '<td>' + (r.enabled ? '<span class="tag-on">启用</span>' : '<span class="tag-off">停用</span>') + (r.in_use ? ' <span class="tag-cur">当前生效</span>' : '') + '</td>'
        + '<td><div class="ops">'
        + '<button class="btn sm ghost" onclick="openEdit(' + r.id + ')">编辑</button>'
        + '<button class="btn sm ghost" onclick="toggle(' + r.id + ',' + (r.enabled?0:1) + ')">' + (r.enabled?'停用':'启用') + '</button>'
        + '<button class="btn sm ghost" style="color:var(--danger,#ff3b30)" onclick="del(' + r.id + ')">删除</button>'
        + '</div></td></tr>';
    });
    if(!(j.rows||[]).length) h += '<tr><td colspan="6" style="color:#999">暂无端点，走 config.php 的 $LLM_ENDPOINTS 兜底。点上方「添加端点」开始管理。</td></tr>';
    h += '</table>';
    document.getElementById('list').innerHTML = h;
  });
}
function openEdit(id){
  document.getElementById('mEdit').classList.add('show');
  document.getElementById('mTitle').textContent = id ? '编辑端点' : '添加端点';
  document.getElementById('e_id').value = id || 0;
  if(id){
    apiGet('ai_endpoint_get','id='+id).then(function(j){
      if(j.error){ alert(j.error); return; }
      var r = j.row;
      document.getElementById('e_sort').value = r.sort;
      document.getElementById('e_base').value = r.base;
      document.getElementById('e_key').value = r.api_key;
      document.getElementById('e_model').value = r.model;
      document.getElementById('e_note').value = r.note;
      document.getElementById('e_enabled').checked = !!r.enabled;
    });
  } else {
    document.getElementById('e_sort').value = 10;
    document.getElementById('e_base').value = '';
    document.getElementById('e_key').value = '';
    document.getElementById('e_model').value = '';
    document.getElementById('e_note').value = '';
    document.getElementById('e_enabled').checked = true;
  }
}
function closeEdit(){ document.getElementById('mEdit').classList.remove('show'); }
function save(){
  var fd = new FormData();
  fd.append('id', document.getElementById('e_id').value);
  fd.append('sort', document.getElementById('e_sort').value);
  fd.append('base', document.getElementById('e_base').value.trim());
  fd.append('key', document.getElementById('e_key').value.trim());
  fd.append('model', document.getElementById('e_model').value.trim());
  fd.append('note', document.getElementById('e_note').value.trim());
  fd.append('enabled', document.getElementById('e_enabled').checked ? 1 : 0);
  api('ai_endpoint_save', fd).then(function(j){
    if(j.error){ alert(j.error); return; }
    closeEdit(); load();
  });
}
function toggle(id,en){
  var fd = new FormData(); fd.append('id',id); fd.append('enabled',en);
  api('ai_endpoint_toggle', fd).then(function(j){ if(j.error) alert(j.error); load(); });
}
function del(id){
  if(!confirm('确认删除该端点？删除后不可恢复（建议先停用观察）。')) return;
  var fd = new FormData(); fd.append('id',id);
  api('ai_endpoint_del', fd).then(function(j){ if(j.error) alert(j.error); load(); });
}
function testAll(){
  var out = document.getElementById('testOut');
  out.className = ''; out.style.display = 'block';
  out.style.background = '#f0f0f3'; out.style.color = '#333';
  out.textContent = '测试中…';
  document.getElementById('busy').style.display = 'inline';
  apiGet('ai_endpoint_test').then(function(j){
    document.getElementById('busy').style.display = 'none';
    if(j.error){ out.className='err'; out.textContent = '失败：' + j.error; return; }
    var h = '';
    (j.rows||[]).forEach(function(r){
      h += '<div>' + (r.ok ? '✅' : '❌') + ' [' + r.sort + '] ' + esc(r.base)
        + ' · ' + esc(r.model)
        + (r.ok ? ' · ' + r.ms + 'ms · ' + esc(r.sample) : ' · ' + esc(r.err || '失败'))
        + '</div>';
    });
    out.className = j.all_ok ? 'ok' : 'err';
    out.innerHTML = h;
  }).catch(function(e){
    document.getElementById('busy').style.display = 'none';
    out.className='err'; out.textContent = '请求失败：' + e;
  });
}
load();
</script>
</body>
</html>
