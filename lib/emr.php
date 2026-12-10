<?php
/* 电子病历规范合规（共享库）
 * 依据《电子病历应用管理规范》的四件事：病历必须「可追溯、不可篡改、修改留痕、归档锁定」。
 * 系统原先只有「归档」这一步写了哈希链，另外三件是缺的：
 *   1) 修改不留痕 —— record_save 直接覆盖 records.content_md，改了什么、谁改的、什么时候改的，全丢；
 *   2) 归档后仍可改 —— archived=1 只是页面把按钮置灰，接口照样覆盖，哈希链与当前记录就对不上了；
 *   3) 签名没落地 —— records.is_signed 没有任何代码写，signatures 表建了却空着。
 * 本库把这三件补齐，并把「谁看了/谁改了/谁签了」记进 emr_access_logs（含被拒的那次）。
 * 业务错误抛 InvalidArgumentException，由调用方转 400 或页面提示。 */

require_once __DIR__ . '/crypt.php';

/* 版本动作字典：留痕与页面展示共用一份，避免一处写「签名」一处写「签署」 */
function emr_action_map(): array {
    return ['view' => '查看', 'print' => '打印', 'export' => '导出', 'verify' => '链校验',
        'save' => '保存修改', 'commit' => '归档', 'sign' => '签名', 'revoke' => '撤销签名',
        'reopen' => '修订解锁', 'reject' => '动作被拒'];
}

function emr_seed(): string {
    return defined('EMR_SEED') ? (string)EMR_SEED : 'youyibang-emr-genesis-2026';
}

/* 使用留痕：任何异常都不得影响业务动作本身（与 audit_write 同一取舍） */
function emr_access(PDO $pdo, int $caseId, string $action, int $uid, string $uname, bool $ok = true, string $msg = ''): void {
    try {
        $pdo->prepare('INSERT INTO emr_access_logs (case_id, action, ok, msg, uid, uname, ip) VALUES (?,?,?,?,?,?,?)')
            ->execute([$caseId, mb_substr($action, 0, 24), $ok ? 1 : 0, mb_substr($msg, 0, 255), $uid,
                mb_substr($uname, 0, 50), mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)]);
    } catch (Throwable $e) { /* 留痕失败不阻断 */ }
}

/* 当前病历状态：是否归档、是否已签名、当前草稿版本号、最近一条版本 id */
function emr_state(PDO $pdo, int $caseId): array {
    $st = $pdo->prepare('SELECT id, content_md, is_signed, archived, UNIX_TIMESTAMP(updated_at) AS ver FROM records WHERE case_id=? LIMIT 1');
    $st->execute([$caseId]);
    $rec = $st->fetch() ?: [];
    $st = $pdo->prepare('SELECT id, kind, content_hash, created_at, uname FROM emr_records WHERE case_id=? ORDER BY id DESC LIMIT 1');
    $st->execute([$caseId]);
    $last = $st->fetch() ?: [];
    $st = $pdo->prepare('SELECT COUNT(*) FROM emr_records WHERE case_id=?');
    $st->execute([$caseId]);
    $verCnt = (int)$st->fetchColumn();
    $st = $pdo->prepare('SELECT COUNT(*) FROM signatures WHERE case_id=? AND revoked=0');
    $st->execute([$caseId]);
    $signCnt = (int)$st->fetchColumn();
    return [
        'case_id' => $caseId,
        /* 加密后不能直接 trim 密文：密文永远非空，空病历会被判成"有草稿"。先解密再判断 */
        'has_draft' => $rec && trim((string)(crypt_dec((string)($rec['content_md'] ?? '')) ?? '')) !== '',
        'archived' => (bool)($rec['archived'] ?? 0),
        'signed' => (bool)($rec['is_signed'] ?? 0),
        'ver' => (int)($rec['ver'] ?? 0),
        'versions' => $verCnt,
        'last_emr_id' => (int)($last['id'] ?? 0),
        'last_kind' => (string)($last['kind'] ?? ''),
        'last_hash' => (string)($last['content_hash'] ?? ''),
        'sign_count' => $signCnt,
        /* 两种锁同时存在时必须把顺序说清楚：签名没撤销就解不了锁，只提"已归档"会让人点了解锁却被告知不行 */
        'lock_reason' => ($rec && (int)($rec['archived'] ?? 0) === 1 && (int)($rec['is_signed'] ?? 0) === 1)
            ? '病历已归档且已签名：先撤销签名，再解锁修订（两步都会留痕）'
            : (($rec && (int)($rec['archived'] ?? 0) === 1) ? '病历已归档，修订需先解锁（会留痕）'
                : ((bool)($rec['is_signed'] ?? 0) ? '病历已签名，修改需先撤销签名' : '')),
    ];
}

/* 追加一条版本到哈希链。链是全局的（prev 取全表最后一条），所以必须串行：
 * 并发两次保存若各自读到同一个 prev，链就分叉，事后校验必然报"被篡改"——实际只是抢写。
 * 用 SELECT ... FOR UPDATE 锁住尾行，把读 prev + 写版本放进同一个事务。 */
function emr_append_version(PDO $pdo, int $caseId, int $visitId, string $content, string $kind,
                            int $uid, string $uname, string $note): array {
    $st = $pdo->query('SELECT id, content_hash FROM emr_records ORDER BY id DESC LIMIT 1 FOR UPDATE');
    $tail = $st->fetch() ?: [];
    $prevHash = (string)($tail['content_hash'] ?? '');
    if ($prevHash === '') $prevHash = emr_seed();
    /* 哈希按**明文**算（链口径不变），入库的是密文——校验时先解密再算哈希，结果对得上。
     * 顺序不能反过来：先加密再算哈希，历史行（明文算的）会全部判成"被篡改"。 */
    $hash = hash('sha256', $content . '|' . $prevHash);
    $pdo->prepare('INSERT INTO emr_records (case_id, visit_id, uid, uname, content_md, content_hash, prev_hash, kind, note, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,NOW())')
        ->execute([$caseId, $visitId, $uid, mb_substr($uname, 0, 50), crypt_enc($content), $hash, $prevHash,
            $kind, mb_substr($note, 0, 255)]);
    /* lastInsertId 必须紧接 INSERT 取，后面任何写操作都会重置它 */
    $id = (int)$pdo->lastInsertId();
    return ['emr_id' => $id, 'content_hash' => $hash, 'prev_hash' => $prevHash];
}

function emr_case_visit_id(PDO $pdo, int $caseId): int {
    $st = $pdo->prepare('SELECT id FROM visits WHERE case_id=? ORDER BY id DESC LIMIT 1');
    $st->execute([$caseId]);
    return (int)$st->fetchColumn();
}

/* 保存草稿：每次保存都进哈希链（修改留痕），归档/签名后拒改。
 * 拒改也要留痕——否则事后只看到"改不动"，看不出是被归档锁还是被签名锁。 */
function emr_save_draft(PDO $pdo, int $caseId, string $md, int $uid, string $uname, string $note = ''): array {
    if ($caseId <= 0) throw new InvalidArgumentException('缺医案');
    if (trim($md) === '') throw new InvalidArgumentException('病历内容为空，无需保存');
    $st = $pdo->prepare('SELECT content_md, is_signed, archived FROM records WHERE case_id=? LIMIT 1');
    $st->execute([$caseId]);
    $rec = $st->fetch() ?: [];
    if ((int)($rec['archived'] ?? 0) === 1) {
        emr_access($pdo, $caseId, 'reject', $uid, $uname, false, '已归档，保存被拒');
        throw new InvalidArgumentException('病历已归档，不能直接修改（先解锁修订，会留痕）');
    }
    if ((int)($rec['is_signed'] ?? 0) === 1) {
        emr_access($pdo, $caseId, 'reject', $uid, $uname, false, '已签名，保存被拒');
        throw new InvalidArgumentException('病历已签名，不能直接修改（先撤销签名，会留痕）');
    }
    $pdo->beginTransaction();
    try {
        $res = emr_append_version($pdo, $caseId, emr_case_visit_id($pdo, $caseId), $md, 'draft', $uid, $uname, $note);
        $pdo->prepare('INSERT INTO records (case_id, content_md) VALUES (?,?) ON DUPLICATE KEY UPDATE content_md=VALUES(content_md)')
            ->execute([$caseId, crypt_enc($md)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        emr_access($pdo, $caseId, 'reject', $uid, $uname, false, '保存失败：' . $e->getMessage());
        throw $e;
    }
    emr_access($pdo, $caseId, 'save', $uid, $uname, true, '版本 #' . $res['emr_id']);
    return $res;
}

/* 归档：进哈希链并锁定。已归档拒重复归档（重复归档会产生两条一模一样的版本，白占链） */
function emr_commit(PDO $pdo, int $caseId, int $uid, string $uname, string $note = ''): array {
    if ($caseId <= 0) throw new InvalidArgumentException('缺医案');
    $st = $pdo->prepare('SELECT content_md, archived FROM records WHERE case_id=? LIMIT 1');
    $st->execute([$caseId]);
    $rec = $st->fetch() ?: [];
    $content = trim((string)(crypt_dec((string)($rec['content_md'] ?? '')) ?? ''));
    if ($content === '') throw new InvalidArgumentException('尚无病历草稿可归档');
    if ((int)($rec['archived'] ?? 0) === 1) {
        emr_access($pdo, $caseId, 'reject', $uid, $uname, false, '已归档，重复归档被拒');
        throw new InvalidArgumentException('该病历已归档，无需重复归档（修订请先解锁）');
    }
    $pdo->beginTransaction();
    try {
        $res = emr_append_version($pdo, $caseId, emr_case_visit_id($pdo, $caseId), $content, 'commit', $uid, $uname, $note);
        $pdo->prepare('UPDATE records SET archived=1 WHERE case_id=?')->execute([$caseId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    emr_access($pdo, $caseId, 'commit', $uid, $uname, true, '版本 #' . $res['emr_id']);
    return $res;
}

/* 解锁修订：卫健委口径不是"归档后永不可改"，而是"改动必须留痕"。
 * 所以给一个显式的解锁动作（记谁解的、为什么），改完再归档，链上就能看到完整修订轨迹。 */
function emr_reopen(PDO $pdo, int $caseId, int $uid, string $uname, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('解锁修订必须写明原因（监管追问时要能回答）');
    $st = $pdo->prepare('SELECT archived, is_signed FROM records WHERE case_id=? LIMIT 1');
    $st->execute([$caseId]);
    $rec = $st->fetch() ?: [];
    if (!(int)($rec['archived'] ?? 0)) throw new InvalidArgumentException('病历未归档，无需解锁');
    if ((int)($rec['is_signed'] ?? 0)) throw new InvalidArgumentException('病历已签名，请先撤销签名再解锁');
    $pdo->prepare('UPDATE records SET archived=0 WHERE case_id=?')->execute([$caseId]);
    emr_access($pdo, $caseId, 'reopen', $uid, $uname, true, $reason);
    return ['archived' => false, 'reason' => $reason];
}

/* 电子签名：签的是「当前病历全文 + 时间戳 + 签名人」的哈希，签完即锁。
 * 同一份内容不允许重复签（重复签等于把同一个意思声明两遍，审计时反而说不清哪次有效）。 */
function emr_sign(PDO $pdo, int $caseId, int $uid, string $uname, string $signerName,
                  string $signPath, array $snapshot = []): array {
    $signerName = trim($signerName);
    if ($signerName === '') $signerName = $uname;
    if ($signerName === '') throw new InvalidArgumentException('签名人姓名不能为空');
    $st = $pdo->prepare('SELECT content_md, is_signed FROM records WHERE case_id=? LIMIT 1');
    $st->execute([$caseId]);
    $rec = $st->fetch() ?: [];
    $content = trim((string)(crypt_dec((string)($rec['content_md'] ?? '')) ?? ''));
    if ($content === '') throw new InvalidArgumentException('尚无病历内容可签名');
    if ((int)($rec['is_signed'] ?? 0) === 1) {
        emr_access($pdo, $caseId, 'reject', $uid, $uname, false, '已签名，重复签名被拒');
        throw new InvalidArgumentException('该病历已签名，如需重签请先撤销原签名');
    }
    /* 签名哈希带时间戳：同一份病历在不同时间签，哈希不同，可证明"什么时候签的" */
    $signedAt = date('Y-m-d H:i:s');
    $hash = hash('sha256', $content . '|' . $signedAt . '|' . $uid);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO signatures (case_id, uid, signer_name, sign_path, snapshot_json, content_hash, signed_at, revoked)
            VALUES (?,?,?,?,?,?,?,0)')
            ->execute([$caseId, $uid, mb_substr($signerName, 0, 50), mb_substr($signPath, 0, 255),
                $snapshot ? json_encode($snapshot, JSON_UNESCAPED_UNICODE) : null, $hash, $signedAt]);
        $sid = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE records SET is_signed=1 WHERE case_id=?')->execute([$caseId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    emr_access($pdo, $caseId, 'sign', $uid, $uname, true, $signerName . ' 签 ' . $signedAt);
    return ['signature_id' => $sid, 'content_hash' => $hash, 'signed_at' => $signedAt, 'signer_name' => $signerName];
}

/* 撤销签名：签名记录不删只置 revoked（删了就丢了"曾经签过"的证据） */
function emr_revoke_sign(PDO $pdo, int $caseId, int $uid, string $uname, string $reason): array {
    $reason = trim($reason);
    if ($reason === '') throw new InvalidArgumentException('撤销签名必须写明原因');
    $st = $pdo->prepare('SELECT id FROM signatures WHERE case_id=? AND revoked=0 ORDER BY id DESC LIMIT 1');
    $st->execute([$caseId]);
    $sid = (int)$st->fetchColumn();
    if ($sid <= 0) throw new InvalidArgumentException('该病历当前没有有效签名');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE signatures SET revoked=1 WHERE id=?')->execute([$sid]);
        $pdo->prepare('UPDATE records SET is_signed=0 WHERE case_id=?')->execute([$caseId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    emr_access($pdo, $caseId, 'revoke', $uid, $uname, true, '签名 #' . $sid . ' 撤销：' . $reason);
    return ['signature_id' => $sid, 'revoked' => true, 'reason' => $reason];
}

function emr_versions(PDO $pdo, int $caseId, int $limit = 100): array {    $limit = max(1, min(300, $limit));
    /* 长度不能用 CHAR_LENGTH(密文)（密文长度与明文无关），取出来解密后按明文算 */
    $st = $pdo->prepare("SELECT id, kind, uid, uname, note, content_hash, prev_hash, created_at, content_md
        FROM emr_records WHERE case_id=? ORDER BY id DESC LIMIT $limit");
    $st->execute([$caseId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $md = crypt_dec((string)($r['content_md'] ?? ''));
        $r['len'] = $md === null ? -1 : mb_strlen($md);   /* -1 = 解不开，页面据此提示而不是显示 0 */
        unset($r['content_md']);
    }
    return $rows;
}

/* 使用留痕回看：监管最常问「这份病历谁看过、改过几次、有没有被拒」。只给最近 30 条，避免页面刷太长 */
function emr_recent_access(PDO $pdo, int $caseId, int $limit = 30): array {
    $limit = max(1, min(100, $limit));
    $st = $pdo->prepare("SELECT id, action, ok, msg, uid, uname, ip, created_at FROM emr_access_logs
        WHERE case_id=? ORDER BY id DESC LIMIT $limit");
    $st->execute([$caseId]);
    $rows = $st->fetchAll();
    $map = emr_action_map();
    foreach ($rows as &$r) $r['action_cn'] = $map[(string)$r['action']] ?? (string)$r['action'];
    return $rows;
}

function emr_signatures(PDO $pdo, int $caseId): array {
    $st = $pdo->prepare('SELECT id, uid, signer_name, sign_path, snapshot_json, content_hash, signed_at, revoked
        FROM signatures WHERE case_id=? ORDER BY id DESC');
    $st->execute([$caseId]);
    return $st->fetchAll();
}

/* 哈希链校验：默认全校验（全表），给 caseId 时额外核对该病历的版本序列。
 * 两种篡改都要能报出来：改内容（hash 对不上）、改链接（prev_hash 对不上）。
 * 只报第一条断点——链断了之后所有条目都不可信，报一堆没有意义。 */
function emr_verify_chain(PDO $pdo, int $caseId = 0): array {
    $st = $pdo->query('SELECT id, case_id, content_md, content_hash, prev_hash, kind FROM emr_records ORDER BY id');
    $rows = $st->fetchAll();
    $prev = emr_seed();
    $broken = 0; $reason = ''; $brokenCase = 0;
    /* 解不开的版本（密钥丢了/数据损坏）单独计数：不能判成"内容被改"——那会误导人去查篡改，
     * 实际问题在密钥。链的判定对解不开的行跳过内容比对，链接仍照常核。 */
    $undecryptable = 0;
    foreach ($rows as $r) {
        $md = crypt_dec((string)$r['content_md']);
        /* 解不开的行只核链接、不核内容哈希：拿空串去算哈希必然对不上，
         * 会把它报成"内容被改"——误导人去查篡改，实际问题在密钥（实测踩过）。 */
        if ($md === null) $undecryptable++;
        if ((string)$r['prev_hash'] !== $prev) {
            $broken = (int)$r['id']; $brokenCase = (int)$r['case_id']; $reason = '链接断：prev_hash 与上一条不接'; break;
        }
        if ($md !== null) {
            $calc = hash('sha256', $md . '|' . (string)$r['prev_hash']);
            if ($calc !== (string)$r['content_hash']) {
                $broken = (int)$r['id']; $brokenCase = (int)$r['case_id']; $reason = '内容被改：hash 与内容不符'; break;
            }
        }
        $prev = (string)$r['content_hash'];
    }
    $out = ['valid' => $broken === 0, 'broken_at' => $broken, 'broken_case' => $brokenCase,
        'reason' => $reason, 'total' => count($rows), 'undecryptable' => $undecryptable,
        'checked_at' => date('Y-m-d H:i:s')];
    if ($undecryptable > 0 && $broken === 0) {
        $out['reason'] = '链完整，但有 ' . $undecryptable . ' 条版本解不开（密钥问题，不是篡改）';
    }
    if ($caseId > 0) {
        $st = $pdo->prepare('SELECT id FROM emr_records WHERE case_id=? ORDER BY id');
        $st->execute([$caseId]);
        $out['case_versions'] = count($st->fetchAll());
    }
    return $out;
}

/* 合规统计：监管问"病历管理得怎么样"，回答要看这几个数——归档率、签名率、修改次数、被拒次数 */
function emr_stats(PDO $pdo, string $from, string $to): array {
    $st = $pdo->prepare("SELECT COUNT(DISTINCT case_id) FROM emr_records WHERE DATE(created_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $cases = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT IFNULL(SUM(kind='commit'),0) commits, IFNULL(SUM(kind='draft'),0) drafts
        FROM emr_records WHERE DATE(created_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $r = $st->fetch() ?: [];
    $st = $pdo->prepare("SELECT COUNT(*) FROM signatures WHERE DATE(signed_at) BETWEEN ? AND ? AND revoked=0");
    $st->execute([$from, $to]);
    $signs = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM signatures WHERE DATE(signed_at) BETWEEN ? AND ? AND revoked=1");
    $st->execute([$from, $to]);
    $revoked = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT IFNULL(SUM(ok=0),0) rejects FROM emr_access_logs WHERE DATE(created_at) BETWEEN ? AND ?");
    $st->execute([$from, $to]);
    $rejects = (int)$st->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM records WHERE archived=1");
    $archived = (int)$st->fetchColumn();
    $st = $pdo->query('SELECT COUNT(*) FROM records');
    $allRec = (int)$st->fetchColumn();
    return [
        'cases' => $cases,
        'commits' => (int)($r['commits'] ?? 0),
        'drafts' => (int)($r['drafts'] ?? 0),
        'signs' => $signs,
        'revoked' => $revoked,
        'rejects' => $rejects,
        'archived' => $archived,
        'records' => $allRec,
        /* 归档率按"有草稿的病历里已归档的占比"算，分母为 0 时给 0 而不是除零 */
        'archive_rate' => $allRec > 0 ? round($archived * 100 / $allRec, 1) : 0.0,
        'sign_rate' => $archived > 0 ? round($signs * 100 / $archived, 1) : 0.0,
    ];
}
