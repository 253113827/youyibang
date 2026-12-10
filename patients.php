<?php
/* 医生后台 - 患者管理（全字段增删改查 + 已删恢复） */
require_once __DIR__ . '/config.php';
need_login();
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>患者管理 - 福俭堂国医馆</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a,.navbar span.mod{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .mod{opacity:.45;cursor:not-allowed}
.navbar .right{margin-left:auto}
body { background:#f5f6f7; }
.pwrap { max-width:1100px; margin:0 auto; padding:14px; }
.ptop { display:flex; gap:10px; align-items:center; flex-wrap:wrap; margin-bottom:12px; }
.stats { display:grid; grid-template-columns:repeat(4,1fr); gap:8px; margin-bottom:12px; }
.stats .s { background:#fff; border-radius:10px; padding:10px 12px; box-shadow:0 1px 4px rgba(0,0,0,.05); }
.stats .s b { display:block; font-size:18px; color:#1f2d3d; }
.stats .s span { font-size:11px; color:#8a929b; }
.filters { display:flex; gap:6px; flex-wrap:wrap; align-items:center; background:#fff; border-radius:10px; padding:8px 10px; margin-bottom:12px; box-shadow:0 1px 4px rgba(0,0,0,.05); }
.filters select, .filters input { padding:6px 8px; border:1px solid #dde1e6; border-radius:6px; font:inherit; font-size:12px; width:auto; min-width:110px; max-width:170px; box-sizing:border-box; }
.filters input[type=number] { width:80px; min-width:80px; }
.filters button { width:auto; }
.filters .lbl { font-size:12px; color:#66707a; }
@media (max-width:640px){ .stats { grid-template-columns:repeat(2,1fr); } }
.ptop h1 { font-size:18px; margin-right:auto; }
.ptop input[type=search] { flex:1; min-width:200px; max-width:340px; padding:8px 12px; border:1px solid #ddd; border-radius:6px; font:inherit; }
.ptable { width:100%; border-collapse:collapse; background:#fff; border-radius:10px; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,.05); }
.ptable th, .ptable td { padding:9px 10px; border-bottom:1px solid #f0f0f0; font-size:13px; text-align:left; white-space:nowrap; }
.ptable th { background:#fafbfc; color:#66707a; font-weight:600; }
.ptable tr:hover td { background:#f8fbfa; }
.ptable td.name b { font-size:14px; }
.ptable .ops a, .ptable .ops button { font-size:12px; cursor:pointer; text-decoration:none; }
.tag-del { color:#e5484d; background:#fdecec; padding:1px 6px; border-radius:8px; font-size:11px; }
.modal { position:fixed; inset:0; background:rgba(0,0,0,.4); display:none; align-items:center; justify-content:center; z-index:50; }
.modal.show { display:flex; }
.mbox { background:#fff; border-radius:12px; width:min(560px, 94vw); max-height:90vh; overflow:auto; padding:18px; }
.mbox h3 { font-size:16px; margin-bottom:12px; }
.mgrid { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
.mgrid label { display:block; font-size:12px; color:#66707a; }
.mgrid input, .mgrid select, .mgrid textarea { width:100%; margin-top:3px; padding:8px 10px; border:1px solid #ddd; border-radius:6px; font:inherit; font-size:14px; }
.mgrid .full { grid-column:1/-1; }
@media (max-width:640px) {
  .ptable thead { display:none; }
  .ptable tr { display:block; background:#fff; border-radius:10px; margin-bottom:10px; box-shadow:0 1px 4px rgba(0,0,0,.05); }
  .ptable td { display:flex; justify-content:space-between; white-space:normal; border:0; }
  .ptable td::before { content:attr(data-l); color:#99a1ad; font-size:12px; flex:none; margin-right:10px; }
  .mgrid { grid-template-columns:1fr; }
}
.dgrp { border:1px solid #e6e9ee; border-radius:10px; padding:10px 12px; margin-bottom:10px; background:#fff; }
.dgrp .gh { font-size:13px; font-weight:600; color:#1f2d3d; margin-bottom:4px; display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.dgrp .cf-high { background:#e8f7ee; color:#1f6f43; padding:1px 7px; border-radius:8px; font-size:11px; font-weight:600; }
.dgrp .cf-mid { background:#fff4e0; color:#a86800; padding:1px 7px; border-radius:8px; font-size:11px; font-weight:600; }
.dgrp .gn { font-size:12px; color:#66707a; margin-bottom:8px; }
.dgrp table { width:100%; border-collapse:collapse; font-size:12px; }
.dgrp td { padding:5px 6px; border-bottom:1px solid #f2f4f6; }
.dgrp tr:last-child td { border-bottom:0; }
.dgrp .keep { color:#1f6f43; font-weight:600; }
.mbox.wide { width:min(880px,96vw); }
.duptip { font-size:12px; color:#66707a; background:#f7f9fa; border-radius:8px; padding:8px 10px; margin-bottom:12px; line-height:1.6; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<?php $NAV_CURRENT='patients.php'; include __DIR__.'/nav.php'; ?>

<div class="pwrap">
  <div class="ptop">
    <h1>👥 患者管理</h1>
    <input type="search" id="q" placeholder="搜索姓名/电话/身份证/建档号/拼音简拼" title="支持拼音简拼，如 lcx 可搜到「李晨曦」" oninput="clearTimeout(window._qt);window._qt=setTimeout(load,300)">
    <label style="font-size:13px;display:flex;align-items:center;gap:4px"><input type="checkbox" id="showDel" onchange="load()" style="width:auto">含已删除</label>
    <button class="btn primary sm" onclick="openEdit(0)">＋ 新增患者</button>
    <button class="btn sm" onclick="dupScan()">🔍 重复档案</button>
    <button class="btn sm" onclick="refCheck()">🧹 引用完整性</button>
  </div>
  <div class="stats" id="stats"></div>
  <div class="filters">
    <span class="lbl">筛选</span>
    <select id="fGender"><option value="">性别不限</option><option>男</option><option>女</option></select>
    <input id="fAgeMin" placeholder="年龄≥" inputmode="numeric" style="width:74px">
    <input id="fAgeMax" placeholder="年龄≤" inputmode="numeric" style="width:74px">
    <select id="fVmin"><option value="">就诊次数不限</option><option value="1">≥1次</option><option value="5">≥5次</option><option value="10">≥10次</option><option value="20">≥20次</option></select>
    <select id="fDays"><option value="">最近就诊不限</option><option value="30">近30天</option><option value="90">近90天</option><option value="180">近半年</option><option value="365">近一年</option></select>
    <select id="fSort"><option value="">默认排序</option><option value="fee">按累计消费</option><option value="visits">按就诊次数</option><option value="last">按最近就诊</option><option value="name">按姓名</option></select>
    <button class="btn sm" onclick="load()">应用</button>
  </div>
  <table class="ptable mtcard">
    <thead><tr><th>姓名</th><th>性别/年龄</th><th>电话</th><th>建档号</th><th>就诊次数</th><th>累计消费</th><th>最近就诊</th><th>过敏史</th><th>操作</th></tr></thead>
    <tbody id="tbody"><tr><td colspan="9" style="color:#99a1ad">加载中…</td></tr></tbody>
  </table>
</div>

<div class="modal" id="mEdit">
  <div class="mbox">
    <h3 id="mTitle">编辑患者</h3>
    <div class="mgrid">
      <label>姓名 *<input id="f_name"></label>
      <label>性别<select id="f_g"><option>男</option><option>女</option><option>未知</option></select></label>
      <label>年龄<input id="f_age" inputmode="numeric"></label>
      <label>出生日期<input id="f_birth" type="date"></label>
      <label>电话<input id="f_phone" inputmode="tel"></label>
      <label>身份证号<input id="f_idc" placeholder="患者自助查询需此字段"></label>
      <label class="full">住址<input id="f_addr"></label>
      <label class="full">过敏史<textarea id="f_al" rows="2"></textarea></label>
      <label class="full">备注<textarea id="f_note" rows="2"></textarea></label>
    </div>
    <div style="display:flex;gap:8px;margin-top:14px;justify-content:flex-end">
      <button class="btn gray sm" onclick="closeEdit()">取消</button>
      <button class="btn primary sm" onclick="save()">💾 保存</button>
    </div>
  </div>
</div>

<div class="modal" id="mRef">
  <div class="mbox wide">
    <h3>🧹 引用完整性</h3>
    <div class="duptip" id="refTip">检查中…</div>
    <div id="refList"></div>
    <div style="display:flex;gap:8px;margin-top:14px;justify-content:flex-end">
      <button class="btn gray sm" onclick="closeRef()">关闭</button>
      <button class="btn primary sm" id="refPurgeBtn" style="display:none" onclick="refPurge()">清理无归属记录</button>
    </div>
  </div>
</div>

<div class="modal" id="mDup">
  <div class="mbox wide">
    <h3>🔍 重复档案</h3>
    <div class="duptip" id="dupTip">扫描中…</div>
    <div id="dupList"></div>
    <div style="display:flex;gap:8px;margin-top:14px;justify-content:flex-end">
      <button class="btn gray sm" onclick="closeDup()">关闭</button>
    </div>
  </div>
</div>

<script>
const A = 'api.php?act=';
const $ = id => document.getElementById(id);
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
const jsq = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
async function load() {
  const qs = 'patient_list&q=' + encodeURIComponent($('q').value)
    + ($('showDel').checked ? '&show_deleted=1' : '')
    + '&gender=' + encodeURIComponent($('fGender').value)
    + '&age_min=' + encodeURIComponent($('fAgeMin').value)
    + '&age_max=' + encodeURIComponent($('fAgeMax').value)
    + '&vmin=' + encodeURIComponent($('fVmin').value)
    + '&days=' + encodeURIComponent($('fDays').value)
    + '&sort=' + encodeURIComponent($('fSort').value);
  const r = await fetch(A + qs);
  const j = await r.json();
  if (!j.ok) return;
  const st = j.stat || {};
  $('stats').innerHTML = [
    ['患者总数', st.total || 0], ['近30天活跃', st.active30 || 0],
    ['近30天新增', st.new30 || 0], ['复诊占比', (st.revisit_rate || 0) + '%'],
  ].map(([k, v]) => `<div class="s"><b>${v}</b><span>${k}</span></div>`).join('');
  $('tbody').innerHTML = (j.patients || []).map(p => `<tr${p.is_deleted ? ' style="opacity:.55"' : ''}>
    <td class="name" data-l="姓名"><b>${esc(p.name)}</b>${p.is_deleted ? ' <span class="tag-del">已删除</span>' : ''}</td>
    <td data-l="性别/年龄">${esc(p.gender)} / ${esc(p.age || '-')}岁</td>
    <td data-l="电话">${esc(p.phone || '-')}</td>
    <td data-l="建档号">${esc(p.archive_no || '-')}</td>
    <td data-l="就诊次数">${p.visit_cnt || 0} 次</td>
    <td data-l="累计消费"><b>¥${Number(p.total_fee || 0).toFixed(2)}</b></td>
    <td data-l="最近就诊">${esc((p.last_visit || '-').slice(0, 10))}</td>
    <td data-l="过敏史">${esc((p.allergy || '-').slice(0, 14))}</td>
    <td class="ops" data-l="操作">
      <a href="patient_profile.php?id=${p.id}" style="color:#1f6f43">📂 档案</a> ·
      <a href="javascript:void(0)" onclick="openEdit(${p.id})">✏️ 编辑</a> ·
      ${p.is_deleted
        ? `<a href="javascript:void(0)" style="color:#00b578" onclick="restore(${p.id})">♻️ 恢复</a>`
        : `<a href="javascript:void(0)" style="color:#e5484d" onclick="del(${p.id}, '${jsq(p.name)}')">🗑 删除</a>`}
    </td></tr>`).join('') || '<tr><td colspan="9" style="color:#99a1ad">无匹配患者</td></tr>';
}
async function openEdit(id) {
  window._editId = id;
  $('mTitle').textContent = id ? '编辑患者 #' + id : '新增患者';
  ['f_name','f_age','f_birth','f_phone','f_idc','f_addr','f_al','f_note'].forEach(i => $(i).value = '');
  $('f_g').value = '未知';
  if (id) {
    const r = await fetch(A + 'patient_get&patient_id=' + id); const j = await r.json();
    if (j.ok) {
      const p = j.patient;
      $('f_name').value = p.name || ''; $('f_g').value = p.gender || '未知'; $('f_age').value = p.age || '';
      $('f_birth').value = p.birthdate || ''; $('f_phone').value = p.phone || ''; $('f_idc').value = p.id_card || '';
      $('f_addr').value = p.address || ''; $('f_al').value = p.allergy || ''; $('f_note').value = p.note || '';
    }
  }
  $('mEdit').classList.add('show');
}
function closeEdit() { $('mEdit').classList.remove('show'); }
async function save() {
  const fd = new FormData();
  fd.append('patient_id', window._editId || 0);
  fd.append('name', $('f_name').value); fd.append('gender', $('f_g').value); fd.append('age', $('f_age').value);
  fd.append('birthdate', $('f_birth').value); fd.append('phone', $('f_phone').value); fd.append('id_card', $('f_idc').value);
  fd.append('address', $('f_addr').value); fd.append('allergy', $('f_al').value); fd.append('note', $('f_note').value);
  const r = await fetch(A + 'patient_admin_save', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { closeEdit(); load(); } else alert(j.error || '保存失败');
}
async function del(id, name) {
  if (!confirm('确定删除患者「' + name + '」？\\n病历/处方数据保留，可随时恢复，仅从列表隐藏。')) return;
  const fd = new FormData(); fd.append('patient_id', id);
  await fetch(A + 'del_patient', { method: 'POST', body: fd });
  load();
}
async function restore(id) {
  const fd = new FormData(); fd.append('patient_id', id);
  await fetch(A + 'patient_restore', { method: 'POST', body: fd });
  load();
}
/* ---- 重复档案：扫描候选 + 人工确认后合并 ----
 * 不自动合：手机号在线上大量被一家人共用，只按号合会把一家人合成一个人。
 * 所以每组的保留对象由人点选，点错了还能靠源档案的软删除 + 审计记录追回来。 */

async function refCheck() {
  $('mRef').classList.add('show'); $('refTip').textContent = '检查中…'; $('refList').innerHTML = '';
  $('refPurgeBtn').style.display = 'none';
  const r = await fetch(A + 'ref_check'); const j = await r.json();
  if (!j.ok) { $('refTip').textContent = '检查失败：' + (j.error || ''); return; }
  const sc = j.scan || {}, tb = sc.tables || {}, wl = sc.whitelisted || {}, ms = j.missing || {};
  const cntOf = t => Object.values(tb[t]).reduce((a, b) => a + b, 0);
  const tbTxt = Object.keys(tb).length
    ? Object.keys(tb).map(t => `${esc(t)} ${cntOf(t)}`).join('、') : '无';
  const wlTxt = Object.keys(wl).length ? Object.keys(wl).map(t => `${esc(t)} ${wl[t]}`).join('、') : '无';
  $('refTip').innerHTML = `孤儿行 <b>${sc.cnt || 0}</b> 条（${tbTxt}）；设计内的挂空 ${wlTxt}。`
    + ` 改挂清单覆盖 ${j.have || 0} 张表，` + (Object.keys(ms).length
      ? `漏 <b>${Object.keys(ms).length}</b> 张（${Object.keys(ms).map(esc).join('、')}）——合并后这些表的数据会留在已删档案名下。`
      : `无漏项。`);
  let h = '';
  const samples = sc.samples || {};
  if (Object.keys(tb).length) {
    h += '<div class="dgrp"><div class="gh">业务孤儿（会漏判据、漏内容、漏统计）</div><table><thead><tr><th>表</th><th>引用列</th><th>条数</th><th>样本 id</th></tr></thead><tbody>';
    Object.keys(tb).forEach(t => {
      Object.keys(tb[t]).forEach(c => {
        const ids = (samples[t + '.' + c] || []).join('、') || '-';
        h += `<tr><td><b>${esc(t)}</b></td><td>${esc(c)}</td><td>${tb[t][c]}</td><td>${ids}</td></tr>`;
      });
    });
    h += '</tbody></table></div>';
  }
  if (Object.keys(wl).length) {
    h += '<div class="dgrp"><div class="gh">设计内的挂空（白名单，不计入孤儿）</div><table><thead><tr><th>表</th><th>条数</th><th>理由</th></tr></thead><tbody>';
    Object.keys(wl).forEach(t => {
      h += `<tr><td>${esc(t)}</td><td>${wl[t]}</td><td style="color:#666;font-size:12px">${esc((j.whitelist || {})[t] || '')}</td></tr>`;
    });
    h += '</tbody></table></div>';
  }
  const pg = j.purgeable || {};
  if (pg.total > 0) {
    h += `<div class="dgrp"><div class="gh">无归属记录（只有就诊一条父链，就诊删了就翻不到）</div><table><thead><tr><th>表</th><th>条数</th></tr></thead><tbody>`;
    Object.keys(pg.tables || {}).forEach(t => { h += `<tr><td>${esc(t)}</td><td>${pg.tables[t]}</td></tr>`; });
    h += '</tbody></table></div>';
    $('refPurgeBtn').style.display = '';
    $('refPurgeBtn').textContent = '清理无归属记录（' + pg.total + ' 条）';
  }
  $('refList').innerHTML = h || '<div style="color:#99a1ad;font-size:13px;padding:10px 0">没有孤儿行，引用完整。</div>';
}

function closeRef() { $('mRef').classList.remove('show'); }

async function refPurge() {
  if (!confirm('删除无归属记录（病历/审核留痕/舌诊/附图/录音）。删除会写审计，不可恢复——继续？')) return;
  const r = await fetch(A + 'ref_purge'); const j = await r.json();
  if (!j.ok) { alert('清理失败：' + (j.error || '')); return; }
  alert('已清理 ' + (j.total || 0) + ' 条。');
  refCheck();
}

async function dupScan() {
  $('mDup').classList.add('show');
  $('dupTip').textContent = '扫描中…';
  $('dupList').innerHTML = '';
  const r = await fetch(A + 'patient_dup_scan'); const j = await r.json();
  if (!j.ok) { $('dupTip').textContent = '扫描失败：' + (j.error || ''); return; }
  const st = j.stats || {};
  $('dupTip').innerHTML = `共 ${st.total || 0} 份档案、${st.phones || 0} 个手机号。`
    + `其中 <b>${st.shared_phone || 0}</b> 个手机号下挂了不止一个姓名（一家人共用号）——`
    + `所以合并只按「姓名+手机」或「身份证」判定，手机号单独相同不算重复。`
    + ` 本次找到硬重复 <b>${st.hard || 0}</b> 组、待确认 <b>${st.soft || 0}</b> 组。`;
  if (!(j.groups || []).length) {
    $('dupList').innerHTML = '<div style="color:#99a1ad;font-size:13px;padding:10px 0">没有发现重复档案。</div>';
    return;
  }
  $('dupList').innerHTML = (j.groups || []).map((g, gi) => {
    const cf = g.confidence === 'high'
      ? '<span class="cf-high">硬重复</span>' : '<span class="cf-mid">待确认</span>';
    const rows = (g.patients || []).map((p, pi) => `<tr>
      <td><input type="radio" name="kp${gi}" value="${p.id}" ${pi === 0 ? 'checked' : ''} style="width:auto"></td>
      <td>#${p.id}</td>
      <td><b>${esc(p.name)}</b> ${esc(p.gender || '')} ${esc(p.age || '-')}岁</td>
      <td>${esc(p.phone || '-')}</td>
      <td>${esc(p.id_card || '-')}</td>
      <td>${esc(p.archive_no || '-')}</td>
      <td>${p.visit_cnt || 0} 次就诊</td>
      <td>${esc((p.created_at || '').slice(0, 10))}</td>
    </tr>`).join('');
    return `<div class="dgrp">
      <div class="gh">${cf} <span>${esc(g.key)}</span></div>
      <div class="gn">${esc(g.note)}　·　勾选要<b>保留</b>的那份档案，其余并入它</div>
      <table>
        <thead><tr><th style="width:28px">保留</th><th>档案号</th><th>姓名/性别/年龄</th><th>电话</th><th>身份证</th><th>建档号</th><th>就诊</th><th>建档日期</th></tr></thead>
        <tbody>${rows}</tbody>
      </table>
      <div style="margin-top:8px;text-align:right">
        <button class="btn primary sm" onclick="dupMerge(${gi})">合并到所选档案</button>
      </div>
    </div>`;
  }).join('');
}
function closeDup() { $('mDup').classList.remove('show'); }
async function dupMerge(gi) {
  const sel = document.querySelector('input[name="kp' + gi + '"]:checked');
  if (!sel) return alert('请先勾选要保留的档案');
  const keep = parseInt(sel.value, 10);
  const ids = Array.from(document.querySelectorAll('input[name="kp' + gi + '"]')).map(e => parseInt(e.value, 10));
  const others = ids.filter(x => x !== keep);
  if (!others.length) return;
  if (!confirm('把 ' + others.map(x => '#' + x).join('、') + ' 并入 #' + keep + '？\n'
    + '就诊/收费/随访等业务记录会改挂到保留档案，被并档案随后软删除（可恢复）。\n'
    + '审计日志不改写——它记的是当时针对哪份档案，改一下整条哈希链就验不过了。')) return;
  for (const src of others) {
    const fd = new FormData();
    fd.append('keep_id', keep); fd.append('merge_id', src);
    const r = await fetch(A + 'patient_merge', { method: 'POST', body: fd });
    const j = await r.json();
    if (!j.ok) { alert('合并 #' + src + ' 失败：' + (j.error || '') + '\n已完成的会保留，未完成的不动。'); break; }
    const mv = Object.entries(j.moved || {}).map(([t, n]) => t + ' ' + n).join('、') || '无业务记录';
    if (j.sealed_card) {
      alert('提示：# 的会员卡有余额 ¥' + j.sealed_card.balance + '，两边都有卡时不合并卡，'
        + '源卡（' + j.sealed_card.card_no + '）随源档案封存，需要人工处置。');
    }
    console.log('merged', src, '->', keep, mv);
  }
  dupScan(); load();
}
load();
/* 深链接：patients.php?dup=1 直接打开重复档案面板（便于把"去查重复"发给人） */
if (new URLSearchParams(location.search).get('dup') === '1') dupScan();
</script>
</body>
</html>
