<?php
/* 有医帮 - 药品知识库（说明书检索与维护）
 * 定位：开方/审方时要能查到「这药治什么、谁不能用、和什么冲突」。
 * 口径：一个品种（名称+规格）一条，说明书字段与检索逻辑在 lib/kb.php，页面只负责展示与收集。
 * 数据规模：内置种子是高频品种，真实规模靠 CSV 批量导入扩充（不假装自己有 20 万条）。
 * 权限：查看 kb_view；维护与导入 kb_edit。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/kb.php';
need_login();
if (!can('kb_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('kb_edit');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>药品知识库 - 有医帮</title>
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
.btn[disabled]{opacity:.5;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters input,.filters select{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
.filters input#kw{width:280px;max-width:100%}
.filters label{white-space:nowrap;font-size:13px;color:#66707a}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable tr.sel td{background:#f0f8f3}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
/* 操作按钮不许竖排（列窄时「说明书」会被拆成三行），药名列留够宽度避免品名折行 */
.utable .ops button{white-space:nowrap}
.utable td.bn{min-width:160px;white-space:nowrap}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap;background:#eef4f0;color:#1f6f43}
.pill.herb{background:#e9f6ec;color:#2e7d32}
.pill.patent{background:#fff7e6;color:#a06b00}
.pill.western{background:#eaf0fb;color:#2f5aa8}
.issuebox{border-radius:8px;padding:10px 12px;margin:10px 0;font-size:13px}
.issuebox.bad{background:#fdecec;color:#c62828}
.issuebox.warn{background:#fff8e6;color:#a06b00}
.issuebox.good{background:#e6f9ef;color:#00794d}
.detail{background:#fafcfb;border:1px solid #e2ece6;border-radius:8px;padding:12px 14px}
.detail h4{margin:0 0 8px;font-size:15px;color:#1f6f43}
.detail .row{font-size:13px;line-height:1.7;padding:4px 0;border-bottom:1px dashed #ececec}
.detail .row:last-child{border-bottom:0}
.detail .lb{color:#66707a;display:inline-block;min-width:110px}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:50}
.modal.show{display:flex}
.modal .box{background:#fff;border-radius:10px;padding:16px 18px;width:720px;max-width:calc(100vw - 24px);max-height:86vh;overflow:auto}
.modal h4{margin:0 0 10px;font-size:15px;color:#1f6f43}
.modal .row{display:flex;gap:8px;margin-bottom:8px;align-items:flex-start;flex-wrap:wrap}
.modal label{font-size:13px;color:#66707a;min-width:110px;padding-top:6px}
.modal input,.modal select,.modal textarea{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;font-family:inherit}
.modal textarea{width:100%;min-height:56px}
.modal .foot{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.modal .hint{font-size:12px;color:#8a939b;line-height:1.6;margin:6px 0 10px}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th.hide,.utable td.hide{display:none}
}
</style>
</head>
<body>
<?php $NAV_CURRENT='kb.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>📚 药品知识库</h2>
    <span class="sub">说明书检索（适应症/禁忌/相互作用），开方与审方时查依据；支持 CSV 批量扩充。</span>
    <span class="sp"></span>
    <?php if ($canEdit): ?><button class="btn ghost" onclick="doSeed()">导入内置种子</button><?php endif; ?>
  </div>
  <div class="msg" id="msg"></div>

  <div class="card"><div class="kpis" id="kpis"></div></div>

  <div class="card">
    <h3>🔍 检索<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">关键词同时搜名称与适应症/禁忌——医生常记得「治什么」，记不清确切品名</span></h3>
    <div class="filters">
      <input id="kw" placeholder="药品名 / 适应症 / 禁忌" onkeydown="if(event.key==='Enter')doSearch()">
      <select id="cat" onchange="doSearch()"><option value="">全部类别</option></select>
      <button class="btn sm" onclick="doSearch()">查询</button>
      <?php if ($canEdit): ?><button class="btn sm ghost" onclick="openEdit()">＋ 新增条目</button><?php endif; ?>
    </div>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card" id="detailCard" style="display:none">
    <h3>📄 说明书详情<span class="sp"></span>
      <?php if ($canEdit): ?><button class="btn sm ghost" onclick="editCurrent()">编辑</button><?php endif; ?></h3>
    <div id="detailBox"></div>
  </div>

  <div class="card">
    <h3>🧩 覆盖缺口<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">药品字典里还没有说明书的品种——这是知识库该补的清单</span></h3>
    <div id="gapBox"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>📥 CSV 批量导入<span class="sp"></span>
      <span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">列头固定，缺列整批拒（宁可拒也不猜列序，猜错会把禁忌写进适应症）</span></h3>
    <div class="hint" id="headHint" style="font-size:12px;color:#8a939b;margin-bottom:8px"></div>
    <textarea id="csv" placeholder="name,spec,category,manufacturer,indications,dosage,contraindications,adverse,interactions,precautions,storage,source" style="width:100%;min-height:110px;border:1px solid #d9dee3;border-radius:6px;padding:8px;font-family:ui-monospace,Menlo,monospace;font-size:12px"></textarea>
    <div style="margin-top:8px">
      <button class="btn" onclick="doImport()" <?= $canEdit ? '' : 'disabled' ?>>导入</button>
      <span class="dim" style="font-size:12px;color:#8a939b">category 取 western/patent/herb/other</span>
    </div>
    <div id="importBox" style="margin-top:8px"></div>
  </div>
</div>

<div class="modal" id="dlg"><div class="box"><div id="dlgBody"></div></div></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let CATS = {}, FIELDS = {}, ROWS = [], CUR = null;
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
function msg(t, ok) {
  const m = document.getElementById('msg');
  m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err');
  setTimeout(() => { m.className = 'msg'; }, 5000);
}
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
const catPill = c => '<span class="pill ' + esc(c) + '">' + esc(CATS[c] || c) + '</span>';

async function boot() {
  /* 深链：接诊页说明书弹层「维护知识库」跳过来时带 kw/id，直接落到对应条目 */
  const qp = new URLSearchParams(location.search);
  if (qp.get('kw')) document.getElementById('kw').value = qp.get('kw');
  try {
    const j = await api('kb_stats');
    CATS = j.cats || {};
    const s = j.stats || {};
    document.getElementById('kpis').innerHTML = [
      ['说明书条目', s.cnt || 0, ''],
      ['启用', s.active || 0, ''],
      ['药品字典品种', s.drug_dict_cnt || 0, ''],
      ['未覆盖品种', s.uncovered || 0, 'hot'],
      ['类别分布', Object.entries(s.by_category || {}).map(([k, v]) => (CATS[k] || k) + ' ' + v).join(' / ') || '—', ''],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    const sel = document.getElementById('cat');
    if (sel.options.length <= 1) Object.entries(CATS).forEach(([k, v]) => sel.insertAdjacentHTML('beforeend', '<option value="' + esc(k) + '">' + esc(v) + '</option>'));
    document.getElementById('headHint').textContent = '列头：' + (j.headers || []).join(', ');
    renderGap(j.uncovered || []);
    await doSearch();
    if (qp.get('id')) await openDetail(qp.get('id'));
  } catch (e) { msg(e.message, false); }
}

function renderGap(rows) {
  const box = document.getElementById('gapBox');
  if (!rows.length) { box.innerHTML = '<div class="issuebox good">药品字典里的品种都已覆盖</div>'; return; }
  box.innerHTML = '<div class="issuebox warn"><b>未覆盖 ' + rows.length + ' 个品种（此处只列前 60 个）：</b>'
    + rows.map(r => '<div style="padding:2px 0">' + catPill(r.cat) + ' ' + esc(r.name) + ' <span class="dim">' + esc(r.spec || '') + '</span>'
      + (CAN_EDIT ? ' <button class="btn sm ghost" data-act="fill" data-name="' + esc(r.name) + '" data-spec="' + esc(r.spec || '') + '" data-cat="' + esc(r.cat) + '">补录</button>' : '') + '</div>').join('')
    + '</div>';
}

async function doSearch() {
  const box = document.getElementById('listBox');
  try {
    const kw = document.getElementById('kw').value.trim(), cat = document.getElementById('cat').value;
    const j = await api('kb_search&kw=' + encodeURIComponent(kw) + '&cat=' + encodeURIComponent(cat));
    CATS = j.cats || {}; FIELDS = j.fields || {}; ROWS = j.rows || [];
    if (!ROWS.length) { box.innerHTML = '<div class="empty">没有匹配的说明书条目' + (CAN_EDIT ? '（可点右上「导入内置种子」先铺一批）' : '') + '</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>药品</th><th>类别</th><th class="hide">适应症</th>'
      + '<th>禁忌</th><th class="hide">相互作用</th><th class="hide">更新</th><th>操作</th></tr></thead><tbody>'
      + ROWS.map(r => '<tr><td class="bn"><b>' + esc(r.name) + '</b><div class="dim">' + esc(r.spec) + ' ' + esc(r.manufacturer || '') + '</div></td>'
        + '<td>' + catPill(r.category) + '</td>'
        + '<td class="hide dim">' + esc(String(r.indications || '').slice(0, 46)) + '</td>'
        + '<td class="dim">' + esc(String(r.contraindications || '—').slice(0, 30)) + '</td>'
        + '<td class="hide dim">' + esc(r.interactions_brief || '—') + '</td>'
        + '<td class="hide dim">' + esc(r.updated_at || '') + '</td>'
        + '<td><div class="ops"><button class="btn sm ghost" data-act="open" data-id="' + esc(r.id) + '">说明书</button></div></td></tr>').join('')
      + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

async function openDetail(id) {
  try {
    const j = await api('kb_get&id=' + id);
    CUR = j.row; FIELDS = j.fields || FIELDS; CATS = j.cats || CATS;
    document.getElementById('detailCard').style.display = '';
    const r = j.row;
    let html = '<div class="detail"><h4>' + esc(r.name) + ' <span class="dim" style="font-size:13px">' + esc(r.spec) + '</span> ' + catPill(r.category) + '</h4>';
    html += '<div class="row"><span class="lb">生产厂家</span>' + esc(r.manufacturer || '—') + '</div>';
    Object.entries(FIELDS).forEach(([k, lb]) => { html += '<div class="row"><span class="lb">' + esc(lb) + '</span>' + esc(r[k] || '—') + '</div>'; });
    html += '<div class="row"><span class="lb">来源</span>' + esc(r.source || '—') + '</div>';
    html += '<div class="row"><span class="lb">维护</span>' + esc(r.uname || '—') + ' · ' + esc(r.updated_at || '') + '</div></div>';
    document.getElementById('detailBox').innerHTML = html;
  } catch (e) { msg(e.message, false); }
}

function openEdit(pre) {
  pre = pre || {};
  const opts = Object.entries(CATS).map(([k, v]) => '<option value="' + esc(k) + '"' + ((pre.category || 'western') === k ? ' selected' : '') + '>' + esc(v) + '</option>').join('');
  let html = '<h4>' + (pre.id ? '编辑说明书' : '新增说明书') + '</h4>'
    + '<div class="hint">一个品种（名称+规格）一条；规格不同禁忌可能不同，不要合并。</div>'
    + '<div class="row"><label>药品名</label><input id="fName" style="flex:1" value="' + esc(pre.name || '') + '"></div>'
    + '<div class="row"><label>规格</label><input id="fSpec" style="flex:1" value="' + esc(pre.spec || '') + '" placeholder="如 0.25g×24粒 / 饮片"></div>'
    + '<div class="row"><label>类别</label><select id="fCat">' + opts + '</select>'
    + '<label style="min-width:auto">厂家</label><input id="fMfr" style="flex:1" value="' + esc(pre.manufacturer || '') + '"></div>';
  Object.entries(FIELDS).forEach(([k, lb]) => {
    html += '<div class="row"><label>' + esc(lb) + '</label><textarea id="f_' + esc(k) + '">' + esc(pre[k] || '') + '</textarea></div>';
  });
  html += '<div class="row"><label>来源</label><input id="fSource" style="flex:1" value="' + esc(pre.source || '') + '" placeholder="说明书 / 药监局 / 厂商"></div>'
    + '<div class="foot"><button class="btn ghost" onclick="closeDlg()">取消</button><button class="btn" onclick="saveEdit(' + (pre.id || 0) + ')">保存</button></div>';
  showDlg(html);
}

async function saveEdit(id) {
  const d = { name: document.getElementById('fName').value, spec: document.getElementById('fSpec').value,
    category: document.getElementById('fCat').value, manufacturer: document.getElementById('fMfr').value,
    source: document.getElementById('fSource').value };
  Object.keys(FIELDS).forEach(k => { d[k] = document.getElementById('f_' + k).value; });
  if (id) d.id = id;
  try {
    const j = await api('kb_save', d);
    closeDlg();
    msg('已保存：' + j.row.name + ' ' + j.row.spec, true);
    await boot();
    await openDetail(j.row.id);
  } catch (e) { msg(e.message, false); }
}
function editCurrent() { if (CUR) openEdit(CUR); }

async function doSeed() {
  if (!confirm('导入内置高频品种说明书（已存在的品种跳过，不覆盖人工维护过的内容）？')) return;
  try {
    const j = await api('kb_seed');
    msg('种子导入完成：新增 ' + j.inserted + ' 条，已存在跳过 ' + j.skipped + ' 条', true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

async function doImport() {
  const csv = document.getElementById('csv').value;
  const box = document.getElementById('importBox');
  try {
    const j = await api('kb_import', { csv: csv });
    box.innerHTML = '<div class="issuebox ' + (j.bad_cnt ? 'warn' : 'good') + '">导入 ' + j.imported + ' 条'
      + (j.bad_cnt ? '，失败 ' + j.bad_cnt + ' 条：' : '')
      + (j.bad || []).map(b => '<div>第 ' + b.line + ' 行：' + esc(b.msg) + '</div>').join('') + '</div>';
    await boot();
  } catch (e) { box.innerHTML = '<div class="issuebox bad">' + esc(e.message) + '</div>'; }
}

function closeDlg() { document.getElementById('dlg').className = 'modal'; }
function showDlg(html) { document.getElementById('dlgBody').innerHTML = html; document.getElementById('dlg').className = 'modal show'; }

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  try {
    if (b.dataset.act === 'open') await openDetail(b.dataset.id);
    else if (b.dataset.act === 'fill') openEdit({ name: b.dataset.name, spec: b.dataset.spec, category: b.dataset.cat });
  } catch (e) { msg(e.message, false); }
});
document.getElementById('dlg').addEventListener('click', ev => { if (ev.target.id === 'dlg') closeDlg(); });
boot();
</script>
</body>
</html>
