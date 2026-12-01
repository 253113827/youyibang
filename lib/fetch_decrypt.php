<?php
/* 有医帮 - 取数层解密单点（手机号 + 处方明细）
 *
 * 为什么在取数层做，而不是像病历那样逐个读点改：
 * 手机号有 35 处读点（患者列表、随访、营销、快递、收费、会员、患者端、开放 API……），
 * 处方明细有二十余处读点（收费构造、发药单、煎药单、打印件、OFD 导出、患者端、模板套用、
 * 历史处方、修复脚本……）。逐个加解密调用的失败模式是"漏一处就把密文流给用户"——
 * 漏了不报错：手机号显示成 enc:v1:AbCd...（人眼能看出来），处方则是"这张处方是空的"
 * 或"检查费治疗费算成 0"（人眼看不出来）。放在取数层，覆盖是按构造保证的：
 * 只要走 db() 取的数，这些列一律已解密，漏不掉。
 *
 * 口径：
 *  - 只认列名白名单（phone/patient_phone/contact_phone/receiver_phone/mobile/items），
 *    病历自由文本列与结构化列仍由 clinical_dec_row() 显式解密，两套互不干扰；
 *  - 只处理带 enc:v1: 前缀的值：明文历史行原样返回，不误伤；`clinics.phone`（机构电话）、
 *    `rx_templates.items`（医生处方模板）、`member_packages.items`（卡项说明）这种
 *    **同名不同义**的列也不会被动——它们不带前缀，解密是空操作；
 *  - `items` 解不开时给**能解码的占位数组**（rx_items_fallback），不是裸占位串：
 *    裸串会让下游 json_decode 失败、`?: []` 把"解不开"当成"没开药"，静默变空；
 *  - 只在关联数组模式下生效；FETCH_NUM/FETCH_COLUMN 不动（键不是列名，认不出来）。
 *
 * 代价（诚实说明）：取数层"顺手"解密，写回时必须显式再加密——谁把取出的明文直接 UPDATE
 * 回去，库里就留一条明文。所以每个写点都过 phone_fields() / rx_items_enc()，
 * merge 的补录分支单独处理。
 *
 * **一个必须记住的坑：不许 `foreach ($st as $row)` 直接遍历 PDOStatement。**
 * PHP 的 foreach 走的是 PDOStatement 内部实现的 fetch，**不经过子类覆写的 fetch()**，
 * 于是拿到的是密文——而且不报错：处方会算成 0、手机号会显示成 enc:v1:…。
 * 线上金额自检就因此报过一堆"存 731.22、算 0"的假账（`lib/fee.php` 曾用 foreach 遍历
 * 处方表）。一律用 `->fetchAll()`（已覆写、会解密）或显式 `->fetch()`。
 * `verify.sh` 第 35 组守着这条。
 */
declare(strict_types=1);
require_once __DIR__ . '/crypt.php';
require_once __DIR__ . '/rx_crypt.php';

class YybDecryptStatement extends PDOStatement {
    /* 列名白名单：只有这些列会被尝试解密 */
    private const COLS = ['phone' => 1, 'patient_phone' => 1, 'contact_phone' => 1,
        'receiver_phone' => 1, 'mobile' => 1, 'items' => 1];

    protected function __construct() {}

    private static function fix(array $row): array {
        foreach ($row as $k => $v) {
            if (!is_string($v) || $v === '' || !isset(self::COLS[$k])) continue;
            if (strncmp($v, 'enc:v1:', 7) !== 0) continue;
            /* JSON 列（处方明细）解不开要给可解码占位；文本列给占位文字即可 */
            $row[$k] = ($k === 'items') ? rx_items_dec($v) : crypt_dec_or($v);
        }
        return $row;
    }

    private static function assoc(int $mode): bool {
        return $mode === PDO::FETCH_ASSOC || $mode === PDO::FETCH_DEFAULT;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
                          int $cursorOffset = 0): mixed {
        $r = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        if (!is_array($r) || !self::assoc($mode)) return $r;
        return self::fix($r);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        $rows = parent::fetchAll($mode, ...$args);
        if (!self::assoc($mode)) return $rows;
        foreach ($rows as $i => $r) { if (is_array($r)) $rows[$i] = self::fix($r); }
        return $rows;
    }
}
