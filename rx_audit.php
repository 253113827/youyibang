<?php
/* 有医帮 - 审方台账（处方审核留痕）
 * 为什么要有这一页：审方原先只在保存时弹一句提示，事后查不出「当时系统提示过吗、医生看到没有」。
 * 出了用药争议，能拿出来的证据只有这一页。所以这里只做一件事：把每次审核的命中项摊开，
 * 谁、哪次就诊、多少味药、几项拦截、几项提示，一条不落。
 * 权限跟审计页一致（audit_view）——这是审计类数据，不是临床数据。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
need_login();
if (!can('audit_view')) { header('Location: index.php'); exit; }
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>审方台账 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.wrap{max-width:1180px;margin:18px auto 40px;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:12px;flex-wrap:wrap}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.hd .sub{color:#66707a;font-size:12px}
.hd .sp{margin-left:auto}
.btn{background:#1f6f43;color:#fff;border:0;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer}
.btn.ghost{background:#fff;color:#1f6f43;border:1px solid #cfe3d7}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:22px;color:#1f6f43;line-height:1.2}
.kpi span{font-size:12px;color:#66707a}
.kpi.hot b{color:#c0392b}
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto;font-weight:400;font-size:12px;color:#66707a}
.filters{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.filters input{border:1px solid #d9dee3;border-radius:6px;padding:6px 8px;font-size:13px;background:#fff}
.filters input[type=date]{width:150px;flex:0 0 auto}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:top}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable tr:hover td{background:#f8fbfa}
.utable .dim{color:#8a939b;font-size:12px}
.tag{display:inline-block;padding:1px 7px;border-radius:10px;font-size:11px;margin:1px 3px 1px 0}
.tag.stop{background:#fdecea;color:#c0392b}
.tag.warn{background:#fff7e6;color:#d48806}
.empty{color:#8a939b;font-size:13px;padding:14px 0;text-align:center}
.hit{font-size:12px;color:#5a636b;line-height:1.6}
@media (max-width:640px){
  .utable th.hide,.utable td.hide{display:none}
  .filters input[type=date]{width:132px}
}
</style>
</head>
<body>
<?php $NAV_CURRENT='rx_audit.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div class="hd">
    <h2>📋 审方台账</h2>
    <span class="sub">处方审核留痕：每次保存（含被拦下的那次）都记一条，命中项逐条可查。</span>
    <span class="sp"></span>
    <button class="btn ghost" data-act="reload">刷新</button>
  </div>

  <div class="card">
    <div class="filters">
      <label>统计区间</label>
      <input type="date" id="from">
      <label>至</label>
      <input type="date" id="to">
      <button class="btn" data-act="reload">查看</button>
    </div>
    <div class="kpis" id="kpis"></div>
  </div>

  <div class="card">
    <h3>审核记录<span class="sp" id="tip"></span></h3>
    <div id="box"><div class="empty">加载中…</div></div>
  </div>
</div>

<script>
const A = 'api.php';
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
function msg(t, ok) {
  const d = document.createElement('div');
  d.textContent = t;
  d.style.cssText = 'position:fixed;left:50%;top:14px;transform:translateX(-50%);z-index:99;padding:9px 16px;border-radius:8px;font-size:13px;color:#fff;background:' + (ok ? '#1f6f43' : '#c0392b');
  document.body.appendChild(d);
  setTimeout(() => d.remove(), 2200);
}
async function api(q) {
  const r = await fetch(A + '?' + q);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
function ymd(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
(function initDates() {
  const t = new Date();
  const f = new Date(t.getTime() - 6 * 86400 * 1000);
  document.getElementById('from').value = ymd(f);
  document.getElementById('to').value = ymd(t);
})();

async function load() {
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  if (!from || !to) { msg('请选择区间', false); return; }
  if (from > to) { msg('起始日期不能晚于结束日期', false); return; }
  const box = document.getElementById('box');
  try {
    const j = await api('act=rx_logs&from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to));
    const s = j.stats || {};
    document.getElementById('kpis').innerHTML = [
      ['审核次数', s.cnt || 0, ''],
      ['拦截项（必须看一眼）', s.stops || 0, 'hot'],
      ['提示项', s.warns || 0, ''],
      ['有拦截的就诊', s.bad || 0, 'hot'],
      ['规则库条数', s.rules || 0, ''],
    ].map(([t, v, cls]) => '<div class="kpi ' + cls + '"><b>' + esc(v) + '</b><span>' + esc(t) + '</span></div>').join('');
    const rows = j.rows || [];
    document.getElementById('tip').textContent = rows.length ? '共 ' + rows.length + ' 条（最多显示 200 条）' : '';
    if (!rows.length) { box.innerHTML = '<div class="empty">这段时间没有处方审核记录</div>'; return; }
    box.innerHTML = '<table class="utable"><thead><tr><th>时间</th><th>就诊/患者</th><th>味数</th>'
      + '<th>拦截</th><th>提示</th><th>操作人</th><th class="hide">命中明细</th></tr></thead><tbody>'
      + rows.map(r => {
        let det = [];
        try { det = JSON.parse(r.detail || '[]') || []; } catch (e) { det = []; }
        const hits = det.length
          ? det.map(h => '<span class="tag stop">' + esc(h.title || h.code || '') + '</span>' + esc(h.detail || '')).join('<br>')
          : '<span class="dim">无拦截项</span>';
        const st = (Number(r.stop_cnt) > 0)
          ? '<span class="tag stop">' + esc(r.stop_cnt) + ' 项</span>'
          : '<span class="dim">0</span>';
        const wn = (Number(r.warn_cnt) > 0)
          ? '<span class="tag warn">' + esc(r.warn_cnt) + ' 项</span>'
          : '<span class="dim">0</span>';
        return '<tr><td class="dim">' + esc((r.created_at || '').slice(5, 16)) + '</td>'
          + '<td>#' + esc(r.visit_id) + ' ' + esc(r.patient_name || '（患者已删）')
          + '<div class="dim">' + esc(r.visit_type || '') + (r.visit_status ? ' · ' + esc(r.visit_status) : '') + '</div></td>'
          + '<td>' + esc(r.items_cnt) + '</td><td>' + st + '</td><td>' + wn + '</td>'
          + '<td class="dim">' + esc(r.uname || '') + '</td>'
          + '<td class="hide hit">' + hits + '</td></tr>';
      }).join('') + '</tbody></table>';
  } catch (e) { box.innerHTML = '<div class="empty">' + esc(e.message) + '</div>'; }
}

document.body.addEventListener('click', ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  if (b.dataset.act === 'reload') load();
});
load();
</script>
</body>
</html>
