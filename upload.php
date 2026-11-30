<?php
/* 有医帮 · 数据导入中心
 * 上传就诊流水表 → 自动识别字段 → 查重跳过 → 新数据入库 → 额外字段冗余留档 → 导入后分析
 */
require __DIR__ . '/config.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>数据导入 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
body{background:#f5f6f7;color:#1f2d3d}
.wrap{max-width:1180px;margin:0 auto;padding:14px}
.card{background:#fff;border-radius:10px;padding:14px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:12px}
.card h3{font-size:15px;margin:0 0 10px}
.hd{display:flex;align-items:center;gap:10px;margin-bottom:12px}
.hd h1{font-size:18px;margin:0}
.hd .sub{font-size:12px;color:#8a929b}
.drop{border:2px dashed #cfe0d6;border-radius:12px;padding:30px 16px;text-align:center;background:#fbfdfc;transition:.15s;cursor:pointer}
.drop.hot{border-color:#2e9159;background:#f2faf5}
.drop b{display:block;font-size:15px;margin-bottom:6px}
.drop span{font-size:12px;color:#8a929b}
.drop .ico{font-size:34px;line-height:1;margin-bottom:8px}
.pbar{height:8px;background:#eef1f3;border-radius:6px;overflow:hidden;margin:12px 0 6px;display:none}
.pbar i{display:block;height:100%;width:0;background:linear-gradient(90deg,#2e9159,#7bc49a);transition:width .2s}
.pmsg{font-size:12px;color:#66707a}
.kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:8px;margin-bottom:10px}
.kpi{background:#fff;border:1px solid #eef1f3;border-radius:10px;padding:10px 12px}
.kpi b{display:block;font-size:19px;color:#1f2d3d}
.kpi span{font-size:11px;color:#8a929b}
.kpi.ok b{color:#1f6f43}.kpi.warn b{color:#b76e00}.kpi.gray b{color:#8a929b}
table.dt{width:100%;border-collapse:collapse}
#hist{overflow-x:auto;-webkit-overflow-scrolling:touch}
#hist table.dt{min-width:660px}
.swipehint{display:none}
@media (max-width:860px){.swipehint{display:block;margin-top:6px}}
table.dt th,table.dt td{padding:7px 9px;border-bottom:1px solid #f0f2f5;font-size:13px;text-align:left;white-space:nowrap}
table.dt th{background:#fafbfc;color:#66707a;font-weight:600;font-size:12px}
table.dt tr:hover td{background:#f8fbfa}
.tag{font-size:11px;padding:1px 7px;border-radius:8px;background:#f0f2f5;color:#66707a}
.tag.new{background:#e6f4ec;color:#1f6f43}
.tag.dup{background:#fdf0cd;color:#8a6100}
.tag.inv{background:#fdeaea;color:#c0392b}
.bar-row{display:flex;align-items:center;gap:8px;margin:5px 0;font-size:12px}
.bar-row .lbl{width:170px;color:#66707a;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar-row .track{flex:1 1 auto;height:13px;background:#f1f3f5;border-radius:3px;overflow:hidden;min-width:60px}
.bar-row .track .bar{display:block;height:13px;background:#2e9159}
.bar-row .val{color:#1f2d3d;flex:none}
.btn{display:inline-block;padding:8px 14px;border:1px solid #dde1e6;background:#fff;border-radius:8px;font:inherit;font-size:13px;cursor:pointer;text-decoration:none;color:#1f2d3d}
.btn.primary{background:#1f6f43;border-color:#1f6f43;color:#fff}
.btn.sm{padding:5px 10px;font-size:12px}
.btn[disabled]{opacity:.55;cursor:not-allowed}
.hide{display:none}
.muted{color:#8a929b;font-size:12px}
.maptab td{font-size:12px}
.chips{display:flex;flex-wrap:wrap;gap:6px}
.chip{font-size:12px;background:#f4f6f8;border-radius:8px;padding:3px 8px;color:#3c4858}
.note{background:#fffdf5;border:1px solid #fdf0cd;border-radius:8px;padding:10px 12px;font-size:12px;color:#8a6100;margin:8px 0}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.42);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.mbox{background:#fff;border-radius:12px;width:min(920px,94vw);max-height:80vh;overflow:auto;padding:16px}
@media (max-width:860px){
  .kpis{grid-template-columns:repeat(2,minmax(0,1fr))}
  .res2{grid-template-columns:minmax(0,1fr)!important}
  .hd{display:block}
  .hd h1{font-size:17px;white-space:nowrap}
  .hd .sub{display:block;margin-top:6px;line-height:1.7}
}
</style>
<link rel="stylesheet" href="assets/mobile.css?v=1">
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <a href="reception.php">门诊</a>
  <a href="index.php">医案问诊</a>
  <a href="patients.php">患者管理</a>
  <a href="analytics.php">数据分析</a>
  <a href="upload.php" class="act">数据导入</a>
<?php if (($_SESSION['role'] ?? '') === 'admin'): ?>
  <a href="users.php">账号管理</a>
<?php endif; ?>
  <span class="right"><a href="account.php">我的账号</a> <a href="logout.php">退出</a></span>
</nav>

<div class="wrap">
  <div class="hd">
    <h1>📥 数据导入中心</h1>
    <span class="sub">上传就诊流水表 → 自动识别字段 → 查重跳过 → 补齐档案 → 分析入库结果</span>
  </div>

  <div class="card">
    <h3>① 上传表格</h3>
    <div class="drop" id="drop">
      <div class="ico">📄</div>
      <b>拖拽 .xlsx / .csv 到此处，或点击选择文件</b>
      <span>支持「医生看诊信息统计表」这类流水表；单文件 ≤ 50MB</span>
    </div>
    <input type="file" id="file" accept=".xlsx,.xlsm,.csv" class="hide">
    <div class="pbar" id="pbar"><i id="pfill"></i></div>
    <div class="pmsg" id="pmsg"></div>
    <div style="margin-top:12px;display:flex;gap:8px;flex-wrap:wrap">
      <button class="btn primary" id="btnUp" disabled>开始导入</button>
      <button class="btn" id="btnReset">清空</button>
      <span class="muted" id="fname"></span>
    </div>
    <div class="note" style="margin-top:12px">
      自动识别字段：<b>姓名/会员、日期、手机号、性别、年龄、主诊断、挂号费、草药费、治疗费、西成药费、费用合计、国医馆名称/ID、初复诊</b>。
      识别不了的列不会丢，会原样存入「额外字段」冗余区；重复记录按「姓名+日期+金额+诊断」指纹自动跳过；缺姓名或缺日期的行留档为异常行，可回看。
    </div>
  </div>

  <div class="card" id="resultCard">
    <h3>② 本次导入结果 <span class="muted" id="rFile"></span></h3>
    <div class="kpis" id="rKpis"></div>
    <div id="rBody"><div class="muted">上传表格后，这里会显示本次导入的字段识别、查重跳过、异常留档与入库结果。</div></div>
  </div>

  <div class="card">
    <h3>③ 导入历史（批次台账）</h3>
    <div id="hist"><div class="muted">加载中…</div></div>
  </div>
</div>

<div class="modal" id="mDetail"><div class="mbox" id="mBox"></div></div>

<script>
const API = 'import.php?act=';
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const money = v => '¥' + Number(v || 0).toLocaleString('zh-CN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
let picked = null;

/* ---- 选择/拖拽 ---- */
$('drop').onclick = () => $('file').click();
['dragover', 'dragenter'].forEach(e => $('drop').addEventListener(e, ev => { ev.preventDefault(); $('drop').classList.add('hot'); }));
['dragleave', 'drop'].forEach(e => $('drop').addEventListener(e, ev => { ev.preventDefault(); $('drop').classList.remove('hot'); }));
$('drop').addEventListener('drop', ev => {
  const f = ev.dataTransfer.files && ev.dataTransfer.files[0];
  if (f) setFile(f);
});
$('file').onchange = () => { if ($('file').files[0]) setFile($('file').files[0]); };

function resetResult() {
  $('rFile').textContent = '';
  $('rKpis').innerHTML = '';
  $('rBody').innerHTML = '<div class="muted">上传表格后，这里会显示本次导入的字段识别、查重跳过、异常留档与入库结果。</div>';
}

function setFile(f) {
  const ok = /\.(xlsx|xlsm|csv)$/i.test(f.name);
  if (!ok) { $('pmsg').textContent = '仅支持 .xlsx / .csv'; picked = null; $('btnUp').disabled = true; return; }
  picked = f;
  $('fname').textContent = f.name + ' · ' + (f.size / 1024).toFixed(0) + ' KB';
  $('pmsg').textContent = '';
  $('btnUp').disabled = false;
  resetResult();
}
$('btnReset').onclick = () => { picked = null; $('file').value = ''; $('fname').textContent = ''; $('btnUp').disabled = true; $('pmsg').textContent = ''; $('pbar').style.display = 'none'; resetResult(); };

/* ---- 上传 ---- */
$('btnUp').onclick = () => {
  if (!picked) return;
  const fd = new FormData();
  fd.append('file', picked);
  const xhr = new XMLHttpRequest();
  xhr.open('POST', API + 'upload');
  $('btnUp').disabled = true;
  $('pbar').style.display = 'block';
  $('pfill').style.width = '0%';
  $('pmsg').textContent = '上传中…';
  xhr.upload.onprogress = e => {
    if (e.lengthComputable) {
      const p = Math.round(e.loaded / e.total * 100);
      $('pfill').style.width = p + '%';
      $('pmsg').textContent = p < 100 ? ('上传中 ' + p + '%') : '解析并写入数据库…';
    }
  };
  xhr.onload = () => {
    let j = null;
    try { j = JSON.parse(xhr.responseText); } catch (e) {}
    $('btnUp').disabled = false;
    $('pfill').style.width = '100%';
    if (!j || !j.ok) {
      $('pmsg').innerHTML = '<span style="color:#c0392b">✗ ' + esc((j && j.error) || ('导入失败（HTTP ' + xhr.status + '）')) + '</span>';
      return;
    }
    $('pmsg').innerHTML = '<span style="color:#1f6f43">✓ 导入完成</span>';
    renderResult(j.result);
    loadHist();
  };
  xhr.onerror = () => { $('btnUp').disabled = false; $('pmsg').innerHTML = '<span style="color:#c0392b">✗ 网络错误</span>'; };
  xhr.send(fd);
};

/* ---- 结果 ---- */
function renderResult(r) {
  $('rFile').textContent = r.filename;
  $('rKpis').innerHTML = [
    ['新增入库', r.rows_new + ' 条', 'ok'],
    ['重复跳过', r.rows_dup + ' 条', 'gray'],
    ['异常留档', r.rows_invalid + ' 条', 'warn'],
    ['新增金额', money(r.fee_new), 'ok'],
    ['新增患者', r.new_patients + ' 人', 'ok'],
  ].map(([k, v, c]) => `<div class="kpi ${c}"><b>${v}</b><span>${k}</span></div>`).join('');

  const FIELD_CN = {name:'姓名/会员',date:'日期',visit_type:'初复诊',gender:'性别',age:'年龄',phone:'手机号',diagnosis:'主诊断',reg_fee:'挂号费',herb_fee:'草药费',treat_fee:'治疗费',drug_fee:'西成药费',total_fee:'费用合计',clinic_name:'国医馆名称',clinic_id:'国医馆ID',doctor_name:'医生'};
  const mapRows = Object.entries(r.mapping || {}).map(([f, h]) => `<tr><td>${esc(FIELD_CN[f] || f)}</td><td>${esc(h)}</td></tr>`).join('');
  const extra = (r.extra_fields || []);
  const diagRows = (r.diag_top || []).map(x => {
    const max = Math.max(...r.diag_top.map(y => y.c), 1);
    return `<div class="bar-row"><span class="lbl" title="${esc(x.d)}">${esc(x.d)}</span><span class="track"><span class="bar" style="width:${Math.max(0.5, x.c / max * 100)}%"></span></span><span class="val">${x.c} 次</span></div>`;
  }).join('') || (r.replay ? '<div class="muted">回看模式：该批次的诊断分布未留存</div>' : '<div class="muted">本次无新增诊断</div>');

  const invRows = (r.invalid_rows || []).map(x => `<tr><td>${x.row_no}</td><td>${esc(x.reason)}</td><td style="white-space:normal">${esc(x.preview)}</td></tr>`).join('');

  const lead = r.replay
    ? `🕘 回看批次 #${r.batch_id}（${esc(r.filename)}）。当时共读取 ${r.rows_total} 行：${r.rows_new} 行入库、${r.rows_dup} 行判重跳过、${r.rows_invalid} 行异常留档。`
    : `✅ 共读取 ${r.rows_total} 行。其中 ${r.rows_new} 行写入数据库、${r.rows_dup} 行判定为库内已有（已跳过）、${r.rows_invalid} 行异常留档。所有原始行已完整存入批次台账，可随时回看。`;

  $('rBody').innerHTML = `
    <div class="note">${lead}</div>
    ${extra.length ? `<div class="note" style="background:#f2faf5;border-color:#cfe0d6;color:#1f6f43">🧩 已自动保留 ${extra.length} 个额外字段（未映射列，原样存入冗余区）：${extra.map(x => `<span class="chip">${esc(x)}</span>`).join(' ')}</div>` : ''}
    <div class="res2" style="display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px">
      <div>
        <h3 style="margin-top:4px">字段识别结果</h3>
        <div style="max-height:300px;overflow:auto">
          <table class="dt maptab"><thead><tr><th>目标字段</th><th>来源列</th></tr></thead><tbody>${mapRows || '<tr><td colspan="2" class="muted">无</td></tr>'}</tbody></table>
        </div>
        ${Object.keys(r.mapping || {}).length > 8 ? `<div class="muted" style="margin-top:4px">共 ${Object.keys(r.mapping || {}).length} 项已识别，框内可滚动查看</div>` : ''}
      </div>
      <div>
        <h3 style="margin-top:4px">本次新增诊断分布</h3>
        ${diagRows}
        ${r.totals ? `<h3 style="margin-top:12px">导入后库内现状</h3>
        <div class="muted" style="line-height:1.9">
          患者 ${r.totals.patients} 人 · 就诊 ${r.totals.visits} 人次 · 累计收入 ${money(r.totals.revenue)}<br>
          数据区间 ${esc((r.totals.first_at || '').slice(0, 10))} ~ ${esc((r.totals.last_at || '').slice(0, 10))}
        </div>` : ''}
      </div>
    </div>
    ${invRows ? `<h3 style="margin-top:12px">异常行（已留档，未丢弃）</h3>
      <table class="dt"><thead><tr><th>行号</th><th>原因</th><th>原始内容</th></tr></thead><tbody>${invRows}</tbody></table>` : ''}
    <div style="margin-top:10px"><a class="btn sm primary" href="analytics.php">查看全院数据分析 →</a> <a class="btn sm" href="patients.php">查看患者档案 →</a></div>`;
}

/* ---- 历史 ---- */
async function loadHist() {
  const r = await fetch(API + 'history');
  const j = await r.json();
  if (!j.ok) { $('hist').innerHTML = '<div class="muted">加载失败</div>'; return; }
  const bs = j.batches || [];
  if (!bs.length) { $('hist').innerHTML = '<div class="muted">暂无导入记录</div>'; return; }
  $('hist').innerHTML = `<table class="dt"><thead><tr><th>#</th><th>文件</th><th>总行数</th><th>新增</th><th>重复</th><th>异常</th><th>额外字段</th><th>新增金额</th><th>时间</th><th>状态</th><th></th></tr></thead><tbody>
    ${bs.map(b => `<tr>
      <td>${b.id}</td>
      <td style="white-space:normal;max-width:260px">${esc(b.filename)}</td>
      <td>${b.rows_total}</td>
      <td><span class="tag new">${b.rows_new}</span></td>
      <td><span class="tag dup">${b.rows_dup}</span></td>
      <td><span class="tag inv">${b.rows_invalid}</span></td>
      <td>${b.rows_extra}</td>
      <td>${money(b.fee_new)}</td>
      <td>${esc((b.created_at || '').slice(0, 16))}</td>
      <td>${b.status === 'done' ? '<span class="tag new">完成</span>' : (b.status === 'failed' ? '<span class="tag inv">失败</span>' : '<span class="tag">' + esc(b.status) + '</span>')}</td>
      <td><button class="btn sm" onclick="showBatch(${b.id})">明细</button></td>
    </tr>`).join('')}
  </tbody></table><div class="muted swipehint">← 表格可左右滑动查看完整列 →</div>`;
}

async function showBatch(id) {
  const r = await fetch(API + 'batch&id=' + id);
  const j = await r.json();
  if (!j.ok) { alert(j.error || '加载失败'); return; }
  const rows = j.rows || [];
  $('mBox').innerHTML = `<div style="display:flex;align-items:center;gap:10px;margin-bottom:10px">
      <h3 style="margin:0">批次 #${id} 逐行留档</h3>
      <span class="muted">共 ${rows.length} 行（单批最多显示 300 行）</span>
      <button class="btn sm" style="margin-left:auto" onclick="closeModal()">关闭</button>
    </div>
    <table class="dt"><thead><tr><th>行号</th><th>结论</th><th>说明</th><th>额外字段</th><th>原始行</th></tr></thead><tbody>
    ${rows.map(x => {
      const cls = x.status === 'new' ? 'new' : (x.status === 'dup' ? 'dup' : 'inv');
      const label = x.status === 'new' ? '已入库' : (x.status === 'dup' ? '重复跳过' : '异常');
      let raw = '';
      try { const o = JSON.parse(x.raw_json || '{}'); raw = Object.entries(o).map(([k, v]) => v).join(' | '); } catch (e) {}
      let ex = '';
      try { const o = JSON.parse(x.extra_json || '{}'); ex = Object.entries(o).map(([k, v]) => k + '=' + v).join('，'); } catch (e) {}
      return `<tr><td>${x.row_no}</td><td><span class="tag ${cls}">${label}</span></td><td style="white-space:normal;max-width:200px">${esc(x.reason || '')}</td><td style="white-space:normal;max-width:180px">${esc(ex)}</td><td style="white-space:normal;max-width:320px;font-size:12px;color:#66707a">${esc(raw.slice(0, 160))}</td></tr>`;
    }).join('') || '<tr><td colspan="5" class="muted">无记录</td></tr>'}
    </tbody></table>`;
  $('mDetail').classList.add('show');
}
function closeModal() { $('mDetail').classList.remove('show'); }
$('mDetail').onclick = e => { if (e.target.id === 'mDetail') closeModal(); };

/* 深链接：upload.php?batch=5 复现该批次当时的导入结果（回看模式） */
loadHist().then(() => {
  const B = new URLSearchParams(location.search).get('batch');
  if (!B) return;
  fetch(API + 'replay&id=' + encodeURIComponent(B))
    .then(r => r.json())
    .then(j => { if (j.ok) renderResult(j.result); })
    .catch(() => {});
});
</script>
</body>
</html>
