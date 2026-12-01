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

/* 就诊状态（内部口径：接诊页、接口、审计、收费/发药引用） */
function labels_visit_map(): array {
    return [
        'waiting'  => '待诊',
        'in_visit' => '就诊中',
        'done'     => '已诊',
    ];
}

function labels_visit(string $st): string {
    $m = labels_visit_map();
    return $m[$st] ?? $st;
}

/* 就诊状态（患者端口径：不用「已诊」这种内部术语） */
function labels_visit_patient_map(): array {
    return [
        'waiting'  => '待诊',
        'in_visit' => '就诊中',
        'done'     => '已完成',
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
