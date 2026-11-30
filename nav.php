<?php
/* 全站导航唯一来源（partial，被各页 include）
 * 为什么抽出来：导航原先在每个页面里各写一份，24 个页面写成了 6 种口径——条目数从 8 到 14 不等，
 * 「患者查询/患者管理」两种叫法并存，新加的医保合规只在自身页面有入口。改一处漏一处，
 * 用户在不同页面看到的菜单都不一样，这是最容易被投诉的不一致。
 * 现在只有一个清单：条目、文案、权限闸门、顺序全在这里；页面只传自己的文件名标当前项。
 * 权限闸门沿用 lib/perm.php 的 can()，与接口鉴权同一份矩阵，不会出现「菜单有、点进去 403」。
 * 窄屏处理：导航条目多，手机上不能靠横向滚动（用户看不到滚动条就不认为右边还有入口），
 * 改成换行铺开，账号/退出单独占一行，避免跟业务入口混在一起误点。 */
if (!function_exists('can')) require_once __DIR__ . '/lib/perm.php';

$navCur = isset($NAV_CURRENT) ? (string)$NAV_CURRENT : '';
/* [文件名, 文案, 能力闸门]：闸门为 null 表示所有登录角色可见；
 * 数组表示「任一能力命中即可」（如库存：药房有 stock_edit，管理员有 drug_master）。 */
$navItems = [
    ['index.php',     '工作台',   null],
    ['reception.php', '接诊',     null],
    ['charge.php',    '收费',     null],
    ['member.php',    '会员储值', 'member_view'],
    ['therapy.php',   '理疗执行', 'therapy_view'],
    ['trace.php',     '追溯码',   'trace_view'],
    ['insurance.php', '医保合规', 'ins_view'],
    ['followup.php',  '客户维护', 'followup_view'],
    ['mkt.php',       '营销触达', 'mkt_view'],
    ['dispense.php',  '药房',     'dispense'],
    ['decoction.php', '代煎快递', 'decoction_view'],
    ['stock.php',     '库存',     ['stock_edit', 'drug_master']],
    ['kb.php',        '知识库',   'kb_view'],
    ['clinic.php',    '门店',     'clinic_view'],
    ['webhook.php',   '对接',     'webhook_view'],
    ['daily.php',     '日报',     'daily_view'],
    ['tongue.php',    '舌诊',     'tongue_view'],
    ['lab.php',       '检验',     'lab_view'],
    ['analytics.php', '统计',     'report_view'],
    ['report.php',    '业绩',     'report_view'],
    ['comm.php',      '提成',     'comm_view'],
    ['audit.php',     '审计',     'audit_view'],
    ['rx_audit.php',  '审方台账', 'audit_view'],
    ['reg.php',       '卫健监管', 'reg_view'],
    ['export.php',    '导出',     'export_data'],
];
?>
<style>
/* 基础样式也放在这里：组件自带样式，页面不必再各写一份。
 * 历史坑：新增页面只 include 了 nav.php 却没抄 .navbar 样式，导航渲染成一排默认蓝色链接。
 * 各页原先自带的 .navbar 规则与此等价，重复定义不影响；此处位于文档靠后，窄屏规则优先。 */
.navbar{display:flex;gap:4px;align-items:center;background:#1f6f43;color:#fff;padding:0 12px;height:44px;overflow-x:auto;-webkit-overflow-scrolling:touch}
.navbar .logo{font-weight:700;margin-right:14px;white-space:nowrap}
.navbar a{color:#d6efe0;text-decoration:none;padding:6px 10px;border-radius:6px;font-size:13px;white-space:nowrap}
.navbar a.act{background:#2e9159;color:#fff}
.navbar .right{margin-left:auto;white-space:nowrap}
/* 窄屏：条目多，横向滚动等于把右边的入口藏起来。改成换行铺开；
 * 账号/退出单独占一行靠左并加一道分隔线，不跟业务入口混排误点。 */
@media (max-width:640px){
  .navbar{height:auto!important;min-height:44px;flex-wrap:wrap;padding:6px 8px!important;overflow:visible!important}
  .navbar .logo{margin-right:8px}
  .navbar a{padding:5px 8px!important;font-size:12px!important}
  .navbar .right{margin-left:0!important;flex-basis:100%;display:flex;gap:4px;padding-top:5px;border-top:1px solid rgba(255,255,255,.15)}
}
</style>
<nav class="navbar">
  <span class="logo">有医帮</span>
<?php foreach ($navItems as [$file, $label, $cap]):
    $show = true;
    if ($cap !== null) {
        $caps = is_array($cap) ? $cap : [$cap];
        $show = false;
        foreach ($caps as $c) { if (can($c)) { $show = true; break; } }
    }
    if (!$show) continue;
    $act = ($navCur === $file) ? ' class="act"' : '';
?>
  <a href="<?= htmlspecialchars($file, ENT_QUOTES) ?>"<?= $act ?>><?= htmlspecialchars($label, ENT_QUOTES) ?></a>
<?php endforeach; ?>
  <span class="right"><a href="account.php">我的账号</a> <a href="logout.php">退出</a></span>
</nav>
