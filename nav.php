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
    ['m.php',         '📱移动端', null],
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
    ['sec.php',       '安全中心', 'sec_view'],
    ['rx_audit.php',  '审方台账', 'audit_view'],
    ['reg.php',       '卫健监管', 'reg_view'],
    /* 两个"藏起来的页面"：患者管理（patients.php）全字段增删改查 + 已删恢复，
       数据导入中心（upload.php）上传就诊流水表。两页都只从别处链进去、导航里没有自己的一格，
       于是"上传表格的地方不见了""患者管理在哪"这类问题反复出现——页面在、功能在，入口不在。
       补入口时按页面自己的守卫取闸门：患者管理给患者档案权限（它改的就是档案），
       导入给登录用户（柜台导表是日常动作，与接诊/收费同级）。 */
    ['patients.php',  '患者管理', 'patient_edit'],
    ['upload.php',    '数据导入', null],
    ['export.php',    '导出',     'export_data'],
    /* 下面三个页面原先没有任何导航入口——功能是有的，但只能靠直接输 URL 才进得去，
       等于"藏起来的页面"。补入口时按各自的页面守卫取闸门：打印中心给就诊相关角色，
       三单核销与它自己的守卫一致（日结或报表任一即可），账号管理只有管理员。 */
    ['print.php',     '打印中心', null],
    ['reconcile.php', '三单核销', ['cashier_close', 'report_view']],
    ['appointment_admin.php', '预约管理', 'queue_manage'],
    ['users.php',     '账号管理', 'user_manage'],
    ['ai_config.php', 'AI配置',   'user_manage'],
];
?>
<!-- 设计令牌：全站颜色/字号/间距唯一来源（Apple HIG 基准），换主题只改这一个文件 -->
<link rel="stylesheet" href="assets/design-tokens.css">
<style>
/* 头部导航（Apple HIG 风格升级）：
 * - sticky 顶栏 + 毛玻璃（saturate+blur），滚动时内容从导航底下穿过，iOS 控制中心质感
 * - 品牌名带叶标（中医门诊气质），条目分组：高频业务 / 管理 / 右侧账号区
 * - 当前项胶囊高亮（半透明白浮起），hover 有过渡
 * - 高度写进 --navh 供各页 sticky 工具条自适应（脚本在底部） */
.navbar{position:sticky;top:0;z-index:100;display:flex;flex-wrap:wrap;gap:2px;align-items:center;
  background:rgba(31,122,82,.88);backdrop-filter:saturate(1.6) blur(18px);-webkit-backdrop-filter:saturate(1.6) blur(18px);
  color:#fff;padding:6px 14px;min-height:48px;overflow:visible;
  box-shadow:0 1px 0 rgba(255,255,255,.12) inset, 0 1px 4px rgba(0,0,0,.08)}
.navbar .logo{font-weight:700;font-size:15px;margin-right:12px;white-space:nowrap;display:inline-flex;align-items:center;gap:6px;letter-spacing:.5px}
.navbar .logo .leaf{display:inline-flex;width:18px;height:18px;align-items:center;justify-content:center;border-radius:50%;background:rgba(255,255,255,.22);font-size:11px}
.navbar .group{display:flex;gap:2px;align-items:center;flex-wrap:wrap}
.navbar .sep{width:1px;height:16px;background:rgba(255,255,255,.25);margin:0 6px}
.navbar a{color:rgba(255,255,255,.85);text-decoration:none;padding:5px 10px;border-radius:7px;font-size:13px;white-space:nowrap;transition:background .15s ease,color .15s ease}
.navbar a:hover{background:rgba(255,255,255,.12);color:#fff}
.navbar a.act{background:rgba(255,255,255,.2);color:#fff;font-weight:600;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.navbar .right{margin-left:auto;white-space:nowrap;display:flex;gap:2px;align-items:center}
.navbar .right .sep{background:rgba(255,255,255,.25)}
/* 工具条（.subbar）通用修正：各页把日期/搜索框交给全局 input 规则后会被撑成整行，
 * 把同一行的筛选按钮挤成竖排单字（收费页"待收费/已收费"变成一列字，点起来都认不出）。
 * 这里统一给宽度上限 + 按钮不换行，页面各自的内联规则仍可覆盖。 */
.subbar input[type=date], .subbar input[type=datetime-local], .subbar input[type=month]{max-width:180px;width:auto}
.subbar .tabs{flex:none}
.subbar .tabs span{white-space:nowrap}
/* 窄屏：条目多，横向滚动等于把右边的入口藏起来。改成换行铺开；
 * 账号/退出单独占一行靠左并加一道分隔线，不跟业务入口混排误点。 */
@media (max-width:640px){
  .navbar{flex-wrap:wrap;padding:6px 8px!important;overflow:visible!important}
  .navbar .logo{margin-right:8px}
  .navbar a{padding:5px 8px!important;font-size:12px!important}
  .navbar .right{margin-left:0!important;flex-basis:100%;display:flex;gap:4px;padding-top:5px;border-top:1px solid rgba(255,255,255,.2)}
}
</style>
<nav class="navbar">
  <span class="logo"><span class="leaf">🌿</span>有医帮</span>
<?php
/* 条目分组：高频业务（接诊/收费/药房）与管理类之间加一道竖分隔线，
 * 视觉上把「今天要用」和「偶尔要用」分开，降低扫视成本。 */
$navGroups = [
    ['index.php','reception.php','charge.php','member.php','therapy.php','dispense.php','decoction.php','stock.php','m.php'],
];
foreach ($navItems as $i => [$file, $label, $cap]):
    $show = true;
    if ($cap !== null) {
        $caps = is_array($cap) ? $cap : [$cap];
        $show = false;
        foreach ($caps as $c) { if (can($c)) { $show = true; break; } }
    }
    if (!$show) continue;
    $act = ($navCur === $file) ? ' class="act"' : '';
    $isLastHigh = ($i < count($navItems)) && isset($navItems[$i+1]) && !in_array($navItems[$i+1][0], $navGroups[0], true) && in_array($file, $navGroups[0], true);
    if ($isLastHigh) echo '<span class="sep" aria-hidden="true"></span>';
?>
  <a href="<?= htmlspecialchars($file, ENT_QUOTES) ?>"<?= $act ?>><?= htmlspecialchars($label, ENT_QUOTES) ?></a>
<?php endforeach; ?>
  <span class="right"><span class="sep" aria-hidden="true"></span><a href="account.php">我的账号</a><a href="logout.php">退出</a></span>
</nav>
<script>
/* 导航实际高度写进 --navh：导航会随屏幕宽度换行（条目多少因角色而异），
 * 页面里 sticky 的工具条若写死 top:46px 就会压住导航。各页改用 top:var(--navh,46px) 自适应。 */
(function () {
  var nav = document.querySelector('.navbar');
  if (!nav) return;
  function sync() {
    var h = Math.round(nav.getBoundingClientRect().height);
    document.documentElement.style.setProperty('--navh', h + 'px');
  }
  sync();
  window.addEventListener('resize', sync);
  window.addEventListener('load', sync);
})();
</script>
