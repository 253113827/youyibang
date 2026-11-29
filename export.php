<?php
/* 有医帮 · 数据导出中心
 * 五类数据出 CSV：就诊明细 / 处方逐味 / 患者档案 / 收费流水 / 审计日志。
 * 权限按能力判定（export_data、audit_view），矩阵来自 lib/perm.php——与 api.php 同一份，
 * 不在页面里复制矩阵，避免两处漂移。 */
require __DIR__ . '/config.php';
need_login();
require __DIR__ . '/lib/perm.php';
header('Content-Type: text/html; charset=utf-8');
$me = current_user();
$canExport = can('export_data');
$canAudit = can('audit_view');
$ROLE_CN = ['admin' => '管理员', 'doctor' => '医生', 'cashier' => '收费员', 'pharmacy' => '药房', 'assistant' => '前台'];
$today = date('Y-m-d');
$mStart = date('Y-m-01');
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>数据导出 - 有医帮</title>
<link rel="stylesheet" href="assets/style.css">
<style>
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px}
.navbar .logo{font-weight:700;margin-right:14px}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto}
.wrap{max-width:980px;margin:20px auto;padding:0 14px}
.hd{display:flex;align-items:center;gap:12px;margin-bottom:6px}
.hd h2{font-size:18px;color:#1f6f43;margin:0}
.sub{font-size:12px;color:#99a1ad;margin-bottom:14px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
.xcard{background:#fff;border-radius:10px;padding:14px 16px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.xcard h3{font-size:14px;margin:0 0 6px;color:#1f2937}
.xcard p{font-size:12px;color:#66707a;margin:0 0 10px;line-height:1.6}
.xcard .cols{font-size:11px;color:#99a1ad;margin-bottom:10px}
.xcard.dis{opacity:.55}
.range{display:flex;gap:8px;align-items:center;flex-wrap:wrap;background:#fff;border-radius:10px;padding:10px 12px;margin-bottom:14px;box-shadow:0 1px 4px rgba(0,0,0,.05)}
.range label{font-size:12px;color:#66707a}
.range input{width:130px;padding:6px 8px;border:1px solid #d3dce6;border-radius:4px;font-size:13px}
.range .hint{font-size:12px;color:#99a1ad}
.note{font-size:12px;color:#99a1ad;margin-top:14px;line-height:1.8}
@media (max-width:760px){
  .navbar{overflow-x:auto}
  .navbar .logo,.navbar a,.navbar .right{white-space:nowrap;flex:none}
  .wrap{padding:0 10px}
  .grid{grid-template-columns:1fr}
  .range input{width:100%;max-width:150px}
}
</style>
</head>
<body>
<nav class="navbar">
  <span class="logo">有医帮</span>
  <a href="reception.php">门诊</a>
  <a href="patients.php">患者管理</a>
  <a href="analytics.php">数据分析</a>
  <a href="report.php">业绩报表</a>
  <a class="act" href="export.php">数据导出</a>
  <span class="right"><a href="account.php">我的账号</a> <a href="logout.php">退出</a></span>
</nav>

<div class="wrap">
  <div class="hd"><h2>📤 数据导出中心</h2></div>
  <div class="sub">当前账号 <?= htmlspecialchars((string)$me['username']) ?> · 角色 <?= htmlspecialchars($ROLE_CN[$me['role']] ?? $me['role']) ?>。
    导出为 Excel 兼容 CSV（UTF-8 BOM），可直接双击打开。</div>

  <div class="range">
    <label>区间</label>
    <input type="date" id="from" value="<?= htmlspecialchars($mStart) ?>">
    <label>至</label>
    <input type="date" id="to" value="<?= htmlspecialchars($today) ?>">
    <span class="hint">就诊/处方/收费/审计按此区间过滤；留空表示全量导出</span>
  </div>

  <div class="grid">
    <div class="xcard <?= $canExport ? '' : 'dis' ?>">
      <h3>就诊明细</h3>
      <p>一行一次就诊：患者信息、接诊医生、就诊类型、费用构成、支付状态、诊断。</p>
      <div class="cols">就诊号 · 挂号时间 · 姓名 · 电话 · 建档号 · 挂号/中药/治疗/西药费 · 合计 · 诊断</div>
      <button class="btn sm" <?= $canExport ? '' : 'disabled' ?> onclick="go('export_visits')">下载 CSV</button>
    </div>

    <div class="xcard <?= $canExport ? '' : 'dis' ?>">
      <h3>处方逐味明细</h3>
      <p>一行一味，供抓药核对与用药审计。空处方保留一行，避免剂数与金额信息丢失。</p>
      <div class="cols">处方ID · 就诊号 · 患者 · 开方时间 · 处方类型 · 剂数 · 药味 · 炮制 · 数量 · 单价 · 备注</div>
      <button class="btn sm" <?= $canExport ? '' : 'disabled' ?> onclick="go('export_rx_items')">下载 CSV</button>
    </div>

    <div class="xcard <?= $canExport ? '' : 'dis' ?>">
      <h3>患者档案</h3>
      <p>全量患者档案（未删除）：身份、联系方式、过敏史、既往史、标签与会员等级。</p>
      <div class="cols">建档号 · 姓名 · 性别 · 年龄 · 出生日期 · 电话 · 身份证 · 过敏史 · 既往史 · 初/末诊时间</div>
      <button class="btn sm" <?= $canExport ? '' : 'disabled' ?> onclick="go('export_patients')">下载 CSV</button>
    </div>

    <div class="xcard <?= $canExport ? '' : 'dis' ?>">
      <h3>收费流水</h3>
      <p>按开单时间导出：应收/实收/找零、支付方式、操作员、退款时间与原因，对账与日结的底稿。</p>
      <div class="cols">单号 · 就诊号 · 患者 · 应收 · 实收 · 状态 · 支付方式 · 操作员 · 支付/退款时间</div>
      <button class="btn sm" <?= $canExport ? '' : 'disabled' ?> onclick="go('export_charge')">下载 CSV</button>
    </div>

    <div class="xcard <?= $canAudit ? '' : 'dis' ?>">
      <h3>审计日志</h3>
      <p>操作留痕导出，合规检查与纠纷复盘用。需「审计查看」权限（医生/收费/药房/管理员持有）。</p>
      <div class="cols">时间 · 操作人 · 角色 · 动作 · 对象 · 摘要 · IP</div>
      <button class="btn sm" <?= $canAudit ? '' : 'disabled' ?> onclick="go('export_audit')">下载 CSV</button>
    </div>
  </div>

  <div class="note">
    导出文件不落服务器磁盘：每次请求即时生成并直接下发，因此不占空间，也不会出现「导出文件堆积」的问题。<br>
    全量导出（区间留空）在数据量大时会占用较多内存——当前量级（数千次就诊）没有问题，数据量上到十万级后再考虑分批流式输出。<br>
    <?= $canExport ? '' : '当前角色无「数据导出」权限，卡片置灰。' ?>
  </div>
</div>

<script>
function go(act) {
  const f = document.getElementById('from').value;
  const t = document.getElementById('to').value;
  const q = [];
  if (f) q.push('from=' + encodeURIComponent(f));
  if (t) q.push('to=' + encodeURIComponent(t));
  location.href = 'api.php?act=' + act + (q.length ? '&' + q.join('&') : '');
}
</script>
</body>
</html>
