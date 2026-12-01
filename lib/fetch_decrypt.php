<?php
/* 有医帮 - 取数层手机号解密单点（配合 lib/phone.php 的库内加密）
 *
 * 为什么在取数层做，而不是像病历那样逐个读点改：
 * 手机号有 35 处读点（患者列表、随访、营销、快递、收费、会员、患者端、开放 API……），
 * 逐个加解密调用的失败模式是"漏一处就把密文流给用户"——漏了不报错，页面上显示
 * enc:v1:AbCd...，只有人眼看得出来。放在取数层，覆盖是按构造保证的：只要走 db() 取的数，
 * 手机号一律已解密，漏不掉。
 *
 * 口径：
 *  - 只认列名白名单（phone/patient_phone/contact_phone/receiver_phone/mobile），
 *    病历自由文本列仍由 clinical_dec_row() 显式解密，两套互不干扰；
 *  - 只处理带 enc:v1: 前缀的值：明文历史行原样返回，不误伤；clinics.phone（机构电话）
 *    这种同名不同义的列也不会被动；
 *  - 只在关联数组模式下生效；FETCH_NUM/FETCH_COLUMN 不动（键不是列名，认不出来）。
 *
 * 代价（诚实说明）：取数层"顺手"解密，写回时必须显式再加密——谁把取出的明文直接 UPDATE
 * 回去，库里就留一条明文。所以每个写点都过 phone_fields()，merge 的补录分支单独处理。
 */
declare(strict_types=1);
require_once __DIR__ . '/crypt.php';

class YybDecryptStatement extends PDOStatement {
    /* 列名白名单：只有这些列会被尝试解密 */
    private const COLS = ['phone' => 1, 'patient_phone' => 1, 'contact_phone' => 1,
        'receiver_phone' => 1, 'mobile' => 1];

    protected function __construct() {}

    private static function fix(array $row): array {
        foreach ($row as $k => $v) {
            if (!is_string($v) || $v === '' || !isset(self::COLS[$k])) continue;
            if (strncmp($v, 'enc:v1:', 7) !== 0) continue;
            $row[$k] = crypt_dec_or($v);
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
