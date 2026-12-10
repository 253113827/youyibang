<?php
/* 有医帮 - 安全中心（等保 2.0 二级技术要求：自评 + 登录审计 + 安全基线）
 * 定位：业务审计（audit.php）回答"谁改了什么"；这里回答"谁进来了、谁没进来、口令还合规吗、
 * 会话多久该退、备份有没有"。等保测评第一眼看的就是这几项。
 * 权限：sec_view（管理员/医生）；基线调整与日志清理要 sec_edit（仅管理员）。 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/sec.php';
require_once __DIR__ . '/lib/labels.php';
need_login();
if (!can('sec_view')) { header('Location: index.php'); exit; }
$me = current_user();
$cfg = sec_cfg(db());
$exp = sec_pw_expired(db(), (int)$me['uid']);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 安全中心</title>
<style>
:root { --nav-blue:#33538f; --primary:#2b7de1; --green:#00b578; --warn:#d48806; --danger:#c0392b; --line:#e8e8e8; }
* { box-sizing:border-box; }
body { margin:0; font:13px/1.6 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif; background:#eef1f6; color:#333; }
button { font-family:inherit; }
.subbar { display:flex; align-items:center; gap:8px; background:#fff; padding:8px 14px; border-bottom:1px solid var(--line); position:sticky; top:var(--navh,46px); z-index:40; flex-wrap:wrap; }
.subbar input, .subbar select { padding:5px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.btn.danger { background:#fff; color:var(--danger); border-color:#e8c4c4; }
.btn[disabled] { opacity:.5; cursor:not-allowed; }
.wrap { padding:14px; }
.card { background:#fff; border:1px solid var(--line); border-radius:6px; margin-bottom:12px; }
.card h3 { margin:0; padding:10px 14px; font-size:13px; font-weight:600; border-bottom:1px solid var(--line); background:#fafbfc; border-radius:6px 6px 0 0; display:flex; align-items:center; gap:8px; }
.card h3 .n { margin-left:auto; font-weight:400; font-size:12px; color:#888; }
.card .body { padding:12px 14px; }
.kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(150px,1fr)); gap:10px; margin-bottom:12px; }
.kpi { background:#fff; border:1px solid var(--line); border-radius:6px; padding:12px 14px; }
.kpi .l { font-size:12px; color:#888; }
.kpi .v { font-size:22px; font-weight:700; margin-top:4px; }
.kpi .s { font-size:11px; color:#aaa; margin-top:2px; }
.kpi.warn .v { color:var(--warn); }
.kpi.danger .v { color:var(--danger); }
.kpi.good .v { color:var(--green); }
table.t { width:100%; border-collapse:collapse; font-size:12px; }
table.t th { text-align:left; padding:7px 8px; background:#f7f8fa; border-bottom:1px solid var(--line); font-weight:600; color:#555; white-space:nowrap; }
table.t td { padding:7px 8px; border-bottom:1px solid #f4f4f4; vertical-align:top; }
table.t tr:hover td { background:#fafcff; }
.tag { font-size:10px; border-radius:3px; padding:1px 5px; white-space:nowrap; }
.tag.g { background:#e8f8ef; color:#00875a; }
.tag.y { background:#fff4e0; color:#ad6800; }
.tag.r { background:#fde8e8; color:#c0392b; }
.tag.d { background:#f0f0f0; color:#777; }
.mono { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:11px; color:#666; }
.ev { color:#666; font-size:11.5px; }
.gap { color:#a06000; font-size:11.5px; }
.empty { padding:26px; text-align:center; color:#aaa; }
.pgrid { display:grid; grid-template-columns:repeat(auto-fit,minmax(230px,1fr)); gap:10px; }
.pitem { border:1px solid var(--line); border-radius:6px; padding:10px 12px; }
.pitem label { display:block; font-size:12px; color:#555; margin-bottom:4px; }
.pitem .hint { font-size:11px; color:#999; margin-top:3px; }
.pitem input { width:100%; padding:6px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
.grp { font-size:12px; font-weight:600; color:#33538f; background:#f4f7fc; padding:6px 8px; }
.warnbar { background:#fff8e6; border:1px solid #ffe1a8; color:#8a5a12; padding:8px 12px; border-radius:6px; font-size:12.5px; margin-bottom:12px; }
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body>
<?php $NAV_CURRENT='sec.php'; include __DIR__.'/nav.php'; ?>

<div class="subbar">
  <input type="date" id="f_from" title="起始日期">
  <span style="font-size:12px;color:#999">至</span>
  <input type="date" id="f_to" title="截止日期">
  <input id="f_user" placeholder="账号（支持模糊）" style="width:150px">
  <select id="f_ok"><option value="">全部结果</option><option value="1">仅成功</option><option value="0">仅失败</option></select>
  <button class="btn primary" onclick="loadLogins()">查询</button>
  <button class="btn gray" onclick="resetFilter()">重置</button>
  <button class="btn gray" onclick="exportLogs()">导出 CSV</button>
  <?php if (can('sec_edit')): ?><button class="btn danger" onclick="purge()">按留存期清理</button><?php endif; ?>
  <span style="margin-left:auto;font-size:12px;color:#888" id="roleChip"></span>
</div>

<div class="wrap">
  <?php if ($exp['expired']): ?>
    <div class="warnbar">你的口令已使用 <b><?= $exp['days'] ?></b> 天（策略要求 <?= $cfg['pw_expire_days'] ?> 天更换）。请到 <a href="account.php">我的账号</a> 改密。</div>
  <?php endif; ?>

  <div class="kpis" id="kpis"><div class="empty">加载中…</div></div>

  <div class="card">
    <h3>等保 2.0 二级技术要求自评 <span class="n" id="scSum"></span> <span class="n"><a href="policy_print.php" target="_blank">制度打印件（可盖章）</a></span></h3>
    <div class="body" style="padding:0" id="selfcheck"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>接口鉴权覆盖 <span class="n" id="authSum">加载中…</span></h3>
    <div class="body" style="padding:0" id="authMatrix"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>登录审计 <span class="n" id="lgCnt">—</span></h3>
    <div class="body" style="padding:0" id="logins"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>安全基线 <?php if (!can('sec_edit')): ?><span class="n">仅管理员可改</span><?php endif; ?></h3>
    <div class="body">
      <div class="pgrid" id="policy"></div>
      <?php if (can('sec_edit')): ?>
        <div style="margin-top:12px"><button class="btn primary" onclick="savePolicy()">保存基线</button>
          <span style="font-size:11.5px;color:#999;margin-left:8px">保存后立即对下一次登录/请求生效</span></div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <h3>数据备份状态 <span class="n"><?php if (can('sec_edit')): ?><button class="btn gray" style="font-size:11px;padding:3px 9px" onclick="drill()">恢复演练</button> <button class="btn gray" style="font-size:11px;padding:3px 9px" onclick="backupNow()">立即备份</button><?php endif; ?></span></h3>
    <div class="body" style="padding:0" id="backup"><div class="empty">加载中…</div></div>
    <div class="body" style="padding:8px 12px" id="offsite"><div class="empty">加载中…</div></div>
    <div id="drillOut"></div>
  </div>

  <div class="card">
    <h3>端口暴露面与补丁 <span class="n" id="expSum"></span></h3>
    <div class="body" style="padding:0" id="exposure"><div class="empty">加载中…</div></div>
    <div class="body" style="padding:8px 12px" id="patch"><div class="empty">加载中…</div></div>
  </div>

  <div class="card">
    <h3>安全巡检台账 <span class="n" id="patrolSum">—</span>
      <?php if (can('sec_edit')): ?><button class="btn gray" style="font-size:11px;padding:3px 9px" onclick="patrolRun()">立即巡检</button><?php endif; ?></h3>
    <div class="body" style="padding:0" id="patrol"><div class="empty">加载中…</div></div>
    <div class="body" style="padding:8px 12px" id="patrolSign"><div class="empty">加载中…</div></div>
  </div>
</div>

<script>
var A = 'api.php?act=';
var S = { cfg: null, canEdit: <?= can('sec_edit') ? 'true' : 'false' ?> };
function $(id){ return document.getElementById(id); }
function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];}); }
function ymd(d){ return d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0')+'-'+String(d.getDate()).padStart(2,'0'); }
function money0(n){ return Number(n||0).toLocaleString('zh-CN'); }
var ROLE_CN = <?= labels_js(labels_role_map()) ?>;

function loadAll(){
  fetch(A+'sec_stats').then(function(r){return r.json();}).then(function(j){
    if (j.error) { $('kpis').innerHTML = '<div class="empty">'+esc(j.error)+'</div>'; return; }
    renderKpis(j);
    S.cfg = j.cfg;
    renderPolicy(j.cfg);
    window._offsite = j.offsite || null;
    renderBackup(j.backup || []);
    renderExposure(j.exposure || null, j.patch || null);
    $('roleChip').textContent = '当前：' + (ROLE_CN[j.me && j.me.role] || '');
  });
  fetch(A+'sec_selfcheck').then(function(r){return r.json();}).then(function(j){ renderSelfcheck(j); });
  loadAuth();
  loadPatrol();
  loadLogins();
}


function loadAuth(){
  fetch(A+'auth_matrix').then(function(r){return r.json();}).then(function(j){
    if (j.error) { $('authMatrix').innerHTML = '<div class="empty">'+esc(j.error)+'</div>'; $('authSum').textContent='—'; return; }
    var ex = j.exempt || {}, ms = j.missing || {};
    var exN = Object.keys(ex).length, msN = Object.keys(ms).length;
    $('authSum').innerHTML = msN
      ? '<span style="color:#c0392b">漏鉴权 '+msN+' 个</span>'
      : ('分支 '+money0(j.total)+' 个 · 例外 '+exN+' 个 · 漏鉴权 0');
    var h = '<table class="t"><thead><tr><th>分支</th><th>鉴权方式</th><th>说明</th></tr></thead><tbody>';
    Object.keys(ex).forEach(function(k){
      h += '<tr><td>'+esc(k)+'</td><td>'+(ms[k]?'<b style="color:#c0392b">'+esc(ms[k])+'</b>':'例外')+'</td><td style="color:#666;font-size:12px">'+esc(ex[k])+'</td></tr>';
    });
    Object.keys(ms).forEach(function(k){
      h += '<tr><td>'+esc(k)+'</td><td><b style="color:#c0392b">'+esc(ms[k])+'</b></td><td style="color:#c0392b;font-size:12px">有写操作却没有任何角色闸，任何登录角色都能改</td></tr>';
    });
    h += '</tbody></table>';
    h += '<div style="padding:8px 12px;font-size:12px;color:#666">登录闸只保证「已登录」，角色闸才决定「谁能写」。例外必须写理由：公开（三要素/签名/令牌自证）、自证（验证当前密码）、按 uid 限定（只读写自己那行）、协作类（多角色都要做）。</div>';
    $('authMatrix').innerHTML = h;
  });
}

function renderKpis(j){
  var sc = j.selfcheck || {count:{},score:0,total:0};
  var items = [
    ['今日登录成功', j.today_ok, 'ok', ''],
    ['今日登录失败', j.today_fail, j.today_fail > 0 ? 'warn' : 'good', '含账号不存在'],
    ['锁定中账号', (j.locked||[]).length, (j.locked||[]).length ? 'danger' : 'good', '窗口内失败达阈值'],
    ['来源限速', (j.ip_lock && j.ip_lock.blocked) ? '限速中' : '正常', (j.ip_lock && j.ip_lock.blocked) ? 'danger' : 'good',
      (j.ip_lock && j.ip_lock.blocked) ? ('本来源失败 ' + j.ip_lock.fails + ' 次，剩 ' + Math.ceil(j.ip_lock.left_sec/60) + ' 分钟') : ('阈值 ' + (j.cfg?j.cfg.login_ip_fail_max:0) + ' 次（0=不限）')],
    ['口令过期账号', j.pw_expired, j.pw_expired > 0 ? 'warn' : 'good', '按 ' + (j.cfg?j.cfg.pw_expire_days:0) + ' 天策略'],
    ['登录审计存量', money0(j.login_cnt), 'ok', j.oldest_login ? ('最早 ' + j.oldest_login) : '暂无记录'],
    ['审计行签名', (j.audit_sig && j.audit_sig.key) ? ((j.audit_sig.key_swap) ? '换过密钥' : '生效中') : '无密钥',
      (j.audit_sig && j.audit_sig.key && !j.audit_sig.key_swap) ? 'good' : 'warn',
      (j.audit_sig ? ('已签 ' + money0(j.audit_sig.signed) + ' / 未签 ' + money0(j.audit_sig.unsigned) + (j.audit_sig.key_fp ? ('　指纹 ' + j.audit_sig.key_fp) : '')) : '—')],
    ['审计库外锚点', (j.audit_anchor && j.audit_anchor.ok === true) ? '一致'
        : ((j.audit_anchor && j.audit_anchor.ok === false) ? '不一致' : '无法比对'),
      (j.audit_anchor && j.audit_anchor.ok === true) ? 'good'
        : ((j.audit_anchor && j.audit_anchor.ok === false) ? 'danger' : 'warn'),
      (j.audit_anchor ? ((j.audit_anchor.file && j.audit_anchor.file.last_id ? ('锚在第 ' + money0(j.audit_anchor.file.last_id) + ' 行　') : '')
        + (j.audit_anchor.msg || '—')) : '—')],
    ['安全补丁未打', (j.patch && typeof j.patch.cve_total === 'number') ? (j.patch.cve_total > 0 ? (money0(j.patch.cve_total) + ' 个 CVE') : '无') : '未统计',
      (j.patch && typeof j.patch.cve_total === 'number') ? (j.patch.cve_total > 0 ? 'danger' : 'good') : 'warn',
      (j.patch && typeof j.patch.cve_total === 'number')
        ? (j.patch.cve_total > 0
            ? ('涉及 ' + money0(j.patch.cve_pkgs || 0) + ' 个组件：' + (j.patch.sec_pkgs || []).slice(0, 3).map(function (x) { return x.n; }).join('、') + '　示例 ' + (j.patch.cve_samples || []).slice(0, 3).join('、'))
            : ('按 changelog 差集核对，无未打 CVE（全库待更新 ' + money0(j.patch.total || 0) + ' 个功能更新）'))
        : '采集脚本未升级'],
    ['业务组件版本', (j.patch && j.patch.biz && j.patch.biz.php) ? ('PHP ' + j.patch.biz.php) : '未采集',
      (j.patch && j.patch.biz && j.patch.biz.php) ? 'good' : 'warn',
      (j.patch && j.patch.biz && j.patch.biz.php)
        ? ('nginx ' + (j.patch.biz.nginx || '?') + '　MySQL ' + (j.patch.biz.mysql || '?') + (j.patch.biz.panel ? ('　面板 ' + j.patch.biz.panel) : '') + '　（源码编译，不在 dnf 体系内，走面板升级）')
        : '—'],
    ['病历正文加密', (j.crypt && j.crypt.key) ? (j.crypt.plain > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && j.crypt.plain === 0) ? 'good' : 'warn',
      (j.crypt ? ('已加密 ' + money0(j.crypt.encrypted) + ' / 仍明文 ' + money0(j.crypt.plain)) : '—')],
    ['临床文本加密', (j.crypt && j.crypt.key) ? (j.crypt.clin_plain > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && j.crypt.clin_plain === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.clin_encrypted === 'number'
        ? ('主诉/诊断/医嘱等六列：已加密 ' + money0(j.crypt.clin_encrypted) + ' / 仍明文 ' + money0(j.crypt.clin_plain))
        : '未统计')],
    ['病历结构化列', (j.crypt && j.crypt.key) ? ((j.crypt.clin_json_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.clin_json_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.clin_json_encrypted === 'number'
        ? ('望诊/检查/治疗/四诊/牙位五列：已加密 ' + money0(j.crypt.clin_json_encrypted) + ' / 仍明文 ' + money0(j.crypt.clin_json_plain))
        : '未统计')],
    ['处方明细加密', (j.crypt && j.crypt.key) ? ((j.crypt.rx_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.rx_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.rx_encrypted === 'number'
        ? ('处方 items：已加密 ' + money0(j.crypt.rx_encrypted) + ' / 仍明文 ' + money0(j.crypt.rx_plain))
        : '未统计')],
    ['手机号加密', (j.crypt && j.crypt.key) ? (j.crypt.phone_plain > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && j.crypt.phone_plain === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.phone_encrypted === 'number'
        ? ('主档号码：已加密 ' + money0(j.crypt.phone_encrypted) + ' / 仍明文 ' + money0(j.crypt.phone_plain)
           + ' · 盲索引 ' + money0(j.crypt.phone_index || 0) + ' 行')
        : '未统计')],
    ['姓名加密', (j.crypt && j.crypt.key) ? ((j.crypt.name_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.name_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.name_encrypted === 'number'
        ? ('主档姓名：已加密 ' + money0(j.crypt.name_encrypted) + ' / 仍明文 ' + money0(j.crypt.name_plain)
           + ' · 子串盲索引 ' + money0(j.crypt.name_index || 0) + ' 行')
        : '未统计')],
    ['证件号加密', (j.crypt && j.crypt.key) ? ((j.crypt.id_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.id_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.id_encrypted === 'number'
        ? ('主档证件号：已加密 ' + money0(j.crypt.id_encrypted) + ' / 仍明文 ' + money0(j.crypt.id_plain)
           + ' · 有号 ' + money0(j.crypt.id_present || 0) + ' 份 · 子串盲索引 ' + money0(j.crypt.id_index || 0) + ' 行')
        : '未统计')],
    ['预约表加密', (j.crypt && j.crypt.key) ? ((j.crypt.appt_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.appt_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.appt_encrypted === 'number'
        ? ('预约姓名/电话/证件号：已加密 ' + money0(j.crypt.appt_encrypted) + ' / 仍明文 ' + money0(j.crypt.appt_plain)
           + ' · 整值盲索引 ' + money0(j.crypt.appt_index || 0) + ' 条')
        : '未统计')],
    ['营销名单加密', (j.crypt && j.crypt.key) ? ((j.crypt.mkt_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.mkt_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.mkt_encrypted === 'number'
        ? ('名单姓名/号码/正文：已加密 ' + money0(j.crypt.mkt_encrypted) + ' / 仍明文 ' + money0(j.crypt.mkt_plain))
        : '未统计')],
    ['档案自由文本加密', (j.crypt && j.crypt.key) ? ((j.crypt.free_plain || 0) > 0 ? '部分明文' : '全密文') : '无密钥',
      (j.crypt && j.crypt.key && (j.crypt.free_plain || 0) === 0) ? 'good' : 'warn',
      (j.crypt && typeof j.crypt.free_encrypted === 'number'
        ? ('过敏史/既往史/家族史/血压/职业/住址/备注 + 代煎收件人/号码/地址/备注/作废原因 + 随访记录/随访原因/家属备注/会员流水备注：已加密 ' + money0(j.crypt.free_encrypted) + ' / 仍明文 ' + money0(j.crypt.free_plain))
        : '未统计')],
    ['密钥可读性', (j.crypt && j.crypt.key_perm)
        ? ({ok:'可读', dir_blocked:'目录穿不过去', file_blocked:'文件读不到', missing:'文件不存在'}[j.crypt.key_perm.verdict] || j.crypt.key_perm.verdict)
        : '未诊断',
      (j.crypt && j.crypt.key_perm && j.crypt.key_perm.verdict === 'ok') ? 'good' : 'danger',
      (j.crypt && j.crypt.key_perm
        ? ('密钥 ' + (j.crypt.key_perm.path || '?') + '（目录 ' + (j.crypt.key_perm.dir_mode || '?') + ' / 文件 ' + (j.crypt.key_perm.file_mode || '?') + '）'
           + (j.crypt.key_perm.verdict !== 'ok' ? '　' + (j.crypt.key_perm.hint || '') : ''))
        : '未诊断')],
    ['等保自评得分', sc.score, sc.score >= 85 ? 'good' : (sc.score >= 70 ? 'warn' : 'danger'), '满足 ' + sc.count['满足'] + ' / 部分 ' + sc.count['部分满足'] + ' / 未满足 ' + sc.count['未满足']]
  ];
  var h = '';
  items.forEach(function(it){
    h += '<div class="kpi '+it[2]+'"><div class="l">'+esc(it[0])+'</div><div class="v">'+esc(it[1])+'</div><div class="s">'+esc(it[3])+'</div></div>';
  });
  $('kpis').innerHTML = h;
}

function stTag(st){
  var m = { '满足':'g', '部分满足':'y', '未满足':'r' };
  return '<span class="tag '+(m[st]||'d')+'">'+esc(st)+'</span>';
}

function renderSelfcheck(j){
  if (!j || j.error) { $('selfcheck').innerHTML = '<div class="empty">'+esc(j&&j.error||'加载失败')+'</div>'; return; }
  var s = j.summary;
  $('scSum').textContent = '得分 ' + s.score + '（满足 ' + s.count['满足'] + ' · 部分 ' + s.count['部分满足'] + ' · 未满足 ' + s.count['未满足'] + '）';
  /* 分组并入条款列（"身份鉴别 · 口令复杂度与定期更换"）：单列分组在窄屏卡片化时
   * 同组后续项会出现一行空白标签，桌面也白占一列。 */
  var h = '<table class="t mtcard"><thead><tr><th style="width:220px">条款</th><th style="width:74px">结论</th><th>证据</th><th style="width:230px">差距</th></tr></thead><tbody>';
  (j.items||[]).forEach(function(it){
    h += '<tr><td data-l="条款"><span class="grp" style="display:inline-block;margin-right:6px">'+esc(it.g)+'</span>'+esc(it.k)+'</td>'
      + '<td data-l="结论">'+stTag(it.st)+'</td>'
      + '<td data-l="证据" class="ev">'+esc(it.ev)+'</td><td data-l="差距" class="gap">'+esc(it.gap||'—')+'</td></tr>';
  });
  h += '</tbody></table>';
  $('selfcheck').innerHTML = h;
}

function loadLogins(){
  var q = 'sec_login_list&limit=100'
    + '&from=' + encodeURIComponent($('f_from').value || '')
    + '&to=' + encodeURIComponent($('f_to').value || '')
    + '&username=' + encodeURIComponent($('f_user').value || '')
    + '&ok=' + encodeURIComponent($('f_ok').value || '');
  fetch(A+q).then(function(r){return r.json();}).then(function(j){
    if (j.error) { $('logins').innerHTML = '<div class="empty">'+esc(j.error)+'</div>'; return; }
    $('lgCnt').textContent = '共 ' + j.total + ' 条（显示最近 ' + j.rows.length + ' 条）';
    if (!j.rows.length) { $('logins').innerHTML = '<div class="empty">没有符合条件的记录</div>'; return; }
    var h = '<table class="t mtcard"><thead><tr><th style="width:140px">时间</th><th>账号</th><th>角色</th><th>结果</th><th>原因</th><th>来源 IP</th><th>浏览器</th></tr></thead><tbody>';
    j.rows.forEach(function(r){
      var okTag = r.ok == 1 ? '<span class="tag g">成功</span>' : '<span class="tag r">失败</span>';
      h += '<tr><td data-l="时间" class="mono">'+esc(r.created_at)+'</td>'
        + '<td data-l="账号">'+esc(r.username)+(r.uid > 0 ? '' : ' <span class="tag d">未匹配</span>')+'</td>'
        + '<td data-l="角色">'+esc(ROLE_CN[r.role] || r.role || '—')+'</td><td data-l="结果">'+okTag+'</td>'
        + '<td data-l="原因">'+esc(r.reason || '—')+'</td>'
        + '<td data-l="来源IP" class="mono">'+esc(r.ip)+'</td>'
        + '<td data-l="浏览器" class="ev" title="'+esc(r.ua)+'">'+esc((r.ua||'').slice(0,46))+'</td></tr>';
    });
    h += '</tbody></table>';
    $('logins').innerHTML = h;
  });
}

function resetFilter(){
  $('f_from').value = ''; $('f_to').value = ''; $('f_user').value = ''; $('f_ok').value = '';
  loadLogins();
}

function exportLogs(){
  var q = 'sec_login_export'
    + '&from=' + encodeURIComponent($('f_from').value || '')
    + '&to=' + encodeURIComponent($('f_to').value || '')
    + '&username=' + encodeURIComponent($('f_user').value || '')
    + '&ok=' + encodeURIComponent($('f_ok').value || '');
  window.location = A + q;
}

function purge(){
  if (!confirm('按留存期清理登录日志？业务审计（audit_logs）不受影响。')) return;
  var fd = new FormData(); fd.append('act','sec_purge');
  fetch('api.php', { method:'POST', body: fd }).then(function(r){return r.json();}).then(function(j){
    if (j.error) return alert(j.error);
    alert('已清理 ' + j.deleted + ' 条过期登录日志');
    loadAll();
  });
}

var PITEMS = [
  ['pw_min_len','口令最小长度','位','6~32'],
  ['pw_classes','至少字符类数','类（大写/小写/数字/符号）','1~4'],
  ['pw_expire_days','口令有效期','天（0=不过期）','0~365'],
  ['pw_history_n','禁止重复历史口令','条（0=不校验）','0~20'],
  ['login_fail_max','登录失败锁定阈值','次','1~20'],
  ['login_lock_min','锁定时长','分钟','1~1440'],
  ['login_ip_fail_max','同源 IP 失败限速阈值','次（跨账号累计，0=不限）','0~500'],
  ['idle_timeout_min','会话闲置超时','分钟（0=不超时）','0~720'],
  ['audit_keep_days','登录审计留存','天（等保要求≥180）','30~3650']
];

function renderPolicy(cfg){
  var h = '';
  PITEMS.forEach(function(it){
    var v = cfg && cfg[it[0]] != null ? cfg[it[0]] : '';
    h += '<div class="pitem"><label>'+esc(it[1])+'</label><input type="number" id="p_'+it[0]+'" value="'+esc(v)+'"'
      + (S.canEdit ? '' : ' disabled') + '><div class="hint">'+esc(it[2])+' · '+esc(it[3])+'</div></div>';
  });
  $('policy').innerHTML = h;
}

function savePolicy(){
  var fd = new FormData(); fd.append('act','sec_policy_save');
  PITEMS.forEach(function(it){ fd.append(it[0], $('p_'+it[0]).value); });
  fetch('api.php', { method:'POST', body: fd }).then(function(r){return r.json();}).then(function(j){
    if (j.error) return alert(j.error);
    S.cfg = j.cfg; renderPolicy(j.cfg);
    alert('安全基线已保存');
    loadAll();
  });
}

function renderBackup(list){
  if (!list.length) { $('backup').innerHTML = '<div class="empty">未配置备份目录</div>'; return; }
  /* mtcard + data-l：窄屏下这张表原先被裁掉右侧（大小/时间/新鲜度全看不见），
   * 与登录审计表同一套卡片化口径 */
  var h = '<table class="t mtcard"><thead><tr><th>目录</th><th>用途</th><th>状态</th><th>最近备份</th><th>大小</th><th>时间</th><th>新鲜度</th></tr></thead><tbody>';
  list.forEach(function(d){
    var f = (d.files||[])[0];
    var stTag = d.exists && d.readable ? '<span class="tag g">可读</span>' : (d.exists ? '<span class="tag y">存在但不可读</span>' : '<span class="tag r">未找到</span>');
    var fresh = f ? (d.fresh ? '<span class="tag g">36 小时内</span>' : '<span class="tag r">'+d.latest_ago_h+' 小时前</span>') : '<span class="tag d">无</span>';
    h += '<tr><td data-l="目录" class="mono">'+esc(d.dir)+'</td><td data-l="用途">'+esc(d.label||'')+'</td><td data-l="状态">'+stTag+'</td>'
      + '<td data-l="最近备份" class="mono">'+esc(f ? f.name : '—')+'</td>'
      + '<td data-l="大小">'+(f ? (f.size/1048576).toFixed(2)+' MB' : '—')+'</td>'
      + '<td data-l="时间" class="mono">'+(f ? new Date(f.mtime*1000).toLocaleString('zh-CN') : '—')+'</td>'
      + '<td data-l="新鲜度">'+fresh+'</td></tr>';
  });
  h += '</tbody></table>';
  $('backup').innerHTML = h;
  renderOffsite(window._offsite || null);
}

/* 异地副本：本机（运营者电脑）每天拉一份走。回执是"本机自述"，所以页面上把三件事分开显示——
 * 拉过没有、拉的是不是当前这份、是不是过期。三者混成一句"已备份"等于没说。 */
function renderExposure(e, p){
  var box = $('exposure'); if (!box) return;
  if (!e) { box.innerHTML = '<div class="empty">加载中…</div>'; }
  else {
    $('expSum').textContent = e.summary || '';
    var h = '<table class="t mtcard"><thead><tr><th style="width:64px">端口</th><th style="width:150px">服务</th>'
      + '<th style="width:110px">绑定</th><th style="width:92px">判定</th><th>说明</th></tr></thead><tbody>';
    (e.ports||[]).forEach(function(x){
      var tag = x.verdict === 'bad' ? '<span class="tag r">暴露不当</span>'
        : (x.verdict === 'warn' ? '<span class="tag y">需知情</span>' : '<span class="tag g">正常</span>');
      h += '<tr><td data-l="端口" class="mono">' + esc(x.port) + '</td>'
        + '<td data-l="服务">' + esc(x.service) + '</td>'
        + '<td data-l="绑定" class="mono">' + esc(x.bind) + '</td>'
        + '<td data-l="判定">' + tag + '</td>'
        + '<td data-l="说明" class="gap">' + esc(x.note||'—') + '</td></tr>';
    });
    h += '</tbody></table>';
    box.innerHTML = h;
  }
  var pb = $('patch'); if (!pb) return;
  if (!p || !p.scanned) {
    pb.innerHTML = '<div class="hint">补丁状态：<span class="tag d">未采集</span> '
      + esc((p && p.note) || '') + '　（cron 每日采集 <span class="mono">scripts/patch_scan.sh</span>）</div>';
    return;
  }
  var tg = (typeof p.cve_total === 'number' && p.cve_total === 0)
    ? '<span class="tag g">安全补丁已打齐</span>'
    : (p.stale ? '<span class="tag y">结果已过期</span>'
      : (typeof p.cve_total === 'number' && p.cve_total > 0
          ? '<span class="tag r">未打 ' + esc(p.cve_total) + ' 个 CVE</span>'
          : '<span class="tag y">待更新 ' + esc(p.total) + ' 个</span>'));
  var t = '<div class="hint">补丁状态 ' + tg + '　采集于 ' + esc(p.at || '—')
    + (p.os ? '　系统 ' + esc(p.os) : '') + '　' + esc(p.note || '') + '</div>';
  /* 未打 CVE：这才是"安全补丁到底打没打"的直接答案。待更新个数不等于有漏洞
   * （内核更新就没有 CVE 修复），两个数不能互相替代，所以单独一行。 */
  if (typeof p.cve_total === 'number') {
    t += '<div style="font-size:12px;margin-top:4px">未打 CVE：'
      + (p.cve_total > 0
          ? '<span class="tag r">' + money0(p.cve_total) + ' 个</span>　涉及 ' + money0(p.cve_pkgs || 0) + ' 个组件：<span class="mono">'
            + esc((p.sec_pkgs || []).slice(0, 6).map(function (x) { return x.n + '(' + x.cve + ')'; }).join('、')) + '</span>'
          : '<span class="tag g">无</span>')
      + '<span style="color:#999">（口径：可更新版 changelog 里的 CVE 集合减已装版的差集'
      + (p.updateinfo === 0 ? '；本机仓库不带 updateinfo 公告元数据，<span class="mono">dnf --security</span> 恒报「无安全更新」不可信' : '')
      + '）</span></div>';
  }
  /* 业务组件：dnf 管不到的那几个，单独报真实二进制版本，别让人以为补丁计数把它们算进去了 */
  if (p.biz && p.biz.php) {
    t += '<div style="font-size:12px;margin-top:4px">业务组件（源码编译，不在 dnf 体系内，走面板升级）：<span class="mono">'
      + 'PHP ' + esc(p.biz.php) + '　nginx ' + esc(p.biz.nginx || '?') + '　MySQL ' + esc(p.biz.mysql || '?')
      + (p.biz.panel ? ('　面板 ' + esc(p.biz.panel)) : '') + '</span></div>';
  }
  /* 核心组件单列：216 这个数字没有可操作性，运维真正要判断的是"核心组件里有没有要动的" */
  if (typeof p.core_total === 'number') {
    t += '<div style="font-size:12px;margin-top:4px">核心组件：'
      + (p.core_total > 0
          ? '<span class="tag r">待更新 ' + p.core_total + ' 个</span> <span class="mono">' + esc((p.core || []).join('、')) + '</span>'
          : '<span class="tag g">无待更新</span>')
      + '<span style="color:#999">（内核/glibc/openssh/systemd/curl/mysql 客户端库 等，按包名前缀判定，不做依赖分析；'
      + 'PHP/nginx 是源码编译，不在这一栏里，见下面的业务组件）</span></div>';
  } else {
    t += '<div style="font-size:11.5px;color:#999;margin-top:4px">核心组件未统计（采集脚本未升级到含核心分类的版本）</div>';
  }
  if (p.samples && p.samples.length) {
    t += '<div style="font-size:11.5px;color:#888;margin-top:4px">示例：' + esc(p.samples.join('、')) + '</div>';
  }
  t += '<div style="font-size:11.5px;color:#999;margin-top:4px">不自动安装：本机是 OpenCloudOS 9.6（滚动更新的发行版），'
    + '自动升级可能动到 PHP/MySQL，装不装由人定（<span class="mono">dnf upgrade</span>）</div>';
  pb.innerHTML = t;
}

/* 安全巡检台账：制度 4.1 要求"巡检记录留存、异常项写明处置结论"。
 * 台账里一条记录 = 机器采集的实况 + 人的处置结论与签收；两者缺一记录不成立，
 * 所以这里既显示每项实况，也把"未签收"顶在最前面——没签收的记录等于没人看过。 */
function loadPatrol(){
  fetch(A+'sec_patrol_list').then(function(r){return r.json();}).then(function(j){ renderPatrol(j); });
}
function patrolRun(){
  var fd = new FormData(); fd.append('act','sec_patrol_run'); fd.append('kind','daily');
  fetch('api.php', { method:'POST', body: fd }).then(function(r){return r.json();}).then(function(j){
    if (j.error) { alert(j.error); return; }
    loadPatrol();
  });
}
function patrolSign(id, abn){
  var c = prompt(abn > 0 ? ('本次有 ' + abn + ' 项异常，写明处置结论（必填）：') : '处置结论（各项正常可留空）：', '');
  if (c === null) return;
  var fd = new FormData(); fd.append('act','sec_patrol_sign'); fd.append('id', id); fd.append('conclusion', c);
  fetch('api.php', { method:'POST', body: fd }).then(function(r){return r.json();}).then(function(j){
    if (j.error) { alert(j.error); return; }
    loadPatrol();
  });
}
function renderPatrol(j){
  var box = $('patrol'), sign = $('patrolSign'), sum = $('patrolSum');
  if (!box) return;
  if (j.error) { box.innerHTML = '<div class="empty">'+esc(j.error)+'</div>'; return; }
  var rows = j.rows || [], gaps = j.gaps || {};
  var unsign = rows.filter(function(r){ return !r.signed; }).length;
  sum.innerHTML = rows.length + ' 条记录' + (unsign ? ' · <span style="color:#b45309">未签收 ' + unsign + '</span>' : '')
    + (gaps.missing_cnt ? ' · 近 7 天缺 ' + gaps.missing_cnt + ' 天' : '');
  var h = '<table class="t mtcard"><thead><tr><th style="width:96px">日期</th><th style="width:56px">类型</th><th style="width:70px">异常</th>'
    + '<th>处置结论</th><th style="width:110px">签收</th><th style="width:70px">操作</th></tr></thead><tbody>';
  rows.forEach(function(r){
    var abn = r.abnormal_cnt > 0 ? '<span class="tag y">'+r.abnormal_cnt+' 项</span>' : '<span class="tag g">无</span>';
    var sg = r.signed ? '<span class="mono">'+esc(r.signed_username||'')+'</span><br><span style="color:#999;font-size:11px">'+esc(r.signed_at||'')+'</span>'
      : '<span class="tag y">未签收</span>';
    h += '<tr><td class="mono">'+esc(r.patrol_date)+'</td><td>'+(r.kind==='weekly'?'每周':'每日')+'</td><td>'+abn+'</td>'
      + '<td style="font-size:12px">'+esc(r.conclusion||'—')+'</td><td>'+sg+'</td>'
      + '<td>'+(S.canEdit ? '<button class="btn gray" style="font-size:11px;padding:2px 8px" onclick="patrolSign('+r.id+','+r.abnormal_cnt+')">'+(r.signed?'改结论':'签收')+'</button>' : '—')+'</td></tr>';
  });
  h += '</tbody></table>';
  if (!rows.length) h = '<div class="empty">还没有巡检记录（cron 每日 06:00 自动采集；也可以点「立即巡检」）</div>';
  box.innerHTML = h;
  /* 签收区：把最新一条未签收的记录展开，让人看到"当时到底哪几项异常"——只给一个结论框，
     等于让人凭记忆写处置。 */
  var cur = rows.filter(function(r){ return !r.signed; })[0] || rows[0];
  if (!cur) { sign.innerHTML = ''; return; }
  var items = [];
  try { items = (JSON.parse(cur.items_json || '{}').items) || []; } catch(e) { items = []; }
  var ih = '';
  items.forEach(function(it){
    var cls = it.st==='ok' ? 'ev' : (it.st==='manual' ? 'mono' : 'gap');
    ih += '<div class="'+cls+'">['+(it.st==='ok'?'正常':(it.st==='manual'?'需人判断':(it.st==='warn'?'注意':'异常')))+'] '+esc(it.k)+'：'+esc(it.detail)+'</div>';
  });
  sign.innerHTML = '<div style="font-size:12px;color:#666;margin-bottom:6px">'
    + esc(cur.patrol_date) + ' ' + (cur.kind==='weekly'?'每周':'每日') + '巡检逐项（异常 ' + cur.abnormal_cnt + ' 项）'
    + (cur.signed ? '　已签收：' + esc(cur.signed_username||'') : '　<span style="color:#b45309">未签收</span>')
    + '</div>' + ih
    + (S.canEdit ? '<div style="margin-top:8px"><button class="btn primary" style="font-size:11.5px" onclick="patrolSign('+cur.id+','+cur.abnormal_cnt+')">'+(cur.signed?'修改处置结论':'签收本次巡检')+'</button></div>' : '');
}

function renderOffsite(o){
  var box = $('offsite');
  if (!box) return;
  if (!o) { box.innerHTML = '<div class="empty">加载中…</div>'; return; }
  if (!o.configured) {
    box.innerHTML = '<div class="hint">异地副本：<span class="tag y">未拉取过</span> ' + esc(o.msg||'')
      + '　（本机执行 <span class="mono">scripts/backup_pull.sh</span>，cron 每天一次）</div>';
    return;
  }
  var r = o.receipt || {};
  var tag = o.stale ? '<span class="tag r">过期</span>'
    : (o.same_as_latest === false ? '<span class="tag y">不是当前这份</span>' : '<span class="tag g">在位</span>');
  var same = o.same_as_latest === true ? '<span class="tag g">与当前备份一致</span>'
    : (o.same_as_latest === false ? '<span class="tag y">与当前备份不一致</span>' : '<span class="tag d">无法比对</span>');
  box.innerHTML = '<div class="hint">异地副本 ' + tag + ' ' + same
    + '　最近拉取 <span class="mono">' + esc(r.ts||'—') + '</span>'
    + '（' + esc(o.age_h===null?'—':o.age_h) + ' 小时前）'
    + '　文件 <span class="mono">' + esc(r.file||'—') + '</span>'
    + '　大小 ' + (r.size ? (r.size/1048576).toFixed(2)+' MB' : '—')
    + '　来自 <span class="mono">' + esc(r.host||'—') + '</span>'
    + '<br>' + esc(o.msg||'')
    + '<br>链锚比对：' + (o.anchor_ok === true ? '<span class="tag g">一致</span>'
        : (o.anchor_ok === false ? '<span class="tag r">不一致</span>' : '<span class="tag d">无法比对</span>'))
    + ' ' + esc(o.anchor_msg||'')
    + '<br>异地参照覆盖度：' + (o.cover_warn ? '<span class="tag y">有缺口</span>' : '<span class="tag d">—</span>')
    + ' ' + esc(o.cover_msg||'（未统计）')
    + '<br>副本加密：' + (o.encrypted
        ? '<span class="tag g">已加密</span> <span class="mono">' + esc(o.cipher||'—') + '</span>'
        : '<span class="tag y">明文</span>（本机跑 scripts/backup_pull.sh --encrypt-existing 补加密）')
    + '</div>';
}

function drill(){
  if (!confirm('用最近一份备份做恢复演练？能建库时建独立库原样导入（不碰生产库），无权限才回落「表名加 drill_ 前缀导回本库」；跑完自动清场。')) return;
  var fd = new FormData(); fd.append('act','sec_restore_drill');
  $('drillOut').innerHTML = '<div class="empty">演练中…</div>';
  fetch('api.php', { method:'POST', body: fd }).then(function(r){return r.json();}).then(function(j){
    var h = '<div style="padding:8px 14px;line-height:1.7">';
    if (j.error) h += '<div class="gap">'+esc(j.error)+'</div>';
    (j.lines || []).forEach(function(l){
      var cls = /^FAIL/.test(l) ? 'gap' : (/^PASS|^OK/.test(l) ? 'ev' : 'mono');
      h += '<div class="'+cls+'">'+esc(l)+'</div>';
    });
    h += '</div>';
    $('drillOut').innerHTML = h;
    loadAll();
  });
}

function backupNow(){
  if (!confirm('立即执行一次数据库备份？约需数秒。')) return;
  var fd = new FormData(); fd.append('act','sec_backup_now');
  fetch('api.php', { method:'POST', body: fd }).then(function(r){return r.json();}).then(function(j){
    if (j.error) return alert('备份失败：' + j.error);
    alert('备份完成：' + (j.latest ? j.latest.name : ''));
    loadAll();
  });
}

loadAll();
</script>
</body>
</html>
