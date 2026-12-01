<?php
/* 有医帮 - AI 舌诊
 * 流程：选就诊 → 上传舌象照片 → AI 结构化（舌质/舌苔/苔色/舌形/润燥/络脉 + 证型倾向）→
 *       医生修正 → 保存留痕 → 一键写入病历（只写舌质/舌苔两个字段，不动病历结构）。
 * 口径：AI 只给"倾向"，confidence 固定三档；特征值不在字典时原样保留并标出（见 lib/tongue.php）。
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/tongue.php';
need_login();
if (!can('tongue_view')) { header('Location: index.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
$canEdit = can('tongue_edit');
$pdo = db();
$NAV_CURRENT = 'tongue.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>AI 舌诊 - 有医帮</title>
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
.card{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:14px}
.card h3{font-size:15px;color:#1f6f43;margin:0 0 10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.card h3 .sp{margin-left:auto}
.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin-bottom:14px}
.kpi{background:#fff;border-radius:10px;padding:12px 14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.kpi b{display:block;font-size:20px;color:#1f6f43}
.kpi span{font-size:12px;color:#66707a}
.frow{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px}
.frow label{font-size:12px;color:#66707a}
.frow input,.frow select{padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:8px}
.grid .cell label{display:block;font-size:12px;color:#66707a;margin-bottom:3px}
.grid .cell select,.grid .cell input{width:100%;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit}
.utable{width:100%;border-collapse:collapse}
.utable th,.utable td{padding:8px 9px;border-bottom:1px solid #f0f0f0;font-size:13px;text-align:left;vertical-align:middle}
.utable th{background:#fafbfc;color:#66707a;font-weight:600;white-space:nowrap}
.utable .dim{color:#8a939b;font-size:12px}
.utable .ops{display:flex;gap:5px;flex-wrap:wrap}
.utable .ops button,.utable td button{white-space:nowrap}
.pill{display:inline-block;border-radius:3px;padding:2px 8px;font-size:12px}
.pill.ok{background:#e8f5ec;color:#1f6f43}
.pill.pending{background:#eef1f5;color:#66707a}
.pill.warn{background:#fff7e6;color:#a86b00}
.code{font-family:ui-monospace,Menlo,monospace;font-size:12px;background:#f7f9fb;border-radius:4px;padding:2px 6px;word-break:break-all}
.msg{position:fixed;top:14px;left:50%;transform:translateX(-50%);padding:8px 16px;border-radius:6px;font-size:13px;opacity:0;pointer-events:none;transition:.2s;z-index:200}
.msg.ok{background:#1f6f43;color:#fff;opacity:1}
.msg.err{background:#c0392b;color:#fff;opacity:1}
.empty{color:#99a1ad;font-size:13px;padding:10px 0}
.hint{font-size:12px;color:#8a939b;margin:0 0 8px}
.thumb{max-width:180px;max-height:180px;border-radius:6px;border:1px solid #eee}
.warnbox{background:#fff7e6;border:1px solid #f3d9a4;color:#a86b00;border-radius:6px;padding:8px 10px;font-size:12.5px;margin-bottom:10px}
</style>
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<div class="wrap">
  <div class="hd">
    <h2>👅 AI 舌诊</h2>
    <span class="sub">拍照识别舌象特征与证型倾向；AI 只给倾向，最终由医生确认后写入病历</span>
  </div>

  <div class="card">
    <h3>① 拍照识别</h3>
    <div class="frow">
      <label>就诊号</label><input id="fVisit" type="number" min="0" placeholder="如 6535" style="width:110px">
      <label>患者号</label><input id="fPid" type="number" min="0" placeholder="可空" style="width:110px">
      <?php if ($canEdit): ?>
      <input type="file" id="fPhoto" accept="image/*">
      <button class="btn" onclick="analyze()">识别</button>
      <?php endif; ?>
    </div>
    <p class="hint">建议正对舌面、自然光线拍摄；光线偏色会让 AI 的苔色判断失准，此时请以医生判断为准。</p>
    <div id="photoBox"></div>
  </div>

  <div class="card" id="resCard" style="display:none">
    <h3>② 医生确认（可修正 AI 结果）<span class="sp"></span><span class="dim" style="font-size:12px" id="confTip"></span></h3>
    <div id="unknownTip"></div>
    <div class="grid" id="grid"></div>
    <div class="frow" style="margin-top:10px">
      <label>证型倾向</label><input id="fSynd" style="width:240px">
      <label>把握度</label>
      <select id="fConf"><option>需结合四诊</option><option>可能</option><option>较可能</option></select>
    </div>
    <div class="frow">
      <label>判断依据</label><input id="fReason" style="flex:1;min-width:280px">
    </div>
    <div class="frow">
      <label>医生修正说明</label><input id="fNote" style="flex:1;min-width:280px" placeholder="如：光线偏黄，苔色以白为主">
      <?php if ($canEdit): ?><button class="btn" onclick="saveTongue()">保存舌诊记录</button><?php endif; ?>
    </div>
    <p class="hint" id="disclaim"></p>
  </div>

  <div class="card">
    <h3>③ 舌诊记录<span class="sp"></span><span class="dim" style="font-size:12px">写入病历只写舌质/舌苔两个字段</span></h3>
    <div class="frow">
      <label>按就诊号查</label><input id="qVisit" type="number" min="0" style="width:110px">
      <label>按患者号查</label><input id="qPid" type="number" min="0" style="width:110px">
      <button class="btn ghost sm" onclick="loadList()">查询</button>
    </div>
    <div id="listBox"><div class="empty">加载中…</div></div>
  </div>
</div>
<div class="msg" id="msg"></div>

<script>
const CAN_EDIT = <?= $canEdit ? 'true' : 'false' ?>;
const ESC = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
let DICT = {}, ROWS = [], CUR = null;
function msg(t, ok) { const m = document.getElementById('msg'); m.textContent = t; m.className = 'msg ' + (ok ? 'ok' : 'err'); setTimeout(() => { m.className = 'msg'; }, 4500); }
async function api(action, data, isForm) {
  let opt = {};
  if (isForm) opt = { method: 'POST', body: data };
  else if (data) opt = { method: 'POST', body: new URLSearchParams(data) };
  const r = await fetch('api.php?act=' + action, opt);
  let j = null;
  try { j = await r.json(); } catch (e) { throw new Error('接口返回异常（HTTP ' + r.status + '）'); }
  if (!j.ok) throw new Error(j.error || '操作失败');
  return j;
}
const FIELD_CN = {tongue_body:'舌质', tongue_coat:'舌苔', coat_color:'苔色', tongue_shape:'舌形', moisture:'润燥', vessels:'舌下络脉'};

function buildGrid(st) {
  const g = document.getElementById('grid');
  g.innerHTML = Object.entries(FIELD_CN).map(([k, cn]) =>
    '<div class="cell"><label>' + cn + '</label><select id="s_' + k + '"><option value="">（未识别）</option>'
    + (DICT[k] || []).map(v => '<option value="' + ESC(v) + '"' + (st && st[k] === v ? ' selected' : '') + '>' + ESC(v) + '</option>').join('')
    + '</select></div>').join('');
  /* 字典里没有的值（AI 原样描述）也要能选：塞一个自定义选项，避免医生被迫二选一 */
  Object.keys(FIELD_CN).forEach(k => {
    if (st && st[k] && !(DICT[k] || []).includes(st[k])) {
      const s = document.getElementById('s_' + k);
      const o = document.createElement('option'); o.value = st[k]; o.textContent = st[k] + '（AI 原描述）'; o.selected = true;
      s.appendChild(o);
    }
  });
}

async function boot() {
  try {
    const j = await api('tongue_stats');
    DICT = j.dict || {};
    document.getElementById('confTip').textContent = '';
    const qp = new URLSearchParams(location.search);
    if (qp.get('visit')) document.getElementById('qVisit').value = qp.get('visit');
    if (qp.get('patient')) document.getElementById('qPid').value = qp.get('patient');
    await loadList();
  } catch (e) { msg(e.message, false); }
}

async function loadList() {
  const vid = document.getElementById('qVisit').value || 0;
  const pid = document.getElementById('qPid').value || 0;
  try {
    const j = await api('tongue_stats&visit_id=' + vid + '&patient_id=' + pid);
    ROWS = j.rows || [];
    renderList();
  } catch (e) { msg(e.message, false); }
}

function renderList() {
  const box = document.getElementById('listBox');
  if (!ROWS.length) { box.innerHTML = '<div class="empty">还没有舌诊记录</div>'; return; }
  box.innerHTML = '<table class="utable"><thead><tr><th>就诊</th><th>舌质</th><th>舌苔</th><th>舌形/润燥</th><th>证型倾向</th><th>把握度</th><th>状态</th><th>时间</th><th>操作</th></tr></thead><tbody>'
    + ROWS.map(r => '<tr><td>' + (r.visit_id || '—') + '</td><td>' + ESC(r.tongue_body || '—') + '</td>'
      + '<td>' + ESC(r.tongue_coat || '—') + '</td>'
      + '<td class="dim">' + ESC([r.tongue_shape, r.moisture].filter(Boolean).join(' / ') || '—') + '</td>'
      + '<td>' + ESC(r.syndrome || '—') + '</td><td class="dim">' + ESC(r.confidence || '—') + '</td>'
      + '<td>' + (r.adopted ? '<span class="pill ok">已入病历</span>' : '<span class="pill pending">未写入</span>') + '</td>'
      + '<td class="dim">' + ESC(r.created_at || '') + '</td>'
      + '<td><div class="ops">' + (CAN_EDIT && !r.adopted && r.visit_id ? '<button class="btn ghost sm" data-act="adopt" data-id="' + r.id + '">写入病历</button>' : '')
      + (r.image_path ? '<button class="btn ghost sm" data-act="view" data-path="' + ESC(r.image_path) + '">看照片</button>' : '') + '</div></td></tr>').join('')
    + '</tbody></table>';
}

async function analyze() {
  const f = document.getElementById('fPhoto');
  if (!f.files.length) { msg('请先选择舌象照片', false); return; }
  const fd = new FormData();
  fd.append('photo', f.files[0]);
  try {
    const j = await api('tongue_analyze', fd, true);
    CUR = {image_path: j.image_path, ai_raw: j.ai_raw || ''};
    document.getElementById('photoBox').innerHTML = '<img class="thumb" src="' + ESC(j.image_path) + '">';
    document.getElementById('resCard').style.display = 'block';
    const st = j.structured;
    if (!st) {
      document.getElementById('unknownTip').innerHTML = '<div class="warnbox">' + ESC(j.note || 'AI 暂不可用，请手工填写') + '</div>';
      buildGrid(null);
    } else {
      buildGrid(st);
      document.getElementById('fSynd').value = st.syndrome || '';
      document.getElementById('fReason').value = st.syndrome_reason || '';
      document.getElementById('fConf').value = st.confidence || '需结合四诊';
      document.getElementById('disclaim').textContent = st.disclaimer || '';
      const unk = (st.unknown_fields || []).map(k => FIELD_CN[k] || k);
      document.getElementById('unknownTip').innerHTML = unk.length
        ? '<div class="warnbox">以下字段 AI 给的值不在标准字典内，已按原描述保留，请确认：' + ESC(unk.join('、')) + '</div>'
        : '';
      document.getElementById('confTip').textContent = 'AI 特征要点：' + (st.features || []).join('、');
    }
  } catch (e) { msg(e.message, false); }
}

async function saveTongue() {
  const g = id => document.getElementById(id).value;
  const d = {
    visit_id: g('fVisit'), patient_id: g('fPid'),
    image_path: CUR ? CUR.image_path : '', ai_raw: CUR ? CUR.ai_raw : '',
    syndrome: g('fSynd'), syndrome_reason: g('fReason'), confidence: g('fConf'), doctor_note: g('fNote'),
    features: '',
  };
  Object.keys(FIELD_CN).forEach(k => { d[k] = g('s_' + k); });
  try {
    await api('tongue_save', d);
    msg('舌诊记录已保存', true);
    document.getElementById('qVisit').value = d.visit_id;
    await loadList();
  } catch (e) { msg(e.message, false); }
}

document.body.addEventListener('click', async ev => {
  const b = ev.target.closest('button[data-act]');
  if (!b) return;
  try {
    const act = b.dataset.act;
    if (act === 'adopt') {
      const j = await api('tongue_adopt', { id: b.dataset.id });
      msg('已写入病历（就诊 ' + j.visit_id + '）', true); await loadList();
    } else if (act === 'view') {
      window.open(b.dataset.path, '_blank');
    }
  } catch (e) { msg(e.message, false); }
});

boot().then(() => {
  const qp = new URLSearchParams(location.search);
  if (qp.get('visit')) document.getElementById('fVisit').value = qp.get('visit');
  if (qp.get('patient')) document.getElementById('fPid').value = qp.get('patient');
});
</script>
</body>
</html>
