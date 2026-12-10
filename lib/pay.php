<?php
/* 有医帮 - 支付方式口径唯一来源
 *
 * 为什么要单列：这个映射原来在 api.php 里抄了三份（收费导出、收费单打印、
 * 收款校验各一份），任何一份改了另外两份不会跟着改，导出与打印就会出现
 * 「同一笔收款一边显示微信、一边显示 wechat」。新增支付渠道时只改这里。
 */
function pay_methods(): array {
    return ['cash' => '现金', 'wechat' => '微信', 'alipay' => '支付宝', 'card' => '银行卡',
        'insurance' => '医保', 'balance' => '储值余额', 'other' => '其他'];
}
function pay_method_cn(string $k): string {
    $m = pay_methods();
    return $m[$k] ?? $k;
}
/* 校验用：不在表里的支付方式一律拒绝，避免脏数据进库 */
function pay_method_valid(string $k): bool {
    return isset(pay_methods()[$k]);
}
