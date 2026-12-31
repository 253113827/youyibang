<?php
/* 有医帮 - 门诊接诊工作台（1:1 还原 ABC诊所管家 UI）
 * 布局：深蓝导航栏 | 左栏患者队列 | 中栏病历处方（黄色编辑区） | 右栏智能诊断
 * v3：按截图还原 UI，功能逻辑（JS/API/ID）不变 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/perm.php';
require_once __DIR__ . '/lib/labels.php';
need_login();
/* 页面层守卫：导航隐藏不等于访问控制，直接输 URL 也要拦。接诊台需要病历编辑或叫号管理能力 */
if (!(can('opd_edit') || can('queue_manage'))) { header('Location: index.php'); exit; }
$uid = (int)($_SESSION['uid'] ?? 1);
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>有医帮 - 接诊工作台</title>
<link rel="stylesheet" href="assets/style.css?v=2">
<link rel="preload" href="assets/speech.js?v=3" as="script">
<link rel="preload" href="assets/recorder.js?v=14" as="script">
<script>var YYB_ASR = <?= empty($ASR_ENDPOINTS) ? 'false' : 'true' ?>;</script>
<script defer src="assets/speech.js?v=3"></script>
<script defer src="assets/recorder.js?v=14"></script>
<style>
:root {
  --nav-blue: #33538f; --primary: #2b7de1; --green: #00b578; --warn: #d48806;
  --danger: #c0392b; --edit-bg: #fffbe6; --edit-border: #f0e1a8; --line: #e8e8e8;
}
* { box-sizing: border-box; }
body { margin:0; font:13px/1.6 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif; background:#eef1f6; color:#333; }
button { font-family: inherit; }
textarea { resize: vertical; }

/* ===== 顶部导航栏（深蓝） ===== */

/* ===== 次级工具条 ===== */
.subbar { display:flex; align-items:center; gap:8px; background:#fff; padding:8px 14px; border-bottom:1px solid var(--line); position:sticky; top:var(--navh,46px); z-index:40; }
.subbar .search { display:flex; align-items:center; gap:0; }
.subbar .search input { width:220px; padding:6px 10px; border:1px solid #d9d9d9; border-radius:4px 0 0 4px; font:inherit; outline:none; }
.subbar .search input:focus { border-color:var(--primary); }
.btn-jz { background:var(--green); color:#fff; border:0; border-radius:0 4px 4px 0; padding:7px 12px; cursor:pointer; font-size:13px; white-space:nowrap; }
.subbar .crumb { margin-left:10px; font-size:13px; }
.subbar .crumb b { color:#333; font-size:14px; }
.subbar .crumb em { font-style:normal; color:#999; font-size:12px; }
.subbar .rtabs { margin-left:auto; display:flex; align-items:center; gap:2px; }
.subbar .rtabs span { font-size:12px; color:#666; padding:4px 10px; cursor:pointer; border-radius:4px; position:relative; }
.subbar .rtabs span.on { color:var(--primary); font-weight:600; }
.subbar .rtabs span sup { color:#ff4d4f; font-size:10px; }
.subbar .actions { display:flex; gap:6px; margin-left:14px; flex-wrap:wrap; }
/* 按钮多了以后默认会被挤扁（文字折成两行），故禁止折行、允许换到第二行 */
.subbar .actions .btn { white-space:nowrap; flex:none; }

/* ===== 按钮 ===== */
.btn { border:1px solid transparent; border-radius:4px; padding:6px 14px; cursor:pointer; font-size:13px; background:#fff; color:#333; }
.btn.primary { background:var(--primary); color:#fff; }
.btn.primary:hover { background:#1f6bd0; }
.btn.outline-blue { border-color:var(--primary); color:var(--primary); background:#fff; }
.btn.outline { border-color:#d9d9d9; color:#333; background:#fff; }
.btn.green { background:var(--green); color:#fff; }
.btn.gray { background:#f5f5f5; color:#666; border-color:#d9d9d9; }
.btn.red { background:var(--danger); color:#fff; }
.btn.sm { padding:3px 10px; font-size:12px; }
.btn.ghost { background:#fff; color:var(--primary); border:1px solid var(--primary); }

/* ===== 三栏工作区 ===== */
.workspace { display:grid; grid-template-columns: 250px 1fr 310px; gap:0; height:calc(100vh - 88px); }
.col { overflow-y:auto; background:#fff; }
.col.left { border-right:1px solid var(--line); padding:10px 0; }
.col.mid { padding:0 14px 30px; }
.col.right { border-left:1px solid var(--line); padding:10px; }

/* ===== 左栏：患者队列 ===== */
.qhead { display:flex; align-items:center; padding:2px 12px 8px; }
.qhead b { color:var(--primary); font-size:14px; }
.qhead .qtoday { margin-left:12px; color:#999; font-size:12px; }
.qsearch-row { display:flex; gap:6px; padding:0 12px 10px; }
.qsearch-row input { flex:1; min-width:0; padding:6px 9px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; outline:none; }
.qsearch-row input:focus { border-color:var(--primary); }
/* 患者库搜索下拉：命中患者库（不限今日），点选可看历史就诊 */
.qsearch-wrap { position:relative; flex:1; min-width:0; }
.qsearch-wrap input { width:100%; box-sizing:border-box; }
.ptdrop { position:absolute; top:100%; left:0; right:0; margin-top:4px; background:#fff; border:1px solid #e3e8ee; border-radius:6px; box-shadow:0 8px 20px rgba(0,0,0,.14); max-height:320px; overflow:auto; z-index:30; }
.ptdrop .row { padding:7px 10px; cursor:pointer; border-bottom:1px solid #f3f5f7; }
.ptdrop .row:last-child { border-bottom:none; }
.ptdrop .row.on, .ptdrop .row:hover { background:#eef6f1; }
.ptdrop .nm { font-size:13px; font-weight:600; color:#1f2d3d; }
.ptdrop .mt { font-size:11px; color:#7a8590; margin-top:2px; }
.ptdrop .none { padding:10px; font-size:12px; color:#99a1ad; }
.ptinfo { display:flex; flex-wrap:wrap; gap:6px 14px; font-size:13px; color:#1f2d3d; padding:8px 10px; background:#f6f8fa; border-radius:6px; }
.ptalg { margin-top:8px; font-size:12px; color:#b45309; background:#fff7ed; border:1px solid #fed7aa; border-radius:6px; padding:6px 10px; }
.qsec { padding:6px 12px 2px; font-size:12px; color:#999; }
.qitem { display:flex; align-items:center; gap:8px; padding:9px 12px; cursor:pointer; border-left:2px solid transparent; }
.qitem:hover { background:#f7f9fc; }
.qitem.sel { background:#e8f1fd; border-left-color:var(--primary); }
.avic { width:26px; height:26px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-size:12px; color:#fff; flex:none; }
.avic.m { background:#4a90d9; } .avic.f { background:#f0728f; }
.qmain { flex:1; min-width:0; display:flex; flex-direction:column; }
.qmain b { font-size:13px; font-weight:600; }
.qmain .qdoc { font-size:11px; color:#00b578; }
.qright { display:flex; flex-direction:column; align-items:flex-end; gap:2px; }
.qright .qtime { font-size:11px; color:#999; }
.st { font-size:12px; }
.st.waiting, .st.in_visit { color:var(--primary); }
.st.done { color:#bbb; }
.histitem { padding:8px 14px; font-size:12px; border-bottom:1px solid #f5f5f5; }
.histitem b { color:#333; }
/* 小工具 */
/* 三个入口吸底常驻可见（DOM 仍在左栏末尾，不改变位置）；底部余量避免滚动时遮住最后几条历史记录 */
.tools { border-top:1px solid var(--line); margin-top:10px; padding:8px 0 8px; position:sticky; bottom:0; background:#fff; z-index:5; box-shadow:0 -1px 6px rgba(0,0,0,.07); }
.tools .tt { padding:6px 14px; font-size:13px; color:#333; cursor:pointer; display:flex; align-items:center; gap:8px; }
.tools .tt:hover { background:#f7f9fc; }
.tools .tt .sub { margin-left:auto; font-size:11px; color:#bbb; }
.tools .ticon { width:22px; height:22px; border-radius:5px; display:inline-flex; align-items:center; justify-content:center; font-size:12px; color:#fff; }
.ticon.b1 { background:#4a90d9; } .ticon.b2 { background:#00b578; } .ticon.b3 { background:#f5a623; }

/* ===== 中栏：患者条 ===== */
.ptbar { display:flex; align-items:center; gap:10px; padding:12px 4px; flex-wrap:wrap; border-bottom:1px solid var(--line); }
.ptbar .gavic { width:30px; height:30px; border-radius:50%; background:#f0728f; color:#fff; display:inline-flex; align-items:center; justify-content:center; font-size:14px; flex:none; }
.ptbar b { font-size:16px; }
.ptbar .meta { color:#666; font-size:13px; }
.ptbar .doc-chip { color:#00b578; font-size:12px; background:#e8faf1; border-radius:3px; padding:2px 8px; }
.ptbar .fee { color:#333; font-size:13px; }
.ptbar .fee b { color:var(--danger); font-size:14px; }
.ptbar .paytype { color:#999; font-size:12px; }
.ptbar .actions { margin-left:auto; display:flex; gap:6px; }

/* ===== 语音问诊条 ===== */
.voicebar { display:flex; gap:10px; align-items:flex-start; background:#f7fafd; border:1px solid #dbe7f5; border-radius:6px; padding:8px; margin:10px 0; }
.vb-left { flex:none; }
.vb-right { flex:1; min-width:0; }

/* ===== 病历表单：标签左 + 黄色编辑区右 ===== */
.frow2 { display:grid; grid-template-columns: 100px 1fr; border-bottom:1px solid #f5eed3; }
.frow2 > .flabel { padding:9px 6px 9px 2px; color:#99a1ad; font-size:12px; text-align:left; line-height:1.4; }
.frow2 > .flabel small { font-size:10px; }
.frow2 > .fval { background:var(--edit-bg); padding:6px 8px; position:relative; }
.frow2 > .fval:focus-within { background:#fff8d9; }
.frow2 .mic-btn { position:absolute; right:8px; top:50%; transform:translateY(-50%); margin:0; }
.frow2 textarea, .frow2 input[type=text], .frow2 input:not([type]) { width:100%; border:0; background:transparent; font:inherit; color:#333; outline:none; padding:2px 0; }
.frow2 .pe3 { display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:2px 0; }
.frow2 .pe3 input { width:64px; border:1px solid #e8d99a; background:#fff; border-radius:3px; padding:2px 6px; font:inherit; text-align:center; }
.frow2 .pe3 span { color:#8a6d1a; font-size:12px; }
.frow2 .auxline { display:flex; align-items:center; gap:8px; padding:2px 0; font-size:13px; }
.frow2 .auxline .times { width:56px; text-align:center; border:1px solid #e8d99a; background:#fff; border-radius:3px; padding:2px 4px; font:inherit; }
.frow2 .auxline .price { color:var(--danger); }
.frow2 .auxline .del { color:#bbb; cursor:pointer; font-size:12px; border:0; background:none; padding:0 4px; }
.frow2 .auxline .del:hover { color:var(--danger); }
.frow2 input.dd-input { border:0; background:transparent; font:inherit; outline:none; color:#bbb; }
.frow2 input.dd-input:focus { color:#333; }
/* 中医四诊面板 */
details.tcm { border:1px solid #d9e5dd; border-radius:6px; margin:10px 0; background:#fbfdfc; }
details.tcm summary { cursor:pointer; font-weight:600; font-size:13px; padding:8px 10px; color:var(--nav-blue); }
details.tcm .body { padding:4px 10px 10px; }
.tcmgrp { margin-bottom:8px; }
.tcmgrp > b { font-size:12px; color:#555; display:inline-block; min-width:64px; }
.tcmrow { display:flex; align-items:center; gap:4px; flex-wrap:wrap; margin:3px 0 3px 8px; }
.tcmrow .rl { font-size:11px; color:#888; min-width:56px; }
.chip { display:inline-block; font-size:12px; padding:2px 10px; border-radius:3px; border:1px solid #d3dce6; background:#fff; cursor:pointer; margin:1px 2px; user-select:none; color:#555; }
.chip.on { background:var(--primary); border-color:var(--primary); color:#fff; }
.chip.sym { border-color:#bcd9c8; background:#eefaf4; color:var(--green); cursor:pointer; }

/* ===== 牙科牙位图（FDI） ===== */
.drow { display:flex; align-items:flex-start; gap:4px; margin:6px 0; }
.drowlab { font-size:11px; color:#99a1ad; width:28px; flex:none; padding-top:8px; }
.dquad { flex:1; min-width:0; }
.teeth { display:grid; grid-template-columns:repeat(8,1fr); gap:3px; }
.teeth.p5 { grid-template-columns:repeat(5,1fr); }
.dset { display:flex; gap:6px; align-items:center; margin-bottom:8px; flex-wrap:wrap; }
.dset button { border:1px solid #d3dce6; background:#fff; color:#555; border-radius:4px; padding:4px 10px; font-size:12px; cursor:pointer; }
.dset button.on { background:var(--primary); border-color:var(--primary); color:#fff; }
.dset .hint { font-size:11px; }
.tooth { display:flex; flex-direction:column; align-items:center; justify-content:center; height:30px; font-size:10px; line-height:1.1;
  border:1px solid #d3dce6; border-radius:3px; background:#fff; color:#555; cursor:pointer; user-select:none; }
.tooth::after { content:""; font-size:9px; line-height:1; margin-top:1px; }
.tooth:hover { border-color:var(--primary); }
.tooth.sel { outline:2px solid var(--primary); outline-offset:1px; }
.tooth[data-st] { color:#fff; border-color:transparent; }
.tooth[data-st="caries"] { background:#e5484d; } .tooth[data-st="caries"]::after { content:"龋"; }
.tooth[data-st="missing"] { background:#99a1ad; } .tooth[data-st="missing"]::after { content:"缺"; }
.tooth[data-st="filled"] { background:#2563eb; } .tooth[data-st="filled"]::after { content:"充"; }
.tooth[data-st="crown"] { background:#7c3aed; } .tooth[data-st="crown"]::after { content:"冠"; }
.tooth[data-st="rct"] { background:#d48806; } .tooth[data-st="rct"]::after { content:"根"; }
.tooth[data-st="extracted"] { background:#66707a; } .tooth[data-st="extracted"]::after { content:"拔"; }
.tooth[data-st="mobile"] { background:#eab308; } .tooth[data-st="mobile"]::after { content:"松"; }
.tooth[data-st="impacted"] { background:#92400e; } .tooth[data-st="impacted"]::after { content:"阻"; }
.dsep { width:7px; flex:none; align-self:stretch; background:linear-gradient(#d3dce6,#d3dce6) center/1px 100% no-repeat; }
.dqlab { display:block; text-align:center; font-size:10px; color:#bbb; margin-top:2px; }
.dtools { margin-top:10px; padding:8px; background:#f8fafb; border:1px solid #e8eef3; border-radius:4px; font-size:12px; color:#66707a; }
.dtools .dtbtn { display:inline-block; padding:3px 9px; border-radius:3px; border:1px solid #d3dce6; background:#fff; cursor:pointer; margin:2px; font-size:12px; color:#555; }
.dtools .dtbtn:hover { border-color:var(--primary); color:var(--primary); }
.dtools .dtbtn.on { background:var(--primary); border-color:var(--primary); color:#fff; }
.dlegend { font-size:11px; color:#99a1ad; margin-top:6px; }
.dlegend i { font-style:normal; padding:1px 5px; border-radius:2px; color:#fff; margin:0 2px 0 8px; }

/* ===== 处方区 ===== */
.rx-actions { display:flex; gap:8px; align-items:center; margin:12px 0 8px; flex-wrap:wrap; }
.rx-actions .addsheet { background:#fff; border:1px solid #d9d9d9; border-radius:4px; padding:5px 12px; font-size:13px; cursor:pointer; color:#333; }
.rx-actions .addsheet:hover { border-color:var(--primary); color:var(--primary); }
.rx-actions .right { margin-left:auto; display:flex; gap:8px; }
.rx-actions .tplbtn { background:none; border:0; color:#555; font-size:13px; cursor:pointer; }
.rx-actions .tplbtn:hover { color:var(--primary); }
/* 模板选择弹窗内的行 */
.tplrow { position:relative; padding:9px 34px 9px 12px; border-bottom:1px solid #f2f2f2; cursor:pointer; }
.tplrow:hover { background:#f6faff; }
.tplrow .tr-main b { font-size:13px; color:#222; }
.tplrow .tr-cat { font-size:10px; background:#eaf2fd; color:#2b6cb0; border-radius:3px; padding:1px 6px; margin-left:6px; }
.tplrow .tr-meta { display:block; font-size:11px; color:#999; margin-top:2px; }
.tplrow .tr-sub { font-size:11px; color:#777; margin-top:2px; }
.tplrow .tr-del { position:absolute; right:8px; top:9px; border:0; background:none; color:#c3c9d2; cursor:pointer; font-size:13px; }
.tplrow .tr-del:hover { color:var(--danger); }
.rxsheet { margin-bottom:10px; }
.rxsheet .hd { display:flex; align-items:center; gap:10px; padding:6px 0; }
.rxsheet .hd .rxtag { font-weight:600; font-size:13px; }
.rxsheet .hd .free { font-size:11px; color:#999; }
.rxsheet .hd .addrow { margin-left:8px; }
.rxsub { margin-left:auto; font-size:12px; color:var(--danger); font-weight:600; }
table.rx { width:100%; border-collapse:collapse; font-size:12px; }
table.rx th { border:0; border-bottom:1px solid var(--line); padding:6px 5px; color:#99a1ad; font-weight:400; text-align:left; white-space:nowrap; }
table.rx td { border-bottom:1px solid #f5f5f5; padding:4px 5px; vertical-align:middle; }
table.rx tr.hl td { background:#e8f1fd; }
table.rx input, table.rx select { border:0; background:transparent; font:inherit; width:100%; min-width:0; outline:none; }
table.rx input:focus, table.rx select:focus { background:#fff8d9; }
table.rx .drugname { color:var(--primary); }
table.rx .amount { color:#333; white-space:nowrap; }
table.rx .rowdel { color:#bbb; cursor:pointer; font-size:14px; border:0; background:none; }
table.rx .rowdel:hover { color:var(--danger); }
/* 库存预警：药名旁徽标 + 处方区聚合告警条 */
.stk { font-size:10px; border-radius:3px; padding:1px 5px; margin-left:5px; white-space:nowrap; }
.stk.out { background:#fde8e8; color:#c0392b; }
.stk.low { background:#fff4e0; color:#ad6800; }
.stk.near { background:#eef4ff; color:#2b6cb0; }
.stk.none { background:#f2f4f7; color:#7a8290; }
#rxStockWarn { margin:8px 0 10px; padding:9px 12px; border-radius:5px; font-size:12px; line-height:1.7;
  background:#fffbe6; border:1px solid #ffe58f; color:#ad6800; }
#rxStockWarn b { color:#c0392b; }
#rxStockWarn .ok { color:#00875a; }
/* 处方审核规则提示条：拦截项红、提示项黄 */
#rxRuleWarn { margin:8px 0 10px; padding:9px 12px; border-radius:5px; font-size:12px; line-height:1.75; }
#rxRuleWarn.blk { background:#fdeeee; border:1px solid #f5b7b1; color:#a93226; }
#rxRuleWarn.wrn { background:#fffbe6; border:1px solid #ffe58f; color:#ad6800; }
#rxRuleWarn b { font-weight:700; }
#rxRuleWarn .rt { display:block; margin-top:3px; }
#rxRuleWarn .rt em { font-style:normal; font-weight:700; }
.step { display:inline-flex; align-items:center; gap:1px; }
.step button { border:1px solid #d9d9d9; background:#fff; width:20px; height:22px; line-height:1; cursor:pointer; font-size:12px; border-radius:3px 0 0 3px; padding:0; color:#666; }
.step button + input, .step button + button { border-left:0; border-radius:0; }
.step button:last-child { border-radius:0 3px 3px 0; }
.step input { width:44px; text-align:center; border-top:1px solid #d9d9d9; border-bottom:1px solid #d9d9d9; height:22px; }
.rxtotal-row { display:flex; justify-content:flex-end; padding:4px 8px; font-size:13px; color:#333; }
.rxtotal-row b { color:var(--danger); font-size:15px; }
.dd { position:relative; }
.dd-list { position:absolute; z-index:30; background:#fff; border:1px solid #ddd; border-radius:6px; max-height:220px; overflow:auto; width:100%; box-shadow:0 4px 12px rgba(0,0,0,.12); }
.dd-list div { padding:6px 10px; cursor:pointer; font-size:12px; }
.dd-list div:hover { background:#e8f1fd; }
.mic-btn { background:#eef4fd; border:1px solid #c4d8f2; border-radius:4px; margin-left:4px; padding:4px 7px; cursor:pointer; font-size:13px; line-height:1; }
.mic-btn.rec { background:var(--danger); color:#fff; animation:pulse 1.2s infinite; }
@keyframes pulse { 50% { opacity:.55; } }
.hint { font-size:11px; color:#999; }

/* ===== 右栏：智能诊断（截图1样式） ===== */
.tabs.rtop { display:flex; gap:18px; border-bottom:1px solid var(--line); padding:2px 4px; margin-bottom:6px; }
.tabs.rtop button { border:0; background:none; font-size:14px; color:#666; cursor:pointer; padding:6px 2px; position:relative; }
.tabs.rtop button.on { color:#333; font-weight:700; }
.tabs.rtop button.on::after { content:''; position:absolute; left:0; right:0; bottom:-1px; height:2px; background:var(--primary); }
.aibox { border-bottom:1px solid #f0f0f0; padding:10px 4px; }
.dxname { font-weight:700; font-size:14px; color:#333; margin-bottom:4px; display:flex; align-items:center; gap:6px; }
.dxname .conf { font-size:10px; color:#fff; border-radius:3px; padding:1px 6px; font-weight:400; }
.airow { font-size:12px; margin:4px 0; display:flex; align-items:flex-start; gap:6px; flex-wrap:wrap; }
.airow > b { color:#99a1ad; font-weight:400; flex:none; line-height:22px; }
.pill { display:inline-block; background:#f2f4f7; color:#555; border-radius:3px; padding:2px 8px; font-size:12px; margin:1px 2px 1px 0; }
.chip.sym { margin:1px 2px 1px 0; }
.pill.blue { background:#e8f1fd; color:var(--primary); }
.ai-note { font-size:11px; color:#bbb; padding:8px 4px; }
.pill.redf { background:#fff1f0; color:var(--danger); }

/* ===== 弹窗 ===== */
.modal { position:fixed; inset:0; background:rgba(0,0,0,.4); display:none; align-items:center; justify-content:center; z-index:100; }
.modal.show { display:flex; }
.modal .box { background:#fff; border-radius:10px; padding:18px; width:380px; max-width:92vw; max-height:88vh; overflow:auto; }
.modal h3 { margin-top:0; font-size:15px; }
.modal label.fl { display:block; margin-bottom:10px; font-size:13px; color:#555; }
.modal label.fl input, .modal label.fl select, .modal label.fl textarea { width:100%; box-sizing:border-box; margin-top:3px; padding:6px 8px; border:1px solid #d9d9d9; border-radius:4px; font:inherit; }
/* 说明书速查：禁忌/相互作用单独标红，扫一眼就知道能不能开 */
.kbmeta { font-size:12px; color:#66707a; margin-bottom:8px; }
.kbmeta a { color:#4a90d9; text-decoration:none; margin:0 2px; }
.kbf { border-bottom:1px solid #f0f2f5; padding:7px 0; }
.kbf b { display:block; font-size:12px; color:#1f6f43; margin-bottom:2px; }
.kbf p { margin:0; font-size:13px; color:#333; line-height:1.75; white-space:pre-wrap; }
.kbf.warn { background:#fff8f8; padding:7px 8px; border-radius:5px; border-bottom:0; margin-bottom:4px; }
.kbf.warn b { color:#c0392b; }

/* ===== 叫号 / 工作汇总 / 预约看板 面板（保持蓝色系视觉） ===== */
.pnl .sec { font-size:12px; color:#66707a; font-weight:700; margin:12px 0 5px; }
.pnl .sec:first-child { margin-top:0; }
.pnl .empty { font-size:12px; color:#99a1ad; padding:8px 0; line-height:1.7; }
.pnl .nowbar { background:#4a90d9; color:#fff; border-radius:6px; padding:10px 12px; display:flex; align-items:center; gap:12px; }
.pnl .nowbar .no { font-size:24px; font-weight:700; line-height:1.1; }
.pnl .nowbar .meta { font-size:12px; opacity:.92; }
.pnl .nowbar.idle { background:#f2f4f7; color:#66707a; }
.pnl table { width:100%; border-collapse:collapse; }
.pnl th, .pnl td { padding:6px 8px; border-bottom:1px solid #f0f2f5; font-size:13px; text-align:left; }
.pnl th { background:#fafbfc; color:#66707a; font-weight:600; font-size:12px; }
/* 叫号台表格：号位/姓名/状态/操作各自不换行，操作分两行放，避免列被挤成竖排单字 */
.pnl .qc td { white-space:nowrap; vertical-align:middle; }
.pnl .qc .sub2 { font-size:11px; color:#99a1ad; margin-top:2px; }
.pnl .qc .ops { white-space:normal; }
.pnl .qc .opline { display:block; line-height:1.9; }
.pnl .qc .btn.sm { padding:2px 7px; font-size:11px; }
.pnl td .no { font-weight:700; color:#4a90d9; }
.pnl .ast { font-size:12px; padding:1px 7px; border-radius:4px; background:#f0f1f2; color:#99a1ad; }
.pnl .ast.pending { background:#fff3e0; color:#ef6c00; }
.pnl .ast.called { background:#ffebee; color:#e53935; font-weight:700; }
.pnl .ast.in_visit { background:#e3f2fd; color:#1565c0; }
.pnl .ast.done { background:#e8f5e9; color:#00b578; }
.pnl .ast.noshow { background:#f5f5f5; color:#8a8f99; text-decoration:line-through; }
.pnl .ops { white-space:nowrap; }
.pnl .ops .btn { margin-right:4px; }
/* 叫号台：调序、超时提示、播报开关 */
.pnl .ops .ord { padding:2px 5px; font-size:11px; line-height:1; border-radius:3px; border:1px solid #d9d9d9; background:#fff; color:#66707a; cursor:pointer; margin-right:2px; }
.pnl .ops .ord:hover { border-color:#4a90d9; color:#4a90d9; }
.pnl .ops .ord:disabled { opacity:.35; cursor:default; }
.pnl .tm { font-size:11px; margin-left:4px; padding:1px 5px; border-radius:3px; background:#f2f4f7; color:#66707a; }
.pnl .tm.warn { background:#fff3e0; color:#ef6c00; font-weight:700; }
.pnl .tm.out { background:#ffebee; color:#e53935; font-weight:700; }
.pnl .spk { display:inline-flex; align-items:center; gap:4px; font-size:12px; color:#66707a; cursor:pointer; user-select:none; }
.pnl .spk input { margin:0; }
.pnl .reqt { font-size:11px; color:#99a1ad; margin-left:4px; }
.pnl .btn[disabled] { opacity:.45; cursor:not-allowed; }
.pnl .kpi2 { display:grid; grid-template-columns:repeat(4,1fr); gap:8px; }
.pnl .kpi2 div { background:#f7f9fc; border:1px solid #e8f1fd; border-radius:6px; padding:8px 10px; }
.pnl .kpi2 b { display:block; font-size:17px; color:#1f2d3d; line-height:1.3; }
.pnl .kpi2 span { font-size:11px; color:#8a929b; }
.pnl .trend { display:flex; gap:6px; align-items:flex-end; height:112px; margin:6px 0 2px; }
.pnl .trend .col { flex:1; text-align:center; font-size:10px; color:#8a929b; display:flex; flex-direction:column; justify-content:flex-end; height:100%; }
.pnl .trend .bar { background:#4a90d9; border-radius:2px 2px 0 0; min-height:2px; }
.pnl .trend .vl { font-size:10px; color:#4a90d9; font-weight:700; }
.pnl .row2 { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
.pnl .dist { display:flex; align-items:center; gap:6px; font-size:12px; margin:4px 0; }
.pnl .dist .lbl { width:88px; flex:none; color:#66707a; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.pnl .dist .track { flex:1 1 auto; height:12px; background:#f1f3f5; border-radius:2px; overflow:hidden; }
.pnl .dist .bar { display:block; height:12px; background:#4a90d9; }
.pnl .dist .val { flex:none; color:#1f2d3d; }
.pnl .foot { display:flex; gap:8px; align-items:center; margin-top:12px; }
.pnl .foot .btn { margin-left:auto; }
.pnl a.lnk { color:#4a90d9; text-decoration:none; font-size:13px; }

/* ===== 移动端 ===== */
.mview { display:none; gap:6px; margin:6px; position:sticky; top:var(--navh,46px); z-index:45; }
.mview button { flex:1; padding:9px 0; font-size:14px; }
@media (max-width: 900px) {
  /* 装饰性无功能元素隐藏 */
  .desk-only { display:none !important; }
  /* 视图切换：单栏 + 底部式切换按钮 */
  .workspace { display:block; height:auto; padding-bottom:70px; }
  .col.left, .col.right { display:none; border:0; }
  body[data-view="queue"] .col.left { display:block; }
  body[data-view="dx"] .col.right { display:block; }
  /* 单栏语义要互斥：切到队列/AI·历史时中间接诊栏必须让位。
   * 原先 mid 一直 display:block，切到「AI/历史」后右栏被整页接诊表单顶到最底部，
   * 患者历史在手机上等于够不着——这不是样式问题，是功能不可达。 */
  body[data-view="queue"] .col.mid { display:none; }
  body[data-view="dx"] .col.mid { display:none; }
  /* 视图切换条不再写死 top:44px：窄屏导航已改换行铺开、高度不固定，
   * 写死会让切换条压在导航上（顶部入口点不到）。改为随内容流排布。 */
  .mview { display:flex; position:static; }
  /* 导航栏精简 */
  .subbar { position:static; flex-wrap:wrap; padding:6px 8px; }
  .subbar .search { flex:1; min-width:150px; }
  .subbar .search input { width:100%; }
  .subbar .actions { margin-left:0; flex-wrap:wrap; }
  /* 列间距紧凑 */
  .col.mid { padding:0 8px 30px; }
  .col.left { padding:6px 0; }
  .col.right { padding:8px; }
  /* 患者条 */
  .ptbar .actions { margin-left:0; width:100%; }
  .ptbar .actions .btn { flex:1; }
  /* 语音条纵向堆叠 */
  .voicebar { flex-direction:column; }
  .vb-left { display:flex; justify-content:center; width:100%; }
  /* 处方表横向滚动，不挤爆 */
  .rxsheet { overflow-x:auto; -webkit-overflow-scrolling:touch; }
  table.rx { min-width:640px; }
  /* 病历表单标签列收窄 */
  .frow2 { grid-template-columns: 78px 1fr; }
  /* 弹窗全宽 */
  .modal .box { width:94vw; padding:14px; }
  /* AI 卡片行距 */
  .airow { flex-wrap:wrap; }
  /* 顶部 sticky 让位：mview 在 navbar(44px) 之下 */
}
@media (max-width: 480px) {
  body { font-size:14px; } /* 提升 iOS 缩放可读性 */
  .btn { padding:8px 12px; }
  .btn.sm { padding:6px 10px; }
  .frow2 { grid-template-columns: 70px 1fr; }
  .frow2 .mic-btn { position:static; transform:none; margin-top:4px; display:inline-block; }
  .ptbar b { font-size:15px; }
  .subbar .actions .btn { padding:7px 8px; }
}
</style>
<link rel="stylesheet" href="assets/mobile.css?v=2">
</head>
<body data-view="mid">
<?php $NAV_CURRENT='reception.php'; include __DIR__.'/nav.php'; ?>

<div class="mview">
  <button class="btn gray sm" onclick="document.body.dataset.view='queue'">队列</button>
  <button class="btn primary sm" onclick="document.body.dataset.view='mid'">接诊</button>
  <button class="btn gray sm" onclick="document.body.dataset.view='dx'">AI/历史</button>
</div>

<div class="subbar">
  <div class="search"><input id="qsearch" placeholder="姓名/手机/项目/单号" oninput="renderQueue()"></div>
  <button class="btn green" style="border-radius:4px" onclick="openNewPt()">＋接诊</button>
  <span class="crumb desk-only"><b>门诊</b>　<em>第1次就诊【预约：转诊自康乐诊所】</em></span>
  <div class="rtabs desk-only">
    <span style="cursor:pointer" onclick="openPtChat()">💬 会话</span><span style="cursor:pointer" onclick="openPtVisits()">历史 <sup id="tabHistN">0</sup></span><span style="cursor:pointer" onclick="openPtImages()">影像 <sup id="tabImgN">0</sup></span><span style="cursor:pointer" onclick="openWuyun()">五运六气</span><span class="on" style="cursor:pointer" onclick="const el=document.getElementById('aiResult'); if(el) el.scrollIntoView({behavior:'smooth'})">AI诊断</span>
  </div>
  <div class="actions">
    <button class="btn outline-blue sm" onclick="saveOpd()">费用预览</button>
    <button class="btn primary sm" onclick="saveOpd()">保存</button>
    <button class="btn outline sm" onclick="cancelOpd()">取消</button>
    <button class="btn outline sm" onclick="printOpd()">🖨 打印</button>
    <button class="btn outline sm" onclick="exportOfd()">📄 OFD-H</button>
    <button class="btn outline sm" onclick="verifyOfd()">🔏 校验 OFD</button>
    <input type="file" id="ofdFile" accept=".ofd" style="display:none" onchange="doVerifyOfd(this)">
  </div>
</div>

<div class="workspace">
<!-- 左栏：患者队列 -->
<div class="col left">
  <div class="qhead"><b>门诊</b><span class="qtoday" id="qCount">0</span></div>
  <div class="qsearch-row">
    <div class="qsearch-wrap">
      <input id="qsearch2" placeholder="搜索患者姓名/手机/身份证/拼音简拼…" autocomplete="off"
             oninput="onPtSearch(this.value)" onkeydown="ptDropKey(event)" onfocus="onPtSearch(this.value)">
      <div id="ptDrop" class="ptdrop" hidden></div>
    </div>
    <button class="btn green sm" onclick="openNewPt()">快速接诊</button>
  </div>
  <div class="qsec">今天 · 全部</div>
  <div id="todayList"></div>
  <div class="qsec" style="margin-top:8px" id="apptSec" hidden>今日预约（点击接诊）</div>
  <div id="apptList"></div>
  <div class="qsec" style="margin-top:8px">历史就诊</div>
  <div id="histList"></div>
  <div class="tools desk-only">
    <div class="tt" onclick="openCallPanel()"><span class="ticon b1">📢</span>叫号<span class="sub" id="callSub">加载中… ›</span></div>
    <div class="tt" onclick="openSummaryPanel()"><span class="ticon b2">📊</span>工作汇总<span class="sub" id="sumSub">加载中… ›</span></div>
    <div class="tt" onclick="openApptBoard()"><span class="ticon b3">📅</span>预约看板<span class="sub" id="boardSub">加载中… ›</span></div>
  </div>
</div>

<!-- 中栏：病历+处方 -->
<div class="col mid">
  <div class="ptbar" id="ptbar">未选择患者（点底部「队列」选择患者）</div>
  <div id="recForm" style="display:none">
  <!-- 语音问诊横条 -->
  <div class="voicebar" id="voiceBar">
    <div class="vb-left" id="recMount"></div>
    <div class="vb-right">
      <label class="fl" style="display:block;font-size:12px;color:#99a1ad">转写全文（可编辑后再整理）
        <textarea id="f_transcript" rows="3" placeholder="点击左侧麦克风开始问诊录音，转写自动填入此处" style="width:100%;border:1px solid #dbe7f5;border-radius:4px;padding:5px 8px;font:inherit;margin-top:3px;box-sizing:border-box"></textarea></label>
      <div style="display:flex;gap:8px;align-items:center">
        <button class="btn primary sm" onclick="organizeTranscript('western')">🩺 整理成病历(西医)</button>
        <button class="btn green sm" onclick="organizeTranscript('tcm')">🌿 整理成病历(中医)</button>
        <span id="orgNote" class="hint"></span>
      </div>
    </div>
  </div>

  <!-- 病历表单：标签左 + 黄色编辑区右 -->
  <div class="frow2"><div class="flabel">主诉</div><div class="fval"><textarea id="f_cc" rows="2"></textarea></div></div>
  <div class="frow2"><div class="flabel">现病史/既往史</div><div class="fval"><textarea id="f_pi" rows="3"></textarea></div></div>
  <div class="frow2"><div class="flabel">过敏/个人史</div><div class="fval"><input id="f_al"></div></div>
  <div class="frow2"><div class="flabel">体格检查</div><div class="fval"><div class="pe3">
    <span>体温</span><input id="pe_t" inputmode="decimal" placeholder="35.6">℃
    <span>血压</span><input id="pe_bp" placeholder="105/90">mmhg
    <span>心率</span><input id="pe_hr" inputmode="numeric" placeholder="120">bpm
  </div></div></div>
  <div class="frow2"><div class="flabel">望诊<small style="color:#bbb">（中医）</small></div><div class="fval"><div class="pe3">
    <span>脸色</span><input id="in_face" placeholder="红润/苍白/萎黄/潮红" style="width:110px">
    <span>舌质</span><input id="in_tb" placeholder="淡红/红绛/淡白/紫暗" style="width:110px">
    <span>舌苔</span><input id="in_tc" placeholder="薄白/黄腻/白腻/少苔" style="width:110px">
  </div></div></div>
  <div class="frow2"><div class="flabel">检验报告<small style="color:#bbb">（拍照/上传+AI 分析）</small></div><div class="fval">
    <div style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
      <select id="lab_type" style="border:1px solid #e8d99a;background:#fff;border-radius:3px;padding:2px 6px;font:inherit">
        <option>化验单</option><option>面色</option><option>舌苔</option><option>其他</option>
      </select>
      <label class="filebtn" style="background:var(--primary);border-radius:4px;padding:5px 10px;font-size:12px">📷 拍照/上传<input type="file" id="lab_files" accept="image/*" capture="environment" multiple hidden onchange="labUpload(this)"></label>
    </div>
    <div id="labList" style="margin-top:6px"></div>
  </div></div>
  <div class="frow2"><div class="flabel">诊断</div><div class="fval"><textarea id="f_dx" rows="2" oninput="diagSearch(this.value)" placeholder="输入可联想诊断字典"></textarea></div></div>
  <div class="frow2"><div class="flabel">辅助检查<small style="color:#bbb">（自动计费）</small></div><div class="fval">
    <div id="auxRows"></div>
    <div class="dd"><input id="f_aux" class="dd-input" placeholder="输入检查项" oninput="auxSearch(this.value)" autocomplete="off"></div>
  </div></div>
  <div class="frow2"><div class="flabel">治疗项目</div><div class="fval">
    <div id="trtRows"></div>
    <div class="dd"><input id="f_trt" class="dd-input" placeholder="输入治疗项" oninput="trtSearch(this.value)" autocomplete="off"></div>
  </div></div>

  <!-- 中医四诊勾选面板 -->
  <details class="tcm" id="tcmPanel">
    <summary>🀄 中医四诊勾选（问诊 · 舌象 · 面色 · 脉象）<span id="tcmCount" class="hint"></span></summary>
    <div class="body">
      <?php
      /* 四诊勾选数据（服务端静态渲染，JS 仅负责勾选状态） */
      $TCM_GROUPS = [
        '问诊' => ['寒热' => '畏寒,发热,寒热往来,午后潮热', '汗' => '自汗,盗汗,无汗,大汗', '头身' => '头痛,头晕,身重,关节痛',
                   '胸腹' => '胸闷,心悸,胁胀,脘痞,腹痛', '饮食口味' => '口渴,口苦,口淡,纳呆,多食易饥', '睡眠' => '失眠,多梦,嗜睡',
                   '二便' => '便秘,便溏,腹泻,尿黄,尿频,夜尿多', '其他' => '乏力,气短,五心烦热,动则汗出'],
        '舌象' => ['舌色' => '淡白,红,绛,紫暗', '苔色' => '白,黄,灰黑', '苔质' => '薄,厚,腻,燥,剥落', '舌形' => '胖大,齿痕,瘦薄,裂纹'],
        '面色' => ['面色' => '红,白,黄,青,黑,正常光泽'],
        '脉象' => ['脉象' => '浮,沉,迟,数,滑,涩,弦,细,弱,结代'],
      ];
      foreach ($TCM_GROUPS as $g => $rows) {
        echo '<div class="tcmgrp"><b>' . $g . '</b>';
        foreach ($rows as $rl => $opts) {
          echo '<div class="tcmrow"><span class="rl">' . $rl . '</span>';
          foreach (explode(',', $opts) as $o) {
            echo '<span class="chip" data-k="' . $rl . ':' . $o . '" onclick="tcmToggle(this)">' . $o . '</span>';
          }
          echo '</div>';
        }
        echo '</div>';
      } ?>
      <div style="display:flex;gap:8px;margin-top:6px;flex-wrap:wrap">
        <button class="btn primary sm" onclick="tcmReplaceBlock();this.textContent='✅ 已同步到现病史';setTimeout(()=>this.textContent='📋 同步到现病史',1500)">📋 同步到现病史</button>
        <button class="btn gray sm" onclick="tcmClear()">清空勾选</button>
        <span class="hint">勾选后【保存】时自动写入现病史「四诊摘要」段（替换式，不重复）；也可手动点同步预览</span>
      </div>
    </div>
  </details>

  <!-- 牙科牙位图（FDI 编号，恒牙 32 颗 + 乳牙 20 颗；两套同存一份 teeth 表，按牙位号区分） -->
  <details class="tcm" id="dentalPanel">
    <summary>🦷 牙科牙位图（FDI 编号）<span id="dentalCount" class="hint"></span></summary>
    <div class="body">
      <div class="dset">
        <button type="button" class="on" data-set="pri" onclick="dentalSwitch('pri')">恒牙 32<span id="dCntPri"></span></button>
        <button type="button" data-set="dec" onclick="dentalSwitch('dec')">乳牙 20<span id="dCntDec"></span></button>
        <span class="hint">儿童患者用乳牙；两套可同时标记，切换只是看图</span>
      </div>
      <?php
      /* 牙位按 FDI 编号排列；图面视角为「面对患者」，故患者右侧在图的左侧。
         恒牙象限 1-4（1-8 号牙），乳牙象限 5-8（1-5 号牙）——乳牙没有第三磨牙，故每象限 5 颗。 */
      $DENTAL_SETS = [
        'pri' => ['cols' => 8, 'quads' => [
          ['label' => '右上', 'row' => 'up',   'pos' => [18, 17, 16, 15, 14, 13, 12, 11]],
          ['label' => '左上', 'row' => 'up',   'pos' => [21, 22, 23, 24, 25, 26, 27, 28]],
          ['label' => '右下', 'row' => 'down', 'pos' => [48, 47, 46, 45, 44, 43, 42, 41]],
          ['label' => '左下', 'row' => 'down', 'pos' => [31, 32, 33, 34, 35, 36, 37, 38]],
        ]],
        'dec' => ['cols' => 5, 'quads' => [
          ['label' => '右上', 'row' => 'up',   'pos' => [55, 54, 53, 52, 51]],
          ['label' => '左上', 'row' => 'up',   'pos' => [61, 62, 63, 64, 65]],
          ['label' => '右下', 'row' => 'down', 'pos' => [85, 84, 83, 82, 81]],
          ['label' => '左下', 'row' => 'down', 'pos' => [71, 72, 73, 74, 75]],
        ]],
      ];
      foreach ($DENTAL_SETS as $setKey => $set) {
        echo '<div id="dset-' . $setKey . '"' . ($setKey === 'pri' ? '' : ' hidden') . '>';
        $byRow = ['up' => [], 'down' => []];
        foreach ($set['quads'] as $q) $byRow[$q['row']][] = $q;
        foreach (['up' => '上颌', 'down' => '下颌'] as $rowKey => $rowName) {
          echo '<div class="drow"><span class="drowlab">' . $rowName . '</span>';
          foreach ($byRow[$rowKey] as $qi => $q) {
            if ($qi > 0) echo '<span class="dsep"></span>';
            echo '<div class="dquad"><div class="teeth' . ($set['cols'] === 5 ? ' p5' : '') . '">';
            foreach ($q['pos'] as $p) echo '<span class="tooth" data-pos="' . $p . '" onclick="dentalPick(this)">' . $p . '</span>';
            echo '</div><span class="dqlab">' . $q['label'] . '</span></div>';
          }
          echo '</div>';
        }
        echo '</div>';
      }
      ?>
      <div id="dentalTools" class="dtools"></div>
      <div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap">
        <button class="btn primary sm" onclick="dentalInsert()">📋 同步到现病史</button>
        <button class="btn gray sm" onclick="dentalClearAll()">清空牙位</button>
        <span class="hint">点牙位后选状态；保存时随病历写入，历史就诊可回读</span>
      </div>
    </div>
  </details>

  <div class="rx-actions" id="rxTabs">
    <button class="addsheet" data-t="western">＋ 西药处方</button>
    <button class="addsheet" data-t="infusion">＋ 输液处方</button>
    <button class="addsheet" data-t="external">＋ 外治处方</button>
    <button class="addsheet" data-t="chinese">＋ 中药处方</button>
    <div class="right">
      <button class="tplbtn" onclick="applyTemplate()">选择模板</button>
      <button class="tplbtn" onclick="saveTemplate()">存为模板</button>
      <button class="tplbtn" onclick="reuseLastRx()">复用上次处方</button>
    </div>
  </div>
  <div id="rxRuleWarn" style="display:none"></div>
  <div id="rxStockWarn" style="display:none"></div>
  <div id="rxArea"></div>
  <div class="rxtotal-row">合计金额：<b id="grandTotal" style="margin-left:4px">¥0.00</b></div>
  <div class="frow2" style="border-bottom:0"><div class="flabel">注意事项</div><div class="fval"><textarea id="f_notes" rows="2"></textarea></div></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
    <button class="btn primary" onclick="saveOpd()">💾 保存</button>
    <button class="btn green" onclick="finishVisit()">✅ 完成接诊</button>
    <span class="hint" style="align-self:center">AI 调用与打印需先保存</span>
  </div>
  </div>
</div>

<!-- 右栏：智能诊断 / 患者历史 -->
<div class="col right">
  <div class="tabs rtop">
    <button class="on" data-rtab="dx" onclick="rTab(this)">智能诊断</button>
    <button data-rtab="hist" onclick="rTab(this)">患者历史</button>
    <button data-rtab="rec" onclick="rTab(this);loadRecordings()">录音档案</button>
  </div>
  <div id="rtab-dx">
    <div style="display:flex;gap:6px;margin:8px 0;align-items:center;flex-wrap:wrap">
      <button class="btn primary sm" onclick="aiDx('western')">🤖 西医鉴别诊断</button>
      <button class="btn green sm" onclick="aiDx('tcm')">🌿 中医辨证论治</button>
      <button class="btn outline sm" onclick="aiRxReview()">🛡 处方安全审查</button>
    </div>
    <div class="hint" style="margin-bottom:6px">西医按 ICD-10 鉴别诊断；中医按证型辨证论治（含方剂出处）。内容严格依据教材/药典/指南，无出处不编造；仅供参考</div>
    <div id="aiResult"></div>
  </div>
  <div id="rtab-hist" style="display:none">
    <div class="hint" style="margin:6px 0">该患者历次就诊；点任一条切换到那次病历，当前就诊标「本次」</div>
    <div id="ptHist"><p class="hint">（先选择患者）</p></div>
  </div>
  <div id="rtab-rec" style="display:none">
    <div class="hint" style="margin:6px 0">问诊录音归档（医疗留档）：录音结束自动上传；逐字稿可修正；行首标注 [医]/[患] 区分说话人</div>
    <div id="recList">（先选择患者）</div>
  </div>
</div>
</div>

<!-- 整理成病历预览确认弹窗 -->
<div class="modal" id="mRefine">
  <div class="box" style="width:640px">
    <h3>🎧 整段精听校对（更准确）</h3>
    <p class="hint" id="rfNote">等待精听校对…</p>
    <label class="fl">实时转写（分片，仅供对照）
      <textarea id="rf_realtime" rows="4" style="background:#f7f7f7;color:#888" readonly></textarea></label>
    <label class="fl">精转稿（可编辑修正，确认后采用）
      <textarea id="rf_refined" rows="7"></textarea></label>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:6px">
      <button class="btn outline sm" id="rfRetry" style="display:none" onclick="refineFullRecording(window._refineRecId||window.__lastRecId||0)">🔄 重新精转</button>
      <button class="btn gray sm" onclick="closeRefine()">放弃</button>
      <button class="btn green sm" onclick="applyRefine()">✅ 采用精转稿</button>
    </div>
  </div>
</div>
<div class="modal" id="mOrg">
  <div class="box" style="width:520px">
    <h3>🩺 整理成病历（<span id="orgModeLabel">西医</span>标准 · 预览确认）</h3>
    <p class="hint">以下为 AI 整理结果，请核对编辑后确认写入（追加到对应栏，不覆盖已有内容）</p>
    <label class="fl">主诉<textarea id="org_cc" rows="2"></textarea></label>
    <label class="fl">现病史<textarea id="org_pi" rows="4"></textarea></label>
    <label class="fl">四诊摘要（写入体格检查）<textarea id="org_tcm" rows="3"></textarea></label>
    <div style="display:flex;gap:8px"><button class="btn primary" onclick="orgApply()">确认写入病历</button>
    <button class="btn gray" onclick="document.getElementById('mOrg').classList.remove('show')">取消</button></div>
  </div>
</div>

<!-- 模板选择弹窗 -->
<div class="modal" id="mTpl">
  <div class="box" style="width:640px">
    <h3>📋 选择模板（病历要点 + 处方一键填入）</h3>
    <div style="display:flex;gap:8px;margin-bottom:10px">
      <select id="tplCat" onchange="loadTplList()" style="flex:0 0 150px;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit"><option value="">全部分类</option></select>
      <input id="tplKw" placeholder="搜索模板名" oninput="loadTplList()" style="flex:1;padding:6px 8px;border:1px solid #d9d9d9;border-radius:4px;font:inherit">
    </div>
    <div id="tplList" style="max-height:46vh;overflow:auto;border:1px solid #eee;border-radius:6px"></div>
    <div style="display:flex;gap:8px;margin-top:12px">
      <button class="btn gray" onclick="document.getElementById('mTpl').classList.remove('show')">关闭</button>
      <span class="hint" style="margin-left:auto;align-self:center">点一行即填入，确认后点「保存」即成稿</span>
    </div>
  </div>
</div>

<!-- 存为模板弹窗 -->
<div class="modal" id="mTplSave">
  <div class="box">
    <h3>💾 存为模板</h3>
    <p class="hint">保存当前病历要点与处方（含未保存的编辑），下次一键填入。</p>
    <label class="fl">模板名*<input id="ts_name" placeholder="如：咳嗽-风热犯肺"></label>
    <label class="fl">分类<input id="ts_cat" list="ts_cats" placeholder="如：呼吸 / 消化 / 妇科"><datalist id="ts_cats"></datalist></label>
    <div style="display:flex;gap:8px"><button class="btn primary" onclick="doTplSave()">保存模板</button>
    <button class="btn gray" onclick="document.getElementById('mTplSave').classList.remove('show')">取消</button></div>
  </div>
</div>

<!-- 快速接诊弹窗 -->
<div class="modal" id="mNew">
  <div class="box">
    <h3>快速接诊（新建患者）</h3>
    <label class="fl">姓名*<input id="np_name"></label>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
    <label class="fl">性别<select id="np_g"><option>男</option><option>女</option><option>未知</option></select></label>
    <label class="fl">年龄<input id="np_age" inputmode="numeric"></label>
    </div>
    <label class="fl">电话*<input id="np_phone"></label>
    <label class="fl">身份证号*<input id="np_idc" placeholder="用于患者自助查询"></label>
    <label class="fl">过敏史<input id="np_al"></label>
    <label class="fl">挂号费 ¥<input id="np_fee" value="10" inputmode="decimal"></label>
    <div style="display:flex;gap:8px"><button class="btn primary" onclick="createPatient()">挂号并接诊</button>
    <button class="btn gray" onclick="document.getElementById('mNew').classList.remove('show')">取消</button></div>
  </div>
</div>

<!-- 患者档案编辑弹窗 -->
<div class="modal" id="mEdit">
  <div class="box">
    <h3>编辑患者档案</h3>
    <label class="fl">姓名<input id="ep_name"></label>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px">
    <label class="fl">性别<select id="ep_g"><option>男</option><option>女</option><option>未知</option></select></label>
    <label class="fl">年龄<input id="ep_age" inputmode="numeric"></label>
    </div>
    <label class="fl">电话<input id="ep_phone"></label>
    <label class="fl">身份证号<input id="ep_idc" placeholder="用于患者自助查询"></label>
    <label class="fl">过敏史<input id="ep_al"></label>
    <div style="display:flex;gap:8px"><button class="btn primary" onclick="savePatient()">保存档案</button>
    <button class="btn gray" onclick="document.getElementById('mEdit').classList.remove('show')">取消</button>
    <button class="btn red" style="margin-left:auto" onclick="delPatient()">🗑 删除患者</button></div>
  </div>
</div>

<!-- 叫号面板 -->
<!-- 患者速览面板（搜索命中后打开：基本信息 + 历史就诊） -->
<div class="modal" id="mPt">
  <div class="box pnl" style="width:620px">
    <h3 id="ptTitle">👤 患者</h3>
    <div id="ptBody"><div class="empty">加载中…</div></div>
    <div class="foot" id="ptFoot"></div>
  </div>
</div>

<div class="modal" id="mCall">
  <div class="box pnl" style="width:900px">
    <h3>📢 叫号台（今日）</h3>
    <div id="callNow"><div class="empty">加载中…</div></div>
    <div class="sec">今日待诊队列</div>
    <div id="callBody"><div class="empty">加载中…</div></div>
    <div class="foot" style="flex-wrap:wrap;gap:8px">
      <span class="hint" style="flex:1 1 100%;font-size:11px;line-height:1.6">流程：叫号 → 接诊（关闭本面板并打开该患者病历）→ 就诊完成后点「完成」；叫号超 10 分钟会提示过号，过号后可重新排队</span>
      <span id="callSpeak"></span>
      <a class="lnk" href="board.php" target="_blank" style="margin-left:auto;white-space:nowrap">屏显大屏 ↗</a>
      <button class="btn gray" onclick="closePanel('mCall')">关闭</button>
    </div>
  </div>
</div>

<!-- 工作汇总面板 -->
<div class="modal" id="mSummary">
  <div class="box pnl" style="width:760px">
    <h3>📊 工作汇总</h3>
    <div style="display:flex;gap:8px;align-items:center;margin-bottom:8px;flex-wrap:wrap">
      <label style="font-size:12px;color:#66707a">日期
        <input type="date" id="sumDate" onchange="loadSummary()" style="margin-left:4px;padding:4px 6px;border:1px solid #d9d9d9;border-radius:4px;font:inherit;font-size:12px"></label>
      <span class="hint">收入口径＝就诊 total_fee 合计（与数据分析一致）</span>
    </div>
    <div id="sumBody"><div class="empty">加载中…</div></div>
    <div class="foot">
      <span class="hint">数据实时取自门诊库，无写死数值</span>
      <button class="btn gray" onclick="closePanel('mSummary')">关闭</button>
    </div>
  </div>
</div>

<!-- 预约看板 -->
<div class="modal" id="mBoard">
  <div class="box pnl" style="width:680px">
    <h3>📅 预约看板（今日）</h3>
    <div id="boardBody"><div class="empty">加载中…</div></div>
    <div class="foot">
      <a class="lnk" href="appointment_admin.php">进入预约管理 ›</a>
      <button class="btn gray" onclick="closePanel('mBoard')">关闭</button>
    </div>
  </div>
</div>

<div class="modal" id="mKb">
  <div class="box" style="width:620px">
    <h3>📖 说明书速查 <span id="kbTitle" style="font-weight:400;color:#66707a;font-size:12px"></span></h3>
    <div id="kbBox"><p class="hint">查询中…</p></div>
    <div style="display:flex;gap:8px;align-items:center;justify-content:flex-end;margin-top:10px">
      <a class="lnk" id="kbEditLink" href="kb.php" target="_blank" style="margin-right:auto">维护知识库 ›</a>
      <button class="btn gray sm" onclick="$('mKb').classList.remove('show')">关闭</button>
    </div>
  </div>
</div>

<script>
var YYB_ASR = <?= empty($ASR_ENDPOINTS) ? 'false' : 'true' ?>;
function logout(){ location.href='logout.php'; }
const A = 'api.php?act=';
let CUR = { visit: null, patient: null, record: null, rx: {} };
let Q = { today: [], history: [] };
const $ = id => document.getElementById(id);
const esc = s => (s ?? '').toString().replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const jsq = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");

/* ---------- 语音转文字：给所有文本输入区挂 🎤（不支持的环境自动隐藏） ---------- */
function speechInit(scope) {
  if (!window.speechSupported || !window.speechSupported()) return; // 不支持 MediaRecorder/getUserMedia 的环境隐藏按钮
  window.YYB_ASR_URL = A + 'asr_chunk'; /* 字段级话筒走服务器 ASR 分片转写 */
  const sel = '#f_cc,#f_pi,#f_al,#f_dx,#f_notes,#f_aux,#f_trt,#pe_t,#pe_bp,#pe_hr,#qsearch';
  (scope || document).querySelectorAll(sel).forEach(el => window.attachSpeech(el));
}

/* ---------- 中医四诊勾选（chips 由服务端渲染，此处仅状态管理） ---------- */
let _tcm = {}; /* key: 行名:选项 → true */
function tcmToggle(el) {
  const k = el.dataset.k;
  if (_tcm[k]) { delete _tcm[k]; el.classList.remove('on'); } else { _tcm[k] = true; el.classList.add('on'); }
  tcmCount();
}
function tcmCount() {
  $('tcmCount').textContent = Object.keys(_tcm).length ? '（已勾 ' + Object.keys(_tcm).length + ' 项）' : '';
}
function tcmClear() {
  _tcm = {};
  document.querySelectorAll('#tcmPanel .chip.on').forEach(el => el.classList.remove('on'));
  tcmCount();
}
function tcmText() {
  const LABELS = { '问诊': 1, '舌象': 1, '面色': 1, '脉象': 1 };
  const parts = [];
  document.querySelectorAll('#tcmPanel .tcmgrp').forEach(g => {
    const gname = g.querySelector('b').textContent;
    const seg = [];
    g.querySelectorAll('.tcmrow').forEach(row => {
      const rl = row.querySelector('.rl').textContent;
      const sel = Array.from(row.querySelectorAll('.chip.on')).map(c => c.textContent);
      if (!sel.length) return;
      seg.push(rl === '面色' ? '面色' + sel.join('、') : rl + sel.join('、'));
    });
    if (seg.length) parts.push(gname + '：' + seg.join('；'));
  });
  return parts.join('\n');
}
function tcmInsert() {
  if (!Object.keys(_tcm).length) return alert('请先勾选四诊项目');
  tcmReplaceBlock();
  $('orgNote') && ($('orgNote').textContent = '');
}
/* 四诊摘要块：替换式写入现病史（幂等，多次保存/点击不重复） */
const TCM_MARK = '【四诊摘要】';
function tcmReplaceBlock() {
  if (!Object.keys(_tcm).length) return;
  const el = $('f_pi');
  let v = el.value.replace(/\s*$/, '');
  const start = v.indexOf(TCM_MARK);
  if (start >= 0) {
    let end = v.length;
    const m = v.slice(start + TCM_MARK.length).match(/\n【/);
    if (m) end = start + TCM_MARK.length + m.index + 1;
    v = (v.slice(0, start) + v.slice(end)).replace(/\s+$/, '');
  }
  el.value = (v ? v + '\n' : '') + TCM_MARK + '\n' + tcmText();
  el.dispatchEvent(new Event('change', { bubbles: true }));
}
function tcmCollect() { return Object.keys(_tcm).length ? { selected: _tcm } : null; }
function tcmRestore(json) {
  _tcm = {};
  try { const j = typeof json === 'string' ? JSON.parse(json) : json; if (j && j.selected) _tcm = j.selected; } catch (e) {}
  document.querySelectorAll('#tcmPanel .chip').forEach(el => el.classList.toggle('on', !!_tcm[el.dataset.k]));
  tcmCount();
}

/* ---------- 牙科牙位图（FDI 编号） ---------- */
let _dental = {}; /* pos → status */
let _dSel = null; /* 当前选中牙位 */
let _dSet = 'pri'; /* 当前查看的牙列：pri 恒牙 / dec 乳牙 */
const DENTAL_ST = [
  ['caries', '龋齿'], ['missing', '缺失'], ['filled', '充填'], ['crown', '冠修复'],
  ['rct', '根管'], ['extracted', '拔除'], ['mobile', '松动'], ['impacted', '阻生'],
];
/* 牙位号归属：象限 1-4 是恒牙、5-8 是乳牙。切换牙列只换图，不换数据——
   两套牙可以同时标记（儿童换牙期恒牙乳牙并存是真实情况），但一次只看一套，
   否则 52 颗挤在一起点不准。 */
function dentalSetOf(pos) { return (pos >= 51) ? 'dec' : 'pri'; }
function dentalSwitch(set) {
  _dSet = (set === 'dec') ? 'dec' : 'pri';
  const pri = $('dset-pri'), dec = $('dset-dec');
  if (pri) pri.hidden = (_dSet !== 'pri');
  if (dec) dec.hidden = (_dSet !== 'dec');
  document.querySelectorAll('#dentalPanel .dset button').forEach(b => b.classList.toggle('on', b.dataset.set === _dSet));
  _dSel = null;
  dentalRender();
}
function dentalPick(el) {
  const pos = el.dataset.pos;
  _dSel = (_dSel === pos) ? null : pos;
  dentalRender();
}
function dentalSet(st) {
  if (!_dSel) return;
  if (st === null) delete _dental[_dSel]; else _dental[_dSel] = st;
  dentalRender();
}
function dentalRender() {
  document.querySelectorAll('#dentalPanel .tooth').forEach(el => {
    const p = el.dataset.pos;
    const st = _dental[p];
    el.classList.toggle('sel', _dSel === p);
    if (st) el.setAttribute('data-st', st); else el.removeAttribute('data-st');
  });
  const cnt = Object.keys(_dental).length;
  $('dentalCount').textContent = cnt ? '（已标记 ' + cnt + ' 颗）' : '';
  /* 两套牙列各自的标记数写在切换按钮上：切走的那套也看得见，避免"标记了却以为没标" */
  const cp = Object.keys(_dental).filter(p => dentalSetOf(p) === 'pri').length;
  const cd = Object.keys(_dental).filter(p => dentalSetOf(p) === 'dec').length;
  if ($('dCntPri')) $('dCntPri').textContent = cp ? ' · ' + cp : '';
  if ($('dCntDec')) $('dCntDec').textContent = cd ? ' · ' + cd : '';
  const tools = $('dentalTools');
  if (!tools) return;
  if (!_dSel) { tools.innerHTML = '<span class="hint">点击上方牙位后可选择状态</span>'; return; }
  tools.innerHTML = '<b>牙位 ' + _dSel + '</b>（' + (_dSet === 'dec' ? '乳牙' : '恒牙') + '）　' + DENTAL_ST.map(([k, n]) =>
    '<span class="dtbtn' + (_dental[_dSel] === k ? ' on' : '') + '" onclick="dentalSet(\'' + k + '\')">' + n + '</span>').join('')
    + '<span class="dtbtn" onclick="dentalSet(null)">清除</span>';
}
function dentalClearAll() { _dental = {}; _dSel = null; dentalRender(); }
function dentalText() {
  const LAB = Object.fromEntries(DENTAL_ST);
  const keys = Object.keys(_dental).sort((a, b) => a - b);
  return keys.length ? keys.map(p => '牙位 ' + p + '（' + (dentalSetOf(p) === 'dec' ? '乳' : '恒') + '）' + (LAB[_dental[p]] || _dental[p])).join('；') : '';
}
const DENTAL_MARK = '【牙位】';
function dentalInsert() {
  if (!Object.keys(_dental).length) return alert('请先标记牙位');
  dentalReplaceBlock();
}
/* 牙位摘要块：替换式写入现病史（幂等，多次保存/点击不重复） */
function dentalReplaceBlock() {
  const t = dentalText(); if (!t) return;
  const el = $('f_pi');
  let v = el.value.replace(/\s*$/, '');
  const start = v.indexOf(DENTAL_MARK);
  if (start >= 0) {
    let end = v.length;
    const m = v.slice(start + DENTAL_MARK.length).match(/\n【/);
    if (m) end = start + DENTAL_MARK.length + m.index + 1;
    v = (v.slice(0, start) + v.slice(end)).replace(/\s+$/, '');
  }
  el.value = (v ? v + '\n' : '') + DENTAL_MARK + '\n' + t;
  el.dispatchEvent(new Event('change', { bubbles: true }));
}
function dentalCollect() { return Object.keys(_dental).length ? { teeth: _dental } : null; }
function dentalRestore(json) {
  _dental = {}; _dSel = null;
  try { const j = typeof json === 'string' ? JSON.parse(json) : json; if (j && j.teeth) _dental = j.teeth; } catch (e) {}
  /* 回读时落到"有标记的那套牙列"上：只标了乳牙却打开恒牙图，医生会以为标记丢了 */
  const keys = Object.keys(_dental);
  const hasDec = keys.some(p => dentalSetOf(p) === 'dec');
  const hasPri = keys.some(p => dentalSetOf(p) === 'pri');
  dentalSwitch(hasDec && !hasPri ? 'dec' : 'pri');
}

/* ---------- 队列 ---------- */
async function loadQueue() {
  const r = await fetch(A + 'queue'); const j = await r.json();
  if (j.ok) { Q = j; renderQueue(); }
}
function renderQueue() {
  const kw = $('qsearch').value.trim();
  $('qCount').textContent = Q.today.filter(v => !kw || v.name.includes(kw)).length + ' 例';
  $('todayList').innerHTML = Q.today.filter(v => !kw || v.name.includes(kw)).map(v =>
    `<div class="qitem ${CUR.visit === v.id ? 'sel' : ''}" onclick="openVisit(${v.id})">
      <span class="avic ${v.gender === '女' ? 'f' : 'm'}">${v.gender === '女' ? '♀' : '♂'}</span>
      <span class="qmain"><b>${esc(v.name)}</b><span class="qdoc">${esc(v.gender)}/${esc(v.age)}岁</span></span>
      <span class="qright"><span class="qtime">${v.registered_at.slice(11,16) || ''}</span>
      <span class="st ${v.status}">${(VISIT_ST)[v.status]}</span></span></div>`).join('')
    || '<p class="hint" style="padding:10px 14px">今日暂无患者，点击「快速接诊」。</p>';
  const appts = (Q.appt_today || []).filter(v => !kw || v.name.includes(kw));
  $('apptSec').hidden = !appts.length;
  $('apptList').innerHTML = appts.map(v =>
    `<div class="qitem" onclick="apptWalkin(${v.id})">
      <span class="avic m">⏱</span>
      <span class="qmain"><b>${esc(v.name)}</b><span class="qdoc">预约 ${esc(v.time_period)} ${esc(v.time_slot)} · ${v.queue_no}号</span></span>
      <span class="qright"><span class="st waiting">接诊 ›</span></span></div>`).join('');
  $('histList').innerHTML = Q.history.filter(v => !kw || v.name.includes(kw)).map(v =>
    `<div class="histitem" style="cursor:pointer" onclick="openVisit(${v.id})"><b>${esc(v.name)}</b> · ${esc(v.diagnosis || '未记录诊断')}<br><span class="hint">${esc(v.finished_at)} · ${esc(v.doctor_name || ('医生#' + v.uid))} · 点击重新打开本次就诊</span></div>`).join('')
    || '<p class="hint">无历史就诊。</p>';
}

/* ---------- 患者库搜索：命中库内患者（不限今日），点选打开「患者速览」看历史就诊 ---------- */
let PT_DROP = [], PT_DROP_I = -1, ptTimer = null;
function onPtSearch(v) {
  document.getElementById('qsearch').value = v; renderQueue();   /* 输入同时过滤今日队列，保留原行为 */
  clearTimeout(ptTimer);
  const kw = (v || '').trim();
  if (!kw) { hidePtDrop(); return; }
  ptTimer = setTimeout(() => ptSearch(kw), 260);
}
async function ptSearch(kw) {
  try {
    const r = await fetch(A + 'patient_list&q=' + encodeURIComponent(kw)); const j = await r.json();
    if (!j.ok) { hidePtDrop(); return; }
    if (($('qsearch2').value || '').trim() !== kw) return;   /* 输入已变，丢弃过期结果 */
    renderPtDrop((j.patients || []).slice(0, 12));
  } catch (e) { hidePtDrop(); }
}
function renderPtDrop(list) {
  PT_DROP = list; PT_DROP_I = -1;
  const el = $('ptDrop'); if (!el) return;
  if (!list.length) {
    el.innerHTML = '<div class="none">患者库无匹配，可点右侧「快速接诊」新建患者</div>';
  } else {
    el.innerHTML = list.map((p, i) => `<div class="row" data-i="${i}" onclick="openPtCard(${p.id})">
      <div class="nm">${esc(p.name)}<span class="mt" style="display:inline;margin-left:6px">${esc(p.gender)}/${esc(p.age || '-')}岁</span></div>
      <div class="mt">${esc(p.phone || '无手机')} · 就诊 ${p.visit_cnt || 0} 次 · 最近 ${esc((p.last_visit || '无就诊').slice(0, 10))}</div>
    </div>`).join('');
  }
  el.hidden = false;
}
function hidePtDrop() { const el = $('ptDrop'); if (el) { el.hidden = true; el.innerHTML = ''; } PT_DROP = []; PT_DROP_I = -1; }
function ptDropKey(e) {
  if (e.key === 'Escape') { hidePtDrop(); return; }
  if (!PT_DROP.length) return;
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault();
    PT_DROP_I = e.key === 'ArrowDown' ? Math.min(PT_DROP_I + 1, PT_DROP.length - 1) : Math.max(PT_DROP_I - 1, 0);
    document.querySelectorAll('#ptDrop .row').forEach((r, i) => r.classList.toggle('on', i === PT_DROP_I));
  } else if (e.key === 'Enter') {
    e.preventDefault();
    const p = PT_DROP[PT_DROP_I >= 0 ? PT_DROP_I : 0];
    if (p) openPtCard(p.id);
  }
}
/* 患者速览：基本信息 + 全部历史就诊（点任一条直接打开该次病历）；今日有就诊则一键进入 */
async function openPtCard(pid) {
  hidePtDrop();
  const box = $('ptBody'); box.innerHTML = '<div class="empty">加载中…</div>';
  $('ptTitle').textContent = '👤 患者'; $('ptFoot').innerHTML = '';
  $('mPt').classList.add('show');
  try {
    const [jp, jv] = await Promise.all([
      fetch(A + 'patient_get&patient_id=' + pid).then(r => r.json()),
      fetch(A + 'patient_visits&patient_id=' + pid).then(r => r.json()),
    ]);
    const p = (jp && jp.ok && jp.patient) ? jp.patient : null;
    if (!p) { box.innerHTML = '<div class="empty">患者不存在</div>'; return; }
    const vs = (jv && jv.ok && jv.visits) ? jv.visits : [];
    const todayStr = new Date().toLocaleDateString('sv-SE');   /* 本地 YYYY-MM-DD */
    const today = vs.find(v => String(v.registered_at || '').slice(0, 10) === todayStr);
    $('ptTitle').textContent = '👤 ' + p.name;
    box.innerHTML = `
      <div class="ptinfo">
        <span>${esc(p.gender)} · ${esc(p.age || '-')}岁</span>
        <span>${esc(p.phone || '无手机')}</span>
        <span>建档号 ${esc(p.archive_no || '-')}</span>
        <span>就诊 ${vs.length} 次</span>
      </div>
      ${p.allergy ? `<div class="ptalg">⚠️ 过敏史：${esc(p.allergy)}</div>` : ''}
      <div class="sec">历史就诊（${vs.length} 次 · 点击任一条打开该次病历）</div>
      ${vs.length ? vs.map(v => `<div class="histitem" style="cursor:pointer" onclick="openPtVisit(${v.id})">
        <b>${esc(String(v.registered_at || '').slice(0, 16))}</b> · ${esc(v.diagnosis || '未记录诊断')}
        <br><span class="hint">${esc(v.chief_complaint || '无主诉')} · ${esc((VISIT_ST)[v.status] || v.status)}${v.finished_at ? ' · 完成 ' + esc(String(v.finished_at).slice(0, 16)) : ''}</span></div>`).join('')
        : '<div class="empty">暂无就诊记录</div>'}`;
    $('ptFoot').innerHTML = `
      ${today
        ? `<button class="btn primary sm" onclick="openPtVisit(${today.id})">进入今日就诊（${(VISIT_ST)[today.status] || '就诊中'}）</button>`
        : `<button class="btn primary sm" onclick="newVisitForPt(${pid})">＋ 为 TA 开今日就诊</button>`}
      <a class="lnk" href="patient_profile.php?id=${pid}">📂 完整档案 ›</a>
      <button class="btn gray" onclick="closePanel('mPt')">关闭</button>`;
  } catch (e) { box.innerHTML = '<div class="empty">加载失败，请重试</div>'; }
}
function openPtVisit(vid) { closePanel('mPt'); openVisit(vid); }
async function newVisitForPt(pid) {
  const fd = new FormData(); fd.append('patient_id', pid);
  const r = await fetch(A + 'visit_start', { method: 'POST', body: fd }); const j = await r.json();
  if (!j.ok) return alert('❌ ' + (j.error || '开单失败'));
  closePanel('mPt'); await loadQueue(); openVisit(j.visit_id);
}

/* ---------- 预约一键接诊 ---------- */
async function apptWalkin(id) {
  const fd = new FormData(); fd.append('id', id);
  const r = await fetch(A + 'appt_walkin', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { await loadQueue(); openVisit(j.visit_id); }
  else alert('❌ ' + (j.error || '接诊失败'));
}
/* 叫号面板/看板里的一键接诊：先关闭当前面板（否则病历被弹窗遮住），再复用上面的 apptWalkin 走接诊流程 */
async function apptAdopt(id, panelId) {
  if (panelId) closePanel(panelId);
  await apptWalkin(id);
}

/* ---------- 门诊工具面板：叫号 / 工作汇总 / 预约看板（数据全部来自接口，无写死值） ---------- */
const APPT_ST = <?= labels_js(labels_appt_map()) ?>;
/* 时段排序权重：上午 → 下午 → 其他 */
const periodRank = p => (p === '上午' ? 0 : (p === '下午' ? 1 : 2));
const money = v => '¥' + Number(v || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
function closePanel(id) { const el = $(id); if (el) el.classList.remove('show'); }
/* 卡片副标题：由接口实时数据生成（叫号显示下一位，汇总显示今日接诊/收入，看板显示预约条数） */
async function refreshHomeSubs() {
  try {
    const [ja, jw] = await Promise.all([
      fetch(A + 'appt_admin_list').then(r => r.json()),
      fetch(A + 'work_summary').then(r => r.json()),
    ]);
    const list = (ja && ja.ok && ja.list) ? ja.list : [];
    const pend = list.filter(a => a.status === 'pending')
      .sort((x, y) => periodRank(x.time_period) - periodRank(y.time_period) || (x.queue_no || 0) - (y.queue_no || 0));
    if ($('callSub')) $('callSub').textContent = pend.length ? ('下一位：' + pend[0].name + '（' + pend[0].queue_no + '号） ›') : '今日暂无待诊 ›';
    if ($('boardSub')) $('boardSub').textContent = list.length ? ('今日预约 ' + list.length + ' 条 ›') : '今日暂无预约 ›';
    if ($('sumSub')) $('sumSub').textContent = (jw && jw.ok)
      ? ('今日接诊 ' + jw.visits.total + ' 人次 · ' + money(jw.visits.revenue) + ' ›') : '点击查看工作汇总 ›';
  } catch (e) {
    if ($('callSub')) $('callSub').textContent = '点击查看 ›';
    if ($('boardSub')) $('boardSub').textContent = '点击查看 ›';
    if ($('sumSub')) $('sumSub').textContent = '点击查看 ›';
  }
}
/* 叫号面板 */
async function openCallPanel() { $('mCall').classList.add('show'); await refreshCallPanel(); }
/* ---------- 叫号台（阶段二第 3 项）：调序 / 重复叫号 / 过号规则 / 重新排队 / 语音播报 ----------
 * 播报口径：浏览器 speechSynthesis 念服务端返回的 speak 文本（服务端拼「请 X 号 姓名 到诊室就诊」），
 * 默认关闭（门诊环境嘈杂、且浏览器需用户交互后才允许发声），开关状态存 localStorage。 */
const SPEAK_KEY = 'yyb_speak_on';
function speakOn() { try { return localStorage.getItem(SPEAK_KEY) === '1'; } catch (e) { return false; } }
function setSpeakOn(v) { try { localStorage.setItem(SPEAK_KEY, v ? '1' : '0'); } catch (e) {} renderSpeakToggle(); }
function renderSpeakToggle() {
  const el = $('callSpeak');
  if (!el) return;
  const on = speakOn();
  el.innerHTML = '<label class="spk"><input type="checkbox" ' + (on ? 'checked' : '') +
    ' onchange="setSpeakOn(this.checked)"> 语音播报' + (on ? '（开）' : '（关）') + '</label>';
}
function speakText(t) {
  if (!speakOn() || !t) return;
  if (!('speechSynthesis' in window)) return;
  try {
    window.speechSynthesis.cancel();
    const u = new SpeechSynthesisUtterance(t);
    u.lang = 'zh-CN'; u.rate = 0.95; u.pitch = 1;
    const vs = window.speechSynthesis.getVoices() || [];
    const zh = vs.filter(v => /zh|Chinese|中文/i.test(v.lang + v.name));
    if (zh.length) u.voice = zh[0];
    window.speechSynthesis.speak(u);
  } catch (e) {}
}
async function refreshCallPanel() {
  renderSpeakToggle();
  const j = await fetch(A + 'appt_admin_list').then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { $('callBody').innerHTML = '<div class="empty">加载失败：' + esc((j && j.error) || '接口异常') + '</div>'; return; }
  const jn = await fetch(A + 'appt_now').then(r => r.json()).catch(() => null);
  const cur = (jn && jn.ok) ? jn.current : null;
  $('callNow').innerHTML = cur
    ? '<div class="nowbar"><span class="no">' + esc(cur.queue_no) + ' 号</span><span class="meta">' + esc(cur.name_full || cur.name) + ' · ' + esc(cur.time_period) + ' · ' + esc(APPT_ST[cur.status] || cur.status) + '<br>当前叫号/就诊中，请据此安排下一位</span></div>'
    : '<div class="nowbar idle">当前无叫号 / 就诊中的患者</div>';
  const list = j.list || [];
  const wait = list.filter(a => ['pending', 'called', 'in_visit', 'noshow'].includes(a.status))
    .sort((x, y) => periodRank(x.time_period) - periodRank(y.time_period) || (x.queue_no || 0) - (y.queue_no || 0));
  /* 同一时段内的活跃号位次，用于「上移/下移」可用性判断 */
  const posOf = a => wait.filter(b => b.time_period === a.time_period && b.status !== 'in_visit').map(b => b.id);
  $('callBody').innerHTML = wait.length ? ('<table class="qc"><thead><tr><th style="width:78px">号</th><th>姓名 / 来源</th><th style="width:152px">状态</th><th>操作</th></tr></thead><tbody>' +
    wait.map(a => {
      const p = posOf(a), i = p.indexOf(a.id), last = p.length - 1;
      const movable = a.status !== 'in_visit';
      /* 叫号计时：超过阈值标红并给「过号」建议，只提示不自动过号 */
      let tm = '';
      if (a.status === 'called') {
        const el = Number(a.elapsed_min || 0);
        tm = '<span class="tm ' + (a.suggest_noshow ? 'out' : (el >= 5 ? 'warn' : '')) + '">' + el + ' 分' +
          (a.suggest_noshow ? ' · 建议过号' : '') + '</span>';
      }
      const callBtn = '<button class="btn primary sm"' + (['pending', 'called'].includes(a.status) ? '' : ' disabled') +
        ' onclick="apptCall(' + a.id + ')">' + (a.status === 'called' ? '🔁 重叫' : '📢 叫号') + '</button>';
      const adoptBtn = '<button class="btn green sm"' + (['pending', 'called'].includes(a.status) ? '' : ' disabled') + ' onclick="apptAdopt(' + a.id + ',&#39;mCall&#39;)">🩺 接诊</button>';
      const noshowBtn = '<button class="btn outline sm"' + (['pending', 'called'].includes(a.status) ? '' : ' disabled') +
        ' onclick="apptSetStatus(' + a.id + ',&#39;noshow&#39;,' + (a.suggest_noshow ? '1' : '0') + ')">过号</button>';
      const requeueBtn = a.status === 'noshow'
        ? '<button class="btn outline sm" onclick="apptRequeue(' + a.id + ',' + (a.noshow_cnt || 0) + ')">↺ 重排</button>' : '';
      const doneBtn = '<button class="btn green sm"' + (a.status === 'in_visit' ? '' : ' disabled') + ' onclick="apptSetStatus(' + a.id + ',&#39;done&#39;)">✅ 完成</button>';
      const ords = movable ? '<span style="margin-right:4px">' +
        '<button class="ord" title="上移" ' + (i <= 0 ? 'disabled' : '') + ' onclick="apptReorder(' + a.id + ',&#39;up&#39;)">▲</button>' +
        '<button class="ord" title="下移" ' + (i >= last ? 'disabled' : '') + ' onclick="apptReorder(' + a.id + ',&#39;down&#39;)">▼</button>' +
        '<button class="ord" title="置顶（加急）" ' + (i <= 0 ? 'disabled' : '') + ' onclick="apptReorder(' + a.id + ',&#39;top&#39;)">⇧</button>' +
        '<button class="ord" title="置末" ' + (i >= last ? 'disabled' : '') + ' onclick="apptReorder(' + a.id + ',&#39;bottom&#39;)">⇩</button></span>' : '';
      const extra = (a.priority ? '<span class="tm warn">加急</span>' : '') +
        (Number(a.call_cnt || 0) > 0 ? '<span class="reqt">叫 ' + a.call_cnt + ' 次</span>' : '') +
        (Number(a.requeue_cnt || 0) > 0 ? '<span class="reqt">重排 ' + a.requeue_cnt + ' 次</span>' : '');
      return '<tr>' +
        '<td><span class="no">' + esc(a.queue_no) + '</span>' + (extra ? '<div class="sub2">' + extra + '</div>' : '') + '</td>' +
        '<td>' + esc(a.name) + '<div class="sub2">' + esc(a.time_period) + ' · ' + esc(a.source || '未记录') + '</div></td>' +
        '<td><span class="ast ' + esc(a.status) + '">' + esc(APPT_ST[a.status] || a.status) + '</span>' + tm + '</td>' +
        '<td class="ops"><span class="opline">' + ords + callBtn + adoptBtn + noshowBtn + '</span>' +
        '<span class="opline">' + requeueBtn + doneBtn + '</span></td></tr>';
    }).join('') + '</tbody></table>')
    : '<div class="empty">今日暂无待诊患者。<br>现场登记请到「预约管理」，患者也可通过预约页自助预约。</div>';
}
/* 叫号 / 改状态；动作后刷新当前打开的面板与卡片副标题 */
async function afterApptChange() {
  if ($('mCall').classList.contains('show')) await refreshCallPanel();
  if ($('mBoard').classList.contains('show')) await refreshBoard();
  await refreshHomeSubs();
  loadQueue();
}
async function apptCall(id) {
  const fd = new FormData(); fd.append('id', id);
  const j = await fetch(A + 'appt_call', { method: 'POST', body: fd }).then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { alert('❌ ' + ((j && j.error) || '叫号失败')); return; }
  /* 播报走服务端拼好的文本，前端不重复拼装，避免姓名/号位口径分叉 */
  speakText(j.speak || '');
  await afterApptChange();
}
/* 调序：上移/下移/置顶/置末，服务端只换同日期同时段活跃号的号序 */
async function apptReorder(id, dir) {
  const fd = new FormData(); fd.append('id', id); fd.append('dir', dir);
  const j = await fetch(A + 'appt_reorder', { method: 'POST', body: fd }).then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { alert('❌ ' + ((j && j.error) || '调序失败')); return; }
  await afterApptChange();
}
/* 重新排队：过号/取消的号拿到该时段末尾新号；过号次数多时提示，但不阻断 */
async function apptRequeue(id, noshowCnt) {
  const tip = Number(noshowCnt || 0) >= 3 ? ('该患者今日已过号 ' + noshowCnt + ' 次，确认重新排队？') : '重新排队将获得该时段末尾的新号，确认？';
  if (!confirm(tip)) return;
  const fd = new FormData(); fd.append('id', id);
  const j = await fetch(A + 'appt_requeue', { method: 'POST', body: fd }).then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { alert('❌ ' + ((j && j.error) || '重新排队失败')); return; }
  await afterApptChange();
}
/* 改预约状态；「完成」优先走 finish_visit（同时结束 visits 与 appointments，不留悬空就诊）。
 * 历史预约没有 visit_id（未走过接诊流程）→ 退回原 appt_set_status，仅置预约状态。 */
async function apptSetStatus(id, status, suggest) {
  if (status === 'noshow') {
    const msg = suggest ? '该患者叫号已超时，标记为过号？（过号后可在队列里「重新排队」拿新号）' : '标记为过号？（过号后可在队列里「重新排队」拿新号）';
    if (!confirm(msg)) return;
  }
  if (status === 'done') {
    /* 实时取该预约的 visit_id（接口 SELECT * 已含此字段），避免用缓存里的过期值 */
    const ja = await fetch(A + 'appt_admin_list').then(r => r.json()).catch(() => null);
    const row = ((ja && ja.ok && ja.list) || []).find(a => Number(a.id) === Number(id));
    const vid = (row && row.visit_id) ? Number(row.visit_id) : 0;
    if (vid) {
      const fv = new FormData(); fv.append('visit_id', vid);
      const jv = await fetch(A + 'finish_visit', { method: 'POST', body: fv }).then(r => r.json()).catch(() => null);
      if (!jv || !jv.ok) { alert('❌ ' + ((jv && jv.error) || '完成就诊失败')); return; }
      await afterApptChange();
      return;
    }
  }
  const fd = new FormData(); fd.append('id', id); fd.append('status', status);
  const j = await fetch(A + 'appt_set_status', { method: 'POST', body: fd }).then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { alert('❌ ' + ((j && j.error) || '操作失败')); return; }
  await afterApptChange();
}
/* 工作汇总面板 */
async function openSummaryPanel() { $('mSummary').classList.add('show'); await loadSummary(); }
async function loadSummary() {
  const dv = $('sumDate').value;
  const j = await fetch(A + 'work_summary' + (dv ? ('&date=' + encodeURIComponent(dv)) : '')).then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { $('sumBody').innerHTML = '<div class="empty">加载失败：' + esc((j && j.error) || '接口异常') + '</div>'; return; }
  if (!dv) $('sumDate').value = j.date; /* 用服务端日期回填，避免前端时区偏差 */
  const v = j.visits || {}, ap = j.appts || {};
  const kpi = [
    ['接诊人次', (v.total || 0) + ' 人次'],
    ['已完成人次', (v.done || 0) + ' 人次'],
    ['收入合计', money(v.revenue)],
    ['新增患者', (v.new_patients || 0) + ' 人'],
    ['预约总数', (ap.total || 0) + ' 条'],
    ['待诊预约', (ap.pending || 0) + ' 条'],
    ['已叫号', (ap.called || 0) + ' 条'],
    ['已完成预约', (ap.done || 0) + ' 条'],
  ];
  const tr = j.trend7 || [];
  const mx = Math.max.apply(null, tr.map(x => Number(x.revenue) || 0).concat([1]));
  const trendHtml = tr.length ? tr.map(x => '<div class="col" title="' + esc(x.date) + '：' + (x.visits || 0) + ' 人次 · ' + money(x.revenue) + '">' +
    '<span class="vl">' + (x.visits || 0) + '</span>' +
    '<span class="bar" style="height:' + Math.max(2, Math.round((Number(x.revenue) || 0) / mx * 70)) + 'px"></span>' +
    '<span>' + esc(String(x.date || '').slice(5)) + '</span></div>').join('') : '<div class="empty">无数据</div>';
  const distHtml = (arr, labelKey, valKey) => {
    if (!arr.length) return '<div class="empty">当日无记录</div>';
    const m0 = Math.max.apply(null, arr.map(x => Number(x[valKey]) || 0).concat([1]));
    return arr.map(x => '<div class="dist"><span class="lbl" title="' + esc(x[labelKey]) + '">' + esc(x[labelKey]) + '</span>' +
      '<span class="track"><span class="bar" style="width:' + Math.max(1, Math.round((Number(x[valKey]) || 0) / m0 * 100)) + '%"></span></span>' +
      '<span class="val">' + (x[valKey] || 0) + '</span></div>').join('');
  };
  $('sumBody').innerHTML =
    '<div class="sec">' + esc(j.date) + ' 核心数据</div>' +
    '<div class="kpi2">' + kpi.map(k => '<div><b>' + k[1] + '</b><span>' + k[0] + '</span></div>').join('') + '</div>' +
    '<div class="sec">预约状态明细</div>' +
    '<div style="font-size:12px;color:#66707a;line-height:1.9">取消 ' + (ap.cancelled || 0) + ' 条 · 过号 ' + (ap.noshow || 0) + ' 条 · 就诊中 ' + (ap.in_visit || 0) + ' 条</div>' +
    '<div class="sec">近 7 日趋势（柱高＝收入，数字＝人次）</div>' +
    '<div class="trend">' + trendHtml + '</div>' +
    '<div class="row2"><div><div class="sec">按医生分布（当日就诊人次）</div>' + distHtml(j.by_doctor || [], 'doctor', 'visits') + '</div>' +
    '<div><div class="sec">按时段分布（人次 / 预约条数）</div>' + (j.by_period || []).map(x =>
      '<div class="dist"><span class="lbl">' + esc(x.period) + '</span><span class="track"><span class="bar" style="width:' +
      Math.max(1, Math.round((Number(x.visits) || 0) / Math.max.apply(null, (j.by_period || []).map(y => Number(y.visits) || 0).concat([1])) * 100)) +
      '%"></span></span><span class="val">' + (x.visits || 0) + ' / ' + (x.appts || 0) + '</span></div>').join('') + '</div></div>';
}
/* 预约看板：今日预约按上午/下午分组 */
async function openApptBoard() { $('mBoard').classList.add('show'); await refreshBoard(); }
async function refreshBoard() {
  const j = await fetch(A + 'appt_admin_list').then(r => r.json()).catch(() => null);
  if (!j || !j.ok) { $('boardBody').innerHTML = '<div class="empty">加载失败：' + esc((j && j.error) || '接口异常') + '</div>'; return; }
  const list = j.list || [];
  if (!list.length) {
    $('boardBody').innerHTML = '<div class="empty">今日暂无预约。<br>可在「预约管理」登记现场/电话预约，或由患者通过预约页自助预约。</div>';
    return;
  }
  const groups = {};
  list.forEach(a => { const k = a.time_period || '未标注时段'; (groups[k] = groups[k] || []).push(a); });
  $('boardBody').innerHTML = Object.keys(groups).map(k => '<div class="sec">' + esc(k) + ' · ' + groups[k].length + ' 条</div>' +
    '<table><thead><tr><th>号</th><th>时段</th><th>姓名</th><th>状态</th><th>来源</th><th>操作</th></tr></thead><tbody>' +
    groups[k].sort((x, y) => (x.queue_no || 0) - (y.queue_no || 0)).map(a => '<tr>' +
      '<td><span class="no">' + esc(a.queue_no) + '</span></td>' +
      '<td>' + esc(a.time_slot || '未标注') + '</td>' +
      '<td>' + esc(a.name) + '</td>' +
      '<td><span class="ast ' + esc(a.status) + '">' + esc(APPT_ST[a.status] || a.status) + '</span></td>' +
      '<td>' + esc(a.source || '未记录') + '</td>' +
      '<td class="ops">' +
        '<button class="btn primary sm"' + (a.status === 'pending' ? '' : ' disabled') + ' onclick="apptCall(' + a.id + ')">📢 叫号</button>' +
        '<button class="btn green sm"' + (['pending', 'called'].includes(a.status) ? '' : ' disabled') + ' onclick="apptAdopt(' + a.id + ',&#39;mBoard&#39;)">🩺 接诊</button>' +
        '<button class="btn green sm"' + (a.status === 'in_visit' ? '' : ' disabled') + ' onclick="apptSetStatus(' + a.id + ',&#39;done&#39;)">✅ 完成</button>' +
      '</td></tr>').join('') + '</tbody></table>').join('');
}

/* ---------- 打开接诊 ---------- */
async function openVisit(vid) {
  const r = await fetch(A + 'get_opd&visit_id=' + vid); const j = await r.json();
  if (!j.ok) { alert(j.error || '加载失败'); return; }
  CUR.visit = vid; CUR.patient = j.patient; CUR.record = j.record; CUR.rx = j.prescriptions || {};
  /* 患者历史面板与角标一次拉齐：面板内容与 tabHistN 计数同源，避免两处口径不一致 */
  loadPtHist();
  window._rxDoses = { chinese: (CUR.rx.chinese && CUR.rx.chinese.doses) || 7 }; /* 中药剂数（整方属性，默认 7 剂） */
  loadHerbSuppliers(); /* 药材价格源下拉 */
  const p = j.patient;
  $('ptbar').innerHTML = `<span class="gavic">${p.gender === '女' ? '♀' : '♂'}</span><b>${esc(p.name)}</b>
    <span class="meta">${esc(p.gender)} · ${esc(p.age)}岁 · ${esc(p.phone || p.archive_no || '')}</span>
    <span class="doc-chip">施宣赫 - 中医科</span><span class="fee" style="cursor:pointer" title="点击修改挂号费" onclick="editRegFee()">挂号费 <b id="ptFee">¥${(+p.reg_fee).toFixed(2)}</b></span>
    <span class="paytype">自费</span>
    <button class="btn outline sm" title="编辑患者档案" onclick="openEditPt()">✏️</button>
    ${p.case_id ? `<a class="btn outline sm" style="color:#00b578;border-color:#00b578" href="case.php?id=${p.case_id}">进入医案 →</a>` : ''}
    <span class="actions">
      <button class="btn primary sm" onclick="saveOpd()">保存</button>
      <button class="btn outline sm" onclick="cancelOpd()">取消</button>
      <button class="btn outline sm" onclick="printOpd()">🖨 打印</button>
    </span>`;
  $('recForm').style.display = 'block';
  const rec = j.record || {};
  $('f_cc').value = rec.chief_complaint || ''; $('f_pi').value = rec.present_illness || '';
  $('f_al').value = rec.allergy_history || p.allergy || '';
  peFill(rec.physical_exam || '');
  try { const ins = JSON.parse(rec.inspection || '{}');
    $('in_face').value = ins.face || ''; $('in_tb').value = ins.tongue_body || ''; $('in_tc').value = ins.tongue_coat || '';
  } catch (e) {}
  loadLabImages();
  $('f_dx').value = rec.diagnosis || ''; $('f_notes').value = rec.notes || '';
  window._aux = JSON.parse(rec.auxiliary_exam || '[]'); window._trt = JSON.parse(rec.treatments || '[]');
  tcmRestore(rec.tcm_checklist || null);
  dentalRestore(rec.dental_chart || null);
  renderAux(); renderTrt(); renderRx();
  $('aiResult').innerHTML = '<p class="hint">未运行。点击上方按钮生成鉴别诊断。</p>';
  window._aiData = {}; window._aiHtml = {}; window._aiAdopted = {}; window._aiVisit = null;
  renderQueue();
}
/* 体格检查三项（体温/血压/心率）与文本互转 */
function peCompose() {
  const t = $('pe_t').value.trim(), b = $('pe_bp').value.trim(), h = $('pe_hr').value.trim();
  const seg = [];
  if (t) seg.push('体温 ' + t + 'C');
  if (b) seg.push('血压 ' + b + 'mmhg');
  if (h) seg.push('心率 ' + h + 'bpm');
  return seg.join('  ');
}
function peFill(txt) {
  const m = { t: (txt.match(/体温\s*([\d.]+)/i) || [])[1], b: (txt.match(/血压\s*([\d/]+)/i) || [])[1], h: (txt.match(/心率\s*([\d.]+)/i) || [])[1] };
  $('pe_t').value = m.t || ''; $('pe_bp').value = m.b || ''; $('pe_hr').value = m.h || '';
  if (!m.t && !m.b && !m.h && txt) $('pe_t').value = txt; /* 旧自由文本兜底 */
}

/* ---------- 保存 / 取消 ---------- */
function collectRx() {
  const out = [];
  for (const t of ['western', 'infusion', 'chinese', 'external']) {
    (window['_rx_' + t] || []).forEach(it => {
      const copy = Object.assign({ type: t }, it);
      if (t === 'chinese') copy.doses = (window._rxDoses && window._rxDoses.chinese) || 7; /* 剂数随首味上传，后端提取为整方属性 */
      out.push(copy);
    });
  }
  return out;
}
function opdForm() {
  tcmReplaceBlock(); /* 四诊勾选自动写入现病史（替换式，幂等不重复） */
  const fd = new FormData();
  fd.append('visit_id', CUR.visit);
  fd.append('chief_complaint', $('f_cc').value); fd.append('present_illness', $('f_pi').value);
  fd.append('allergy_history', $('f_al').value); fd.append('physical_exam', peCompose());
  fd.append('diagnosis', $('f_dx').value); fd.append('notes', $('f_notes').value);
  fd.append('auxiliary_exam', JSON.stringify(window._aux || [])); fd.append('treatments', JSON.stringify(window._trt || []));
  const ins = {};
  if ($('in_face').value.trim()) ins.face = $('in_face').value.trim();
  if ($('in_tb').value.trim()) ins.tongue_body = $('in_tb').value.trim();
  if ($('in_tc').value.trim()) ins.tongue_coat = $('in_tc').value.trim();
  fd.append('inspection', JSON.stringify(ins));
  fd.append('rx_items', JSON.stringify(collectRx()));
  fd.append('herb_src', sessionStorage.getItem('herbSrc') || ''); /* 价格来源随单上报：后端据此取价并回报出处 */
  const tcm = tcmCollect(); if (tcm) fd.append('tcm_checklist', JSON.stringify(tcm));
  const den = dentalCollect(); if (den) fd.append('dental_chart', JSON.stringify(den));
  return fd;
}
async function saveOpd() {
  if (!CUR.visit) return alert('未选择患者');
  /* 保存前再核一次库存：缺货项收费后无法发药，给医生一次反悔机会（不硬拦，可先存草稿） */
  await runStockCheck();
  const short = (_stkLast && (_stkLast.items || []).filter(x => !x.enough)) || [];
  if (short.length) {
    const msg = short.map(x => `· ${x.name || ('#' + x.drug_id)} 需 ${x.need}${x.unit || ''}，现有 ${x.stock === undefined ? '—' : x.stock}${x.unit || ''}`).join('\n');
    if (!confirm('以下药品库存不足，收费后无法发药：\n' + msg + '\n\n仍要保存处方吗？')) return;
  }
  const r = await fetch(A + 'save_opd', { method: 'POST', body: opdForm() }); const j = await r.json();
  if (j.ok) {
    /* 保存成功 ≠ 计价成功：未定价条目与缺剂数的处方由后端点名回报，这里必须照抄出来，
       否则患者拿着 0 元的中药方走了，收款处也看不出少了什么。 */
    const h = j.herb || {};
    const zero = h.zero || [], noArc = h.no_archive || [], noDoses = h.no_doses || [];
    let msg = '已保存，合计 ¥' + (+j.total).toFixed(2);
    if (zero.length) msg += '\n\n⚠ 未定价 ' + zero.length + ' 味（按 0 元计）：' + zero.join('、');
    if (noArc.length) msg += '\n⚠ 无饮片档案 ' + noArc.length + ' 味（发药会卡）：' + noArc.slice(0, 8).join('、') + (noArc.length > 8 ? '…' : '');
    if (noDoses.length) msg += '\n⚠ 中药处方缺剂数，按 1 剂计费';
    if (h.filled) msg += '\n（已按价格来源自动补价 ' + h.filled + ' 味）';
    /* 费用有没有被这次保存改动，也要说清楚：没有处方明细的就诊（历史导入型）会保留原费用，
       页面上不写明，柜台会以为合计是按新处方重算出来的。 */
    const kept = j.fee_kept || [];
    if (kept.length) {
      const cn = { herb: '中药费', drug: '西药费', treat: '治疗费' };
      msg += '\n（本次未提交' + kept.map(k => cn[k] || k).join('、') + '，按原值保留）';
    }
    if (j.rx_cleared) msg += '\n（处方已清空，中药/西药费按 0 计）';
    alert(msg);
    loadQueue();
  } else alert(j.error || '保存失败');
}
async function cancelOpd() {
  if (!CUR.visit) return;
  if (!confirm('放弃当前修改并重新载入？')) return;
  await openVisit(CUR.visit);
}

/* ---------- 辅助检查/治疗 ---------- */
function renderAux() {
  $('auxRows').innerHTML = (window._aux || []).map((a, i) =>
    `<div class="auxline">${esc(a.name)} <input class="times" type="number" value="${a.times || 1}" onchange="window._aux[${i}].times=+this.value;calcTotals()"> 次
     <span class="price">¥${(+a.price * (a.times || 1)).toFixed(2)}</span>
     <button class="del" onclick="window._aux.splice(${i},1);renderAux()">✕</button></div>`).join('');
}
function renderTrt() {
  $('trtRows').innerHTML = (window._trt || []).map((a, i) =>
    `<div class="auxline">${esc(a.name)} <input class="times" type="number" value="${a.times || 1}" onchange="window._trt[${i}].times=+this.value;calcTotals()"> 次
     <span class="price">¥${((+a.price || 0) * (+a.times || 1)).toFixed(2)}</span>
     <button class="del" onclick="window._trt.splice(${i},1);renderTrt()">✕</button></div>`).join('');
}
async function auxSearch(kw) {
  if (!kw) return; const r = await fetch(A + 'search_proc&kw=' + encodeURIComponent(kw)); const j = await r.json();
  showDd($('f_aux'), (j.procs || []).map(p => ({ label: `${p.name} ¥${(+p.price).toFixed(2)}`, fn: () => {
    (window._aux = window._aux || []).push({ name: p.name, price: +p.price, times: 1 }); renderAux(); $('f_aux').value = '';
  }})));
}
async function trtSearch(kw) {
  if (!kw) return; const r = await fetch(A + 'search_proc&kw=' + encodeURIComponent(kw)); const j = await r.json();
  showDd($('f_trt'), (j.procs || []).map(p => ({ label: `${p.name} ¥${(+p.price).toFixed(2)}`, fn: () => {
    (window._trt = window._trt || []).push({ name: p.name, price: +p.price, times: 1 }); renderTrt(); $('f_trt').value = '';
  }})));
}
function showDd(input, opts) {
  let dd = input.parentElement.querySelector('.dd-list'); if (dd) dd.remove();
  if (!opts.length) return;
  dd = document.createElement('div'); dd.className = 'dd-list';
  opts.forEach(o => { const d = document.createElement('div'); d.textContent = o.label; d.onclick = () => { o.fn(); dd.remove(); }; dd.appendChild(d); });
  input.parentElement.appendChild(dd);
  const close = e => { if (!dd.contains(e.target) && e.target !== input) { dd.remove(); document.removeEventListener('click', close); } };
  document.addEventListener('click', close);
}

/* ---------- 处方签（西药/输液/中药） ---------- */
const FREQS = ['qd', 'bid', 'tid', 'q8h', 'q12h', 'qn', 'prn', 'st'];
const DOSE_UNITS = ['片', '粒', '枚', '袋', '支', 'g', 'ml'];
const QTY_UNITS = { western: ['盒', '瓶', '袋', '支', '片'], infusion: ['瓶', '袋', '支'], chinese: ['g'], external: ['次'] };
const RX_TITLE = { western: '西药处方', infusion: '输液处方', chinese: '中药处方', external: '外治处方' };
/* 外治六型：贴/针/灸/罐/痧/推（与 ABC 外治处方同一套手法口径） */
const EXTERNAL_METHODS = ['针', '灸', '罐', '痧', '推', '贴'];
let _openSheets = { western: false, infusion: false, chinese: false, external: false };

function selHtml(opts, cur, onchange) {
  return `<select onchange="${onchange}">` + opts.map(o => `<option ${o === cur ? 'selected' : ''}>${o}</option>`).join('') + '</select>';
}
function stepHtml(t, i, key, unitKey, units) {
  const it = window['_rx_' + t][i];
  return `<span class="step">
    <button type="button" onclick="stepDose('${t}',${i},'${key}',-1)">−</button>
    <input value="${esc(it[key] ?? '')}" onchange="window._rx_${t}[${i}].${key}=this.value;calcTotals()">
    <button type="button" onclick="stepDose('${t}',${i},'${key}',1)">＋</button>
    ${selHtml(units, it[unitKey] || units[0], `window._rx_${t}[${i}].${unitKey}=this.value`)}
  </span>`;
}
function stepDose(t, i, key, d) {
  const arr = window['_rx_' + t]; const v = (parseFloat(arr[i][key]) || 0) + d;
  if (v < 0) return;
  arr[i][key] = String(v); renderRx();
}
function rxSheet(t) {
  const items = window['_rx_' + t] || (window['_rx_' + t] = []);
  /* 小计与后端 lib/fee.php fee_line_amount 同式：中药乘剂数，其余单价×数量。
     原先这里没乘剂数，7 剂方的页面合计只有实际金额的 1/7，收费员看到的应收比库里少一大截。 */
  const DOSES = (window._rxDoses && window._rxDoses.chinese) || 7;
  const sub = items.reduce((s, it) => s + (+it.price || 0) * (+it.qty || 0) * (t === 'chinese' ? DOSES : 1), 0);
  const dosesHtml = t === 'chinese'
    ? `<label style="font-size:12px;color:#8a6d1a;display:flex;align-items:center;gap:3px;white-space:nowrap">剂数<input type="number" min="1" max="100" value="${(window._rxDoses && window._rxDoses.chinese) || 7}" onchange="window._rxDoses=window._rxDoses||{};window._rxDoses.chinese=Math.max(1,parseInt(this.value)||7);renderRx();calcTotals()" style="width:46px;padding:2px 4px;border:1px solid #e8d99a;border-radius:4px;font:inherit;text-align:center"></label>
      <label style="font-size:12px;color:#8a6d1a;display:flex;align-items:center;gap:3px;white-space:nowrap">价格来源<select id="herbSrc" onchange="applyHerbPrices(this.value)" style="padding:2px 4px;border:1px solid #e8d99a;border-radius:4px;font:inherit;min-width:132px"><option value=""${(typeof sessionStorage === 'undefined' || !sessionStorage.getItem('herbSrc') || sessionStorage.getItem('herbSrc') === '0') ? ' selected' : ''}>默认（字典价兜底）</option><option value="none"${(typeof sessionStorage !== 'undefined' && sessionStorage.getItem('herbSrc') === 'none') ? ' selected' : ''}>不计价（全归零）</option>${(window._herbSuppliers || []).map(s => `<option value="${s}"${(typeof sessionStorage !== 'undefined' && sessionStorage.getItem('herbSrc')) === s ? ' selected' : ''}>${s} 价格</option>`).join('')}</select></label>`
    : '';
  return `<div class="rxsheet" id="sheet_${t}">
    <div class="hd"><span class="rxtag">${RX_TITLE[t].replace('处方','')}</span><span class="free">已免费</span>
      ${dosesHtml}
      <button class="btn outline sm addrow" onclick="addRxRow('${t}')">＋ 添加药行</button>
      <span class="rxsub">小计 ¥${sub.toFixed(2)}</span>
      ${t === 'chinese' ? `<span id="herbZero" class="hint" style="margin-left:8px"></span>` : ''}</div>
    ${rxTable(t, items)}
    <div class="rxtotal-row">合计 <b>¥${sub.toFixed(2)}</b></div>
    ${t === 'external' ? '' : `<div class="dd"><input id="dd_${t}" class="dd-input" placeholder="＋ 输入药名" oninput="drugSearch('${t}')" autocomplete="off" style="width:100%;padding:7px 8px;border:0;background:transparent;font:inherit;outline:none;color:#bbb"></div>`}</div>`;
}
function rxTable(t, items) {
  if (t === 'chinese') {
    return `<table class="rx"><tr><th>序号</th><th>药名</th><th>克数</th><th>炮制</th><th>特殊煎法</th><th>单价</th><th>金额</th><th></th></tr>${
      items.map((it, i) => `<tr><td>${i + 1}</td>
      <td><div style="display:flex;align-items:center;gap:4px"><input style="flex:1;width:auto;min-width:0" value="${esc(it.name ?? '')}" onchange="window._rx_chinese[${i}].name=this.value"><span data-stk="1" data-stk-t="chinese" data-stk-i="${i}">${stkBadge(it)}</span><button class="btn gray sm" title="查说明书" onclick="kbLookup(window._rx_chinese[${i}].name,'')">📖</button></div></td>
      <td>${stepHtml('chinese', i, 'qty', 'qty_unit', QTY_UNITS.chinese)}</td>
      <td><input value="${esc(it.prep ?? '')}" onchange="window._rx_chinese[${i}].prep=this.value" placeholder="清炒/蜜炙…"></td>
      <td><input value="${esc(it.decoct ?? '')}" onchange="window._rx_chinese[${i}].decoct=this.value" placeholder="先煎/后下…"></td>
      <td style="width:60px"><input value="${esc(it.price ?? '')}" onchange="window._rx_chinese[${i}].price=this.value;calcTotals()"></td>
      <td>¥${((+it.price || 0) * (+it.qty || 0) * ((window._rxDoses && window._rxDoses.chinese) || 7)).toFixed(2)}</td>
      <td><button class="btn gray sm" onclick="window._rx_chinese.splice(${i},1);renderRx()">删</button></td></tr>`).join('')}</table>`;
  }
  if (t === 'infusion') {
    return `<table class="rx"><tr><th>序号</th><th>药品</th><th>溶媒</th><th>滴速</th><th>频次</th><th>单次剂量</th><th>天数</th><th>开药量</th><th>金额</th><th></th></tr>${
      items.map((it, i) => `<tr><td>${i + 1}</td>
      <td><div style="display:flex;align-items:center;gap:4px"><input style="flex:1;width:auto;min-width:0" value="${esc(it.name ?? '')}" onchange="window._rx_infusion[${i}].name=this.value"><span data-stk="1" data-stk-t="infusion" data-stk-i="${i}">${stkBadge(it)}</span><button class="btn gray sm" title="查说明书" onclick="kbLookup(window._rx_infusion[${i}].name,window._rx_infusion[${i}].spec||'')">📖</button></div></td>
      <td><input value="${esc(it.solvent ?? '')}" onchange="window._rx_infusion[${i}].solvent=this.value" placeholder="0.9%NS 250ml"></td>
      <td style="width:70px"><input value="${esc(it.drip ?? '')}" onchange="window._rx_infusion[${i}].drip=this.value" placeholder="40滴/分"></td>
      <td style="width:80px">${selHtml(FREQS, it.freq || 'qd', `window._rx_infusion[${i}].freq=this.value`)}</td>
      <td style="width:150px">${stepHtml('infusion', i, 'dose', 'dose_unit', DOSE_UNITS)}</td>
      <td style="width:50px"><input value="${esc(it.days ?? '')}" onchange="window._rx_infusion[${i}].days=this.value"></td>
      <td style="width:110px">${stepHtml('infusion', i, 'qty', 'qty_unit', QTY_UNITS.infusion)}</td>
      <td>¥${((+it.price || 0) * (+it.qty || 0)).toFixed(2)}</td>
      <td><button class="btn gray sm" onclick="window._rx_infusion.splice(${i},1);renderRx()">删</button></td></tr>`).join('')}</table>`;
  }
  if (t === 'external') {
    /* 外治不是药，没有克数/用法/频次，只有「做什么手法、在哪做、几次、多少钱」。
       次数与 qty 同步写，让合计沿用同一套计价口径（避免两套算法对不上）。 */
    return `<table class="rx"><tr><th>序号</th><th>治疗项目</th><th>穴位/部位</th><th>手法</th><th>次数</th><th>单价</th><th>金额</th><th></th></tr>${
      items.map((it, i) => `<tr><td>${i + 1}</td>
      <td><input value="${esc(it.name ?? '')}" onchange="window._rx_external[${i}].name=this.value" placeholder="针灸/艾灸/拔罐/推拿/刮痧/贴敷"></td>
      <td><input value="${esc(it.point ?? '')}" list="acupointDl" onchange="window._rx_external[${i}].point=this.value" onfocus="_loadAcupoints()" placeholder="穴位或部位（可从标准穴位选）"></td>
      <td>${selHtml(EXTERNAL_METHODS, it.method || '针', `window._rx_external[${i}].method=this.value`)}</td>
      <td style="width:56px"><input value="${esc(it.times ?? 1)}" onchange="window._rx_external[${i}].times=this.value;window._rx_external[${i}].qty=this.value;calcTotals()"></td>
      <td style="width:70px"><input value="${esc(it.price ?? '')}" onchange="window._rx_external[${i}].price=this.value;calcTotals()"></td>
      <td>¥${((+it.price || 0) * (+it.qty || +it.times || 1)).toFixed(2)}</td>
      <td><button class="btn gray sm" onclick="window._rx_external.splice(${i},1);renderRx()">删</button></td></tr>`).join('')}</table>`;
  }
  /* western */
  return `<table class="rx"><tr><th>序号</th><th>药名(规格)</th><th>用法</th><th>频次</th><th>单次剂量</th><th>天数</th><th>开药量</th><th>金额</th><th></th></tr>${
    items.map((it, i) => `<tr><td>${i + 1}</td>
    <td><div style="display:flex;align-items:center;gap:4px"><input style="flex:1;width:auto;min-width:0" value="${esc((it.name ?? '') + (it.spec ? '（' + it.spec + '）' : ''))}" onchange="window._rx_western[${i}].name=this.value"><span data-stk="1" data-stk-t="western" data-stk-i="${i}">${stkBadge(it)}</span><button class="btn gray sm" title="查说明书" onclick="kbLookup(window._rx_western[${i}].name,window._rx_western[${i}].spec||'')">📖</button></div></td>
    <td style="width:70px"><input value="${esc(it.usage ?? '')}" onchange="window._rx_western[${i}].usage=this.value" placeholder="口服"></td>
    <td style="width:80px">${selHtml(FREQS, it.freq || 'qd', `window._rx_western[${i}].freq=this.value`)}</td>
    <td style="width:150px">${stepHtml('western', i, 'dose', 'dose_unit', DOSE_UNITS)}</td>
    <td style="width:50px"><input value="${esc(it.days ?? '')}" onchange="window._rx_western[${i}].days=this.value"></td>
    <td style="width:110px">${stepHtml('western', i, 'qty', 'qty_unit', QTY_UNITS.western)}</td>
    <td>¥${((+it.price || 0) * (+it.qty || 0)).toFixed(2)}</td>
    <td><button class="btn gray sm" onclick="window._rx_western.splice(${i},1);renderRx()">删</button></td></tr>`).join('')}</table>`;
}
function renderRx() {
  $('rxArea').innerHTML = ['western', 'infusion', 'chinese', 'external'].map(t => {
    if (!_openSheets[t] && !(CUR.rx && CUR.rx[t]) && !window['_rx_' + t]) return '';
    if (!window['_rx_' + t]) window['_rx_' + t] = (CUR.rx[t] && CUR.rx[t].items) || [];
    _openSheets[t] = true;
    return rxSheet(t);
  }).join('');
  ['western', 'infusion', 'chinese', 'external'].forEach(t => { const el = $('dd_' + t); if (el) window.attachSpeech(el); });
  herbZeroHint(); /* 未定价条目点名：0 元方子不许静悄悄保存 */
  calcTotals();
}
/* 药材价格源：加载供应商下拉 + 按供应商批量匹配价格 */
async function loadHerbSuppliers() {
  try {
    const r = await fetch(A + 'herb_suppliers'); const j = await r.json();
    if (!j.ok) return;
    window._herbSuppliers = j.suppliers || [];
    const saved = sessionStorage.getItem('herbSrc');
    if (saved && saved !== '0' && window._herbSuppliers.includes(saved)) applyHerbPrices(saved); /* 恢复上次价格源 */
    renderRx(); /* 重建下拉选项 */
  } catch (e) {}
}
/* 药材取价：价格来源为空 = 按字典价兜底（不是「不计价」），选供应商 = 按该家报价。
   原先空来源直接 items.forEach(it => it.price = 0)，把「没选来源」当成「这味药没价」，
   整方按 0 元存库、患者拿着 0 元的方子走了也没人报错（线上 91 条里 79 条 0 元）。
   现在每味都记 price_src（报价/他行/字典/未定价），取不到价的在表头点名，让人看得见。 */
async function applyHerbPrices(supplier) {
  sessionStorage.setItem('herbSrc', supplier || '');
  const items = window['_rx_chinese'] || [];
  if (supplier === 'none') { items.forEach(it => { it.price = 0; it.price_src = 'none'; }); renderRx(); return; }
  const names = [...new Set(items.map(x => (x.name || '').trim()).filter(Boolean))];
  if (!names.length) { renderRx(); return; }
  try {
    const fd = new FormData();
    fd.append('supplier', supplier || ''); fd.append('names', JSON.stringify(names));
    const r = await fetch(A + 'herb_price_batch', { method: 'POST', body: fd }); const j = await r.json();
    if (!j.ok) return;
    const prices = j.prices || {}, meta = j.meta || {};
    items.forEach(it => {
      const n = (it.name || '').trim();
      if (!n) return;
      if (prices[n] !== undefined) {
        it.price = prices[n]; it.price_src = (meta[n] || {}).src || '';
        if ((meta[n] || {}).norm) it.price_name = (meta[n] || {}).matched;
      } else it.price_src = 'none';
    });
    if ((j.none || []).length) flash('未定价：' + j.none.join('、') + '（报价表与字典都没有，请先补价）', 1);
  } catch (e) {}
  renderRx();
}
/* 表头未定价点名：保存成功不等于计价成功，0 元条目必须在页面上点名 */
function herbZeroHint() {
  const box = document.getElementById('herbZero');
  if (!box) return;
  const items = window['_rx_chinese'] || [];
  const zero = [...new Set(items.filter(it => (it.name || '').trim() && !(+it.price > 0)).map(it => it.name.trim()))];
  box.innerHTML = zero.length ? '<span style="color:#c0392b">未定价 ' + zero.length + ' 味：' + esc(zero.slice(0, 6).join('、')) + (zero.length > 6 ? '…' : '') + '</span>' : '';
}
function addRxRow(t) {
  (window['_rx_' + t] = window['_rx_' + t] || []);
  if (t === 'chinese') window['_rx_' + t].push({ name: '', qty: 1, qty_unit: 'g', prep: '', decoct: '', price: 0, drug_id: null });
  else if (t === 'infusion') window['_rx_' + t].push({ name: '', solvent: '', drip: '', usage: '静滴', freq: 'qd', dose: '', dose_unit: '支', days: 1, qty: 1, qty_unit: '瓶', price: 0, drug_id: null, spec: '' });
  else if (t === 'external') window['_rx_' + t].push({ name: '', point: '', method: '针', times: 1, qty: 1, price: 0 });
  else window['_rx_' + t].push({ name: '', spec: '', usage: '口服', freq: 'qd', dose: 1, dose_unit: '片', days: 3, qty: 1, qty_unit: '盒', price: 0, drug_id: null });
  _openSheets[t] = true;
  renderRx();
}
function calcTotals() {
  /* 合计金额与服务端同一式子（lib/fee.php）：中药乘剂数，其余单价×数量；外治按次数。
     前端这份只做展示，落库以服务端 fee_compose 为准——但两边必须算出同一个数，
     否则收费员按页面金额收钱、库里记另一个数，退费和对账都会打架。 */
  const DOSES = (window._rxDoses && window._rxDoses.chinese) || 7;
  let g = 0;
  for (const t of ['western', 'infusion', 'chinese', 'external']) {
    const rows = window['_rx_' + t] || [];
    const sub = rows.reduce((s, it) => s + (+it.price || 0) * (+it.qty || 0) * (t === 'chinese' ? DOSES : 1), 0);
    g += sub;
    const el = $('sheet_' + t);
    if (el) el.querySelector('.rxsub').textContent = '小计 ¥' + sub.toFixed(2);
  }
  (window._aux || []).forEach(a => g += (+a.price || 0) * (+a.times || 1));
  (window._trt || []).forEach(a => g += (+a.price || 0) * (+a.times || 1));
  $('grandTotal').textContent = '¥' + g.toFixed(2);
  scheduleStockCheck(); /* 处方变动即触发库存预检（去抖），保证告警条与徽标实时 */
  scheduleRuleCheck(); /* 同时做规则审核预检，命中硬规则提前告知 */
}
document.querySelectorAll('#rxTabs button[data-t]').forEach(b => b.onclick = () => {
  _openSheets[b.dataset.t] = true;
  if (!window['_rx_' + b.dataset.t]) addRxRow(b.dataset.t); else renderRx();
});

/* 药品/诊断搜索下拉 */
async function diagSearch(kw) {
  if (!kw || kw.length < 2) return;
  const r = await fetch(A + 'search_diag&kw=' + encodeURIComponent(kw)); const j = await r.json();
  showDd($('f_dx'), (j.diags || []).map(d => ({ label: `${d.name || d.name_tcm} ${d.icd_code} [${d.category === 'TCM' ? '中医' : '西医'}]`, fn: () => {
    $('f_dx').value = ($('f_dx').value ? $('f_dx').value.replace(/[；;]?\s*$/, '；') : '') + (d.name || d.name_tcm) + '；';
  }})));
}
async function drugSearch(t) {
  const inputId = 'dd_' + t;
  const input = $(inputId); const kw = input.value.trim();
  if (!kw) return;
  const r = await fetch(A + 'search_drug&kw=' + encodeURIComponent(kw)); const j = await r.json();
  showDd(input, (j.drugs || []).map(d => ({
    /* 下拉直接标注库存与预警：缺货/低库存/近效期一眼可见，选药前就能判断 */
    label: `${d.name} ${d.spec} ¥${(+d.price).toFixed(2)} · 库存 ${(+d.stock).toFixed(0)}${d.unit || ''}`
      + ((d.alerts && d.alerts.length) ? ' 【' + d.alerts.join('/') + '】' : ''),
    fn: () => {
      const it0 = { drug_id: d.id, name: d.name, spec: d.spec, usage: d.default_usage, freq: d.default_freq, dose: '', dose_unit: t === 'chinese' ? 'g' : '片', days: 3, qty: 1, qty_unit: (QTY_UNITS[t] || ['盒'])[0], price: t === 'chinese' ? 0 : +d.price,
        stock: +d.stock || 0, min_stock: +d.min_stock || 0, stock_alerts: d.alerts || [] };
      (window['_rx_' + t] = window['_rx_' + t] || []).push(it0);
      if (t === 'chinese') {
        const src = sessionStorage.getItem('herbSrc');
        if (src) applyHerbPrices(src); /* 按当前价格源自动匹配 */
      }
      renderRx(); input.value = '';
    }
  })));
}

/* 库存徽标：按药品当前库存与阈值给出提示（缺货/低库存/近效期），无预警则不显示 */
function stkBadge(it) {
  const al = it.stock_alerts || [];
  if (!al.length) {
    if (it.stock !== undefined && it.stock !== null && +it.stock <= 0) return '<span class="stk out">缺货</span>';
    return '';
  }
  const out = al.includes('缺货') || al.includes('不足');
  const cls = out ? 'out' : (al.some(a => a.indexOf('低库存') === 0) ? 'low' : 'near');
  return '<span class="stk ' + cls + '" title="当前库存 ' + (+it.stock || 0) + '">' + al.join('/') + '</span>';
}

/* 处方库存预检：把所有已开药品（含模板导入的）送后端核对，聚合到告警条。
 * 只提示不阻断——医生可先保存，缺货项在收费/发药环节仍会被硬拦。 */
let _stkTimer = null, _stkLast = null;
function scheduleStockCheck() {
  if (_stkTimer) clearTimeout(_stkTimer);
  _stkTimer = setTimeout(runStockCheck, 450);
}
async function runStockCheck() {
  const items = collectRx().filter(it => it.drug_id || (it.name || '').trim());
  if (!items.length) { _stkLast = null; renderStockWarn(); return; }
  const fd = new FormData();
  fd.append('items', JSON.stringify(items.map(it => ({ drug_id: it.drug_id || 0, name: it.name || '', qty: it.qty, type: it.type, doses: it.doses }))));
  try {
    const r = await fetch(A + 'rx_stock_check', { method: 'POST', body: fd }); const j = await r.json();
    if (!j.ok) return;
    _stkLast = j;
    /* 把后端结果回写到行上，保证模板导入/手改数量后的徽标也准确 */
    const byId = {}, byName = {};
    (j.items || []).forEach(x => { if (x.drug_id) byId[x.drug_id] = x; if (x.name) byName[x.name] = x; });
    ['western', 'infusion', 'chinese', 'external'].forEach(t => (window['_rx_' + t] || []).forEach(it => {
      const x = byId[it.drug_id] || byName[(it.name || '').trim()]; if (!x) return;
      it.stock = x.stock; it.min_stock = x.min_stock; it.stock_alerts = x.alerts || [];
      if (!x.enough) it.stock_alerts = (it.stock_alerts || []).filter(a => a !== '不足').concat(['不足']);
    }));
    renderStockWarn();
    /* 只刷新徽标文本，不整体重渲染（避免打断输入焦点） */
    document.querySelectorAll('[data-stk]').forEach(el => {
      const t = el.getAttribute('data-stk-t'), i = +el.getAttribute('data-stk-i');
      const it = (window['_rx_' + t] || [])[i]; if (!it) return;
      el.innerHTML = stkBadge(it);
    });
  } catch (e) {}
}
/* ---------- 处方审核规则（十八反十九畏/用量上限/妊娠禁忌/特殊人群） ----------
 * 规则命中即拦截保存（后端硬校验），前端只做提前告知；规则优先级高于 AI 审方。 */
let _ruleTimer = null, _ruleLast = null;
function scheduleRuleCheck() {
  if (_ruleTimer) clearTimeout(_ruleTimer);
  _ruleTimer = setTimeout(runRuleCheck, 500);
}
async function runRuleCheck() {
  const items = collectRx().filter(it => (it.name || '').trim());
  if (!items.length) { _ruleLast = null; renderRuleWarn(); return; }
  const p = CUR.patient || {};
  const age = parseInt(String(p.age || '').replace(/\D/g, ''), 10) || 0;
  const fd = new FormData();
  fd.append('items', JSON.stringify(items.map(it => ({ type: it.type, name: it.name, qty: it.qty }))));
  fd.append('age', age);
  fd.append('gender', p.gender || '');
  fd.append('diagnosis', $('f_dx').value || '');
  try {
    const r = await fetch(A + 'rx_review', { method: 'POST', body: fd }); const j = await r.json();
    if (!j.ok) return;
    _ruleLast = j; renderRuleWarn();
  } catch (e) {}
}
function renderRuleWarn() {
  const el = $('rxRuleWarn'); if (!el) return;
  const hits = (_ruleLast && _ruleLast.hits) || [];
  if (!hits.length) { el.style.display = 'none'; el.className = ''; el.innerHTML = ''; return; }
  const blk = hits.filter(h => h.level === 'block');
  const wrn = hits.filter(h => h.level !== 'block');
  el.className = blk.length ? 'blk' : 'wrn';
  el.style.display = 'block';
  let h = '';
  if (blk.length) h += '<b>⛔ 处方审核未通过（' + blk.length + ' 项硬规则命中，保存会被拒绝）</b>';
  if (wrn.length) h += (h ? '<br>' : '') + '<b>⚠ 提示（' + wrn.length + ' 项）</b>';
  const line = (h0, mark) => `<span class="rt"><em>${mark}</em> ${esc(h0.title)}<br><span style="opacity:.85">${esc(h0.detail)}</span></span>`;
  h += blk.map(x => line(x, '禁')).join('');
  h += wrn.map(x => line(x, '慎')).join('');
  el.innerHTML = h;
}
function renderStockWarn() {
  const el = $('rxStockWarn'); if (!el) return;
  if (!_stkLast || !(_stkLast.items || []).length) { el.style.display = 'none'; el.innerHTML = ''; return; }
  const short = (_stkLast.items || []).filter(x => !x.enough);
  const warns = (_stkLast.items || []).filter(x => (x.alerts || []).length && x.enough);
  let h = '';
  if (short.length) {
    h += '⚠ <b>' + short.length + ' 项库存不足</b>，收费后无法发药：' +
      short.map(x => `${esc(x.name || ('#' + x.drug_id))}（需 ${x.need}，现有 ${x.stock === undefined ? '—' : x.stock}${esc(x.unit || '')}）`).join('、');
  }
  if (warns.length) {
    if (h) h += '<br>';
    h += '· 需关注：' + warns.map(x => `${esc(x.name)}【${esc((x.alerts || []).join('/'))}】`).join('、');
  }
  if (!h) h = '<span class="ok">✔ 已开药品库存均充足</span>';
  el.innerHTML = h; el.style.display = 'block';
}

/* ---------- 穴位字典（外治处方选穴提示） ---------- */
/* 「穴位或部位」此前是纯自由文本，同一条经的穴被写成几种写法，统计按穴聚合不了。
   这里给标准穴位做输入提示：datalist 只在第一次聚焦时加载（一次取全量，几十条不重取），
   仍允许自由填写——阿是穴和非常用部位写不进固定列表。 */
let _acupointsLoaded = false;
async function _loadAcupoints() {
  if (_acupointsLoaded) return;
  try {
    const j = await fetch(A + 'acupoint_list').then(r => r.json());
    if (!j.ok || !j.list) return;
    let dl = document.getElementById('acupointDl');
    if (!dl) { dl = document.createElement('datalist'); dl.id = 'acupointDl'; document.body.appendChild(dl); }
    dl.innerHTML = j.list.map(a => `<option value="${esc(a.name)}">${esc((a.meridian || '') + (a.location ? ' · ' + a.location : ''))}</option>`).join('');
    _acupointsLoaded = true;
  } catch (e) { /* 字典取不到不影响填写，输入框照旧自由输入 */ }
}

/* ---------- 模板体系（病历+处方一体，点选即填，不写库） ---------- */
function flash(msg, bad) {
  const d = document.createElement('div');
  d.textContent = msg;
  d.style.cssText = 'position:fixed;left:50%;top:64px;transform:translateX(-50%);z-index:200;padding:9px 18px;border-radius:5px;font-size:13px;color:#fff;background:' + (bad ? '#c0392b' : '#00b578') + ';box-shadow:0 2px 8px rgba(0,0,0,.2)';
  document.body.appendChild(d);
  setTimeout(() => d.remove(), 2600);
}
async function applyTemplate() {
  $('mTpl').classList.add('show');
  await loadTplList();
}
async function loadTplList() {
  const cat = $('tplCat').value, kw = ($('tplKw').value || '').trim();
  const r = await fetch(A + 'tpl_list&category=' + encodeURIComponent(cat) + '&kw=' + encodeURIComponent(kw));
  const j = await r.json();
  if (!j.ok) return;
  if ($('tplCat').options.length <= 1) {
    (j.categories || []).forEach(c => {
      const o = document.createElement('option'); o.value = c.category; o.textContent = c.category + '（' + c.c + '）';
      $('tplCat').appendChild(o);
    });
    /* 分类候选同步给「存为模板」的联想 */
    const dl = $('ts_cats'); dl.innerHTML = '';
    (j.categories || []).forEach(c => { const o = document.createElement('option'); o.value = c.category; dl.appendChild(o); });
  }
  const rows = j.rows || [];
  if (!rows.length) {
    $('tplList').innerHTML = '<p class="hint" style="padding:14px;text-align:center">暂无模板。先编辑好一份病历，点「存为模板」。</p>';
    return;
  }
  $('tplList').innerHTML = rows.map(t => `<div class="tplrow" onclick="applyTpl(${t.id})">
    <div class="tr-main"><b>${esc(t.name)}</b>${t.category ? `<span class="tr-cat">${esc(t.category)}</span>` : ''}
      <span class="tr-meta">处方 ${t.rx_cnt} 味 · 检查 ${t.aux_cnt} 项 · 治疗 ${t.trt_cnt} 项 · 用过 ${t.use_cnt} 次</span></div>
    <div class="tr-sub">${esc((t.chief_complaint || '').slice(0, 46))}${t.diagnosis ? ' ｜ 诊断：' + esc(t.diagnosis.slice(0, 20)) : ''}</div>
    <button class="tr-del" title="删除模板" onclick="event.stopPropagation();delTpl(${t.id},'${jsq(t.name)}')">✕</button>
  </div>`).join('');
}
/* 点选即填：覆盖病历要点与处方（不弹二次确认，误操作可用「取消」还原） */
async function applyTpl(id) {
  const r = await fetch(A + 'tpl_get&id=' + id); const j = await r.json();
  if (!j.ok) return flash(j.error || '加载失败', 1);
  const t = j.template;
  $('f_cc').value = t.chief_complaint || '';
  $('f_pi').value = t.present_illness || '';
  peFill(t.physical_exam || '');
  const ins = t.inspection || {};
  $('in_face').value = ins.face || ''; $('in_tb').value = ins.tongue_body || ''; $('in_tc').value = ins.tongue_coat || '';
  $('f_dx').value = t.diagnosis || ''; $('f_notes').value = t.notes || '';
  window._aux = t.aux || []; window._trt = t.treatments || [];
  /* 表单内容已被模板整体覆盖：清掉旧处方缓存，未用到的类型置 null 以免渲染空表 */
  CUR.rx = {};
  window._rx_western = null; window._rx_infusion = null; window._rx_chinese = null; window._rx_external = null;
  _openSheets = { western: false, infusion: false, chinese: false, external: false };
  let doses = 7;
  (t.rx_items || []).forEach(it => {
    const ty = it.type || 'western';
    _openSheets[ty] = true;
    const copy = Object.assign({}, it); delete copy.type;
    if (ty === 'chinese' && it.doses) doses = +it.doses;
    (window['_rx_' + ty] = window['_rx_' + ty] || []).push(copy);
  });
  window._rxDoses = { chinese: doses };
  renderAux(); renderTrt(); renderRx();
  $('mTpl').classList.remove('show');
  /* 模板条目按药品字典重新取价（后端做的），查不到字典的会进 unpriced——不提示的话医生
     看到合计 0 也不知道为什么，最后按 0 元收钱。这里明确点名哪几味没定价。 */
  const un = j.unpriced || [];
  if (un.length) flash('已应用模板「' + t.name + '」，但 ' + un.length + ' 味药未入药品字典、价格按 0 计：' + un.join('、') + '（请核对或先补档）', 1);
  else flash('已应用模板「' + t.name + '」，核对后点保存');
}
async function delTpl(id, name) {
  if (!confirm('删除模板「' + name + '」？')) return;
  const fd = new FormData(); fd.append('id', id);
  const r = await fetch(A + 'tpl_del', { method: 'POST', body: fd }); const j = await r.json();
  if (!j.ok) return flash(j.error || '删除失败', 1);
  flash('已删除'); loadTplList();
}
function saveTemplate() {
  if (!CUR.visit) return flash('未选择患者', 1);
  $('ts_name').value = '';
  $('ts_cat').value = '';
  $('mTplSave').classList.add('show');
  $('ts_name').focus();
}
/* 存模板带上当前未保存的表单值，缺项由后端回落到该就诊已存病历 */
async function doTplSave() {
  const name = ($('ts_name').value || '').trim();
  if (!name) return flash('模板名必填', 1);
  const fd = new FormData();
  fd.append('name', name);
  fd.append('category', ($('ts_cat').value || '').trim());
  fd.append('visit_id', CUR.visit);
  fd.append('chief_complaint', $('f_cc').value);
  fd.append('present_illness', $('f_pi').value);
  fd.append('physical_exam', peCompose());
  const ins = {};
  if ($('in_face').value.trim()) ins.face = $('in_face').value.trim();
  if ($('in_tb').value.trim()) ins.tongue_body = $('in_tb').value.trim();
  if ($('in_tc').value.trim()) ins.tongue_coat = $('in_tc').value.trim();
  fd.append('inspection', JSON.stringify(ins));
  fd.append('diagnosis', $('f_dx').value);
  fd.append('notes', $('f_notes').value);
  fd.append('rx_items', JSON.stringify(collectRx()));
  fd.append('aux', JSON.stringify(window._aux || []));
  fd.append('treatments', JSON.stringify(window._trt || []));
  const r = await fetch(A + 'tpl_save', { method: 'POST', body: fd }); const j = await r.json();
  if (!j.ok) return flash(j.error || '保存失败', 1);
  $('mTplSave').classList.remove('show');
  flash('模板「' + name + '」已保存');
}
/* 复诊一键复用：取该患者上一次（非本次）处方，填入当前处方区 */
async function reuseLastRx() {
  if (!CUR.patient || !CUR.patient.id) return flash('未选择患者', 1);
  const r = await fetch(A + 'rx_last&patient_id=' + CUR.patient.id + '&exclude_visit_id=' + (CUR.visit || 0));
  const j = await r.json();
  if (!j.ok) return flash(j.error || '查询失败', 1);
  if (!j.visit_id) return flash('该患者没有历史处方', 1);
  const g = j.groups || {};
  const types = Object.keys(g);
  if (!types.length) return flash('上一次就诊没有处方', 1);
  if ((window._rx_western || []).length || (window._rx_infusion || []).length || (window._rx_chinese || []).length) {
    if (!confirm('当前处方区已有内容，用上次处方替换？')) return;
  }
  window._rx_western = null; window._rx_infusion = null; window._rx_chinese = null; window._rx_external = null;
  CUR.rx = {};
  _openSheets = { western: false, infusion: false, chinese: false, external: false };
  let doses = 7;
  types.forEach(ty => {
    _openSheets[ty] = true;
    (g[ty].items || []).forEach(it => {
      const copy = Object.assign({}, it); delete copy.type;
      (window['_rx_' + ty] = window['_rx_' + ty] || []).push(copy);
    });
    if (ty === 'chinese' && g[ty].doses) doses = +g[ty].doses;
  });
  window._rxDoses = { chinese: doses };
  renderRx();
  flash('已复用 ' + (j.registered_at || '').slice(0, 10) + ' 的处方');
}

/* ---------- AI 智能诊断（中西医双模式；伴随症状 chip 可点击写入病历） ---------- */
function appendSymptom(s) {
  $('f_pi').value = ($('f_pi').value ? $('f_pi').value.replace(/[；;]?\s*$/, '；') : '') + s + '；';
  $('f_pi').dispatchEvent(new Event('change', { bubbles: true }));
  $('f_pi').focus();
}
window._aiData = {}; window._aiHtml = {}; window._aiAdopted = {};
/* 收集当前表单里实时采集的病情（供 AI 诊断/方案生成使用，未保存也生效） */
function liveCtxForm(fd) {
  const v = id => ($(id) ? $(id).value.trim() : '');
  if (v('f_cc')) fd.append('cc', v('f_cc'));
  if (v('f_pi')) fd.append('pi', v('f_pi'));
  if (v('f_al')) fd.append('al', v('f_al'));
  const peParts = [];
  if (v('pe_t')) peParts.push('体温 ' + v('pe_t') + '℃');
  if (v('pe_bp')) peParts.push('血压 ' + v('pe_bp') + 'mmHg');
  if (v('pe_hr')) peParts.push('心率 ' + v('pe_hr') + 'bpm');
  if (peParts.length) fd.append('pe', peParts.join('，'));
}
async function aiDx(mode = 'western') {
  if (!CUR.visit) return alert('未选择患者');
  /* 已有该模式结果：直接显示（换患者/重新生成时覆盖） */
  if (window._aiHtml[mode] && window._aiMode === mode && window._aiVisit === CUR.visit) {
    $('aiResult').innerHTML = window._aiHtml[mode];
    return;
  }
  window._aiMode = mode; window._aiVisit = CUR.visit;
  $('aiResult').innerHTML = '<p class="hint">AI 分析中（' + (mode === 'tcm' ? '中医辨证论治' : '西医鉴别诊断') + '标准，依据教材/药典/指南）…</p>';
  const fd = new FormData(); fd.append('visit_id', CUR.visit); fd.append('mode', mode);
  /* 附带实时采集病情（最新主诉/现病史/查体/过敏史），未保存到数据库也能参与 AI 分析 */
  liveCtxForm(fd);
  const r = await fetch(A + 'ai_dx', { method: 'POST', body: fd }); const j = await r.json();
  if (!j.ok) { $('aiResult').innerHTML = '<p class="hint">' + esc(j.error || '失败') + '</p>'; return; }
  if (!(j.differentials || []).length) { $('aiResult').innerHTML = '<p class="hint">' + esc(j.note || 'AI 服务暂不可用（上游模型离线中，数据已保留；恢复后功能自动生效）') + '</p>'; return; }
  window._aiData[mode] = j.differentials; window._aiAdopted = {};
  const rxLabel = mode === 'tcm' ? '🌿 采纳(中药方案)' : '✅ 采纳(西药方案)';
  const rxBtnCls = mode === 'tcm' ? 'btn green sm' : 'btn primary sm';
  const html = '<p class="hint" style="padding:4px">⚠️ 仅供参考，处方均标注出处（教材/药典/指南）；点「采纳」将诊断+检查+处方一键写入病历，请核对后保存</p>' + j.differentials.map((d, di) =>
    `<div class="aibox" id="aidx_${mode}_${di}"><div class="dxname">${di + 1}. ${esc(d.diagnosis)}
      <span class="conf" style="background:${d.confidence === '较可能' ? '#00b578' : (d.confidence === '可能' ? '#d48806' : '#c0392b')}">${esc(d.confidence || '可能')}</span></div>
     <div class="airow"><b>依据：</b>${esc(d.supporting || d.pathogenesis || '—')}</div>
     <div class="airow"><b>伴随：</b>${(d.associated_symptoms || []).map(s => `<span class="chip sym" onclick="appendSymptom('${jsq(s)}')">＋ ${esc(s)}</span>`).join('') || '—'}</div>
     <div class="airow"><b>查体：</b>${esc(d.physical_findings || '—')}</div>
     <div class="airow"><b>检验：</b>${(d.suggested_tests || []).map(t => `<span class="pill blue">${esc(t)}</span>`).join('') || '—'}</div>
     ${d.formula ? `<div class="airow"><b>方剂：</b><span class="pill blue">${esc(d.formula)}</span><span class="hint">出处：${esc(d.formula_source || '方剂学教材')}</span></div>` : ''}
     ${d.against ? `<div class="airow"><b>不符点：</b>${esc(d.against)}</div>` : ''}
     ${d.red_flags ? `<div class="airow"><b>🚩 转诊指征：</b><span class="pill redf">${esc(d.red_flags)}</span></div>` : ''}
     <div style="margin-top:6px"><button class="${rxBtnCls}" onclick="adoptDx(${di},'${mode}')">${rxLabel}</button></div></div>`).join('')
    + ((j.missing_info || []).length ? `<div class="aibox"><b style="font-size:12px">建议补充采集：</b>${j.missing_info.map(m => `<div style="font-size:12px">· ${esc(m)}</div>`).join('')}</div>` : '')
    + '<p class="ai-note">⚠️ ' + esc(j.disclaimer || 'AI 建议仅供参考，最终诊断以执业医师判断为准。') + '</p>';
  window._aiHtml[mode] = html;
  $('aiResult').innerHTML = html;
}
/* 采纳 AI 诊断：诊断名→诊断栏；查体→体格检查；建议检验→辅助检查；
   处方按 type 生成（western=西药标准 / tcm=中药饮片标准）→ 对应处方签；注意事项→注意事项 */
async function adoptDx(di, type = 'western') {
  if (!CUR.visit) return alert('未选择患者');
  const d = ((window._aiData || {})[type] || [])[di];
  if (!d) return;
  const key = type + '_' + di;
  if (window._aiAdopted && window._aiAdopted[key]) return alert('该诊断的' + (type === 'tcm' ? '中药' : '西药') + '方案已采纳过');
  /* 诊断名：去掉 ICD-10 编码括号 */
  const dxName = (d.diagnosis || '').replace(/[（(][A-Z]\d{2}[^）)]*[）)]/g, '').trim() || (d.diagnosis || '').trim();
  const btn = document.querySelector(`#aidx_${type}_${di} .btn`);
  /* 需求1：处方签已有 AI 生成的药行时，询问清空重写还是追加 */
  const sheet = window['_rx_' + (type === 'tcm' ? 'chinese' : 'western')] || [];
  const hasAI = sheet.some(x => x._ai);
  let clearAI = false;
  if (hasAI) {
    clearAI = confirm('该处方签中已有 AI 生成的药' + (type === 'tcm' ? '味' : '品') + '。\n【确定】清空原有 AI 药行后写入新方案\n【取消】保留原方案，新方案追加在后面');
  }
  if (btn) { btn.textContent = '⏳ 正在生成' + (type === 'tcm' ? '中药' : '西药') + '方案…'; btn.disabled = true; }
  let tp = null, err = '';
  try {
    const fd = new FormData(); fd.append('visit_id', CUR.visit); fd.append('diagnosis', dxName); fd.append('type', type);
    liveCtxForm(fd); /* 附带实时采集病情（最新主诉/现病史/查体/过敏史） */
    const r = await fetch(A + 'ai_treatment', { method: 'POST', body: fd });
    const j = await r.json();
    if (j.ok) tp = j; else err = j.error || '生成失败';
  } catch (e) { err = '网络异常'; }
  if (!tp) {
    if (btn) { btn.textContent = type === 'tcm' ? '🌿 中药方案' : '✅ 西药方案'; btn.disabled = false; }
    if (!confirm('治疗方案生成失败（' + err + '）。\n仅写入诊断和检查建议，继续吗？')) { window._aiAdopted[key] = undefined; return; }
  }
  if (dxName) appendField('f_dx', dxName);
  const pf = d.physical_findings || d.supporting || '';
  if (pf) appendField('pe_t', pf, true);
  (d.suggested_tests || []).forEach(t => {
    (window._aux = window._aux || []).push({ name: String(t), price: 0, times: 1 });
  });
  let rxCount = 0, extra = '';
  const aiTag = { _ai: true };
  if (tp && type === 'tcm' && (tp.chinese_rx || []).length) {
    _openSheets.chinese = true;
    if (clearAI) window._rx_chinese = (window._rx_chinese || []).filter(x => !x._ai);
    (window._rx_chinese = window._rx_chinese || []);
    if (tp.formula) { appendField('f_dx', '（中医方剂：' + tp.formula + '）'); extra = '，方剂：' + tp.formula; }
    tp.chinese_rx.forEach(x => {
      window._rx_chinese.push({
        drug_id: null, name: String(x.name || ''), qty: String(x.qty_g ?? ''), qty_unit: 'g',
        prep: String(x.prep || ''), decoct: String(x.decoct || ''), price: 0, note: String(x.note || ''),
        source: String(x.source || ''), _ai: true
      });
      rxCount++;
    });
  }
  if (tp && type === 'tcm' && (tp.physio || []).length) {
    /* 中医理疗方案（针灸/刮痧等）→ 写入「治疗项目」，含穴位/操作/疗程 */
    (window._trt = window._trt || []);
    tp.physio.forEach(x => {
      if (!x || !x.name) return;
      const line = String(x.type || '') + '：' + String(x.name || '') + (x.detail ? '（' + String(x.detail) + '）' : '') + (x.course ? '【' + String(x.course) + '】' : '');
      window._trt.push({ name: line, price: 0, times: 1, _ai: true });
      rxCount++;
    });
    renderTrt();
  }
  if (tp && type === 'western' && (tp.western_rx || []).length) {
    _openSheets.western = true;
    if (clearAI) window._rx_western = (window._rx_western || []).filter(x => !x._ai);
    (window._rx_western = window._rx_western || []);
    tp.western_rx.forEach(x => {
      window._rx_western.push({
        drug_id: null, name: String(x.name || ''), spec: String(x.spec || ''),
        usage: String(x.usage || '口服'), freq: (FREQS.includes(x.freq) ? x.freq : 'bid'),
        dose: String(x.dose ?? ''), dose_unit: DOSE_UNITS.includes(x.dose_unit) ? x.dose_unit : '片',
        days: String(x.days ?? 3), qty: String(x.qty ?? 1),
        qty_unit: (QTY_UNITS.western.includes(x.qty_unit) ? x.qty_unit : '盒'),
        price: 0, note: String(x.note || ''), source: String(x.source || ''), _ai: true
      });
      rxCount++;
    });
  }
  if (tp && tp.aux_tests) {
    tp.aux_tests.forEach(a => { (window._aux = window._aux || []).push({ name: String(a.name || ''), price: 0, times: +(a.times || 1) }); });
  }
  if (tp && tp.notes) appendField('f_notes', String(tp.notes));
  renderAux(); renderRx();
  window._aiAdopted = window._aiAdopted || {}; window._aiAdopted[key] = true;
  if (btn) { btn.textContent = '✅ 已采纳'; btn.onclick = null; }
  alert('已采纳「' + dxName + '」（' + (type === 'tcm' ? '中药' : '西药') + '方案）写入病历' + (rxCount ? '，' + rxCount + ' 条药味/药品' : '') + extra + '\n价格为 0 请核对；药味剂量请按患者情况加减');
}
async function aiRxReview() {
  if (!CUR.visit) return alert('未选择患者');
  $('aiResult').innerHTML = '<p class="hint">处方审查中…</p>';
  const fd = new FormData(); fd.append('visit_id', CUR.visit);
  const r = await fetch(A + 'ai_rx_review', { method: 'POST', body: fd }); const j = await r.json();
  if (!j.ok) { $('aiResult').innerHTML = '<p class="hint">' + esc(j.error || '失败') + '</p>'; return; }
  const sevC = { critical: '#c0392b', high: '#d48806', medium: '#2563eb', info: '#888' };
  const hiCnt = (j.warnings || []).filter(w => w.severity === 'critical' || w.severity === 'high').length;
  $('aiResult').innerHTML = '<div class="aibox"><b>' + (j.pass ? '✅ 审查通过' : '⚠️ 存在警示') + '</b>'
    + (hiCnt ? `<span class="pill" style="background:#d48806;color:#fff">${hiCnt} 条须处理</span>` : '')
    + '<span class="hint">（' + esc(j.note || '') + (j.checked_scope ? '，' + esc(j.checked_scope) : '') + '）</span></div>'
    + (j.warnings || []).map(w =>
      `<div class="aibox"><span class="pill" style="background:${sevC[w.severity] || '#888'};color:#fff">${esc((w.severity || '').toUpperCase())}</span>
       <span class="hint">[${esc(w.source || '')}] ${esc(w.type || '')}</span>
       <div style="font-size:12px"><b>${esc(w.title || w.drug || '')}</b> ${esc(w.drug && w.title ? '（' + w.drug + '）' : '')}</div>
       ${w.mechanism ? `<div style="font-size:12px">${esc(w.mechanism)}</div>` : ''}
       ${w.suggestion ? `<div style="font-size:12px"><b>建议：</b>${esc(w.suggestion)}</div>` : ''}</div>`).join('')
    + '<p class="ai-note">⚠️ ' + esc(j.disclaimer || '') + '</p>';
}
function rTab(btn) {
  document.querySelectorAll('.col.right .tabs button').forEach(b => b.classList.toggle('on', b === btn));
  $('rtab-dx').style.display = btn.dataset.rtab === 'dx' ? 'block' : 'none';
  $('rtab-hist').style.display = btn.dataset.rtab === 'hist' ? 'block' : 'none';
  $('rtab-rec').style.display = btn.dataset.rtab === 'rec' ? 'block' : 'none';
  if (btn.dataset.rtab === 'rec' && CUR.visit) loadRecordings();
  if (btn.dataset.rtab === 'hist') loadPtHist();
}

/* ---------- 患者历史（右栏 tab）----------
 * 此前 #ptHist 只有一句写死的「（先选择患者）」，选中患者后从不填充——tab 等于死页。
 * 现在与角标 tabHistN 共用同一次 patient_visits 请求：省一次往返，也保证面板与角标口径一致。 */
let HIST = { pid: 0, rows: null };
const VISIT_ST = <?= labels_js(labels_visit_map()) ?>;
function renderPtHist() {
  const box = $('ptHist'); if (!box) return;
  if (!CUR.patient) { HIST = { pid: 0, rows: null }; box.innerHTML = '<p class="hint">（先选择患者）</p>'; return; }
  if (HIST.pid !== CUR.patient.id || HIST.rows === null) { box.innerHTML = '<p class="hint">加载中…</p>'; return; }
  if (!HIST.rows.length) { box.innerHTML = '<p class="hint">该患者暂无就诊记录。</p>'; return; }
  box.innerHTML = HIST.rows.map(v => {
    const cur = CUR.visit && v.id == CUR.visit;
    return `<div class="histitem" style="cursor:pointer${cur ? ';background:#f0faf5' : ''}" onclick="openVisit(${v.id})">
      <b>${esc(String(v.registered_at || '').slice(0, 16))}</b>
      <span class="st ${esc(v.status)}">${esc(VISIT_ST[v.status] || v.status)}</span>
      ${cur ? '<span class="pill" style="background:#00b578;color:#fff">本次</span>' : ''}
      <br><span class="hint">${esc(v.diagnosis || v.chief_complaint || '未记录诊断')}</span></div>`;
  }).join('');
}
async function loadPtHist() {
  if (!CUR.patient) { HIST = { pid: 0, rows: null }; renderPtHist(); return; }
  const pid = CUR.patient.id;
  try {
    const r = await fetch(A + 'patient_visits&patient_id=' + pid); const j = await r.json();
    HIST = { pid, rows: j.ok ? (j.visits || []) : [] };
    const t = document.getElementById('tabHistN'); if (t && j.ok) t.textContent = HIST.rows.length;
  } catch (e) { HIST = { pid, rows: [] }; }
  renderPtHist();
}
/* ---------- 录音档案：列表/回放/逐字稿修正 ---------- */
function loadRecordings() {
  if (!CUR.visit) { $('recList').innerHTML = '<p class="hint">（先选择患者）</p>'; return; }
  fetch(A + 'recording_list&visit_id=' + CUR.visit).then(r => r.json()).then(j => {
    if (!j.ok) { $('recList').innerHTML = '<p class="hint">' + esc(j.error || '加载失败') + '</p>'; return; }
    if (!(j.recordings || []).length) { $('recList').innerHTML = '<p class="hint">暂无录音。点上方 🎤 开始问诊录音，结束后自动归档。</p>'; return; }
    $('recList').innerHTML = j.recordings.map(r => {
      let segs = [];
      try { segs = JSON.parse(r.segments || '[]') || []; } catch (e) {}
      const segHtml = segs.length
        ? `<div style="margin-top:4px;border:1px dashed #dbe7f5;border-radius:4px;padding:4px 6px;max-height:180px;overflow:auto">
             <div style="font-size:11px;color:#99a1ad;margin-bottom:2px">逐句还原（点击 ▶ 回放对应录音段；漏了可直接听录音补）：</div>
             ${segs.map((s, i) => s.text ? `<div style="font-size:12px;line-height:1.7">
               <a href="javascript:void(0)" onclick="playSegment('ra_${r.id}', ${+s.offset || 0})" title="回放 ${fmtSec(+s.offset || 0)} 处录音" style="text-decoration:none">▶<small>${fmtSec(+s.offset || 0)}</small></a> ${esc(s.text)}</div>` : '').join('')}
           </div>`
        : '';
      return `<div class="aibox" style="border-bottom:1px solid #f0f0f0">
        <div style="font-size:12px;color:#99a1ad;margin-bottom:4px">#${r.id} · ${esc((r.created_at || '').slice(0, 16))} · ${r.duration_sec || 0}s</div>
        <audio id="ra_${r.id}" controls style="width:100%;height:32px" src="${esc(r.url)}"></audio>
        ${segHtml}
        <textarea id="rt_${r.id}" rows="4" style="width:100%;box-sizing:border-box;margin-top:4px;border:1px solid #e0e0e0;border-radius:4px;font:inherit;font-size:12px;padding:4px 6px" placeholder="逐字稿（可修正，行首标注 [医]/[患] 区分说话人）">${esc(r.transcript || '')}</textarea>
        <div style="text-align:right;margin-top:2px"><button class="btn outline sm" onclick="saveRecTranscript(${r.id})">💾 保存逐字稿</button></div>
      </div>`;
    }).join('');
  }).catch(() => { $('recList').innerHTML = '<p class="hint">加载失败</p>'; });
}
function saveRecTranscript(rid) {
  const txt = document.getElementById('rt_' + rid).value;
  const fd = new FormData(); fd.append('rec_id', rid); fd.append('transcript', txt);
  fetch(A + 'save_recording_transcript', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    alert(j.ok ? '逐字稿已保存' : (j.error || '保存失败'));
  });
}
/* 录音结束自动归档上传（由 onStop 回调触发）：整段音频 + 全文转写 + 分段（offset 秒）一起存，逐句可回放 */
async function uploadRecording(blob, fullText) {
  if (!blob || !CUR.visit) return null;
  const fd = new FormData();
  fd.append('visit_id', CUR.visit);
  fd.append('audio', blob, 'visit.webm');
  fd.append('duration', Math.round((window._recDuration || 0)));
  try {
    const r = await fetch(A + 'upload_recording', { method: 'POST', body: fd });
    const j = await r.json();
    if (j.ok) {
      if (fullText || (window._recSegments || []).length) {
        const fd2 = new FormData();
        fd2.append('rec_id', j.rec_id);
        fd2.append('transcript', fullText || '');
        if ((window._recSegments || []).length) fd2.append('segments', JSON.stringify(window._recSegments));
        await fetch(A + 'save_recording_transcript', { method: 'POST', body: fd2 });
      }
      loadRecordings();
      return j.rec_id;
    }
  } catch (e) {}
  return null;
}
/* ===== 检验报告：上传/AI 分析/删除 ===== */
async function labUpload(input) {
  if (!CUR.visit) return alert('未选择患者');
  const files = input.files;
  if (!files.length) return;
  const fd = new FormData();
  fd.append('visit_id', CUR.visit);
  fd.append('type', document.getElementById('lab_type').value);
  for (const f of files) fd.append('files[]', f);
  input.value = '';
  $('orgNote').textContent = '检验报告上传中…';
  const r = await fetch(A + 'visit_upload', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) {
    (j.images || []).forEach(x => labInsertCard(x)); /* 立即显示，不用整列表刷新 */
    $('orgNote').textContent = '检验报告已上传，点「AI 分析」识别（完成后🔔提醒）';
  } else alert(j.error || '上传失败');
}
function labInsertCard(x) {
  const hint = document.querySelector('#labList .hint');
  if (hint) hint.remove();
  const d = document.createElement('div');
  d.id = 'labcard_' + x.id;
  d.style.cssText = 'display:flex;gap:8px;align-items:flex-start;padding:6px 0;border-bottom:1px dashed #f0e6c8;flex-wrap:wrap';
  d.innerHTML = `<a href="${esc(x.path)}" target="_blank" style="flex:none"><img loading="lazy" src="${esc(x.path)}" style="width:64px;height:64px;object-fit:cover;border-radius:4px"></a>
    <div style="flex:1;min-width:180px">
      <div style="font-size:12px;color:#8a6d1a">${esc(x.type || '化验单')} · 刚上传
        <button class="btn outline-blue sm" onclick="labAI(${x.id})">🤖 AI 分析</button>
        <button class="btn gray sm" onclick="labDel(${x.id})">🗑</button></div>
      <div id="labai_${x.id}" style="font-size:12px;color:#555;white-space:pre-wrap;margin-top:3px"></div>
    </div>`;
  document.getElementById('labList').prepend(d);
}
/* ===== 顶部 rtabs：会话 / 历史 / 影像 ===== */
function editRegFee() {
  if (!CUR.visit) return;
  const v = prompt('请输入挂号费（元）：', ((CUR.patient && CUR.patient.reg_fee) || 10).toString());
  if (v === null) return;
  const fee = parseFloat(v);
  if (isNaN(fee) || fee < 0) return alert('请输入有效金额');
  const fd = new FormData(); fd.append('visit_id', CUR.visit); fd.append('reg_fee', fee);
  fetch(A + 'set_reg_fee', { method: 'POST', body: fd }).then(r => r.json()).then(j => {
    if (j.ok) { CUR.patient.reg_fee = j.reg_fee; const el = document.getElementById('ptFee'); if (el) el.textContent = '¥' + j.reg_fee.toFixed(2); }
    else alert(j.error || '修改失败');
  }).catch(() => alert('网络异常'));
}
function _ptModal(title, bodyHtml) {
  let m = document.getElementById('mPtTab');
  if (!m) {
    m = document.createElement('div'); m.id = 'mPtTab'; m.className = 'modal'; m.style.zIndex = 100;
    m.innerHTML = '<div class="box" style="width:min(560px,94vw)"><h3 style="font-size:16px;margin-bottom:10px" id="ptTabTitle"></h3><div id="ptTabBody" style="max-height:60vh;overflow:auto;font-size:13px"></div><div style="text-align:right;margin-top:10px"><button class="btn gray sm" onclick="document.getElementById(\'mPtTab\').classList.remove(\'show\')">关闭</button></div></div>';
    document.body.appendChild(m);
  }
  m.onclick = e => { if (e.target === m) m.classList.remove('show'); };
  document.getElementById('ptTabTitle').textContent = title;
  document.getElementById('ptTabBody').innerHTML = bodyHtml;
  m.classList.add('show');
}
function openPtChat() {
  if (!CUR.patient) return alert('请先选择患者');
  const cid = CUR.patient.case_id;
  _ptModal('💬 会话 - ' + (CUR.patient.name || ''),
    cid ? `<p style="font-size:13px;margin-bottom:10px">该患者已有医案，可进入医案问诊继续会话：</p><a class="btn primary sm" href="case.php?id=${cid}">进入医案问诊 →</a>`
        : `<p style="font-size:13px">该患者暂无医案。可到 <a href="index.php">医案问诊</a> 页发起问诊会话；或在门诊继续本次接诊。</p>`);
}
async function openPtVisits() {
  if (!CUR.patient) return alert('请先选择患者');
  const r = await fetch(A + 'patient_visits&patient_id=' + CUR.patient.id); const j = await r.json();
  if (!j.ok) return alert(j.error || '加载失败');
  const rows = (j.visits || []).map(v => `<div style="padding:8px 0;border-bottom:1px dashed #eee;font-size:13px;cursor:pointer" onclick="document.getElementById('mPtTab').classList.remove('show'); openVisit(${v.id})">
    <b>${esc(v.registered_at || '')}</b> · <span class="st ${v.status}">${(VISIT_ST)[v.status] || v.status}</span><br>
    <span style="color:#555">${esc(v.diagnosis || v.chief_complaint || '未记录诊断')}</span></div>`).join('');
  _ptModal('🗂 历史就诊 - ' + (CUR.patient.name || ''), rows || '<p class="hint">该患者暂无就诊记录</p>');
}

/* ===== 五运六气：按出生年份起大运/司天在泉，结合就诊日客气主气推演 ===== */
/* 干支纪年：(年-4)%10 取干、%12 取支（公元 4 年为甲子）。抽查 1984=甲子、2024=甲辰正确 */
const _wyStems = ['甲','乙','丙','丁','戊','己','庚','辛','壬','癸'];
const _wyBranches = ['子','丑','寅','卯','辰','巳','午','未','申','酉','戌','亥'];
const _wyYun = { '甲':'土','己':'土','乙':'金','庚':'金','丙':'水','辛':'水','丁':'木','壬':'木','戊':'火','癸':'火' };
const _wyYY = { '甲':'太过','丙':'太过','戊':'太过','庚':'太过','壬':'太过','乙':'不及','丁':'不及','辛':'不及','癸':'不及','己':'不及' };
const _wySuiqi = { '子':'少阴君火','午':'少阴君火','丑':'太阴湿土','未':'太阴湿土',
  '寅':'少阳相火','申':'少阳相火','卯':'阳明燥金','酉':'阳明燥金',
  '辰':'太阳寒水','戌':'太阳寒水','巳':'厥阴风木','亥':'厥阴风木' };
const _wyZaiquan = { '少阴君火':'阳明燥金','太阴湿土':'太阳寒水','少阳相火':'厥阴风木',
  '阳明燥金':'少阴君火','太阳寒水':'太阴湿土','厥阴风木':'少阳相火' };
const _wyZang = { '土':'脾','金':'肺','水':'肾','木':'肝','火':'心' };
const _wyTips = {
  '土': '脾喜燥恶湿，饮食少生冷甜腻，三餐规律；长夏尤防湿困。',
  '金': '肺喜润恶燥，防风寒感冒，秋冬润肺；戒烟少辛。',
  '水': '肾主藏精，冬季防寒保暖，节制房事，少熬夜。',
  '木': '肝喜条达，少怒少郁，保证睡眠（人卧血归于肝），忌过量饮酒。',
  '火': '心主血脉，午间小憩养心，夏季少出汗太过，清心寡欲。'
};
const _wyKeqi = ['厥阴风木','少阴君火','太阴湿土','少阳相火','阳明燥金','太阳寒水']; /* 客气六步循环 */
const _wyZhuqi = ['厥阴风木','少阴君火','少阳相火','太阴湿土','阳明燥金','太阳寒水']; /* 主气六步常年不变 */

function _wyGanzhi(year) {
  return { stem: _wyStems[(year - 4) % 10], branch: _wyBranches[(year - 4) % 12] };
}
/* 就诊日的客气：主气按节气恒定，客气按司天推一步（司天为三之气），简化取司天当作客气的三气 */
function _wyKeqiOf(date, sitian) {
  /* 简化：客气按年支同一六步，取司天所在气位。精确到节气需当年冬至计时，此处给临床常用的「司天-在泉」框架 */
  return sitian;
}
function openWuyun() {
  if (!CUR.patient) { _ptModal('☯ 五运六气', '<p class="hint">请先选择患者</p>'); return; }
  const html = _wyHtml();
  _ptModal('☯ 五运六气 - ' + (CUR.patient.name || ''), html);
}
function _wyHtml() {
  if (!CUR.patient) return '<p class="hint">请先选择患者</p>';
  const p = CUR.patient;
  /* 出生信息：身份证 7-14 位提取出生日期（默认按公历显示，用户可改选农历）；
   * 时辰/地点用于真太阳时校正（每经度差 1° = 4 分钟） */
  let idBirth = '';
  const idc = String(p.id_card || '').replace(/\D/g, '');
  if (idc.length === 18) idBirth = idc.slice(6, 10) + '-' + idc.slice(10, 12) + '-' + idc.slice(12, 14);
  if (!idBirth && p.birthdate) idBirth = String(p.birthdate).slice(0, 10);
  const age = parseInt(String(p.age || '').replace(/\D/g, ''), 10) || 0;
  const now = new Date();
  const by = p.birthdate ? new Date(p.birthdate).getFullYear() : (now.getFullYear() - age);
  const gz = _wyGanzhi(by);
  const yun = _wyYun[gz.stem];
  const yy = _wyYY[gz.stem];
  const sitian = _wySuiqi[gz.branch];
  const zaiquan = _wyZaiquan[sitian] || '';
  const zang = _wyZang[yun] || '';
  /* 就诊当年（今岁）的司天在泉：大运看出生年，客气看当下年 */
  const gzNow = _wyGanzhi(now.getFullYear());
  const sitianNow = _wySuiqi[gzNow.branch];
  const zaiquanNow = _wyZaiquan[sitianNow] || '';
  /* 六气五行归味（饮食宜忌）：风木温散、君火清润、相火清降、湿土燥湿、燥金润肺、寒水温阳 */
  const diet = {
    '少阴君火': '今岁君火当令，宜清淡清润，少辛辣炙煿，午间小憩养心。',
    '太阴湿土': '今岁湿土当令，少生冷甜腻，健脾祛湿（山药、薏米、陈皮）。',
    '少阳相火': '今岁相火偏旺，忌熬夜与辛辣炙煿，清润生津（梨、藕、银耳）。',
    '阳明燥金': '今岁燥金当令，宜润燥养肺（百合、蜂蜜、银耳），少辛辣香燥。',
    '太阳寒水': '今岁寒水当令，注意保暖防寒，温阳散寒（姜、桂圆），少生冷。',
    '厥阴风木': '今岁风木当令，少怒防风动，清淡疏肝（芹菜、佛手），忌酒酪。'
  };
  const tip = _wyTips[yun] || '';
  const dietTip = diet[sitianNow] || '';
  const rel = (yun === '火' && (sitianNow === '少阴君火' || sitianNow === '少阳相火')) ||
              (yun === '水' && sitianNow === '太阳寒水') ||
              (yun === '土' && sitianNow === '太阴湿土') ||
              (yun === '金' && sitianNow === '阳明燥金') ||
              (yun === '木' && sitianNow === '厥阴风木');
  const html = `
    <div class="card" style="margin-bottom:10px">
      <h3>出生信息（用于排盘）</h3>
      <div class="body" style="font-size:13px">
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <label>出生日期 <input id="wyBirth" type="date" value="${idBirth}" onchange="wyRecalc()" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit"></label>
          <label>历法 <select id="wyCal" onchange="wyRecalc()" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <option value="lunar" selected>农历</option><option value="solar">公历</option></select></label>
          <label>出生时辰 <select id="wyHour" onchange="wyRecalc()" style="padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit">
            <option value="">未知</option>
            ${['早子(0-1)','丑(1-3)','寅(3-5)','卯(5-7)','辰(7-9)','巳(9-11)','午(11-13)','未(13-15)','申(15-17)','酉(17-19)','戌(19-21)','亥(21-23)','晚子(23-24)'].map((t,i)=>`<option value="${i}">${t}时</option>`).join('')}
          </select></label>
          <label>出生地点 <input id="wyPlace" placeholder="如：厦门" oninput="wyRecalc()" style="width:80px;padding:4px 6px;border:1px solid var(--line);border-radius:6px;font:inherit"></label>
        </div>
        <div id="wyTrue" style="color:#666;margin-top:6px;font-size:12px">真太阳时：填写出生地点后按经度估算（每经度差 1° ≈ 4 分钟）</div>
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>患者岁运（先天禀赋）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>出生年份：<b>${by}</b> 年（${gz.stem}${gz.branch}年）${idBirth ? '' : '<span style="color:#999">（按年龄 ' + age + ' 岁推算）</span>'}</div>
        <div>岁运：<b style="color:var(--primary)">${yun}运 · ${yy}</b>　　岁气：<b>${sitian}司天，${zaiquan}在泉</b></div>
        <div style="color:#666;margin-top:4px">${zang}系统偏 ${yun}——${tip}</div>
      </div>
    </div>
    <div class="card" style="margin-bottom:10px">
      <h3>今年岁气（${now.getFullYear()} 年，客气）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>今年：<b>${gzNow.stem}${gzNow.branch}年</b>，<b>${sitianNow}司天，${zaiquanNow}在泉</b></div>
        <div style="color:#666;margin-top:4px">${dietTip}</div>
        ${rel ? '<div style="color:#c62828;margin-top:4px">⚠ 出生岁运与今年岁气同气相应（' + yun + '），该脏腑负担偏重，体检与调养可侧重。</div>' : ''}
      </div>
    </div>
    <div class="card">
      <h3>养生建议（${yun}运体质 × ${sitianNow}岁气）</h3>
      <div class="body" style="font-size:13px;line-height:1.9">
        <div>① 体质调养：${tip}</div>
        <div>② 岁气宜忌：${dietTip}</div>
        <div>③ 起居：顺应四时，避免岁气偏盛之脏再受累；症状变化及时就诊。</div>
      </div>
    </div>
    <p class="hint" style="font-size:11px;color:#999;margin-top:8px">五运六气为中医传统推演方法，须结合当下四诊合参，不作诊断依据。</p>`;
  return html;
}

/* 重算：读出生信息卡，刷新排盘区（简化：刷新页面弹窗内容） */
function wyRecalc() {
  const place = ($('wyPlace') && $('wyPlace').value.trim()) || '';
  const hour = $('wyHour') ? $('wyHour').value : '';
  const cal = $('wyCal') ? $('wyCal').value : 'lunar';
  const birth = $('wyBirth') ? $('wyBirth').value : '';
  /* 真太阳时校正：按东经 120° 为基准，每差 1° = 4 分钟；中国主要城市经度简化表 */
  const lonMap = { '北京':116.4,'上海':121.5,'广州':113.3,'深圳':114.1,'厦门':118.1,'福州':119.3,'杭州':120.2,'南京':118.8,
    '成都':104.1,'重庆':106.6,'西安':108.9,'武汉':114.3,'长沙':113.0,'郑州':113.6,'济南':117.0,'青岛':120.4,
    '苏州':120.6,'天津':117.2,'沈阳':123.4,'哈尔滨':126.5,'昆明':102.7,'贵阳':106.7,'南宁':108.4,'海口':110.3,
    '兰州':103.8,'乌鲁木齐':87.6,'拉萨':91.1,'银川':106.3,'西宁':101.8,'呼和浩特':111.7,'太原':112.5,'石家庄':114.5,'合肥':117.3,'南昌':115.9 };
  let trueStr = '真太阳时：填写出生地点后按经度估算（每经度差 1° ≈ 4 分钟）';
  if (place && hour !== '') {
    let correction = 0;
    if (lonMap[place]) {
      correction = Math.round((lonMap[place] - 120) * 4); /* 分钟 */
      trueStr = `${place}（东经 ${lonMap[place]}°）：北京时间 ± ${Math.abs(correction)} 分钟 → 真太阳时`;
      trueStr = correction >= 0 ? trueStr.replace('±', '+') : trueStr.replace('±', '-');
    } else {
      trueStr = `未收录「${place}」经度，可在常见城市中选择或忽略校正（每经度差 1° ≈ 4 分钟）`;
    }
    trueStr += '；出生时辰按 ' + (cal === 'lunar' ? '农历' : '公历') + ' 记录';
  } else if (hour === '' && place) {
    trueStr = '请选择出生时辰以计算真太阳时';
  }
  const el = $('wyTrue');
  if (el) el.textContent = trueStr;
}}
async function openPtImages() {
  if (!CUR.visit) return alert('请先选择患者');
  const r = await fetch(A + 'visit_images&visit_id=' + CUR.visit); const j = await r.json();
  if (!j.ok) return alert(j.error || '加载失败');
  const imgs = (j.images || []).map(labCardHtml).join('');
  _ptModal('🖼 影像资料 - ' + (CUR.patient.name || ''), imgs || '<p class="hint">本次就诊暂无影像；可在左侧「检验报告」区拍照/上传</p>');
}

async function loadLabImages() {
  if (!CUR.visit) return;
  const r = await fetch(A + 'visit_images&visit_id=' + CUR.visit); const j = await r.json();
  if (!j.ok) return;
  const n = (j.images || []).length;
  const tn = document.getElementById('tabImgN'); if (tn) tn.textContent = n;
  $('labList').innerHTML = (j.images || []).map(x => labCardHtml(x)).join('') || '<p class="hint">暂无检验报告图片，点上方「📷 拍照/上传」。</p>';
}
function labCardHtml(x) {
  return `<div style="display:flex;gap:8px;align-items:flex-start;padding:6px 0;border-bottom:1px dashed #f0e6c8;flex-wrap:wrap">
    <a href="${esc(x.path)}" target="_blank" style="flex:none"><img loading="lazy" src="${esc(x.path)}" style="width:64px;height:64px;object-fit:cover;border-radius:4px"></a>
    <div style="flex:1;min-width:180px">
      <div style="font-size:12px;color:#8a6d1a">${esc(x.type)} · ${esc((x.created_at||'').slice(5,16))}
        <button class="btn outline-blue sm" onclick="labAI(${x.id})">🤖 AI 分析</button>
        <button class="btn gray sm" onclick="labDel(${x.id})">🗑</button></div>
      <div id="labai_${x.id}" style="font-size:12px;color:#555;white-space:pre-wrap;margin-top:3px">${x.ai_result ? esc(x.ai_result).slice(0, 500) : ''}</div>
    </div></div>`;
}
async function labAI(id) {
  const el = document.getElementById('labai_' + id);
  el.textContent = 'AI 识别中…（约 10-30 秒）';
  const fd = new FormData(); fd.append('id', id);
  const r = await fetch(A + 'visit_ai_image', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { el.textContent = j.ai_result; notifyAttention('检验报告 AI 分析完成'); }
  else { el.textContent = 'AI 解析失败：' + (j.error || '未知'); }
}
async function labDel(id) {
  if (!confirm('确定删除该报告图片？')) return;
  const fd = new FormData(); fd.append('id', id);
  await fetch(A + 'visit_img_del', { method: 'POST', body: fd });
  loadLabImages();
}

/* 完成提醒：铃声 + 振动 + 标题闪烁（手机后台/锁屏也能感知） */
let _titleTimer = null, _ringAudio = null;
/* 录音开始时调用：解锁铃声（手机浏览器要求用户手势内初始化音频） */
function unlockRing() {
  try {
    if (!_ringAudio) {
      _ringAudio = new Audio();
      _ringAudio.src = 'data:audio/wav;base64,UklGRl9vT19XQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQAAAAA=';
    }
    _ringAudio.muted = true; _ringAudio.play().then(() => { _ringAudio.muted = false; _ringAudio.pause(); _ringAudio.currentTime = 0; }).catch(() => {});
  } catch (e) {}
  /* 同步解锁 AudioContext（iOS 需在手势内 resume） */
  try {
    if (!window._acUnlock) window._acUnlock = new (window.AudioContext || window.webkitAudioContext)();
    if (window._acUnlock.state === 'suspended') window._acUnlock.resume();
  } catch (e) {}
}
function notifyAttention(msg) {
  $('orgNote').textContent = msg;
  /* 手机振动（连续三短） */
  try { navigator.vibrate && navigator.vibrate([120, 80, 120, 80, 120]); } catch (e) {}
  /* 铃声：优先预解锁的 AudioContext 蜂鸣，失败则用 ringAudio */
  try {
    const ac = window._acUnlock || new (window.AudioContext || window.webkitAudioContext)();
    if (ac.state === 'suspended' && ac.resume) ac.resume();
    [0, 0.25, 0.5].forEach(t => {
      const o = ac.createOscillator(), g = ac.createGain();
      o.frequency.value = 880; g.gain.value = 0.2;
      o.connect(g); g.connect(ac.destination);
      o.start(ac.currentTime + t); o.stop(ac.currentTime + t + 0.12);
      g.gain.setValueAtTime(0.2, ac.currentTime + t);
      g.gain.exponentialRampToValueAtTime(0.001, ac.currentTime + t + 0.12);
    });
  } catch (e) {}
  if (_titleTimer) clearInterval(_titleTimer);
  let on = false;
  _titleTimer = setInterval(() => {
    document.title = (on = !on) ? '🔔 ' + msg : '福俭堂国医馆 - 接诊工作台';
  }, 900);
  setTimeout(() => { clearInterval(_titleTimer); document.title = '福俭堂国医馆 - 接诊工作台'; }, 20000);
}
/* 整段精听校对：录音结束后自动用整段音频重新识别（精度高于 2s 分片），弹窗对照修正后采用
 * 优化：直接用服务器已归档的录音文件（rec_id）精转，省一次手机上传大文件；弹窗立即出现 */
async function refineFullRecording(recId, realtimeText, opts) {
  opts = opts || {};
  const dur = Math.round(window._recDuration || 0);
  $('rf_realtime').value = realtimeText || '（无实时转写）';
  $('rf_refined').value = '';
  $('mRefine').classList.add('show');
  $('rfRetry').style.display = 'none';
  window.__lastRecId = recId || window.__lastRecId || 0;
  if (!recId) {
    $('rfNote').textContent = '录音尚未归档完成，无法精转。实时转写仍可用。';
    return;
  }
  $('rfNote').textContent = 'AI 正在精听整段录音' + (dur ? '（' + fmtSec(dur) + '，约需 ' + Math.max(3, Math.round(dur / 12)) + ' 秒）' : '') + '，请稍候…（弹窗出现即为开始，完成后会有🔔提醒）';
  if (opts.silent !== true) $('orgNote').textContent = '精听校对进行中，完成后会有🔔提醒';
  try {
    const fd = new FormData();
    fd.append('visit_id', CUR.visit);
    fd.append('rec_id', recId); /* 服务器直接读已归档文件，手机免二次上传 */
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 300000); /* 5 分钟超时 */
    const r = await fetch(A + 'asr_full', { method: 'POST', body: fd, signal: ctrl.signal });
    clearTimeout(timer);
    const j = await r.json();
    if (j.ok && j.text) {
      $('rf_refined').value = j.text;
      $('rfNote').textContent = '🔔 精转完成！请对照修正，确认无误后点「采用精转稿」（同时更新本条录音的逐字稿）';
      window._refineRecId = recId;
      notifyAttention('精听校对已完成，请确认转写结果');
    } else {
      $('rfNote').textContent = '精转失败：' + (j.error || '未知错误') + '。可点「重新精转」重试，或采用实时转写结果。';
      $('rfRetry').style.display = 'inline-block';
      notifyAttention('精转失败，已保留实时转写结果');
    }
  } catch (e) {
    $('rfNote').textContent = (e && e.name === 'AbortError')
      ? '精转超时（录音过长或网络慢），可点「重新精转」重试。'
      : '精转请求失败（网络异常），可点「重新精转」重试。';
    $('rfRetry').style.display = 'inline-block';
    notifyAttention('精转请求异常，已保留实时转写结果');
  }
}
function closeRefine() { $('mRefine').classList.remove('show'); }
async function applyRefine() {
  const txt = $('rf_refined').value.trim();
  if (!txt) return alert('精转稿为空');
  $('f_transcript').value = txt;
  if (window._refineRecId) {
    const fd = new FormData();
    fd.append('rec_id', window._refineRecId);
    fd.append('transcript', txt);
    fetch(A + 'save_recording_transcript', { method: 'POST', body: fd });
  }
  $('mRefine').classList.remove('show');
  $('orgNote').textContent = '已采用精转稿，可点击「整理成病历」';
}
/* 逐句回放：点击某分段 ▶，在对应归档录音中定位到 offset 秒播放 */
function playSegment(audioId, offset) {
  const a = document.getElementById(audioId);
  if (!a) return;
  a.currentTime = Math.max(0, offset - 0.3);
  a.play();
}
function fmtSec(s) { s = Math.max(0, Math.round(s)); return Math.floor(s / 60) + ':' + (s % 60 < 10 ? '0' : '') + (s % 60); }

/* ---------- 打印 / 完成 / 建患者 / 编辑患者 ---------- */
function printOpd() {
  if (!CUR.visit) return alert('未选择患者');
  window.open(A + 'print_opd&visit_id=' + CUR.visit);
}
/* 导出 OFD-H 病历版式文档（附件下载，不离开当前页） */
function exportOfd() {
  if (!CUR.visit) return alert('未选择患者');
  location.href = A + 'export_ofd&visit_id=' + CUR.visit;
}
/* 校验 OFD 包签名：文件交出去再拿回来时（医保报送/患者索取/审计抽检）要能就地判断
   这份还是不是当初签的那份。验不过不是"请求失败"，要原样告诉人哪几个文件被改了。 */
function verifyOfd() { const el = $('ofdFile'); if (el) el.click(); }
async function doVerifyOfd(inp) {
  const f = inp.files && inp.files[0]; if (!f) return;
  const fd = new FormData(); fd.append('file', f);
  inp.value = '';
  const r = await fetch(A + 'ofd_verify', { method: 'POST', body: fd });
  const j = await r.json().catch(() => ({ ok: false, error: '返回不是 JSON' }));
  if (!j.ok) return alert('校验失败：' + (j.error || '未知错误'));
  if (j.verified) {
    alert('签名有效\n\n文件：' + j.filename + '\n签名方：' + (j.signer || '—')
      + '\n签名时间：' + (j.signed_at || '—') + '\n覆盖文件：' + j.files + ' 个'
      + (j.sm2_id ? '\nSM2 ID：' + j.sm2_id : ''));
  } else {
    const bad = (j.bad || []).length ? '\n被改动的文件：\n' + j.bad.join('\n') : '';
    alert('签名无效：' + (j.reason || '未知原因') + bad);
  }
}
async function finishVisit() {
  if (!CUR.visit) return alert('未选择患者');
  if (!confirm('确认结束本次接诊？')) return;
  await fetch(A + 'save_opd', { method: 'POST', body: opdForm() });
  const fd = new FormData(); fd.append('visit_id', CUR.visit);
  const r = await fetch(A + 'finish_visit', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { alert('接诊已完成'); CUR.visit = null; $('recForm').style.display = 'none'; $('ptbar').textContent = '未选择患者'; renderPtHist(); loadQueue(); }
  else alert(j.error || '失败');
}
function openNewPt() { $('mNew').classList.add('show'); }
async function createPatient() {
  const name = $('np_name').value.trim(); if (!name) return alert('姓名必填');
  const fd = new FormData();
  fd.append('name', name); fd.append('gender', $('np_g').value); fd.append('age', $('np_age').value);
  fd.append('phone', $('np_phone').value); fd.append('id_card', $('np_idc').value); fd.append('allergy', $('np_al').value); fd.append('reg_fee', $('np_fee').value || 10);
  const r = await fetch(A + 'create_patient', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { $('mNew').classList.remove('show'); await loadQueue(); openVisit(j.visit_id); }
  else alert(j.error || '失败');
}
function openEditPt() {
  if (!CUR.patient) return;
  const p = CUR.patient;
  $('ep_name').value = p.name || ''; $('ep_g').value = p.gender || '未知'; $('ep_age').value = p.age || '';
  $('ep_phone').value = p.phone || ''; $('ep_idc').value = p.id_card || ''; $('ep_al').value = p.allergy || '';
  $('mEdit').classList.add('show');
}
async function savePatient() {
  if (!CUR.patient) return;
  const fd = new FormData();
  fd.append('patient_id', CUR.patient.id);
  fd.append('name', $('ep_name').value); fd.append('gender', $('ep_g').value);
  fd.append('age', $('ep_age').value); fd.append('phone', $('ep_phone').value); fd.append('id_card', $('ep_idc').value); fd.append('allergy', $('ep_al').value);
  const r = await fetch(A + 'update_patient', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) { $('mEdit').classList.remove('show'); openVisit(CUR.visit); } else alert(j.error || '失败');
}
async function delPatient() {
  if (!CUR.patient) return;
  const name = CUR.patient.name || '该患者';
  if (!confirm('确定删除患者「' + name + '」吗？\n其历史病历、处方、录音数据将保留在数据库中，但不再显示在列表。')) return;
  if (!confirm('再次确认：删除后如需恢复需联系管理员处理。继续删除？')) return;
  const fd = new FormData(); fd.append('patient_id', CUR.patient.id);
  const r = await fetch(A + 'del_patient', { method: 'POST', body: fd }); const j = await r.json();
  if (j.ok) {
    $('mEdit').classList.remove('show');
    CUR.visit = null; CUR.patient = null;
    HIST = { pid: 0, rows: null }; renderPtHist();   /* 患者没了，历史面板回到「先选择患者」 */
    $('recForm').style.display = 'none'; $('ptbar').textContent = '未选择患者（点底部「队列」选择患者）';
    loadQueue();
    alert('已删除患者「' + name + '」');
  } else alert(j.error || '删除失败');
}

/* ---------- 语音问诊录音组件（边录边转 + 一键整理成病历） ---------- */
let REC = null;
function recorderInit() {
  const mount = $('recMount');
  if (!window.Recorder) return; /* recorder.js 未加载（理论不会） */
  REC = window.Recorder.mount(mount, {
    asr: { enabled: window.YYB_ASR === true, url: A + 'asr_chunk', wsUrl: 'wss://' + location.host + '/asr-ws' },
    onFinal: function (fin) {
      /* final 结果追加进「转写全文」可编辑框（interim 由组件自身实时区显示） */
      const el = $('f_transcript');
      el.value = (el.value ? el.value.replace(/\s*$/, '') + '\n' : '') + fin;
    },
    onStop: function (fullText, blob) {
      /* 立即弹出精听校对弹窗（不等归档），归档完成后用服务器文件精转（手机免二次上传） */
      $('mRefine').classList.add('show');
      $('rf_realtime').value = fullText || '（无实时转写）';
      $('rf_refined').value = '';
      $('rfNote').textContent = '正在归档录音（上传到服务器，约需几秒到几十秒）…';
      $('rfRetry').style.display = 'none';
      if (blob && blob.size > 2000) {
        $('orgNote').textContent = '录音结束，正在归档并精听校对…（完成后会有🔔提醒）';
        window._recDuration = (window.REC && REC.durationSec) ? REC.durationSec() : 0;
        window._lastRecBlob = blob;
        uploadRecording(blob, fullText).then(recId => {
          if (recId && window.YYB_ASR === true) {
            refineFullRecording(recId, fullText, { silent: true });
          } else if (recId) {
            $('rfNote').textContent = '录音已归档。精转未启用，可编辑转写后点「整理成病历」';
            notifyAttention('录音已归档');
          } else {
            $('rfNote').textContent = '归档上传失败（网络原因），转写内容仍可用；可点「重新精转」重试';
            $('rfRetry').style.display = 'inline-block';
            notifyAttention('录音归档失败');
          }
        });
      } else {
        $('rfNote').textContent = '⚠️ 本次录音数据无效（时长过短或麦克风被占用），未归档；实时转写内容仍可用';
      }
    }
  });
  if (!REC) mount.innerHTML = '<span class="hint">当前浏览器不支持语音录音，请手动输入</span>';
}

/* 整理成病历：调 act=organize_transcript，成功弹预览确认框；离线兜底插原始转写 */
async function organizeTranscript(mode = 'western') {
  const transcript = $('f_transcript').value.trim();
  if (!transcript) return alert('请先录音或输入转写内容');
  if (!CUR.visit) return alert('未选择患者');
  $('orgNote').textContent = 'AI 整理中（' + (mode === 'tcm' ? '中医' : '西医') + '标准）…';
  const fd = new FormData();
  fd.append('transcript', transcript);
  fd.append('visit_id', CUR.visit);
  fd.append('mode', mode);
  if ($('f_dx').value.trim()) fd.append('dx', $('f_dx').value.trim()); /* 按诊断规范补全病历结构 */
  const r = await fetch(A + 'organize_transcript', { method: 'POST', body: fd });
  const j = await r.json();
  if (j.ok) {
    $('org_cc').value = j.chief_complaint || '';
    $('org_pi').value = j.present_illness || '';
    $('org_tcm').value = j.tcm_summary || '';
    document.getElementById('orgModeLabel').textContent = (mode === 'tcm' ? '中医' : '西医');
    $('orgNote').textContent = '';
    $('mOrg').classList.add('show');
  } else if (j.raw !== undefined) {
    /* 上游离线兜底：原始转写标注后插入现病史末尾，不丢数据 */
    appendField('f_pi', '【原始转写 待整理】\n' + j.raw);
    $('orgNote').textContent = j.note || 'AI 整理暂不可用';
  } else {
    $('orgNote').textContent = j.error || '整理失败';
  }
}
/* 预览确认：三段追加写入（不覆盖） */
function orgApply() {
  if ($('org_cc').value.trim()) appendField('f_cc', $('org_cc').value.trim());
  if ($('org_pi').value.trim()) appendField('f_pi', $('org_pi').value.trim());
  if ($('org_tcm').value.trim()) appendField('pe_t', $('org_tcm').value.trim(), true);
  $('mOrg').classList.remove('show');
  $('orgNote').textContent = '已写入病历，记得保存';
}
/* 向字段追加文本；peSpecial=true 时写入体格检查文本域语义（pe_t 为自由文本兜底位） */
function appendField(id, text, peSpecial) {
  const el = $(id);
  if (peSpecial) { /* 四诊摘要并入体格检查：优先追加到体温输入后的自由文本 */
    el.value = (el.value ? el.value + '  ' : '') + text;
  } else {
    el.value = (el.value ? el.value.replace(/\s*$/, '') + '\n' : '') + text;
  }
  el.dispatchEvent(new Event('change', { bubbles: true }));
}

/* ---------- 说明书速查（开方链路内联查询） ----------
   医生开方那一刻只有药名，没有条目 id：按名称取说明书，同名多规格给出候选，
   指定规格时精确命中（规格不同禁忌可能不同）。库里没有条目就不假装有，直接给补录入口。 */
async function kbLookup(name, spec) {
  name = (name || '').trim();
  if (!name) return alert('先填药名，再查说明书');
  $('kbTitle').textContent = name + (spec ? '（' + spec + '）' : '');
  $('kbBox').innerHTML = '<p class="hint">查询中…</p>';
  $('kbEditLink').href = 'kb.php';
  $('mKb').classList.add('show');
  try {
    const r = await fetch(A + 'kb_by_name&name=' + encodeURIComponent(name) + (spec ? '&spec=' + encodeURIComponent(spec) : ''));
    const j = await r.json();
    if (!j.ok) { $('kbBox').innerHTML = '<p class="hint">❌ ' + esc(j.error || '查询失败') + '</p>'; return; }
    const row = j.hit;
    if (!row) {
      $('kbBox').innerHTML = `<p class="hint">知识库里还没有「${esc(name)}」的说明书。<br>开方照常，但禁忌与相互作用查不到——建议补录。</p>`;
      $('kbEditLink').href = 'kb.php?kw=' + encodeURIComponent(name);
      return;
    }
    const f = j.fields || {};
    const sec = (k) => row[k] ? `<div class="kbf"><b>${esc(f[k] || k)}</b><p>${esc(row[k])}</p></div>` : '';
    const others = (j.specs || []).filter(s => s.spec !== row.spec);
    $('kbBox').innerHTML = `
      <div class="kbmeta">${esc(j.cat_cn || row.category)} · 规格 ${esc(row.spec)}${row.manufacturer ? ' · ' + esc(row.manufacturer) : ''}${row.updated_at ? ' · 更新 ' + esc(String(row.updated_at).slice(0, 10)) : ''}${j.spec_exact === false ? ' · <span style="color:#c0392b">该规格未维护，下面是同名其他规格</span>' : ''}</div>
      ${sec('indications')}${sec('dosage')}
      <div class="kbf warn">${sec('contraindications') || '<b>禁忌</b><p style="color:#99a1ad">未填写——开方前请人工确认</p>'}${sec('interactions')}</div>
      ${sec('precautions')}${sec('adverse')}${sec('storage')}
      ${others.length ? `<div class="kbmeta">同名其他规格：${others.map(s => `<a href="javascript:;" onclick="kbLookup('${jsq(name)}','${jsq(s.spec)}')">${esc(s.spec)}</a>`).join(' / ')}</div>` : ''}`;
    $('kbEditLink').href = 'kb.php?id=' + row.id;
  } catch (e) {
    $('kbBox').innerHTML = '<p class="hint">❌ 网络异常，说明书暂不可用</p>';
  }
}

/* ---------- 初始化（defer 脚本在 DOMContentLoaded 前执行，需等其就绪） ---------- */
function _initAll() {
  tcmCount();
  dentalRender();
  speechInit();
  recorderInit();
  if (window.matchMedia('(max-width: 768px)').matches) document.querySelector('.mview').style.display = 'flex';
  loadQueue(); setInterval(loadQueue, 30000);
  refreshHomeSubs(); setInterval(refreshHomeSubs, 60000);
  /* 深链：?visit=ID 直接打开该次接诊（外部跳转/验收用）；?kb=药名 顺带打开说明书速查。
     kb 查询不依赖接诊数据（只用传进来的药名），所以直接调用，不必等 CUR 回填。 */
  const qp = new URLSearchParams(location.search);
  if (qp.get('visit')) openVisit(parseInt(qp.get('visit')) || 0);
  if (qp.get('kb')) kbLookup(qp.get('kb'), qp.get('spec') || '');
}
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', _initAll);
else _initAll();
</script>
</body>
</html>
