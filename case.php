<?php
require_once __DIR__ . '/config.php';
need_login();
$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare('SELECT * FROM cases WHERE id=?');
$st->execute([$id]);
$case = $st->fetch();
if (!$case) { http_response_code(404); exit('医案不存在'); }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>医案 #<?= $id ?> <?= htmlspecialchars($case['patient_name']) ?> - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<script src="assets/speech.js"></script>
<script>var YYB_ASR = <?= empty($ASR_ENDPOINTS) ? 'false' : 'true' ?>;</script>
<script src="assets/recorder.js"></script>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<header class="top">
  <a href="index.php" class="logo">← 有医帮</a>
  <span><?= htmlspecialchars($case['patient_name']) ?> · <?= $case['gender'] ?>/<?= htmlspecialchars($case['age']) ?>岁</span>
</header>
<main>
  <div class="case-head card">
    <b>主诉：</b><?= htmlspecialchars($case['chief_complaint'] ?: '（待补充）') ?>
    <time><?= $case['created_at'] ?></time>
  </div>

  <section class="card">
    <h2>问诊对话</h2>
    <div id="chat" class="chat"></div>

    <div id="presetBox" class="preset"></div>

    <div class="send-row">
      <input id="msgInput" placeholder="输入追问内容（可空）">
      <span id="recMountCompact"></span>
      <button id="sendBtn">发送</button>
    </div>
  </section>

  <section class="card">
    <h2>照片</h2>
    <div class="up-row">
      <select id="imgType">
        <option>面色</option><option>舌苔</option><option>化验单</option><option>其他</option>
      </select>
      <label class="filebtn">📷 拍照/上传<input type="file" id="imgInput" accept="image/*" capture="environment" multiple hidden></label>
    </div>
    <div id="imgList" class="imglist"></div>
  </section>

  <section class="card">
    <h2>病案整理</h2>
    <button id="genBtn">🤖 AI 整理病案</button>
    <div id="recView" class="record"></div>
    <details id="recEditBox"><summary>编辑病案</summary>
      <textarea id="recEdit" rows="12"></textarea>
      <button id="recSave">保存</button>
    </details>
    <div id="archStatus"></div>
    <div id="validPanel"></div>
    <div class="send-row" style="flex-wrap:wrap;gap:6px">
      <button id="validateBtn">✅ 规则校验</button>
      <button id="commitBtn">🗄 归档 EMR</button>
      <button id="verifyBtn">🔐 验证哈希链</button>
      <button id="exportBtn">🖨 导出打印版</button>
    </div>

    <!-- 电子病历规范合规面板：签名/撤销/解锁修订/版本留痕。
         这些动作都要留痕（含被拒的那次），所以全部走 api 的 emr_* 接口，页面不做本地判断。 -->
    <div id="emrPanel" style="margin-top:10px;padding:10px 12px;background:#f6faf8;border-radius:8px;border:1px solid #e2ece6">
      <div id="emrState" style="font-size:13px;color:#66707a">病历合规状态加载中…</div>
      <div class="send-row" style="flex-wrap:wrap;gap:6px;margin-top:8px">
        <button id="signBtn">✍️ 电子签名</button>
        <button id="revokeBtn">↩️ 撤销签名</button>
        <button id="reopenBtn">🔓 解锁修订</button>
        <button id="verBtn">📜 版本留痕</button>
      </div>
      <div id="emrVerBox" style="margin-top:8px"></div>
    </div>
  </section>

  <section class="card">
    <h2>追问与推荐</h2>
    <div class="send-row">
      <input id="askInput" placeholder="如：推荐诊断和方剂的依据是什么？">
      <button id="askBtn">提问</button>
    </div>
    <div id="askOut" class="record"></div>
  </section>
</main>
<p class="footer">本系统输出仅供参考，不构成医疗建议。<a href="javascript:window.print()">打印/导出本页</a></p>
<script>
const CASE_ID = <?= $id ?>;
let PRESET = [];
let lastMsg = 0, lastImg = 0, recVer = 0;
let presetDone = new Set(), busy = false;

const $ = s => document.querySelector(s);
function esc(s){const d=document.createElement('div');d.textContent=s??'';return d.innerHTML;}
function mdLite(s){let h=esc(s);h=h.replace(/\*\*(.+?)\*\*/g,'<strong>$1</strong>');return h.split(/\n/).map(l=>{
  if(/^#{1,4}\s/.test(l))return '<h3>'+l.replace(/^#{1,4}\s/,'')+'</h3>';
  if(/^\s*[-*]\s/.test(l))return '<li>'+l.replace(/^\s*[-*]\s/,'')+'</li>';
  return l?'<p>'+l+'</p>':'';}).join('');}

function addMsg(m){
  const div=document.createElement('div');
  div.className='msg '+m.role;
  div.dataset.mid=m.id;
  div.innerHTML=(m.role==='user'?'<b>医生</b>':'<b>AI</b>')+'<span>'+mdLite(m.content)+'</span><time>'+esc(m.created_at)+'</time>';
  $('#chat').appendChild(div);
  $('#chat').scrollTop=1e9;
}
function renderPreset(){
  if(!PRESET.length||presetDone.size>=PRESET.length){if(PRESET.length)$('#presetBox').innerHTML='<small>预设问诊已完成</small>';return;}
  let i=presetDone.size;
  $('#presetBox').innerHTML='<div class="preset-q">预设 '+(i+1)+'/'+PRESET.length+'：'+esc(PRESET[i])+
   ' <button onclick="sendPreset('+i+')">发送</button> <button class="ghost" onclick="skipPreset('+i+')">跳过</button></div>';
}
window.sendPreset=async i=>{if(busy)return;busy=true;$('#sendBtn').disabled=true;
  await post({act:'send',case_id:CASE_ID,preset_index:i});presetDone.add(i);busy=false;$('#sendBtn').disabled=false;};
window.skipPreset=i=>{presetDone.add(i);renderPreset();};

async function post(data){
  const r=await fetch('api.php?act='+data.act,{method:'POST',body:new URLSearchParams(Object.entries(data).filter(([k])=>k!=='act'))});
  if(r.status===401){location='login.php';return{};}
  return r.json();
}

$('#sendBtn').onclick=async()=>{
  const t=$('#msgInput').value.trim();if(!t||busy)return;busy=true;$('#sendBtn').disabled=true;
  $('#msgInput').value='';
  await post({act:'send',case_id:CASE_ID,text:t});
  busy=false;$('#sendBtn').disabled=false;
};

$('#imgInput').onchange=async()=>{
  const fd=new FormData();fd.append('act','upload');fd.append('case_id',CASE_ID);fd.append('type',$('#imgType').value);
  for(const f of $('#imgInput').files)fd.append('files[]',f);
  $('#imgInput').value='';
  const r=await fetch('api.php?act=upload',{method:'POST',body:fd});
  const j=await r.json();
  if(j.error)alert(j.error);
};

function renderImg(im){
  const d=document.createElement('div');d.className='imgcard';d.id='img'+im.id;
  d.innerHTML='<div class="imgtag">'+esc(im.type)+(im.ai_result?' ✅已解析':'')+'</div><img loading="lazy" src="'+esc(im.path)+'">'+
    '<div class="aiout">'+(im.ai_result?mdLite(im.ai_result):'<button onclick="aiParse('+im.id+')">AI 解析</button>')+'</div>';
  $('#imgList').appendChild(d);
}
window.aiParse=async id=>{
  const d=$('#img'+id);d.querySelector('.aiout').innerHTML='解析中…';
  const j=await post({act:'ai_image',id});
  if(j.error)d.querySelector('.aiout').innerHTML='<span class="err">'+esc(j.error)+'</span> <button onclick="aiParse('+id+')">重试</button>';
  else d.querySelector('.aiout').innerHTML=mdLite(j.ai_result);
};

$('#genBtn').onclick=async()=>{
  $('#genBtn').disabled=true;$('#genBtn').textContent='AI 整理中，请稍候…';
  const j=await post({act:'record',case_id:CASE_ID});
  $('#genBtn').disabled=false;$('#genBtn').textContent='🤖 AI 整理病案';
  if(j.error)alert(j.error);else{recVer=Math.floor(Date.now()/1000);$('#recView').innerHTML=mdLite(j.content_md);$('#recEdit').value=j.content_md;}
};

$('#recSave').onclick=async()=>{
  const j=await post({act:'record_save',case_id:CASE_ID,content_md:$('#recEdit').value});
  if(j.ok){recVer=j.ver;$('#recView').innerHTML=mdLite($('#recEdit').value);alert('已保存');}
  else alert(j.error||'保存失败');
};

$('#askBtn').onclick=async()=>{
  const q=$('#askInput').value.trim();if(!q)return;
  $('#askOut').innerHTML='思考中…';
  const j=await post({act:'ask',case_id:CASE_ID,q});
  $('#askOut').innerHTML=j.error?'<span class="err">'+esc(j.error)+'</span>':mdLite(j.reply);
};

// ---------- 语音问诊（紧凑版录音组件：转写结果追加进对话输入框；不支持则回退 speech.js 隐藏逻辑） ----------
(function () {
  const mount = document.getElementById('recMountCompact');
  const target = document.getElementById('msgInput');
  if (window.Recorder && window.Recorder.mount(mount, {
    compact: true,
    asr: { enabled: window.YYB_ASR === true, url: 'api.php?act=asr_chunk' },
    onFinal: function (fin) {
      /* final 结果追加到输入框光标处 */
      const pos = typeof target.selectionEnd === 'number' ? target.selectionEnd : target.value.length;
      target.value = target.value.slice(0, pos) + fin + target.value.slice(pos);
      target.dispatchEvent(new Event('input', { bubbles: true }));
    }
  })) return;
  /* 回退：不支持录音组件 → 旧版隐藏按钮逻辑 */
  const btn = document.createElement('button');
  btn.type = 'button'; btn.id = 'micBtn'; btn.title = '语音输入'; btn.textContent = '🎤';
  mount.replaceWith(btn);
  window.attachSpeech ? window.attachSpeech(target) : (btn.hidden = true);
})();

// ---------- 规则校验面板 ----------
function renderValid(j){
  const p = $('#validPanel');
  const li = (arr, cls) => (arr||[]).map(x=>'<li class="'+cls+'">'+esc(x)+'</li>').join('');
  p.innerHTML = '<ul class="validlist" style="margin:6px 0">'
    + li(j.errors,'err-item') + li(j.warnings,'warn-item') + '</ul>'
    + '<small>' + (j.errors&&j.errors.length ? '<b style="color:#c00">存在阻断项</b>' : (j.warnings&&j.warnings.length?'<b style="color:#8a6d00">存在警告项</b>':'校验通过')) + '</small>';
}
$('#validateBtn').onclick = async () => {
  $('#validPanel').innerHTML = '校验中…';
  const j = await (await fetch('api.php?act=validate&case_id='+CASE_ID)).json();
  if (j.error) $('#validPanel').innerHTML = '<span class="err">'+esc(j.error)+'</span>'; else renderValid(j);
};

// ---------- 归档 / 验证哈希链 / 导出 ----------
$('#commitBtn').onclick=async()=>{
  if(!confirm('将当前病历追加归档到 EMR（不可修改）？'))return;
  const j=await post({act:'commit_emr',case_id:CASE_ID});
  if(j.error)alert(j.error);else{alert('已归档\n内容哈希：'+j.content_hash);refreshStatus();}
};
$('#verifyBtn').onclick=async()=>{
  const j=await (await fetch('api.php?act=verify_emr&case_id='+CASE_ID)).json();
  if(j.error)alert(j.error);
  else alert(j.valid?'✅ 哈希链完整（共 '+j.total+' 条归档）':'❌ 哈希链在第 '+j.broken_at+' 条记录处被篡改！');
};
$('#exportBtn').onclick=()=>window.open('api.php?act=export&case_id='+CASE_ID,'_blank');

// ---------- 电子病历合规面板（签名 / 撤销 / 解锁修订 / 版本留痕） ----------
// 判断全在服务端：页面只是按状态把按钮置灰，避免"看着能点、点了被拒"。
async function refreshEmr(){
  const j=await (await fetch('api.php?act=emr_state&case_id='+CASE_ID)).json();
  const box=$('#emrState');
  if(j.error){box.innerHTML='<span style="color:#c00">'+esc(j.error)+'</span>';return;}
  const tag=(on,t)=>'<span style="display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;'
    +(on?'background:#e6f9ef;color:#00794d':'background:#f0f2f4;color:#66707a')+'">'+t+'</span>';
  box.innerHTML='<b>病历合规状态</b>：'+tag(j.archived,'归档')+tag(j.signed,'已签名')+tag(j.has_draft,'有草稿')
    +'　版本 '+esc(j.versions)+' 条 · 有效签名 '+esc(j.sign_count)+' 份'
    +'<div style="margin-top:4px">最近版本 '+(j.last_emr_id?('#'+esc(j.last_emr_id)+'（'+(j.last_kind==='commit'?'归档':'草稿')+'）'):'—')
    +(j.last_hash?'　哈希 '+esc(j.last_hash.slice(0,12))+'…':'')+'</div>'
    +(j.lock_reason?'<div style="color:#c0392b;margin-top:4px">🔒 '+esc(j.lock_reason)+'</div>':'')
    +(j.access&&j.access.length?('<details style="margin-top:6px"><summary style="cursor:pointer;font-size:12px">使用留痕（最近 '+j.access.length+' 条）</summary>'
      +j.access.map(a=>'<div style="font-size:12px;padding:2px 0;border-bottom:1px dashed #eee">'+esc(a.created_at)+' · '+esc(a.action_cn)
      +' · '+esc(a.uname||('#'+a.uid))+(a.ok?'':' <b style="color:#c0392b">被拒</b>')+(a.msg?' · '+esc(a.msg):'')+'</div>').join('')+'</details>'):'');
  $('#signBtn').disabled = !j.has_draft || j.signed;
  $('#revokeBtn').disabled = !j.signed;
  $('#reopenBtn').disabled = !j.archived || j.signed;
}
$('#signBtn').onclick=async()=>{
  const name=prompt('签名人姓名（留空则用当前账号）','');
  if(name===null)return;
  const j=await post({act:'emr_sign',case_id:CASE_ID,signer_name:name});
  if(j.error)alert(j.error);
  else{alert('已签名\n签名哈希：'+j.content_hash+'\n签名时间：'+j.signed_at);refreshEmr();refreshStatus();}
};
$('#revokeBtn').onclick=async()=>{
  const r=prompt('撤销签名原因（必填，监管追问时要能回答）','');
  if(!r)return;
  const j=await post({act:'emr_revoke_sign',case_id:CASE_ID,reason:r});
  if(j.error)alert(j.error);else{alert('已撤销签名');refreshEmr();refreshStatus();}
};
$('#reopenBtn').onclick=async()=>{
  const r=prompt('解锁修订原因（必填，会记入使用留痕）','');
  if(!r)return;
  const j=await post({act:'emr_reopen',case_id:CASE_ID,reason:r});
  if(j.error)alert(j.error);else{alert('已解锁，可继续修改（改完记得重新归档）');refreshEmr();refreshStatus();}
};
$('#verBtn').onclick=async()=>{
  const j=await (await fetch('api.php?act=emr_versions&case_id='+CASE_ID)).json();
  const box=$('#emrVerBox');
  if(j.error){box.innerHTML='<span style="color:#c00">'+esc(j.error)+'</span>';return;}
  const rows=j.rows||[];
  if(!rows.length){box.innerHTML='<small>还没有版本记录</small>';return;}
  box.innerHTML='<div style="font-size:12px;overflow-x:auto"><table style="width:100%;border-collapse:collapse">'
    +'<thead><tr style="color:#66707a"><th style="text-align:left;padding:3px 6px">版本</th><th style="text-align:left;padding:3px 6px">类型</th>'
    +'<th style="text-align:left;padding:3px 6px">时间</th><th style="text-align:left;padding:3px 6px">操作人</th>'
    +'<th style="text-align:left;padding:3px 6px">哈希</th><th style="text-align:left;padding:3px 6px">说明</th></tr></thead><tbody>'
    +rows.map(v=>'<tr><td style="padding:3px 6px">#'+esc(v.id)+'</td>'
      +'<td style="padding:3px 6px">'+(v.kind==='commit'?'归档':'草稿')+'</td>'
      +'<td style="padding:3px 6px">'+esc(v.created_at)+'</td>'
      +'<td style="padding:3px 6px">'+esc(v.uname||('#'+v.uid))+'</td>'
      +'<td style="padding:3px 6px;font-family:monospace">'+esc(String(v.content_hash).slice(0,12))+'…</td>'
      +'<td style="padding:3px 6px">'+esc(v.note||'')+'</td></tr>').join('')
    +'</tbody></table></div>'
    +(j.signatures&&j.signatures.length?('<div style="font-size:12px;margin-top:6px"><b>签名记录</b>：'
      +j.signatures.map(s=>esc(s.signed_at)+' '+esc(s.signer_name)+(s.revoked?'（已撤销）':'（有效）')).join(' · ')+'</div>'):'');
};

// ---------- 归档状态 ----------
let emrState={archived:false};
async function refreshStatus(){
  const j=await (await fetch('api.php?act=validate&case_id='+CASE_ID)).json();
  if(j.error){$('#archStatus').innerHTML='';return;}
  emrState={archived:j.archived};
  $('#archStatus').innerHTML='<small>状态：'+(j.archived?'<b style="color:#080">已归档 🔐</b>':'未归档')+'</small>';
  $('#commitBtn').disabled=j.archived;
  if(j.errors||j.warnings)renderValid(j);
}

// 轮询同步（手机拍照 → 电脑实时出现）
async function poll(){
  try{
    const j=await (await fetch('api.php?act=poll&case_id='+CASE_ID+'&last_msg='+lastMsg+'&last_img='+lastImg+'&rec_ver='+recVer)).json();
    if(j.error)return;
    for(const m of (j.messages||[])){if(m.id>lastMsg){lastMsg=m.id;addMsg(m);}}
    for(const im of (j.images||[])){if(im.id>lastImg){lastImg=im.id;renderImg(im);}}
    if(j.record){$('#recView').innerHTML=mdLite(j.record.content_md);$('#recEdit').value=j.record.content_md;recVer=j.record.ver;emrState={archived:!!j.record.archived};refreshStatus();}
    if(j.preset&&j.preset.length){PRESET=j.preset;renderPreset();}
  }catch(e){}
}
setInterval(poll,3000);poll();refreshStatus();refreshEmr();
</script>
</body>
</html>
