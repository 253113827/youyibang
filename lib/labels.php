<?php
/* 有医帮 - 文案单点（角色名 / 就诊状态 / 预约状态）
 *
 * 为什么有这个文件：同一批枚举在各页各写一份，已经出现口径漂移——
 *   · 角色名：audit.php 写「收费」，其余五处写「收费员」；
 *   · 就诊状态：接诊页/接口写「已诊」，患者端 wx.php 写「已完成」；
 *   · 预约状态：appointment.php 与 appointment_admin.php 各一份（还带 emoji 差异）。
 * 漂移的后果不是"看起来不整齐"，而是同一件事在两页显示成两个词，患者和收费员对不上。
 *
 * 口径（按业务语义定，不按页面习惯定）：
 *   · 就诊完成态统一「已诊」（内部页与接口同一套）；患者端单独一套 patient 口径，
 *     把内部术语换成「已完成」——患者看不懂「已诊」，这不是漂移，是受众不同。
 *   · 预约状态「待诊」指"已约未到"，与就诊的「待诊」（已挂号未接诊）同词不同对象，
 *     但各自在自己的对象上保持一致。
 *   · 角色名统一「收费员」，不再出现「收费」这种半截写法。
 *
 * 用法：页面/接口一律调用本文件的函数或取 map 注入前端，禁止再手写一份字面量。
 */

/* 角色名（含 admin，内置管理员不在 users 表但审计里会出现） */
function labels_role_map(): array {
    return [
        'admin'     => '管理员',
        'doctor'    => '医生',
        'cashier'   => '收费员',
        'pharmacy'  => '药房',
        'assistant' => '前台',
    ];
}

function labels_role(string $role): string {
    $m = labels_role_map();
    return $m[$role] ?? $role;
}

/* 就诊状态（内部口径：接诊页、接口、审计、收费/发药引用）
 * 作废是第四种事实：挂号了但没形成就诊（无病历/处方/收费单）。没有它，那批挂号只能永远
 * 挂着或被人强行标完成——两种都在说谎。 */
function labels_visit_map(): array {
    return [
        'waiting'   => '待诊',
        'in_visit'  => '就诊中',
        'done'      => '已诊',
        'cancelled' => '作废',
    ];
}

function labels_visit(string $st): string {
    $m = labels_visit_map();
    return $m[$st] ?? $st;
}

/* 就诊状态（患者端口径：不用「已诊」这种内部术语）
 * 作废对患者说「未就诊」——「作废」是内部记账用语，患者看不懂，也不该看到一条"作废的就诊" */
function labels_visit_patient_map(): array {
    return [
        'waiting'   => '待诊',
        'in_visit'  => '就诊中',
        'done'      => '已完成',
        'cancelled' => '未就诊',
    ];
}

function labels_visit_patient(string $st): string {
    $m = labels_visit_patient_map();
    return $m[$st] ?? $st;
}

/* 预约状态（已约未到/叫号/就诊中/完成/过号/取消） */
function labels_appt_map(): array {
    return [
        'pending'   => '待诊',
        'called'    => '已叫号',
        'in_visit'  => '就诊中',
        'done'      => '已完成',
        'noshow'    => '过号',
        'cancelled' => '已取消',
    ];
}

function labels_appt(string $st): string {
    $m = labels_appt_map();
    return $m[$st] ?? $st;
}

/* 收费单状态 */
function labels_charge_map(): array {
    return [
        'unpaid'  => '待收费',
        'paid'    => '已收费',
        'refund'  => '已退费',
    ];
}

function labels_charge(string $st): string {
    $m = labels_charge_map();
    return $m[$st] ?? $st;
}

/* 发药单状态 */
function labels_dispense_map(): array {
    return [
        'pending' => '待发药',
        'issued'  => '已发药',
        'void'    => '已作废',
    ];
}

function labels_dispense(string $st): string {
    $m = labels_dispense_map();
    return $m[$st] ?? $st;
}

/* 提成结算状态（draft→reviewed→paid，void=作废） */
function labels_comm_map(): array {
    return [
        'draft'    => '待审核',
        'reviewed' => '已审核',
        'paid'     => '已发放',
        'void'     => '已作废',
    ];
}

function labels_comm(string $st): string {
    $m = labels_comm_map();
    return $m[$st] ?? $st;
}

/* 前端注入：把某个 map 变成可嵌进 <script> 的 JSON（避免各页各写一份 JS 字面量）。
 * JSON_UNESCAPED_UNICODE 保证中文不变成 \uXXXX（调试时能直接看懂）。 */
function labels_js(array $map): string {
    return json_encode($map, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
}

/* 医生名解析（唯一实现）。
 *
 * 为什么单列：同一件事此前有六份写法，口径还不同——
 *   · api.php 报表用 users.username（显示登录账号，如 test_doctor）；
 *   · dailyreport 用 real_name → username（显示真名，较正确）；
 *   · comm.php 借日报那份；
 *   · 病历打印直接拼「医生#3」；
 *   · 接诊页前端拼「医生#uid」；
 *   · 经营分析还有一份带"单医生诊所猜名"的特例。
 * 结果是同一个医生在打印件上写「医生#3」、在日报里写真名、在报表里写账号名——
 * 患者拿到病历看不出接诊的是谁，管理层对账时又要猜「医生#3」是哪位。
 *
 * 口径（按"给人看"的目标定）：真名优先，没填真名用账号名，都没有才回退「医生#id」；
 * 内置管理员（ADMIN_USER）不在 users 表，uid=1 是历史默认接诊人，用常量兜底。
 * 不编造姓名：两者都空时保留「医生#id」，让人知道要回后台补真名。
 */
function labels_doctor_map(PDO $pdo): array {
    $m = [];
    try {
        $st = $pdo->query("SELECT id, username, real_name FROM users");
        foreach ($st->fetchAll() as $r) {
            $n = trim((string)($r['real_name'] ?? ''));
            if ($n === '') $n = trim((string)($r['username'] ?? ''));
            if ($n !== '') $m[(int)$r['id']] = $n;
        }
    } catch (Throwable $e) {
        /* users 表缺列等异常不能让页面挂掉：回退成空表，标签侧继续用「医生#id」 */
        $m = [];
    }
    if (!isset($m[1]) && defined('ADMIN_USER') && (string)ADMIN_USER !== '') $m[1] = (string)ADMIN_USER;
    return $m;
}

function labels_doctor(int $uid, array $map): string {
    if ($uid <= 0) return '未指定';
    if (isset($map[$uid]) && (string)$map[$uid] !== '') return (string)$map[$uid];
    return '医生#' . $uid;
}

/* 医生姓名快照：写入记录那一刻把「当时的名字」冻住。
 * 为什么需要：姓名是实时解析的（真名→账号名→医生#id），医生改名后历史打印件跟着变——患者手上
 * 那份纸质病历写着旧名，系统重打却是新名，两边对不上；审计上也没法证明「当时是谁接诊」。
 * 快照不是缓存，是凭证：记的是记录发生那一刻的名字，之后不随改名。
 * 取不到名字时返回空串（不是「医生#id」）：空串让打印侧回退实时解析，等真名补上后仍能正确显示；
 * 存「医生#id」反而会把编号冻死，补了真名也不改。 */
function labels_doctor_now(PDO $pdo, int $uid): string {
    if ($uid <= 0) return '';
    try {
        $st = $pdo->prepare('SELECT username, real_name FROM users WHERE id=?');
        $st->execute([$uid]);
        $r = $st->fetch();
        if ($r) {
            $n = trim((string)($r['real_name'] ?? ''));
            if ($n === '') $n = trim((string)($r['username'] ?? ''));
            if ($n !== '') return $n;
        }
    } catch (Throwable $e) {
        return '';
    }
    /* 内置管理员不在 users 表：只有它是已知常量时才有名字可取，否则留空给实时解析兜 */
    if ($uid === 1 && defined('ADMIN_USER') && (string)ADMIN_USER !== '') return (string)ADMIN_USER;
    return '';
}

/* 打印/历史取医生名：优先用记录上的姓名快照（当时是谁），没有快照才回退实时解析。
 * 加列之前的历史行没有快照，回退是唯一选择；新行有快照，改名不再改写已出的单据。 */
function labels_doctor_row(array $row, array $map): string {
    $snap = trim((string)($row['doctor_name_snap'] ?? ''));
    if ($snap !== '') return $snap;
    $uid = (int)($row['doctor_id'] ?? $row['uid'] ?? 0);
    return labels_doctor($uid, $map);
}
