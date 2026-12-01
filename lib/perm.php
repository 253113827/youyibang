<?php
/* 权限矩阵与身份判定（共享库）
 * 抽出来的原因：矩阵原先只写在 api.php 里，页面（如导出中心）要按能力决定按钮可用性
 * 就得复制一份矩阵——两处矩阵必然漂移。这里做成唯一来源，api.php 与页面都引它。
 * 注意：本库不依赖 api.php 的 fail()；拒绝逻辑由调用方处理（api.php 的 require_perm）。 */

function perm_matrix(): array {
    return [
        'admin'     => ['*'],
        'doctor'    => ['opd_edit', 'tpl_manage', 'audit_view', 'queue_manage', 'report_view', 'export_data',
                        'followup_view', 'followup_edit', 'patient_edit', 'decoction_view', 'member_view',
                        'therapy_view', 'trace_view', 'ins_view', 'emr_sign', 'reg_view', 'reg_edit', 'kb_view', 'clinic_view', 'daily_view', 'daily_push', 'tongue_view', 'tongue_edit', 'lab_view', 'lab_edit', 'mkt_view', 'mkt_edit', 'comm_view', 'comm_edit', 'wx_token', 'sec_view'],
        'cashier'   => ['charge_pay', 'charge_refund', 'charge_void', 'cashier_close', 'audit_view', 'report_view', 'export_data',
                        'followup_view', 'queue_manage', 'decoction_view', 'decoction_edit',
                        'member_view', 'member_edit', 'therapy_view', 'therapy_edit', 'trace_view', 'trace_edit', 'ins_view', 'ins_edit',
                        'reg_view', 'kb_view', 'clinic_view', 'daily_view', 'tongue_view', 'lab_view', 'mkt_view', 'mkt_edit', 'comm_view', 'wx_token'],
        'pharmacy'  => ['dispense', 'stock_edit', 'drug_master', 'audit_view', 'export_data',
                        'decoction_view', 'decoction_edit', 'member_view', 'therapy_view', 'trace_view', 'trace_edit', 'ins_view', 'reg_view', 'kb_view', 'kb_edit', 'clinic_view', 'mkt_view', 'comm_view', 'wx_token'],
        'assistant' => ['patient_edit', 'queue_manage', 'export_data', 'followup_view', 'followup_edit',
                        'decoction_view', 'member_view', 'therapy_view', 'therapy_edit', 'trace_view', 'ins_view', 'reg_view', 'kb_view', 'clinic_view', 'mkt_view', 'mkt_edit', 'comm_view', 'comm_edit', 'wx_token'],
    ];
}
function perm_labels(): array {
    return ['opd_edit' => '病历处方编辑', 'tpl_manage' => '模板管理', 'charge_pay' => '收款',
        'charge_refund' => '退费', 'charge_void' => '作废', 'cashier_close' => '日结关账',
        'dispense' => '发药退药', 'stock_edit' => '库存出入库/盘点', 'drug_master' => '药品主数据',
        'patient_edit' => '患者档案', 'audit_view' => '审计查看', 'queue_manage' => '叫号与调序',
        'report_view' => '业绩报表查看', 'user_manage' => '账号管理', 'export_data' => '数据导出',
        'followup_view' => '客户分析与随访查看', 'followup_edit' => '随访任务生成与触达记录',
        'decoction_view' => '代煎单查看', 'decoction_edit' => '代煎开单/流转/发货',
        'member_view' => '会员储值/积分查看', 'member_edit' => '会员开卡/充值/消费/卡项',
        'therapy_view' => '理疗预约/执行单查看', 'therapy_edit' => '理疗预约排期与执行划扣',
        'trace_view' => '药品追溯码查看', 'trace_edit' => '追溯码采集与上报',
        'ins_view' => '医保对码/结算查看', 'ins_edit' => '医保对码维护与结算上报',
        'emr_sign' => '电子签名与归档解锁',
        'reg_view' => '卫健监管上报查看', 'reg_edit' => '卫健监管上报提交',
        'kb_view' => '药品说明书查看', 'kb_edit' => '药品说明书维护与导入',
        'clinic_view' => '连锁门店查看与切换', 'clinic_edit' => '门店档案与人员归属维护',
        'webhook_view' => '事件回调与开放 API 查看', 'webhook_edit' => '回调订阅/密钥/重试维护',
        'daily_view' => '经营日报查看', 'daily_push' => '经营日报生成与推送配置',
        'tongue_view' => 'AI 舌诊查看', 'tongue_edit' => '舌诊识别/保存/写入病历',
        'lab_view' => '检验结果查看', 'lab_edit' => '检验结果录入与写入病历',
        'mkt_view' => '营销触达查看（人群/活动/效果）', 'mkt_edit' => '营销活动创建/执行/导出推送',
        'comm_view' => '业绩提成查看与导出', 'comm_edit' => '提成规则维护与月度核算/审核发放',
        'wx_token' => '患者微信端链接发放与撤销',
        'sec_view' => '安全中心查看（登录审计/自评/基线）', 'sec_edit' => '安全基线调整与日志清理'];
}
/* 当前登录身份。会话里的 role 由 need_login() 的会话复核按库刷新过，取到的即最新值 */
function current_user(): array {
    $uid = (int)($_SESSION['uid'] ?? 1);
    $uname = (string)($_SESSION['uname'] ?? '');
    if ($uname === '' && defined('ADMIN_USER')) $uname = (string)ADMIN_USER;
    $role = (string)($_SESSION['role'] ?? '');
    if ($role === '') $role = 'admin'; /* 旧会话兜底：不锁死 */
    return ['uid' => $uid, 'username' => $uname, 'role' => $role];
}
function can(string $cap): bool {
    $role = current_user()['role'];
    $m = perm_matrix();
    $caps = $m[$role] ?? [];
    return in_array('*', $caps, true) || in_array($cap, $caps, true);
}
