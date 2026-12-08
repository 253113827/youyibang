<?php
/* 有医帮 - 移动端全角色工作台
 * 定位：ABC 的移动端是按角色给"手机上最常做的那几件事"。本项目此前只有 reception.php
 * 做了手机自适应（医生接诊），收费/药房/前台在手机上要自己找入口、还要在桌面表格里翻，
 * 等于"能用但不好用"。这里补一层按角色的移动工作台：进来就看到自己该干的活有几件、
 * 一键直达对应页面，底部固定 tab 切换。
 *
 * 口径：
 *  - 待办数字全部按"今天"算，与各业务页口径同源（医生看自己名下、收费/药房看全院当日）；
 *  - 不做第二套统计：能用现有表直接算的直接算，能复用函数的复用（如库存告警口径与
 *    stock_alerts 一致：stock<=0 记缺货、min_stock>0 且 stock<=min_stock 记低库存）；
 *  - 模块入口按权限矩阵（can()）过滤，没权限的不显示，避免点进去被弹回首页。 */

require_once __DIR__ . '/labels.php';
require_once __DIR__ . '/perm.php'; /* 患者端可见范围按角色判（can），与后台同一套权限口径 */

/* 今日待办：按角色返回 [{k,label,cnt,amount,link,sub}]。cnt=0 也返回（页面显示"无待办"更安心）。 */
function m_todo(PDO $pdo, string $role, int $uid): array {
    $q = function (string $sql, array $args = []) use ($pdo): array {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $r = $st->fetch();
        return $r ?: ['c' => 0, 'a' => 0.0];
    };
    $out = [];
    if ($role === 'doctor' || $role === 'admin') {
        $own = $role === 'doctor' ? ' AND v.doctor_id=' . $uid : '';
        $w = $q("SELECT COUNT(*) c FROM visits v JOIN patients p ON p.id=v.patient_id WHERE DATE(v.registered_at)=CURDATE() AND v.status='waiting' AND p.is_deleted=0" . $own);
        $ing = $q("SELECT COUNT(*) c FROM visits v JOIN patients p ON p.id=v.patient_id WHERE DATE(v.registered_at)=CURDATE() AND v.status='in_visit' AND p.is_deleted=0" . $own);
        $done = $q("SELECT COUNT(*) c FROM visits v JOIN patients p ON p.id=v.patient_id WHERE DATE(v.registered_at)=CURDATE() AND v.status='done' AND p.is_deleted=0" . $own);
        $out[] = ['k' => 'waiting', 'label' => '待诊', 'cnt' => (int)$w['c'], 'link' => 'reception.php', 'sub' => '今天排到的病人'];
        $out[] = ['k' => 'in_visit', 'label' => '就诊中', 'cnt' => (int)$ing['c'], 'link' => 'reception.php', 'sub' => '正在处理的'];
        $out[] = ['k' => 'done', 'label' => '已完成', 'cnt' => (int)$done['c'], 'link' => 'reception.php', 'sub' => '今天已录完病历'];
    }
    if ($role === 'cashier' || $role === 'admin') {
        $un = $q("SELECT COUNT(*) c, SUM(total_fee) a FROM visits v JOIN patients p ON p.id=v.patient_id
            WHERE DATE(v.registered_at)=CURDATE() AND v.status IN ('in_visit','done') AND v.pay_status='unpaid' AND p.is_deleted=0");
        $paid = $q("SELECT COUNT(*) c, SUM(total) a FROM charge_orders WHERE DATE(paid_at)=CURDATE() AND status='paid'");
        $out[] = ['k' => 'unpaid', 'label' => '待收费', 'cnt' => (int)$un['c'], 'amount' => round((float)$un['a'], 2), 'link' => 'charge.php', 'sub' => '今天还没收的钱'];
        $out[] = ['k' => 'paid', 'label' => '今日实收', 'cnt' => (int)$paid['c'], 'amount' => round((float)$paid['a'], 2), 'link' => 'charge.php', 'sub' => '已收款单'];
    }
    if ($role === 'pharmacy' || $role === 'admin') {
        $todo = $q("SELECT COUNT(*) c FROM visits v JOIN patients p ON p.id=v.patient_id
            WHERE DATE(v.registered_at)=CURDATE() AND p.is_deleted=0
              AND EXISTS (SELECT 1 FROM charge_orders o WHERE o.visit_id=v.id AND o.status='paid')
              AND NOT EXISTS (SELECT 1 FROM dispense_orders d WHERE d.visit_id=v.id AND d.status='issued')");
        $alert = $q("SELECT COUNT(*) c FROM drug_dict WHERE stock<=0 OR (min_stock>0 AND stock<=min_stock)");
        $out[] = ['k' => 'dispense', 'label' => '待发药', 'cnt' => (int)$todo['c'], 'link' => 'dispense.php', 'sub' => '已收费未发药'];
        $out[] = ['k' => 'stock', 'label' => '库存告警', 'cnt' => (int)$alert['c'], 'link' => 'stock.php', 'sub' => '缺货/低于下限'];
    }
    if ($role === 'assistant' || $role === 'admin') {
        $apt = $q("SELECT COUNT(*) c FROM appointments WHERE visit_date=CURDATE() AND status!='cancelled'");
        $que = $q("SELECT COUNT(*) c FROM appointments WHERE visit_date=CURDATE() AND status IN ('called','in_visit')");
        $newp = $q("SELECT COUNT(*) c FROM patients WHERE DATE(created_at)=CURDATE() AND is_deleted=0");
        $out[] = ['k' => 'appt', 'label' => '今日预约', 'cnt' => (int)$apt['c'], 'link' => 'appointment_admin.php', 'sub' => '含已叫号'];
        $out[] = ['k' => 'queue', 'label' => '候诊中', 'cnt' => (int)$que['c'], 'link' => 'board.php', 'sub' => '已叫号/就诊中'];
        $out[] = ['k' => 'newp', 'label' => '今日建档', 'cnt' => (int)$newp['c'], 'link' => 'patients.php', 'sub' => '新患者'];
    }
    return $out;
}

/* 模块入口：按权限过滤。返回 [{label,link,icon}]，页面九宫格直接渲染。 */
function m_modules(string $role): array {
    $all = [
        ['label' => '接诊工作台', 'link' => 'reception.php', 'icon' => '🩺', 'cap' => 'opd_edit'],
        ['label' => '患者档案', 'link' => 'patients.php', 'icon' => '👤', 'cap' => 'patient_edit'],
        ['label' => '收费', 'link' => 'charge.php', 'icon' => '💵', 'cap' => 'charge_pay'],
        ['label' => '发药', 'link' => 'dispense.php', 'icon' => '💊', 'cap' => 'dispense'],
        ['label' => '库存', 'link' => 'stock.php', 'icon' => '📦', 'cap' => 'stock_edit'],
        ['label' => '预约管理', 'link' => 'appointment_admin.php', 'icon' => '📅', 'cap' => 'queue_manage'],
        ['label' => '叫号台', 'link' => 'board.php', 'icon' => '📢', 'cap' => 'queue_manage'],
        ['label' => '会员储值', 'link' => 'member.php', 'icon' => '💳', 'cap' => 'member_view'],
        ['label' => '代煎快递', 'link' => 'decoction.php', 'icon' => '🍵', 'cap' => 'decoction_view'],
        ['label' => '理疗执行', 'link' => 'therapy.php', 'icon' => '🧘', 'cap' => 'therapy_view'],
        ['label' => 'AI 舌诊', 'link' => 'tongue.php', 'icon' => '👅', 'cap' => 'tongue_view'],
        ['label' => '检验', 'link' => 'lab.php', 'icon' => '🧪', 'cap' => 'lab_view'],
        ['label' => '随访客户', 'link' => 'followup.php', 'icon' => '📞', 'cap' => 'followup_view'],
        ['label' => '药品知识库', 'link' => 'kb.php', 'icon' => '📖', 'cap' => 'kb_view'],
        ['label' => '业绩报表', 'link' => 'report.php', 'icon' => '📈', 'cap' => 'report_view'],
        ['label' => '经营日报', 'link' => 'daily.php', 'icon' => '🗓', 'cap' => 'daily_view'],
        ['label' => '追溯码', 'link' => 'trace.php', 'icon' => '🔖', 'cap' => 'trace_view'],
        ['label' => '医保合规', 'link' => 'insurance.php', 'icon' => '🏥', 'cap' => 'ins_view'],
        ['label' => '营销触达', 'link' => 'mkt.php', 'icon' => '📣', 'cap' => 'mkt_view'],
        ['label' => '业绩提成', 'link' => 'comm.php', 'icon' => '💰', 'cap' => 'comm_view'],
        ['label' => '审计台账', 'link' => 'audit.php', 'icon' => '🧾', 'cap' => 'audit_view'],
    ];
    $out = [];
    foreach ($all as $m) {
        if ($role === 'admin' || can($m['cap'])) $out[] = ['label' => $m['label'], 'link' => $m['link'], 'icon' => $m['icon']];
    }
    return $out;
}

/* 角色中文名：走 lib/labels.php 单点（原先这里自写一份「接诊医生/前台助理」，
 * 与审计/账号页的「医生/前台」不一致）。 */
function m_role_cn(string $role): string {
    return labels_role($role);
}
