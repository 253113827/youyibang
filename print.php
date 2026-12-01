<?php
/* 有医帮 - 打印中心（阶段二第 6 项）
 * 一处选择就诊、勾选单据、预览、打印：病历/处方笺、收款收据、发药单与用药指导、药袋标签、挂号条。
 * 批量：按日期列出当日就诊，可勾选多条批量打开打印（浏览器逐页打印，避免一次弹太多窗口）。
 * 版式全部由服务端渲染（print_opd/print_charge/print_dispense/print_label/print_reg），前端只做选择与预览。 */
require_once __DIR__ . '/config.php';
need_login();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>打印中心 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
body { background:#f4f6f8; }
.wrap { max-width:1280px; margin:0 auto; padding:14px 16px 30px; }
.panel { background:#fff; border:1px solid #e6e9ee; border-radius:10px; padding:14px; }
.panel h3 { margin:0 0 10px; font-size:15px; }
.row { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-bottom:8px; }
.row input[type=text], .row input[type=date] { padding:7px 9px; border:1px solid #d9d9d9; border-radius:6px; font:inherit; font-size:13px; }
.row input[type=text] { flex:1; min-width:180px; }
.btn { display:inline-block; padding:6px 11px; border-radius:6px; font-size:12px; border:1px solid #d9d9d9; background:#fff; color:#44505c; cursor:pointer; text-decoration:none; }
.btn.primary { background:#00b578; color:#fff; border-color:#00b578; }
.btn.gray { background:#f4f6f8; }
.btn.sm { padding:3px 8px; font-size:11px; }
.btn:disabled { opacity:.45; cursor:default; }
.layout { display:grid; grid-template-columns:400px 1fr; gap:12px; margin-top:12px; }
.docs { display:flex; flex-direction:column; gap:6px; margin-top:6px; }
.doc { display:flex; align-items:center; gap:8px; border:1px solid #e6e9ee; border-radius:7px; padding:8px 10px; font-size:13px; cursor:pointer; }
.doc:hover { border-color:#00b578; }
.doc input { margin:0; }
.doc .d { font-size:11px; color:#99a1ad; margin-left:auto; }
.vlist { max-height:520px; overflow:auto; border:1px solid #e6e9ee; border-radius:8px; }
.vitem { display:flex; gap:8px; align-items:center; padding:8px 10px; border-bottom:1px solid #f2f4f7; font-size:13px; cursor:pointer; }
.vitem:hover { background:#f7fafc; }
.vitem.on { background:#e8f4ee; }
.vitem .no { font-size:11px; color:#99a1ad; font-weight:400; }
.vitem .nm { font-weight:600; }
.vitem .meta { font-size:11px; color:#99a1ad; margin-left:auto; }
.preview { background:#fff; border:1px solid #e6e9ee; border-radius:10px; padding:0; overflow:hidden; height:640px; }
.preview iframe { width:100%; height:100%; border:0; }
.empty { padding:24px; text-align:center; color:#99a1ad; font-size:13px; }
.badge { font-size:11px; padding:1px 7px; border-radius:9px; background:#eef3f8; color:#3a6ea5; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<div class="wrap">
  <div class="panel">
    <h3>🖨 打印中心</h3>
    <div class="row">
      <input type="text" id="q" placeholder="按患者姓名 / 手机号 / 病历号 查找就诊" onkeydown="if(event.key==='Enter')searchPatient()">
      <button class="btn primary" onclick="searchPatient()">🔎 查找</button>
      <span style="font-size:12px;color:#66707a">或按日期列当日就诊：</span>
      <input type="date" id="d" onchange="loadDay()">
      <button class="btn gray" onclick="loadDay()">列当日</button>
    </div>
    <div style="font-size:11px;color:#99a1ad">单据金额一律由服务端按库内价格重算，与收费/发药台账同口径；预览页可直接「打印 / 另存 PDF」。</div>
  </div>

  <div class="layout">
    <div class="panel">
      <h3>① 选择就诊</h3>
      <div class="vlist" id="vlist"><div class="empty">先查找患者，或列当日就诊</div></div>
    </div>

    <div class="panel">
      <h3>② 勾选单据并预览</h3>
      <div class="docs" id="docs"></div>
      <div class="row" style="margin-top:10px">
        <button class="btn primary" id="btnPreview" onclick="previewDoc()" disabled>👁 预览</button>
        <button class="btn gray" id="btnPrint" onclick="printDoc()" disabled>🖨 直接打印</button>
        <button class="btn gray" id="btnBatch" onclick="batchPrint()" disabled>🖨🖨 批量打印所选单据</button>
      </div>
      <div class="preview" id="pv"><div class="empty">选择就诊与单据后在此预览</div></div>
    </div>
  </div>
</div>

<script>
var A = 'api.php?act=';
var $ = id => document.getElementById(id);
var esc = s => (s == null ? '' : String(s)).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
/* 单据清单：act 为服务端渲染入口，size 只作说明 */
var DOCS = [
  { key: 'opd',      act: 'print_opd',      name: '病历 / 处方笺（A4）', d: '含四诊、处方逐味、检查照片' },
  { key: 'charge',   act: 'print_charge',   name: '收款收据（A5）', d: '明细+实收+收款人' },
  { key: 'dispense', act: 'print_dispense', name: '发药单 / 用药指导（A4）', d: '用法用量+注意事项，不含金额' },
  { key: 'label',    act: 'print_label',    name: '药袋标签（90×50mm）', d: '每味一袋一张' },
  { key: 'reg',      act: 'print_reg',      name: '挂号条 / 排队号（80×60mm）', d: '号位+科室+医生' }
];
var S = { vid: 0, name: '', rows: [] };

/* 单据勾选区：默认勾病历 + 收款收据（门诊最常用两张） */
function renderDocs() {
  $('docs').innerHTML = DOCS.map(d =>
    '<label class="doc"><input type="checkbox" value="' + d.key + '"' + (d.key === 'opd' || d.key === 'charge' ? ' checked' : '') + '>' +
    '<span>' + esc(d.name) + '</span><span class="d">' + esc(d.d) + '</span></label>').join('');
  syncBtns();
}
function chosen() {
  return Array.prototype.slice.call(document.querySelectorAll('.doc input:checked')).map(x => x.value);
}
function syncBtns() {
  var ok = !!S.vid && chosen().length > 0;
  $('btnPreview').disabled = !ok;
  $('btnPrint').disabled = !ok;
  $('btnBatch').disabled = !ok;
}
document.addEventListener('change', e => { if (e.target.closest('.doc')) syncBtns(); });

function searchPatient() {
  var q = $('q').value.trim();
  if (!q) return;
  fetch(A + 'patient_list&q=' + encodeURIComponent(q)).then(r => r.json()).then(j => {
    var rows = j.rows || j.list || [];
    if (!rows.length) { $('vlist').innerHTML = '<div class="empty">没有匹配的患者</div>'; return; }
    /* 患者可能多次就诊：逐个取就诊记录，按时间倒序汇总（最多 8 位患者，避免一次拉太多） */
    var ps = rows.slice(0, 8);
    Promise.all(ps.map(p => fetch(A + 'patient_visits&patient_id=' + p.id).then(r => r.json()).catch(() => ({ ok: false }))))
      .then(list => {
        var vs = [];
        list.forEach((j2, i) => {
          ((j2 && j2.visits) || []).forEach(v => vs.push({
            id: v.id, name: ps[i].name, registered_at: v.registered_at, status: v.status,
            total_fee: v.total_fee, visit_type: v.visit_type
          }));
        });
        vs.sort((a, b) => String(b.registered_at || '').localeCompare(String(a.registered_at || '')));
        renderVisits(vs);
      });
  }).catch(() => { $('vlist').innerHTML = '<div class="empty">查找失败</div>'; });
}

function loadDay() {
  var d = $('d').value;
  fetch(A + 'print_batch_list' + (d ? '&date=' + encodeURIComponent(d) : '')).then(r => r.json()).then(j => {
    if (!j.ok) { $('vlist').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
    if (!$('d').value) $('d').value = j.date;
    renderVisits((j.rows || []).map(v => ({
      id: v.id, name: v.name, registered_at: v.registered_at, status: v.status,
      total_fee: v.total_fee, visit_type: v.visit_type, rx_cnt: v.rx_cnt
    })));
  }).catch(() => { $('vlist').innerHTML = '<div class="empty">加载失败</div>'; });
}

function renderVisits(vs) {
  S.rows = vs;
  $('vlist').innerHTML = vs.length ? vs.map(v =>
    '<div class="vitem" data-vid="' + v.id + '" onclick="pickVisit(' + v.id + ',&#39;' + esc(v.name) + '&#39;,this)">' +
    '<span class="badge">#' + v.id + '</span><span class="nm">' + esc(v.name) + '</span>' +
    '<span class="meta">' + esc((v.registered_at || '').slice(0, 16)) + ' · ¥' + Number(v.total_fee || 0).toFixed(2) + '</span></div>').join('')
    : '<div class="empty">无就诊记录</div>';
}

function pickVisit(vid, name, el) {
  S.vid = vid; S.name = name;
  document.querySelectorAll('.vitem').forEach(x => x.classList.remove('on'));
  if (el) el.classList.add('on');
  syncBtns();
  previewDoc();
}

function docUrl(key) {
  var d = DOCS.find(x => x.key === key);
  return d ? (A + d.act + '&visit_id=' + S.vid) : '';
}

function previewDoc() {
  var keys = chosen();
  if (!keys.length || !S.vid) return;
  /* 预览只显示第一张勾选单据；批量打印会把勾选的都打开 */
  $('pv').innerHTML = '<iframe src="' + docUrl(keys[0]) + '"></iframe>';
}

function printDoc() {
  var keys = chosen();
  if (!keys.length || !S.vid) return;
  /* 直接打印：新窗口打开后立即触发打印，用户可取消 */
  var w = window.open(docUrl(keys[0]), '_blank');
  if (w) setTimeout(() => { try { w.print(); } catch (e) {} }, 600);
}

function batchPrint() {
  var keys = chosen();
  if (!keys.length || !S.vid) return;
  /* 批量：每张单据一个窗口；浏览器可能拦截多窗口，故先提示 */
  if (keys.length > 2 && !confirm('将打开 ' + keys.length + ' 个打印窗口（浏览器可能询问是否允许弹窗），继续？')) return;
  keys.forEach((k, i) => {
    var w = window.open(docUrl(k), '_blank');
    if (w) setTimeout(() => { try { w.print(); } catch (e) {} }, 800 + i * 400);
  });
}

renderDocs();
loadDay();
</script>
</body>
</html>
