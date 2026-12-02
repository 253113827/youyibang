<?php
/* 有医帮 - 业务敏感字段加密（等保「数据保密性」：重要数据存储保密）
 *
 * 缺口在哪：病历正文、诊断这些字段一直是明文入库。库账号口令一旦泄露（或磁盘被拷走），
 * 患者病情全暴露。备份副本已经加密了（异地副本密文化），但"库里的那份"仍是明文——
 * 备份加密只护住了副本，护不住活库。
 *
 * 为什么选病历正文而不是手机号/身份证：手机号被 6 处 SQL 用来做 LIKE 模糊检索
 * （患者检索输入 138 就要出所有 138 开头的号码），加密后 LIKE 直接失效，得额外做盲索引；
 * 病历正文没有任何 SQL 模糊检索（只有按 case_id 取整份），加密不影响任何查询。
 * 先把"没有查询依赖、泄露代价最大"的那部分加密，比为了加密而改造检索更划算。
 *
 * 口径：
 *  - AES-256-GCM（openssl），密钥在库外文件 /www/backup/yyb_keys/data.key，站点根之外、
 *    0640 + 属组 www——web 能加解密、其他用户读不到，库账号更读不到；
 *  - 密文自带版本前缀 enc:v1:，明文照旧（历史行不迁移也能读）——加密是"新写入开始加密"，
 *    存量行用 scripts/crypt_backfill.php 一次性迁；
 *  - 取不到密钥时降级为明文（不挡业务），但状态接口会报出来，不当成"已加密"。
 *
 * 边界（诚实说明）：
 *  - 密钥在服务器上，root 能读；它防的是"拿到库/拿到备份的人"，不防 root；
 *  - 只加密病历正文与病历版本正文，诊断/处方/患者标识仍明文（查询依赖所致）；
 *  - 加密后无法在库里做正文全文检索（当前也没有，所以无影响）。
 */
declare(strict_types=1);

function crypt_key_path(): string {
    if (defined('DATA_KEY_FILE') && (string)DATA_KEY_FILE !== '') return (string)DATA_KEY_FILE;
    return '/www/backup/yyb_keys/data.key';
}

/* 取数据密钥。缺失则生成（0640 + 属组 www，与审计签名密钥同一套口径）。 */
function crypt_key(): string {
    static $cached = null;
    if ($cached !== null) return $cached;
    $path = crypt_key_path();
    if (is_file($path)) {
        $k = @file_get_contents($path);
        $cached = ($k === false) ? '' : trim($k);
        if ($cached !== '') return $cached;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    try { $k = bin2hex(random_bytes(32)); } catch (Throwable $e) { $cached = ''; return $cached; }
    if (@file_put_contents($path, $k) === false) { $cached = ''; return $cached; }
    @chmod($path, 0640);
    if (function_exists('posix_getgrnam')) {
        $g = @posix_getgrnam('www');
        if ($g && isset($g['gid'])) @chgrp($path, (int)$g['gid']);
    }
    $cached = $k;
    return $cached;
}

function crypt_ready(): bool { return crypt_key() !== ''; }

/* 密钥"能不能用"和"为什么不能用"是两件事，这个函数答后者。
 *
 * crypt_ready() 只报能不能用：读不到就是 false，看不出是"从没建过"还是"建过、内容完好、
 * 但当前进程读不到"。后者是本项目踩过的坑，形态很阴：密钥目录被改成 0600（连 x 位都没有），
 * php-fpm 以 www 跑、连目录都穿不过去，于是 is_file() 返回 false —— 全站加密字段一起变成
 * "［密文无法解密］"，页面不报错、接口不报错，只是每个姓名、每个手机号都变成了占位符。
 * 而 CLI 以 root 跑永远正常，所以只在 CLI 里自检（verify.sh 的线上段）看不出这个问题，
 * 必须在 web 进程视角检查一次。这也是为什么"能解密"不能只验一处：验的地方和跑的地方
 * 权限不一样，验过了等于没验。
 *
 * 返回 verdict：
 *  - ok            当前进程读得到（is_readable 真）
 *  - dir_blocked   文件其实在，但所在目录当前进程穿不过去（目录缺 x 位、属组不对）——本次的形态
 *  - file_blocked  目录穿得过、文件在，但文件本身读不到（缺组读位、属组不对）
 *  - missing       目录穿得过，文件确实不存在
 * 不返回密钥内容，只返回路径、权限位与判定，页面/巡检可以照它说"改哪个 chmod"。
 *
 * 参数 asUid/asGid 用于"换一个用户视角看"：巡检与 verify.sh 的线上段都以 root 跑，
 * root 读什么都成功，所以它们看到的永远是 ok —— 这恰恰漏掉了真正的读者（php-fpm 的 www）。
 * 传 www 的 uid/gid 进来，函数就按 www 的权限位判断（属主位/other 位/属组位逐一比），
 * 于是 cron 里的巡检也能替 web 进程回答"你读不读得到"。 */
function crypt_key_perm(int $asUid = -1, int $asGid = -1): array {
    $path = crypt_key_path();
    $dir = dirname($path);
    $out = ['path' => $path, 'dir' => $dir, 'readable' => false, 'dir_mode' => '', 'file_mode' => '',
            'dir_owner' => '', 'file_owner' => '', 'verdict' => 'missing', 'hint' => ''];
    $oct = static function (int $m): string { return '0' . dec2oct($m & 0777); };
    $sd = @stat($dir);
    if ($sd === false) {
        /* 连目录都 stat 不到：路径本身不存在（父目录穿不过去），按 missing 报，
         * 但把 hint 写成"父目录也进不去"，避免把权限问题误报成"没建过"。 */
        $out['verdict'] = 'missing';
        $out['hint'] = '密钥目录本身不可达（上级目录权限或路径不存在）';
        return $out;
    }
    $out['dir_mode'] = $oct((int)$sd['mode']);
    if (function_exists('posix_getpwuid')) {
        $u = @posix_getpwuid((int)$sd['uid']);
        $out['dir_owner'] = $u ? ((string)$u['name'] . ':' . (string)$sd['gid']) : (string)$sd['uid'];
    }
    /* 目录可穿越性：当前进程要么是 root、要么是属主、要么有 other-x、要么在属组且有 group-x。
     * 传了 asUid 就按指定用户判——root 跑巡检时也必须走这条，否则 root 视角永远是"穿得过"。 */
    $canTraverse = true;
    if ($asUid >= 0 || (function_exists('posix_geteuid') && (int)posix_geteuid() !== 0)) {
        $euid = $asUid >= 0 ? $asUid : (int)posix_geteuid();
        $egid = $asGid >= 0 ? $asGid : (function_exists('posix_getegid') ? (int)posix_getegid() : -1);
        $dm = (int)$sd['mode'] & 0777;
        $canTraverse = ($euid === (int)$sd['uid'])
            || (($dm & 0001) !== 0)
            || ($egid === (int)$sd['gid'] && ($dm & 0010) !== 0);
    }
    /* 目录可读性（列目录）不判——密钥是按路径直取，只要穿得过就行，不需要能列。 */
    $st = @stat($path);
    /* 先判穿越性再判文件：root 能 stat 到任何文件，所以"按 www 视角"时不能用 stat 的
     * 成败来判断——目录缺 x 位时 www 连 stat 都做不了，而 root 做得了。判定顺序必须是
     * 先看穿不穿得过（按目标用户算），穿不过就直接报 dir_blocked，不再看文件。 */
    if (!$canTraverse) {
        $out['verdict'] = 'dir_blocked';
        if ($st !== false) {
            $out['file_mode'] = $oct((int)$st['mode']);
            if (function_exists('posix_getpwuid')) {
                $u = @posix_getpwuid((int)$st['uid']);
                $out['file_owner'] = $u ? ((string)$u['name'] . ':' . (string)$st['gid']) : (string)$st['uid'];
            }
        }
        $out['hint'] = '密钥目录缺 x 位（web 进程穿不过去），文件其实在；应为目录加 other-x'
            . '（0711 即可：只可穿越、不可列目录），文件本身 0640 + 属组 web 用户组';
        return $out;
    }
    if ($st === false) {
        /* 走到这里说明目录穿得过、但文件 stat 不到——那就真的是文件不存在。
         * （"目录穿不过去"那一种已在上面单独判掉，不再用 stat 成败来猜。） */
        $out['verdict'] = 'missing';
        $out['hint'] = '密钥文件不存在（首次使用时会自动生成）';
        return $out;
    }
    $out['file_mode'] = $oct((int)$st['mode']);
    if (function_exists('posix_getpwuid')) {
        $u = @posix_getpwuid((int)$st['uid']);
        $out['file_owner'] = $u ? ((string)$u['name'] . ':' . (string)$st['gid']) : (string)$st['uid'];
    }
    $out['readable'] = $asUid >= 0
        ? (bool)((($asUid === (int)$st['uid']) && (((int)$st['mode'] & 0400) !== 0))
              || (($asGid === (int)$st['gid']) && (((int)$st['mode'] & 0040) !== 0))
              || ((((int)$st['mode'] & 0004) !== 0)))
        : is_readable($path);
    if ($out['readable']) {
        $out['verdict'] = 'ok';
        return $out;
    }
    $out['verdict'] = 'file_blocked';
    $out['hint'] = '密钥文件读不到：应为文件加属组读位并把属组设成 web 用户组（chgrp www + chmod 640）';
    return $out;
}

/* 按 web 用户（www）视角诊断密钥——巡检与 verify.sh 的线上段都用这个。
 *
 * 它们以 root 跑，看自己的视角永远是 ok（root 读什么都成功），而真正做解密的是 php-fpm
 * 的 www。所以"密钥能不能用"这件事，必须替 web 进程回答一次，否则权限一变，
 * 巡检照样报绿、页面却满屏"［密文无法解密］"。 */
function crypt_key_perm_web(): array {
    $uid = -1; $gid = -1;
    if (function_exists('posix_getpwnam')) {
        $u = @posix_getpwnam('www');
        if (is_array($u) && isset($u['uid'])) $uid = (int)$u['uid'];
    }
    if (function_exists('posix_getgrnam')) {
        $g = @posix_getgrnam('www');
        if (is_array($g) && isset($g['gid'])) $gid = (int)$g['gid'];
    }
    if ($uid < 0 && $gid < 0) return crypt_key_perm();  /* 没有 www 用户的环境退回当前视角 */
    return crypt_key_perm($uid, $gid);
}

/* 十进制转八进制字符串（不依赖 sprintf 的 %o 对 int 的边界行为） */
function dec2oct(int $n): string {
    if ($n <= 0) return '0';
    $s = '';
    while ($n > 0) { $s = (string)($n % 8) . $s; $n = intdiv($n, 8); }
    return $s;
}

/* 密钥指纹：只报"哪把钥匙"，不泄露密钥 */
function crypt_key_fp(): string {
    $k = crypt_key();
    return $k === '' ? '' : substr(hash('sha256', $k), 0, 8);
}

/* 是否已是密文（看版本前缀，不解密） */
function crypt_is_enc(string $s): bool { return strncmp($s, 'enc:v1:', 7) === 0; }

/* 加密。空串原样返回（空值加密没有意义，还会让"没填"和"填了空"分不清）。
 * 密钥缺失时返回明文——降级但不假装加密：crypt_ready() 会报 false。 */
function crypt_enc(string $plain): string {
    if ($plain === '') return '';
    if (crypt_is_enc($plain)) return $plain;   /* 已加密的不重复加密（幂等，回填脚本可反复跑） */
    $k = crypt_key();
    if ($k === '') return $plain;
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) return $plain;          /* 加密失败不丢数据：宁可明文，不可丢 */
    return 'enc:v1:' . base64_encode($iv . $tag . $ct);
}

/* 解密。非密文原样返回（历史明文行照旧可读）；密钥不对/数据损坏返回 null，
 * 由调用方决定怎么报——不能把"解不开"悄悄当成空串，那会让病历看起来被清空了。 */
function crypt_dec(string $stored): ?string {
    if ($stored === '' || !crypt_is_enc($stored)) return $stored;
    $k = crypt_key();
    if ($k === '') return null;
    $raw = base64_decode(substr($stored, 7), true);
    if ($raw === false || strlen($raw) < 28) return null;
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $ct = substr($raw, 28);
    $plain = openssl_decrypt($ct, 'aes-256-gcm', $k, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

/* 读侧兜底：解不开时返回占位提示而不是空串——页面上"病历空了"比"病历解不开"更容易误导人。 */
function crypt_dec_or(string $stored, string $fallback = '［密文无法解密］'): string {
    $p = crypt_dec($stored);
    return $p === null ? $fallback : $p;
}

/* 自由文本列清单（患者档案 + 代煎收件信息）。
 *
 * 为什么单列出来：前面那几批（病历正文、临床文本、处方明细、手机号、姓名证件号）
 * 都是"有检索/比对依赖"的列，加密时得配盲索引或改判据；这一批相反——它们没有任何
 * SQL 运算依赖，加密不改变任何查询语义，属于"顺手就该锁上、却一直敞着"的部分。
 * 具体泄露形态很直白：allergy 写着"青霉素过敏"，past_history 写着"糖尿病十年"，
 * address 写着"某某小区 3 栋 201"，receiver_phone 写着代收人号码——拿到库的人不用
 * 解任何密文就知道这个人得了什么病、住哪儿、谁能代收。
 *
 * 口径：写入侧过 crypt_enc()（空串原样返回、已加密幂等），取数层白名单同名同义，
 * 存量行由 scripts/free_text_backfill.php 一次性迁。**加密之后不许再对这些列做 SQL
 * LIKE/ORDER BY/GROUP BY**——目前一处都没有（唯一一处 address LIKE 是 CSV 防注入的
 * 风险计数，已改成在 PHP 侧按解密后的值判），新增查询时要注意。 */
function crypt_text_cols(string $table = ''): array {
    $m = [
        'patients' => ['allergy', 'past_history', 'family_history', 'blood_pressure',
                       'occupation', 'address', 'note'],
        /* 代煎收件信息：收件人姓名/号码/地址/备注/作废原因——快递面单上那一套，
         * 库里存一份明文等于多一处泄露点。 */
        'decoction_orders' => ['receiver', 'receiver_phone', 'address', 'remark', 'cancel_reason'],
        /* 患者隐私的剩余四列（第六十二章）：随访记录写的是"家属接听、约下周复查"
         * 这类对话内容；家属备注写的是"同住、共用联系人"；随访任务原因是
         * "已流失：末次就诊 2025-05-28"——把某个人最后一次来诊所的日期摆在那儿；
         * 会员流水备注是手工调整的原因（"家属要求退费"）。
         * 四列都不参与任何 SQL 运算（无 LIKE/ORDER BY/GROUP BY），加密不改变查询语义。 */
        'followup_logs' => ['note'],
        'followup_tasks' => ['reason'],
        'patient_family' => ['note'],
        'member_logs' => ['note'],
    ];
    return $table === '' ? $m : ($m[$table] ?? []);
}

/* 整批加密自由文本列：传入 [列=>明文]，返回同键的密文。
 * 为什么有这一层：患者档案完整编辑那一处一次写七列，逐个 crypt_enc 排在位置参数里，
 * 错位不会报错（值写进了别的列），漏一个就留一条明文。按列名进、按列名出，
 * 调用方按列名取值，SQL 里再按列名写——错位在肉眼上就能对上。
 * 不在清单里的键原样返回（不误伤：调用方顺手传进来的别的列不会被加密）。 */
function crypt_text_fields(array $vals): array {
    $cols = [];
    foreach (crypt_text_cols() as $list) { foreach ($list as $c) { $cols[$c] = 1; } }
    foreach ($vals as $k => $v) {
        if (!isset($cols[$k])) continue;
        $vals[$k] = crypt_enc((string)$v);
    }
    return $vals;
}

/* 加密状态（给安全中心 KPI 用）：密钥在位与否、已加密/仍明文的行数。
 * 行数用前缀计数，不解密——只想知道"覆盖面"，不想为此扫全表解密。 */
function crypt_status(PDO $pdo): array {
    $enc = 0; $plain = 0;
    try {
        $enc = (int)$pdo->query("SELECT COUNT(*) FROM records WHERE content_md LIKE 'enc:v1:%'")->fetchColumn();
        $plain = (int)$pdo->query("SELECT COUNT(*) FROM records WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%'")->fetchColumn();
        $enc += (int)$pdo->query("SELECT COUNT(*) FROM emr_records WHERE content_md LIKE 'enc:v1:%'")->fetchColumn();
        $plain += (int)$pdo->query("SELECT COUNT(*) FROM emr_records WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%'")->fetchColumn();
    } catch (Throwable $e) {}
    /* 门诊病历自由文本列（主诉/现病史/过敏史/体格检查/诊断/医嘱）的覆盖面。
     * 单列出来是因为"正文加密了、诊断还明摆着"这种半拉子状态最容易被当成已完成——
     * 一个数字（正文）看着全绿，另一个数字（临床文本）还是满屏明文。 */
    $clEnc = 0; $clPlain = 0;
    try {
        foreach (['chief_complaint', 'present_illness', 'allergy_history', 'physical_exam', 'diagnosis', 'notes'] as $c) {
            $clEnc += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c LIKE 'enc:v1:%'")->fetchColumn();
            $clPlain += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c<>'' AND $c NOT LIKE 'enc:v1:%'")->fetchColumn();
        }
    } catch (Throwable $e) {}
    /* 门诊病历结构化列（望诊/检查/治疗/四诊勾选/牙位图）的覆盖面。单列出来是因为这五列
     * 是"望诊结果、做了什么检查、哪颗牙坏了"，同样是病情；只看六列文本会以为病历全锁了。 */
    $cjEnc = 0; $cjPlain = 0;
    try {
        foreach (['inspection', 'auxiliary_exam', 'treatments', 'tcm_checklist', 'dental_chart'] as $c) {
            $cjEnc += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c LIKE 'enc:v1:%'")->fetchColumn();
            $cjPlain += (int)$pdo->query("SELECT COUNT(*) FROM opd_records WHERE $c IS NOT NULL AND $c<>'' AND $c NOT LIKE 'enc:v1:%'")->fetchColumn();
        }
    } catch (Throwable $e) {}
    /* 处方明细：'开了什么药'本身就泄露病情（抗抑郁药/抗病毒药/降糖药），
     * 拿到库的人不用看病历、看一张处方就知道这个人大概怎么了。单列出来是因为
     * 它和病历是同一件事的两面，只加密病历不加密处方，等于锁了诊断单、把药袋敞着。 */
    $rxEnc = 0; $rxPlain = 0;
    try {
        $rxEnc = (int)$pdo->query("SELECT COUNT(*) FROM prescriptions WHERE items LIKE 'enc:v1:%'")->fetchColumn();
        $rxPlain = (int)$pdo->query("SELECT COUNT(*) FROM prescriptions WHERE items IS NOT NULL AND items<>'' AND items NOT LIKE 'enc:v1:%'")->fetchColumn();
    } catch (Throwable $e) {}
    /* 手机号（主档）：库里最明摆着的患者标识。单列出来是因为它和临床文本是两种风险——
     * 病历泄露病情，号码泄露"这个人是谁、怎么联系"，后者对患者更直观。 */
    $phEnc = 0; $phPlain = 0; $phIdx = 0;
    try {
        $phEnc = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE phone LIKE 'enc:v1:%'")->fetchColumn();
        $phPlain = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE phone<>'' AND phone NOT LIKE 'enc:v1:%'")->fetchColumn();
        $phIdx = (int)$pdo->query("SELECT COUNT(*) FROM phone_idx")->fetchColumn();
    } catch (Throwable $e) {}
    /* 姓名与证件号（主档）：号码加密之后，库里最明摆着的患者标识就是这两列。
     * 姓名 + 诊断 = 这个人得了什么病；身份证号里有出生日期、性别、户籍地。
     * 口径见 lib/name.php（这一层不 require 它，避免与 name.php 的 require 成环，
     * 所以这里直接按密文前缀数行——和 phone 那段同一种写法）。 */
    $nmEnc = 0; $nmPlain = 0; $nmIdx = 0;
    $idEnc = 0; $idPlain = 0; $idIdx = 0; $idPresent = 0;
    try {
        $nmEnc = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE name LIKE 'enc:v1:%'")->fetchColumn();
        $nmPlain = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE name<>'' AND name NOT LIKE 'enc:v1:%'")->fetchColumn();
        $nmIdx = (int)$pdo->query("SELECT COUNT(*) FROM name_idx")->fetchColumn();
        $idEnc = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE id_card LIKE 'enc:v1:%'")->fetchColumn();
        $idPlain = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE id_card<>'' AND id_card NOT LIKE 'enc:v1:%'")->fetchColumn();
        $idIdx = (int)$pdo->query("SELECT COUNT(*) FROM id_idx")->fetchColumn();
        $idPresent = (int)$pdo->query("SELECT COUNT(*) FROM patients WHERE id_h<>''")->fetchColumn();
    } catch (Throwable $e) {}
    /* 预约/叫号表（姓名/电话/证件号三列副本）：它是"当日工作单"，长期被当成可以留明文的表，
     * 实测并没有当日清理（最早一条三周前）。单列出来是因为它容易被漏：主档锁上了、业务过程表
     * 还敞着，拿到库的人翻一眼就知道"谁约过号、电话多少"。 */
    $apEnc = 0; $apPlain = 0; $apIdx = 0;
    try {
        foreach (['name', 'phone', 'id_card'] as $c) {
            $apEnc += (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE $c LIKE 'enc:v1:%'")->fetchColumn();
            $apPlain += (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE $c<>'' AND $c NOT LIKE 'enc:v1:%'")->fetchColumn();
        }
        $apIdx = (int)$pdo->query("SELECT COUNT(*) FROM appointments WHERE name_h<>''")->fetchColumn();
    } catch (Throwable $e) {}
    /* 营销名单（mkt_targets）：发出去的副本——姓名、号码、按模板渲染后的正文（正文里含真名）。
     * 主档锁上之后，这 959 行副本最容易翻：不用解任何密文就知道"这些人是谁、电话多少、发给他什么"。 */
    $mkEnc = 0; $mkPlain = 0;
    try {
        foreach (['name', 'phone', 'content'] as $c) {
            $mkEnc += (int)$pdo->query("SELECT COUNT(*) FROM mkt_targets WHERE $c LIKE 'enc:v1:%'")->fetchColumn();
            $mkPlain += (int)$pdo->query("SELECT COUNT(*) FROM mkt_targets WHERE $c<>'' AND $c NOT LIKE 'enc:v1:%'")->fetchColumn();
        }
    } catch (Throwable $e) {}
    /* 患者档案自由文本 + 代煎收件信息（crypt_text_cols 里那 12 列）。
     * 单列出来是因为它们散在两张表上，前面每个桶都只覆盖一类字段——只看那几个数字，
     * 容易得出"都锁上了"的结论，而"青霉素过敏""某某小区 3 栋 201"仍是明文。 */
    $ftEnc = 0; $ftPlain = 0;
    try {
        foreach (crypt_text_cols() as $t => $cols) {
            foreach ($cols as $c) {
                $ftEnc += (int)$pdo->query("SELECT COUNT(*) FROM {$t} WHERE {$c} LIKE 'enc:v1:%'")->fetchColumn();
                $ftPlain += (int)$pdo->query("SELECT COUNT(*) FROM {$t} WHERE {$c} IS NOT NULL AND {$c}<>'' AND {$c} NOT LIKE 'enc:v1:%'")->fetchColumn();
            }
        }
    } catch (Throwable $e) {}
    return ['key' => crypt_ready(), 'key_fp' => crypt_key_fp(), 'encrypted' => $enc, 'plain' => $plain,
        'clin_encrypted' => $clEnc, 'clin_plain' => $clPlain,
        'clin_json_encrypted' => $cjEnc, 'clin_json_plain' => $cjPlain,
        'rx_encrypted' => $rxEnc, 'rx_plain' => $rxPlain,
        'phone_encrypted' => $phEnc, 'phone_plain' => $phPlain, 'phone_index' => $phIdx,
        'name_encrypted' => $nmEnc, 'name_plain' => $nmPlain, 'name_index' => $nmIdx,
        'id_encrypted' => $idEnc, 'id_plain' => $idPlain, 'id_index' => $idIdx, 'id_present' => $idPresent,
        'appt_encrypted' => $apEnc, 'appt_plain' => $apPlain, 'appt_index' => $apIdx,
        'mkt_encrypted' => $mkEnc, 'mkt_plain' => $mkPlain,
        'free_encrypted' => $ftEnc, 'free_plain' => $ftPlain,
        /* 密钥可读性诊断：key 只答"能不能用"，key_perm 答"为什么不能用"。
         * 页面必须两个都看——只看 key 的话，一次权限变更就能让全站加密字段变占位符，
         * 而所有统计数字（encrypted/plain）照样全绿，因为它们数的是库里的密文行数，
         * 跟当前进程读不读得到密钥无关。 */
        'key_perm' => crypt_key_perm()];
}
