<?php
/* 有医帮 · 门诊用户管理：患者 360° 档案（基本信息 / 就诊历史 / 费用分析 / 诊断分析 / 影像录音） */
require_once __DIR__ . '/config.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>患者档案 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
body{background:#f5f6f7;color:#1f2d3d}
.wrap{max-width:1180px;margin:0 auto;padding:14px}
.hd{background:#fff;border-radius:12px;padding:16px 18px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:12px}
.hd .hdtop{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap}
.avatar{width:56px;height:56px;border-radius:50%;background:#e6f4ec;color:#1f6f43;display:flex;align-items:center;justify-content:center;font-size:22px;font-weight:700;flex:none}
.hd h1{font-size:20px;margin:0 0 4px}
.hd .sub{font-size:13px;color:#66707a}
.chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}
.chip{font-size:11px;padding:2px 8px;border-radius:10px;background:#f0f2f5;color:#66707a}
.chip.g{background:#e6f4ec;color:#1f6f43}
.chip.r{background:#fdecec;color:#e5484d}
.chip.y{background:#fff6e5;color:#b76e00}
.chip.tg{cursor:pointer}
.chip.tg:hover{opacity:.8}
.tagm .grp{margin-top:10px}
.tagm .gt{font-size:12px;color:#66707a;margin-bottom:6px}
.tagm .tl{display:flex;flex-wrap:wrap;gap:6px}
.tagm .titem{font-size:12px;padding:4px 10px;border-radius:12px;border:1px solid #e6e9ee;background:#fff;cursor:pointer;color:#44505c}
.tagm .titem.on{background:#e8f4ee;border-color:#00b578;color:#0a7a52;font-weight:600}
.tagm .titem .c{font-size:10px;color:#99a1ad;margin-left:4px}
.kpis{display:grid;grid-template-columns:repeat(6,1fr);gap:8px;margin-top:14px}
.kpi{background:#fafbfc;border:1px solid #f0f2f5;border-radius:8px;padding:9px 10px}
.kpi b{display:block;font-size:17px;color:#1f2d3d}
.kpi span{font-size:11px;color:#8a929b}
.tabs{display:flex;gap:4px;border-bottom:1px solid #e9ecef;margin:0 0 12px;flex-wrap:wrap}
.tabs button{background:none;border:0;padding:10px 14px;font-size:14px;color:#66707a;cursor:pointer;border-bottom:2px solid transparent}
.tabs button.on{color:#1f6f43;border-bottom-color:#1f6f43;font-weight:600}
.pane{display:none}.pane.on{display:block}
.card{background:#fff;border-radius:10px;padding:14px;box-shadow:0 1px 4px rgba(0,0,0,.05);margin-bottom:12px}
.card h3{font-size:15px;margin:0 0 10px;color:#1f2d3d}
.grid{display:grid;grid-template-columns:repeat(3,1fr);gap:10px}
.grid label{font-size:12px;color:#66707a;display:block}
.grid input,.grid select,.grid textarea{width:100%;margin-top:3px;padding:8px 10px;border:1px solid #dde1e6;border-radius:6px;font:inherit;font-size:14px;box-sizing:border-box}
.grid .full{grid-column:1/-1}
.miss{color:#b76e00;font-size:11px;margin-left:4px}
table.dt{width:100%;border-collapse:collapse}
table.dt th,table.dt td{padding:8px 9px;border-bottom:1px solid #f0f2f5;font-size:13px;text-align:left;white-space:nowrap}
table.dt th{background:#fafbfc;color:#66707a;font-weight:600;font-size:12px}
table.dt tr:hover td{background:#f8fbfa;cursor:pointer}
.tag{font-size:11px;padding:1px 7px;border-radius:8px;background:#f0f2f5;color:#66707a}
.tag.f{background:#e6f4ec;color:#1f6f43}
.bar-row{display:flex;align-items:center;gap:8px;margin:6px 0;font-size:12px}
.bar-row .lbl{width:120px;color:#66707a;flex:none;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar-row .bar{height:14px;background:#2e9159;border-radius:3px;min-width:2px}
.bar-row .track{flex:1 1 auto;height:14px;background:#f1f3f5;border-radius:3px;overflow:hidden;min-width:60px}
.bar-row .track .bar{display:block;height:14px}
.bar-row .val{color:#1f2d3d;flex:none}
.chart{width:100%;height:190px}
.two-col{display:grid;grid-template-columns:300px 1fr;gap:12px;align-items:start}
.vlist{background:#fff;border-radius:10px;box-shadow:0 1px 4px rgba(0,0,0,.05);overflow:hidden;max-height:560px;display:flex;flex-direction:column}
.vlist #vlist{overflow-y:auto;flex:1 1 auto;min-height:0;overscroll-behavior:contain}
.vlist .vh{padding:10px 12px;font-size:13px;color:#66707a;border-bottom:1px solid #f0f2f5;background:#fafbfc}
.vitem{padding:9px 12px;border-bottom:1px solid #f4f6f8;cursor:pointer;font-size:12px}
.vitem:hover{background:#f8fbfa}
.vitem.on{background:#e6f4ec;border-left:3px solid #1f6f43}
.vitem .l1{display:flex;justify-content:space-between;color:#1f2d3d;font-size:13px}
.vitem .l2{color:#66707a;margin-top:3px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vdetail{background:#fff;border-radius:10px;box-shadow:0 1px 4px rgba(0,0,0,.05);padding:14px;min-height:320px}
.vdetail h3{font-size:15px;margin:0 0 8px}
.meta{font-size:12px;color:#66707a;margin-bottom:10px}
.fld-row{margin-bottom:10px}
.fld-row .k{font-size:12px;color:#66707a;margin-bottom:3px}
.fld-row .v{font-size:13px;color:#1f2d3d;background:#fafbfc;border:1px solid #f0f2f5;border-radius:6px;padding:8px 10px;min-height:34px;line-height:1.6;white-space:pre-wrap}
.tabs2{display:flex;gap:2px;border-bottom:1px solid #e9ecef;margin-bottom:10px;flex-wrap:wrap}
.tabs2 span{padding:6px 10px;font-size:12px;color:#66707a}
.tabs2 span.on{color:#1f6f43;border-bottom:2px solid #1f6f43;font-weight:600}
@media (max-width:860px){.two-col{grid-template-columns:1fr}.vlist{max-height:380px}}
.modal{position:fixed;inset:0;background:rgba(0,0,0,.4);display:none;align-items:center;justify-content:center;z-index:60}
.modal.show{display:flex}
.mbox{background:#fff;border-radius:12px;width:min(720px,95vw);max-height:90vh;overflow:auto;padding:18px}
.mbox h3{font-size:16px;margin:0 0 10px}
.sec{margin-top:12px;padding-top:10px;border-top:1px solid #f0f2f5}
.sec h4{font-size:13px;color:#1f6f43;margin:0 0 6px}
.sec p{font-size:13px;line-height:1.65;color:#3c4858;margin:0;white-space:pre-wrap}
.imgs{display:flex;gap:8px;flex-wrap:wrap}
.imgs a img{width:86px;height:86px;object-fit:cover;border-radius:6px;border:1px solid #eee}
.btn{display:inline-block;padding:8px 14px;border-radius:6px;border:1px solid #dde1e6;background:#fff;color:#3c4858;font-size:13px;cursor:pointer;text-decoration:none}
.btn.primary{background:#1f6f43;border-color:#1f6f43;color:#fff}
.btn.sm{padding:6px 10px;font-size:12px}
.empty{color:#99a1ad;font-size:13px;padding:10px 0}
@media (max-width:820px){.kpis{grid-template-columns:repeat(2,1fr)}.grid{grid-template-columns:1fr}}
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<?php $NAV_CURRENT='patient_profile.php'; include __DIR__.'/nav.php'; ?>

<div class="wrap">
  <div id="hd" class="hd"><div class="empty">加载中…</div></div>

  <div class="tabs" id="tabs">
    <button data-p="base" class="on">基本信息</button>
    <button data-p="visits">就诊历史</button>
    <button data-p="fee">费用分析</button>
    <button data-p="diag">诊断分析</button>
    <button data-p="media">影像录音</button>
  </div>

  <div class="pane on" id="p-base">
    <div class="card">
      <h3>📇 患者档案（完整字段）</h3>
      <div class="grid" id="form"></div>
      <div style="margin-top:14px;display:flex;gap:8px;align-items:center">
        <button class="btn primary sm" onclick="saveExt()">💾 保存档案</button>
        <span id="saveMsg" style="font-size:12px;color:#1f6f43"></span>
      </div>
    </div>
    <div class="card" id="wxCard">
      <h3>📱 微信端（患者自助）<span style="font-weight:400;font-size:12px;color:#66707a">　患者点链接即可查自己的就诊记录/处方/消息，不用反复填三要素</span></h3>
      <div id="wxBox"><div class="empty">加载中…</div></div>
      <div style="margin-top:10px">
        <select id="wxDays" style="width:auto;padding:6px 8px;border:1px solid #d9d9d9;border-radius:6px;font:inherit;font-size:12px;vertical-align:middle">
          <option value="30">30 天有效</option>
          <option value="180" selected>180 天有效</option>
          <option value="365">365 天有效</option>
        </select>
        <button class="btn primary sm" style="margin-left:8px;vertical-align:middle" onclick="makeWx()">🔗 生成链接</button>
      </div>
      <input id="wxLabel" placeholder="用途备注（如：复诊提醒短信里的链接，留空则记「诊所发放」）" style="width:100%;margin-top:8px;padding:6px 8px;border:1px solid #d9d9d9;border-radius:6px;font:inherit;font-size:12px">
      <div id="wxNew" style="margin-top:10px"></div>
    </div>
  </div>

  <div class="pane" id="p-visits">
    <div class="two-col">
      <div class="vlist">
        <div class="vh">🕘 就诊历史（点击查看完整病历）</div>
        <div id="vlist"><div class="empty" style="padding:12px">加载中…</div></div>
      </div>
      <div class="vdetail" id="vdetail"><div class="empty">选择左侧就诊记录，查看主诉 / 现病史 / 体格检查 / 诊断 / 处方</div></div>
    </div>
  </div>

  <div class="pane" id="p-fee">
    <div class="card"><h3>📈 消费趋势（按月）</h3><div id="feeTrend" class="empty">加载中…</div></div>
    <div class="card"><h3>💰 费用构成</h3><div id="feeComp"></div></div>
    <div class="card"><h3>📊 关键消费指标</h3><div id="feeKpi" class="grid" style="grid-template-columns:repeat(4,1fr)"></div></div>
  </div>

  <div class="pane" id="p-diag">
    <div class="card"><h3>🩺 诊断分布（按次数）</h3><div id="diagBars"></div></div>
    <div class="card"><h3>🧭 证型演变（按就诊时间）</h3><div id="diagTimeline" class="empty">加载中…</div></div>
  </div>

  <div class="pane" id="p-media">
    <div class="card"><h3>🖼 影像资料</h3><div id="mediaImgs" class="empty">加载中…</div></div>
    <div class="card"><h3>🎙 录音资料</h3><div id="mediaRec"></div></div>
  </div>
</div>

<div class="modal" id="mDetail"><div class="mbox" id="mBox"></div></div>
<div class="modal" id="mTags"><div class="mbox tagm">
  <h3 style="margin:0 0 6px;font-size:15px">🏷 患者标签</h3>
  <p style="font-size:12px;color:#66707a;margin:0 0 10px">勾选即打标、取消即去标，改动立即写入；标签用于筛诊与经营统计。</p>
  <div id="tagBody"><div class="empty">加载中…</div></div>
  <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
    <input type="text" id="newTag" placeholder="新建标签名" style="flex:1;padding:6px 8px;border:1px solid #d9d9d9;border-radius:6px;font:inherit;font-size:12px">
    <button class="btn sm" onclick="createTag()">＋ 新建</button>
    <button class="btn sm primary" onclick="closeTags()">完成</button>
  </div>
</div></div>

<script>
const A = 'api.php?act=';
const PID = parseInt(new URLSearchParams(location.search).get('id') || '0', 10);
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const jsq = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
const dshort = d => String(d || '').split('（')[0].split('\n')[0].split('\r')[0].trim();
const money = v => '¥' + (Number(v || 0)).toFixed(2);
let D = null;

function tab(name) {
  document.querySelectorAll('#tabs button').forEach(b => b.classList.toggle('on', b.dataset.p === name));
  document.querySelectorAll('.pane').forEach(p => p.classList.toggle('on', p.id === 'p-' + name));
  if (name === 'visits') openPick();
}
function openPick() {
  const vs = window._vs || [];
  if (window._vPicked || !vs.length) return;
  window._vPicked = true;
  openDetail(vs[window._vPick || 0].id, window._vPick || 0);
}
document.querySelectorAll('#tabs button').forEach(b => b.onclick = () => tab(b.dataset.p));

async function load() {
  if (!PID) { $('hd').innerHTML = '<div class="empty">缺少患者 ID</div>'; return; }
  const r = await fetch(A + 'patient_profile&patient_id=' + PID);
  const j = await r.json();
  if (!j.ok) { $('hd').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  D = j;
  renderHead(j); renderForm(j.patient); renderVisits(j.visits); renderFee(j); renderDiag(j); renderMedia(j);
}

function renderHead(j) {
  const p = j.patient, s = j.stats;
  const tags = (p.tags || '').split(/[,，]/).filter(Boolean);
  $('hd').innerHTML = `<div class="hdtop">
    <div class="avatar">${esc((p.name || '?').slice(0,1))}</div>
    <div style="flex:1;min-width:220px">
      <h1>${esc(p.name)} <span style="font-size:13px;font-weight:400;color:#66707a">${esc(p.archive_no || '未建档')}</span></h1>
      <div class="sub">${esc(p.gender)} · ${esc(p.age || '-')}岁 · ${esc(p.phone || '无电话')} · ${esc(p.address || '住址未填写')}</div>
      <div class="chips">
        <span class="chip g">${esc(p.member_level || '普通')}</span>
        ${p.member_card ? `<span class="chip">卡号 ${esc(p.member_card)}</span>` : ''}
        ${p.source ? `<span class="chip">来源：${esc(p.source)}</span>` : ''}
        ${p.allergy ? `<span class="chip r">过敏：${esc(p.allergy)}</span>` : '<span class="chip y">过敏史未填写</span>'}
        ${tags.map(t => `<span class="chip tg" title="点击移除该标签" onclick="quickUntag('${jsq(t)}')">${esc(t)} ×</span>`).join('')}
        <button class="btn sm" style="padding:1px 8px;font-size:11px" onclick="openTags()">🏷 管理标签</button>
        ${p.birthdate ? `<span class="chip">生日 ${esc(p.birthdate)}${p.birthdate_est == 1 ? '（推算）' : ''}</span>` : ''}
      </div>
    </div>
    <div style="flex:none;display:flex;gap:6px">
      <a class="btn sm" href="patients.php">← 返回列表</a>
      <a class="btn sm" href="family.php?id=${p.id}">👨‍👩‍👧 家庭档案</a>
      <button class="btn sm primary" onclick="tab('base')">编辑档案</button>
    </div>
  </div>
  <div class="kpis">
    <div class="kpi"><b>${s.visit_cnt}</b><span>就诊次数</span></div>
    <div class="kpi"><b>${money(s.total_fee)}</b><span>累计消费</span></div>
    <div class="kpi"><b>${money(s.avg_fee)}</b><span>次均消费</span></div>
    <div class="kpi"><b>${s.revisit_rate}%</b><span>复诊占比</span></div>
    <div class="kpi"><b>${(s.last_at || '-').slice(0,10)}</b><span>最近就诊</span></div>
    <div class="kpi"><b>${s.days_since_last === null ? '-' : s.days_since_last + ' 天'}</b><span>距上次就诊</span></div>
  </div>`;
}

function fld(label, id, val, opt) {
  opt = opt || {};
  const miss = (val === null || val === undefined || val === '') ? '<span class="miss">未填写</span>' : '';
  let input;
  if (opt.type === 'select') {
    input = `<select id="${id}">${opt.options.map(o => `<option${o === val ? ' selected' : ''}>${o}</option>`).join('')}</select>`;
  } else if (opt.type === 'textarea') {
    input = `<textarea id="${id}" rows="${opt.rows || 2}">${esc(val || '')}</textarea>`;
  } else {
    input = `<input id="${id}" type="${opt.type || 'text'}" value="${esc(val || '')}" ${opt.attrs || ''}>`;
  }
  return `<label${opt.full ? ' class="full"' : ''}>${label}${miss}${input}</label>`;
}

function renderForm(p) {
  $('form').innerHTML = [
    fld('姓名 *', 'e_name', p.name),
    fld('性别', 'e_gender', p.gender, { type: 'select', options: ['男','女','未知'] }),
    fld('年龄', 'e_age', p.age, { attrs: 'inputmode="numeric"' }),
    fld('出生日期', 'e_birth', p.birthdate, { type: 'date' }),
    fld('联系电话', 'e_phone', p.phone, { attrs: 'inputmode="tel"' }),
    fld('身份证号', 'e_idc', p.id_card),
    fld('建档号', 'e_archive', p.archive_no, { attrs: 'disabled' }),
    fld('会员等级', 'e_level', p.member_level, { type: 'select', options: ['普通','银卡','金卡','黑卡'] }),
    fld('会员卡号', 'e_card', p.member_card),
    fld('职业', 'e_occ', p.occupation),
    fld('婚育状况', 'e_marital', p.marital, { type: 'select', options: ['未婚','已婚','离异','丧偶','未知'] }),
    fld('来源渠道', 'e_source', p.source, { type: 'select', options: ['','门诊自然到店','HIS导入','老客转介','线上预约','活动引流','其他'] }),
    fld('身高(cm)', 'e_height', p.height, { attrs: 'inputmode="decimal"' }),
    fld('体重(kg)', 'e_weight', p.weight, { attrs: 'inputmode="decimal"' }),
    fld('血压', 'e_bp', p.blood_pressure, { attrs: 'placeholder="如 120/80"' }),
    fld('紧急联系人', 'e_cname', p.contact_name),
    fld('联系人电话', 'e_cphone', p.contact_phone),
    fld('标签（由「管理标签」维护）', 'e_tags', p.tags, { attrs: 'readonly placeholder="点上方「管理标签」勾选"', full: true }),
    fld('住址', 'e_addr', p.address, { full: true }),
    fld('过敏史', 'e_al', p.allergy, { type: 'textarea' }),
    fld('既往史', 'e_past', p.past_history, { type: 'textarea' }),
    fld('家族史', 'e_family', p.family_history, { type: 'textarea' }),
    fld('备注', 'e_note', p.note, { type: 'textarea', full: true }),
  ].join('');
}

async function saveExt() {
  const fd = new FormData();
  const map = { name: 'e_name', gender: 'e_gender', age: 'e_age', birthdate: 'e_birth', phone: 'e_phone',
    id_card: 'e_idc', member_level: 'e_level', member_card: 'e_card', occupation: 'e_occ', marital: 'e_marital',
    source: 'e_source', height: 'e_height', weight: 'e_weight', blood_pressure: 'e_bp', contact_name: 'e_cname',
    contact_phone: 'e_cphone', tags: 'e_tags', address: 'e_addr', allergy: 'e_al', past_history: 'e_past',
    family_history: 'e_family', note: 'e_note' };
  for (const k in map) fd.append(k, $(map[k]).value);
  fd.append('patient_id', PID);
  const r = await fetch(A + 'patient_ext_save', { method: 'POST', body: fd });
  const j = await r.json();
  $('saveMsg').textContent = j.ok ? '✓ 已保存' : ('✗ ' + (j.error || '保存失败'));
  if (j.ok) { const r2 = await fetch(A + 'patient_profile&patient_id=' + PID); const j2 = await r2.json(); if (j2.ok) { D = j2; renderHead(j2); } }
  setTimeout(() => $('saveMsg').textContent = '', 2500);
}

function statusTag(st) {
  if (st === 'waiting') return '<span class="tag">待诊</span>';
  if (st === 'in_visit') return '<span class="tag f">就诊中</span>';
  if (st === 'done') return '<span class="tag">已完成</span>';
  return '<span class="tag">' + esc(st) + '</span>';
}
function renderVisits(vs) {
  window._vs = vs || [];
  $('vlist').innerHTML = (vs || []).map((v, i) => `<div class="vitem" id="vi-${v.id}" onclick="openDetail(${v.id}, ${i})">
    <div class="l1"><b>${esc((v.registered_at || '').slice(0, 10))}</b>${statusTag(v.status)}</div>
    <div class="l2">${esc(v.visit_type || '未知')} · ${esc(dshort(v.diagnosis) || '未录诊断')} · ${money(v.total_fee)}</div>
  </div>`).join('') || '<div class="empty" style="padding:12px">暂无就诊记录</div>';
  window._vPicked = false;
  if ((vs || []).length) {
    let pick = (vs || []).findIndex(v => v.diagnosis);
    if (pick < 0) pick = 0;
    window._vPick = pick;
    if (document.getElementById('p-visits').classList.contains('on')) openPick();
  }
}

async function openDetail(vid, idx) {
  document.querySelectorAll('.vitem').forEach(e => e.classList.remove('on'));
  const cur = $('vi-' + vid);
  if (cur) {
    cur.classList.add('on');
    const box = $('vlist');
    if (box) {
      const r = cur.getBoundingClientRect(), br = box.getBoundingClientRect();
      if (r.top < br.top || r.bottom > br.bottom) box.scrollTop += (r.top - br.top) - 8;
    }
  }
  const r = await fetch(A + 'patient_visit_detail&visit_id=' + vid);
  const j = await r.json();
  if (!j.ok) { $('vdetail').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  const v = j.visit, rc = j.record || {};
  let tc = '';
  try {
    if (rc.tcm_checklist) {
      const o = typeof rc.tcm_checklist === 'string' ? JSON.parse(rc.tcm_checklist) : rc.tcm_checklist;
      tc = Object.entries(o || {}).map(([k, x]) => `<span class="chip">${esc(k)}：${esc(typeof x === 'object' ? JSON.stringify(x) : x)}</span>`).join(' ');
    }
  } catch (e) {}
  const rx = (j.prescriptions || []).map(p => {
    let items = '';
    try { const a = typeof p.items === 'string' ? JSON.parse(p.items) : p.items; items = (a || []).map(x => esc(x.name || x.drug || JSON.stringify(x)) + (x.dose ? '×' + esc(x.dose) : '')).join('、'); } catch (e) {}
    return `<div style="font-size:13px;padding:6px 0;border-bottom:1px dashed #eee">${esc(p.type === 'chinese' ? '中药' : p.type === 'western' ? '西药' : '输液')} · ${items || '明细缺失'} · ${p.doses || 0}剂 · ${money(p.total)}</div>`;
  }).join('') || (Number(v.herb_fee) > 0
    ? `<div class="empty">本次仅记录费用合计（草药费 ${money(v.herb_fee)}），未留存处方明细</div>`
    : '<div class="empty">本次无处方记录</div>');
  const row = (k, val) => `<div class="fld-row"><div class="k">${k}</div><div class="v">${val ? esc(val) : '<span style="color:#b76e00">未填写</span>'}</div></div>`;
  const narr = ['chief_complaint', 'present_illness', 'allergy_history', 'physical_exam', 'inspection', 'treatments', 'notes'];
  const hasNarr = narr.some(k => rc[k]);
  const emptyHint = `<div class="fld-row" style="background:#fffdf5;border:1px solid #fdf0cd;border-radius:8px;padding:10px 12px;margin:6px 0">
      <div class="v" style="color:#8a6100;font-size:13px">📄 本条为历史导入记录：原始数据仅含<b>诊断、费用与处方</b>，未留存主诉 / 现病史 / 体格检查等文本病历。</div></div>`;
  $('vdetail').innerHTML = `<h3>${esc((v.registered_at || '').slice(0, 16))} 就诊病历</h3>
    <div class="meta">${esc(v.visit_type || '未知')} · 挂号费 ${money(v.reg_fee)} · 草药费 ${money(v.herb_fee)} · 合计 ${money(v.total_fee)} ${v.clinic_name ? '· ' + esc(v.clinic_name) : ''} ${v.source === 'his' ? '· <span class="tag">历史导入</span>' : ''}</div>
    <div class="tabs2"><span class="on">病历详情</span><span>处方 ${(j.prescriptions || []).length}</span><span>影像 ${(j.images || []).length}</span></div>
    ${hasNarr ? '' : emptyHint}
    ${hasNarr ? row('主诉', rc.chief_complaint) : ''}
    ${hasNarr ? row('现病史 / 既往史', rc.present_illness) : ''}
    ${hasNarr ? row('过敏史 / 个人史', rc.allergy_history) : ''}
    ${hasNarr ? row('体格检查', rc.physical_exam) : ''}
    ${hasNarr ? row('辅助检查', rc.inspection) : ''}
    ${row('诊断', rc.diagnosis)}
    ${tc ? `<div class="fld-row"><div class="k">中医四诊</div><div class="v"><div class="chips">${tc}</div></div></div>` : ''}
    ${hasNarr ? row('治法 / 处理', rc.treatments) : ''}
    ${hasNarr ? row('注意事项 / 医嘱', rc.notes) : ''}
    <div class="fld-row"><div class="k">处方</div><div class="v">${rx}</div></div>
    ${(j.images || []).length ? `<div class="fld-row"><div class="k">影像资料</div><div class="v"><div class="imgs">${j.images.map(i => `<a href="${esc(i.path)}" target="_blank"><img src="${esc(i.path)}"></a>`).join('')}</div></div></div>` : ''}`;
}
function sec(t, v) { return v ? `<div class="sec"><h4>${t}</h4><p>${esc(v)}</p></div>` : ''; }
function closeDetail() { $('mDetail').classList.remove('show'); }

/* ---------- 患者标签（阶段二第 4 项）：字典 + 关联表，勾选即打标 ----------
 * 标签以关联表为准，patients.tags 只是展示缓存；这里每次动作后按接口返回重绘芯片，
 * 不本地拼接，避免前端缓存与服务端不一致。 */
let TAGDICT = null;
function openTags() { $('mTags').classList.add('show'); loadTags(); }
function closeTags() { $('mTags').classList.remove('show'); load(); }
function loadTags() {
  Promise.all([
    fetch(A + 'tag_list').then(r => r.json()),
    fetch(A + 'tag_of&patient_id=' + PID).then(r => r.json())
  ]).then(([dict, mine]) => {
    if (!dict.ok) { $('tagBody').innerHTML = '<div class="empty">标签字典加载失败</div>'; return; }
    const on = new Set(((mine && mine.tags) || []).map(t => t.id));
    const groups = {};
    (dict.rows || []).forEach(t => { (groups[t.category] = groups[t.category] || []).push(t); });
    TAGDICT = dict.rows || [];
    $('tagBody').innerHTML = Object.keys(groups).map(cat =>
      '<div class="grp"><div class="gt">' + esc(cat) + '</div><div class="tl">' +
      groups[cat].map(t => '<span class="titem' + (on.has(t.id) ? ' on' : '') + '" data-tid="' + t.id + '" onclick="toggleTag(' + t.id + ',this)">' +
        esc(t.name) + '<span class="c">' + (t.patient_cnt || 0) + ' 人</span></span>').join('') +
      '</div></div>').join('') || '<div class="empty">标签字典为空</div>';
  }).catch(() => { $('tagBody').innerHTML = '<div class="empty">加载失败</div>'; });
}
function toggleTag(tid, el) {
  const on = el.classList.contains('on') ? 0 : 1;
  const fd = new FormData(); fd.append('patient_id', PID); fd.append('tag_id', tid); fd.append('on', on);
  fetch(A + 'tag_set', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    if (!j.ok) { alert('❌ ' + (j.error || '打标失败')); return; }
    el.classList.toggle('on', !!on);
    renderHeadTags(j.tags || []);
  }).catch(() => alert('❌ 打标失败'));
}
function createTag() {
  const n = $('newTag').value.trim();
  if (!n) return;
  const fd = new FormData(); fd.append('name', n); fd.append('category', '自定义');
  fetch(A + 'tag_save', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    if (!j.ok) { alert('❌ ' + (j.error || '新建失败')); return; }
    $('newTag').value = '';
    loadTags();
  }).catch(() => alert('❌ 新建失败'));
}
/* 快速去标：按名字查字典 id 后调用同一接口（芯片上的 × 用这个入口） */
function quickUntag(name) {
  const t = (TAGDICT || []).find(x => x.name === name);
  if (!t) { /* 未开过弹窗时字典为空：先取字典再重试，避免把空 tag_id 传上去 */
    fetch(A + 'tag_list').then(r => r.json()).then(j => {
      TAGDICT = (j && j.rows) || [];
      quickUntag(name);
    });
    return;
  }
  const fd = new FormData(); fd.append('patient_id', PID);
  fd.append('tag_id', t.id); fd.append('on', 0);
  fetch(A + 'tag_set', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    if (!j.ok) { alert('❌ ' + (j.error || '去标失败')); return; }
    renderHeadTags(j.tags || []);
  }).catch(() => alert('❌ 去标失败'));
}
/* 只替换芯片区，不整页重绘（避免打断正在编辑的表单） */
function renderHeadTags(tags) {
  const box = document.querySelector('.chips');
  if (!box) return;
  box.querySelectorAll('.chip.tg').forEach(el => el.remove());
  const btn = box.querySelector('button');
  (tags || []).forEach(t => {
    const sp = document.createElement('span');
    sp.className = 'chip tg';
    sp.title = '点击移除该标签';
    sp.textContent = t.name + ' ×';
    sp.onclick = () => quickUntag(t.name);
    box.insertBefore(sp, btn);
  });
}
$('mDetail').onclick = e => { if (e.target.id === 'mDetail') closeDetail(); };

function renderFee(j) {
  const m = j.monthly || [];
  if (!m.length) { $('feeTrend').innerHTML = '<div class="empty">暂无消费数据</div>'; }
  else {
    const max = Math.max(...m.map(x => Number(x.f) || 0), 1);
    const W = 900, H = 150, padL = 34, usable = W - padL - 14;
    const step = usable / m.length, bw = Math.max(4, Math.min(26, step * 0.68));
    const bars = m.map((x, i) => {
      const h = (Number(x.f) || 0) / max * (H - 34);
      const x0 = padL + i * step + (step - bw) / 2;
      return `<rect x="${x0.toFixed(1)}" y="${(H - 22 - h).toFixed(1)}" width="${bw.toFixed(1)}" height="${h.toFixed(1)}" fill="#2e9159" rx="2"><title>${esc(x.m)} 收入 ${money(x.f)} · ${x.c}次</title></rect>
        <text x="${(x0 + bw / 2).toFixed(1)}" y="${H - 6}" font-size="9" fill="#8a929b" text-anchor="middle">${esc((x.m || '').slice(2))}</text>`;
    }).join('');
    $('feeTrend').innerHTML = `<svg class="chart" viewBox="0 0 ${W} ${H}" preserveAspectRatio="none">
      <text x="0" y="12" font-size="10" fill="#8a929b">峰值 ${money(max)}</text>${bars}</svg>`;
  }
  const fb = j.stats.fee_breakdown || {};
  const total = Object.values(fb).reduce((a, b) => a + Number(b || 0), 0) || 1;
  const rows = [['挂号费', fb.reg, '#1f6f43'], ['草药费', fb.herb, '#2e9159'], ['治疗费', fb.treat, '#7bc49a'], ['西成药费', fb.drug, '#b9dcc8']]
    .map(([n, v, c]) => `<div class="bar-row"><span class="lbl">${n}</span><span class="track"><span class="bar" style="width:${Math.max(0.5, Number(v || 0) / total * 100)}%;background:${c}"></span></span><span class="val">${money(v)} · ${(Number(v || 0) / total * 100).toFixed(1)}%</span></div>`).join('');
  $('feeComp').innerHTML = rows;
  const s = j.stats;
  $('feeKpi').innerHTML = [
    ['累计消费', money(s.total_fee)], ['次均消费', money(s.avg_fee)],
    ['就诊跨度', (s.span_days || 0) + ' 天'], ['复诊次数', s.revisit_cnt + ' 次'],
  ].map(([k, v]) => `<div class="kpi"><b>${v}</b><span>${k}</span></div>`).join('');
}

function renderDiag(j) {
  const d = j.diagnosis || [];
  if (!d.length) { $('diagBars').innerHTML = '<div class="empty">暂无诊断记录</div>'; }
  else {
    const max = Math.max(...d.map(x => Number(x.c) || 0), 1);
    $('diagBars').innerHTML = d.map(x => `<div class="bar-row"><span class="lbl" title="${esc(x.d)}">${esc(x.d)}</span>
      <span class="track"><span class="bar" style="width:${Math.max(0.5, Number(x.c) / max * 100)}%"></span></span><span class="val">${x.c} 次</span></div>`).join('');
  }
  const tl = (j.visits || []).filter(v => v.diagnosis).slice(0, 40)
    .map(v => `<div class="bar-row"><span class="lbl">${esc((v.registered_at || '').slice(0,10))}</span>
      <span style="font-size:12px;color:#3c4858">${esc(dshort(v.diagnosis))}</span></div>`).join('');
  $('diagTimeline').innerHTML = tl || '<div class="empty">暂无诊断演变记录</div>';
}

function renderMedia(j) {
  const imgs = j.images || [];
  $('mediaImgs').innerHTML = imgs.length
    ? `<div class="imgs">${imgs.map(i => `<a href="${esc(i.path)}" target="_blank" title="${esc(i.type)} · ${esc((i.created_at || '').slice(0,16))}"><img src="${esc(i.path)}"></a>`).join('')}</div>`
    : '<div class="empty">暂无影像资料</div>';
  const recs = j.recordings || [];
  const dur = s => { s = Number(s || 0); return s > 0 ? Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0') : '—'; };
  $('mediaRec').innerHTML = recs.length
    ? `<table class="dt"><thead><tr><th>录制时间</th><th>时长</th><th>转写摘要</th><th>音频</th></tr></thead><tbody>
      ${recs.map(r => `<tr><td>${esc((r.created_at || '').slice(0, 16))}</td><td>${dur(r.duration_sec)}</td>
        <td style="white-space:normal;max-width:360px;font-size:12px;color:#3c4858">${esc((r.tx || '').trim() || '—')}</td>
        <td><audio controls preload="none" src="${esc(r.file_path)}" style="height:30px;width:240px"></audio></td></tr>`).join('')}
      </tbody></table>`
    : '<div class="empty">暂无录音资料</div>';
}


/* ===== 微信端链接（患者自助门户）=====
 * 生成的是带 token 的链接（库里只存哈希，明文只在这里出现一次），
 * 患者点一次即长期可用；失效可撤销，撤销即时生效。 */
function wxUrl(t) { return new URL('wx.php?t=' + encodeURIComponent(t), location.href).href; }
function wxStatus(t) {
  if (Number(t.revoked)) return '<span style="color:#e5484d">已停用</span>';
  const exp = String(t.expires_at || '');
  if (exp && new Date(exp.replace(/-/g, '/')) < new Date()) return '<span style="color:#99a1ad">已过期</span>';
  return '<span style="color:#1f6f43">有效</span>';
}
async function loadWx() {
  const r = await fetch(A + 'wx_token_list&patient_id=' + PID);
  const j = await r.json();
  if (!j.ok) { $('wxBox').innerHTML = '<div class="empty">' + esc(j.error || '加载失败') + '</div>'; return; }
  const ts = j.tokens || [];
  $('wxBox').innerHTML = ts.length ? '<table class="utable" style="width:100%;font-size:12px"><thead><tr><th>用途</th><th>有效期至</th><th>状态</th><th>最近使用</th><th>次数</th><th>发放人</th><th></th></tr></thead><tbody>'
    + ts.map(t => '<tr><td>' + esc(t.label || '—') + '</td><td>' + esc(String(t.expires_at || '').slice(0, 10)) + '</td>'
      + '<td>' + wxStatus(t) + '</td><td>' + esc(t.last_used_at ? String(t.last_used_at).slice(0, 16) : '未用过') + '</td>'
      + '<td>' + (t.use_cnt || 0) + '</td><td>' + esc(t.uname || '—') + '</td>'
      + '<td>' + (Number(t.revoked) ? '' : '<button class="btn sm" onclick="revokeWx(' + t.id + ')">撤销</button>') + '</td></tr>').join('')
    + '</tbody></table>' : '<div class="empty">还没有发放过链接。点下面「生成链接」发给患者。</div>';
}
async function makeWx() {
  const days = $('wxDays').value, label = $('wxLabel').value.trim();
  const r = await fetch(A + 'wx_token_make', { method: 'POST', body: new URLSearchParams({ patient_id: PID, days, label }) });
  const j = await r.json();
  if (!j.ok) { $('wxNew').innerHTML = '<span style="color:#e5484d;font-size:12px">' + esc(j.error || '生成失败') + '</span>'; return; }
  const url = wxUrl(j.token);
  $('wxNew').innerHTML = '<div style="background:#f3faf6;border:1px solid #cde9da;border-radius:8px;padding:10px;font-size:12px">'
    + '<div style="color:#1f6f43;margin-bottom:6px">新链接已生成（有效期至 ' + esc(String(j.expires_at).slice(0, 10)) + '）。<b>这条明文只显示这一次</b>，之后库里只有哈希。</div>'
    + '<div style="word-break:break-all;font-family:ui-monospace,monospace;color:#3c4858;margin-bottom:8px">' + esc(url) + '</div>'
    + '<div style="display:flex;gap:8px"><button class="btn sm primary" onclick="copyWx(\'' + jsq(url) + '\')">复制链接</button>'
    + '<a class="btn sm" href="' + esc(url) + '" target="_blank">预览患者端</a></div></div>';
  loadWx();
}
function copyWx(u) {
  if (navigator.clipboard) navigator.clipboard.writeText(u).then(() => { const b = $('wxNew').querySelector('button'); if (b) b.textContent = '已复制'; });
  else prompt('复制这条链接发给患者：', u);
}
async function revokeWx(id) {
  const r = await fetch(A + 'wx_token_revoke', { method: 'POST', body: new URLSearchParams({ id, patient_id: PID }) });
  const j = await r.json();
  if (!j.ok) { alert(j.error || '撤销失败'); return; }
  loadWx();
}

load().then(() => {
  const T = new URLSearchParams(location.search).get('tab');
  if (T && document.getElementById('p-' + T)) tab(T);
});
loadWx();
</script>
</body>
</html>
