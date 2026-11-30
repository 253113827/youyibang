<?php
/* 有医帮 - 药品追溯码采集工作台
 * 定位：医保/药监检查要按批次拿出码级记录，所以采集必须是「一码一行、可查可报」。
 * 口径：归一化、查重、批次上限、码与药品匹配、上报留痕全部在 lib/trace.php，
 *       页面只负责把扫码枪输入送进去、把失败明细摊开给操作员看。
 * 权限：查看 trace_view；采集与上报 trace_edit。
 */
require __DIR__ . '/config.php';
require __DIR__ . '/lib/perm.php';
require __DIR__ . '/lib/trace.php';
need_login();
if (!can('trace_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('trace_edit');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>药品追溯码 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px;overflow-x:auto;-webkit-overflow-scrolling:touch}
.navbar .logo{font-weight:700;margin-right:14px;white-space:nowrap}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px;white-space:nowrap}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto;white-space:nowrap}
.wrap{max-width:1180px;margin:18px auto 40px;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sub{color:#66707a;font-size:12px}
.hd .sp{margin-left:auto}
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.btn.sm{padding:4px 10px;font-size:12px}
.btn.warn{background:#d48806}
.btn:disabled{opacity:.45;cursor:not-allowed}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.kpi.ok b{color:#00a05a}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters select,.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
.filters input[type=date]{width:150px;flex:0 0 auto}
.filters input#kw{width:200px;max-width:100%}
.filters label{white-space:nowrap;font-size:13px;color:#66707a}
/* 全局样式里 select 会占满整行，导致筛选控件各占一行；这里统一收窄成行内控件 */
.filters select{width:auto;flex:0 0 auto;min-width:150px;max-width:280px}
.scanbox .filters select{min-width:180px}
.scanbox{background:#f6faf8;border:2px dashed #9ecfb4;border-radius:10px;padding:14px}
.scanbox input#codes{width:100%;font-size:20px;letter-spacing:1px;padding:10px 12px;border:1px solid #cfe3d7;border-radius:8px;font-family:ui-monospace,Menlo,monospace}
.scanbox .hint{font-size:12px;color:#8a939b;margin-top:8px;line-height:1.7}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.utable .mono{font-family:ui-monospace,Menlo,monospace;font-size:12px}
.pill{display:inline-block;padding:1px 7px;border-radius:3px;font-size:12px;white-space:nowrap}
.tst-collected{background:#fff7e6;color:#d48806}
.tst-reported{background:#e6f9ef;color:#00a05a}
.tst-failed{background:#fdecec;color:#c62828}
.faillist{background:#fdecec;border-radius:8px;padding:10px 12px;margin-top:10px;font-size:13px;color:#c62828}
.faillist b{display:block;margin-bottom:6px}
.faillist .it{font-family:ui-monospace,Menlo,monospace;font-size:12px;padding:3px 0;border-bottom:1px dashed #f5c6c6}
.msg{font-size:13px;padding:8px 12px;border-radius:6px;margin-bottom:10px;display:none}
.msg.ok{background:#e6f9ef;color:#00794d;display:block}
.msg.err{background:#fdecec;color:#c62828;display:block}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
@media (max-width:900px){
  .wrap{padding:0 10px}
  .kpis{grid-template-columns:repeat(2,1fr)}
  .utable th.hide,.utable td.hide{display:none}
  .scanbox input#codes{font-size:16px}
}
</style>
</head>
<body>
<div class="navbar">
  <span class="logo">有医帮</span>
  <a href="index.php">工作台</a>
  <a href="reception.php">接诊</a>
  <a href="charge.php">收费</a>
  <a href="member.php">会员储值</a>
  <a href="therapy.php">理疗执行</a>
  <a href="followup.php">客户维护</a>
  <a href="decoction.php">代煎快递</a>
  <?php if (can('trace_view')): ?><a href="trace.php" class="act">追溯码</a><?php endif; ?>
  <span class="right"><a href="logout.php">退出</a></span>
</div>

<div class="wrap">
  <div class="hd">
    <h2>🔖 药品追溯码采集</h2>
    <span class="sub">一码一行、查重拦截、批次上限、上报留痕。检查时按批次就能拿出码级记录。</span>
    <span class="sp"></span>
    <button class="btn ghost" onclick="boot()">刷新</button>
  </div>
  <div class="msg" id="msg"></div>

  <div class="card">
    <div class="filters">
      <label>统计区间</label>
      <input type="date" id="from" value="<?= date('Y-m-01') ?>">
      <label>至</label>
      <input type="date" id="to" value="<?= date('Y-m-d') ?>">
      <button class="btn sm" onclick="boot()">查看</button>
    </div>
    <div class="kpis" id="kpis"></div>
  </div>

  <?php if ($canEdit): ?>
  <div class="card">
    <h3>📷 扫码采集<span class="sp"></span><span class="dim" style="font-size:12px;color:#8a939b;font-weight:400">扫码枪连扫免点击：回车即提交，失败明细在下方摊开</span></h3>
    <div class="scanbox">
      <div class="filters" style="margin-bottom:8px">
        <label>药品</label>
        <select id="drug" onchange="loadBatches()" style="min-width:260px"><option value="0">— 先选药品 —</option></select>
        <label>批次</label>
        <select id="batch" style="min-width:200px"><option value="">— 选批次（可留空）—</option></select>
        <label>环节</label>
        <select id="source">
          <option value="stock_in">入库</option>
          <option value="dispense">发药</option>
          <option value="charge">收费</option>
          <option value="manual" selected>手工补录</option>
        </select>
      </div>
      <input id="codes" placeholder="扫码或粘贴追溯码（可多枚）" autocomplete="off">
      <div class="hint">扫外箱「大码」时会按 20 位一段自动切成小盒码一起入库；同一枚码重复扫会被拦下。</div>
      <div style="margin-top:8px"><button class="btn" onclick="doCollect()">采集</button>
        <span class="dim" style="font-size:12px;color:#8a939b;margin-left:8px" id="scanHint"></span></div>
      <div id="failBox"></div>
    </div>
  </div>
  <?php endif; ?>

  <div class="card">
    <h3>🧾 采集台账<span class="sp"></span>
      <?php if ($canEdit): ?><button class="btn sm warn" onclick="doReport()">上报选中</button><?php endif; ?>
    </h3>
    <div class="filters">
      <select id="stFilter" onchange="loadList()">
        <option value="">全部状态</option>
        <option value="collected">已采集待上报</option>
        <option value="reported">已上报</option>
        <option value="failed">上报失败</option>
      </select>
      <input id="kw" placeholder="码 / 药品 / 批次" onkeydown="if(event.key==='Enter')loadList()">
      <button class="btn sm ghost" onclick="loadList()">查询</button>
      <span class="dim" style="font-size:12px;color:#8a939b">上报是把码推给「码上放心」，当前为台账式上报（适配点已留）</span>
    </div>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>
</div>

<script>
const A = 'api.php';
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
let DRUGS = [], ROWS = [];
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const STS = { collected:'已采集待上报', reported:'已上报', failed:'上报失败' };
const SRC = { stock_in:'入库', dispense:'发药', charge:'收费', manual:'手工补录' };

function msg(t, ok) {
  const m = document.getElementById('msg');
  m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err');
  setTimeout(() => { m.className = 'msg'; }, 4000);
}
async function api(action, data) {
  const opt = data ? { method: 'POST', body: new URLSearchParams(data) } : {};
  const r = await fetch(A + '?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
const stPill = s => '<span class="pill tst-' + esc(s) + '">' + esc(STS[s] || s) + '</span>';

async function boot() {
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  try {
    const j = await api('trace_stats&from=' + from + '&to=' + to);
    const s = j.stats || {};
    document.getElementById('kpis').innerHTML = [
      ['应采（入库件数）', s.should || 0, ''],
      ['实采码数', s.got || 0, ''],
      ['采集率', (s.collect_rate === null ? '—' : s.collect_rate + '%'), ''],
      ['已上报', s.reported || 0, 'ok'],
      ['待上报', s.pending || 0, 'hot'],
      ['上报失败', s.failed || 0, 'hot'],
      ['上报率', (s.report_rate === null ? '—' : s.report_rate + '%'), 'ok'],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    await loadDrugs();
    await loadList();
  } catch (e) { msg(e.message, false); }
}

async function loadDrugs() {
  const sel = document.getElementById('drug');
  if (!sel) return;
  try {
    const j = await api('stock_list&limit=200');
    DRUGS = j.rows || [];
    sel.innerHTML = '<option value="0">— 先选药品 —</option>' + DRUGS.map(d =>
      '<option value="' + esc(d.id) + '">' + esc(d.name) + ' ' + esc(d.spec || '') + '</option>').join('');
    /* 拆零码记忆：沿用上次采集的药品/批次，连扫拆零码时不用反复选 */
    const rc = await api('trace_recall');
    if (rc.drug_id) {
      sel.value = rc.drug_id;
      await loadBatches();
      const b = document.getElementById('batch');
      if (rc.batch_no && b) {
        const has = Array.from(b.options).some(o => o.value === rc.batch_no);
        if (!has) b.insertAdjacentHTML('beforeend', '<option value="' + esc(rc.batch_no) + '">' + esc(rc.batch_no) + '</option>');
        b.value = rc.batch_no;
      }
    }
  } catch (e) { /* 药品列表失败不阻断采集 */ }
}

async function loadBatches() {
  const sel = document.getElementById('drug'), b = document.getElementById('batch');
  if (!sel || !b) return;
  const id = sel.value;
  b.innerHTML = '<option value="">— 选批次（可留空）—</option>';
  if (!id || id === '0') return;
  try {
    const j = await api('stock_batches&drug_id=' + id);
    (j.rows || []).forEach(x => {
      b.insertAdjacentHTML('beforeend', '<option value="' + esc(x.batch_no) + '">' + esc(x.batch_no)
        + '（入库 ' + esc(x.qty) + ' 件，剩 ' + esc(x.remain) + '）</option>');
    });
  } catch (e) { msg(e.message, false); }
}

async function doCollect() {
  const inp = document.getElementById('codes');
  const codes = inp.value.trim();
  if (!codes) { msg('先扫码或粘贴追溯码', false); return; }
  const drug = document.getElementById('drug').value;
  if (!drug || drug === '0') { msg('先选药品', false); return; }
  const d = {
    codes: codes,
    drug_id: drug,
    batch_no: document.getElementById('batch').value,
    source: document.getElementById('source').value,
  };
  try {
    const j = await api('trace_collect', d);
    inp.value = '';
    inp.focus();
    document.getElementById('scanHint').textContent = '本次成功 ' + j.ok_cnt + ' 枚' + (j.fail_cnt ? '，失败 ' + j.fail_cnt + ' 枚' : '');
    const fb = document.getElementById('failBox');
    fb.innerHTML = (j.fail && j.fail.length)
      ? '<div class="faillist"><b>以下 ' + j.fail.length + ' 枚没有进账（需要处理）：</b>'
        + j.fail.map(f => '<div class="it">' + esc(f.code) + ' — ' + esc(f.error) + '</div>').join('') + '</div>'
      : '';
    if (j.ok_cnt) msg('已采集 ' + j.ok_cnt + ' 枚', true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

async function loadList() {
  const box = document.getElementById('listBox');
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  const st = document.getElementById('stFilter').value;
  const kw = document.getElementById('kw').value.trim();
  try {
    const j = await api('trace_list&from=' + from + '&to=' + to + '&status=' + st + '&kw=' + encodeURIComponent(kw));
    ROWS = j.rows || [];
    if (!ROWS.length) { box.innerHTML = '<div class="empty">这个区间没有采集记录</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr>'
      + (CAN_EDIT ? '<th style="width:30px"><input type="checkbox" id="ckAll" onclick="toggleAll(this)"></th>' : '')
      + '<th>追溯码</th><th>药品 / 批次</th><th class="hide">环节</th><th>状态</th><th class="hide">上报时间</th><th class="hide">采集人</th></tr></thead><tbody>'
      + ROWS.map(r => '<tr>'
        + (CAN_EDIT ? '<td><input type="checkbox" class="ck" value="' + esc(r.id) + '"' + (r.status === 'reported' ? ' disabled' : '') + '></td>' : '')
        + '<td class="mono">' + esc(r.code) + '</td>'
        + '<td>' + esc(r.drug_name || '—') + '<div class="dim">' + esc(r.batch_no || '无批次') + '</div></td>'
        + '<td class="hide dim">' + esc(SRC[r.source] || r.source) + '</td>'
        + '<td>' + stPill(r.status) + (r.report_msg ? '<div class="dim">' + esc(r.report_msg) + '</div>' : '') + '</td>'
        + '<td class="hide dim">' + esc(r.reported_at || '—') + '</td>'
        + '<td class="hide dim">' + esc(r.uname || '') + '</td></tr>').join('')
      + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">加载失败：' + esc(e.message) + '</div>'; }
}

function toggleAll(el) {
  document.querySelectorAll('.ck').forEach(c => { if (!c.disabled) c.checked = el.checked; });
}

async function doReport() {
  const ids = Array.from(document.querySelectorAll('.ck')).filter(c => c.checked && !c.disabled).map(c => c.value);
  if (!ids.length) { msg('先勾选要上报的码（已上报的不可再选）', false); return; }
  try {
    const j = await api('trace_report', { ids: ids.join(',') });
    msg('上报完成：成功 ' + j.ok + ' 条，失败 ' + j.fail + ' 条', true);
    await boot();
  } catch (e) { msg(e.message, false); }
}

/* 扫码枪连扫：输入框回车即采集，采完保持焦点，下一枪直接进来（免点击） */
document.addEventListener('DOMContentLoaded', () => {
  const inp = document.getElementById('codes');
  if (inp) {
    inp.focus();
    inp.addEventListener('keydown', ev => {
      if (ev.key === 'Enter') { ev.preventDefault(); doCollect(); }
    });
  }
});
boot();
</script>
</body>
</html>
