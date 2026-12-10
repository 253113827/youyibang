#!/usr/bin/env bash
# 有医帮 · 异地副本拉取（等保：数据备份的"异地留存"这一层）
#
# 为什么是"拉"不是"推"：服务器在公网、运营者的电脑在家宽 NAT 后面，服务器主动推根本连不上。
# 反过来由本机去拉，只要本机能上网就行，不依赖 NAT/端口映射。所以异地副本落在本机（另一台机器、
# 另一个地理位置），而不是同机另一个目录——同机另一个目录机器一挂照样一起没。
#
# 用法：
#   backup_pull.sh            拉最近一份备份并校验、写回执
#   backup_pull.sh --list     只看服务器上有什么，不拉
#
# 定时：本机 cron 每天拉一次（机器没开就跳过，下次开机会拉最新那份）。
# 回执写到服务器的 /www/backup/yyb/offsite_receipt.json，安全中心据此显示"异地副本最近一次拉取"。
# 回执只是"本机说拉到了"的自述，不是服务器自证——所以回执里带 sha256 与文件大小，
# 服务器侧可再核对最近备份是否同一份；对不上就说明拉的是旧文件。
set -uo pipefail

SRV="${YYB_SRV:-root@43.160.196.55}"
KEY="${YYB_KEY:-$HOME/.ssh/id_ed25519_new}"
RDIR="/www/backup/yyb"
DST="${YYB_PULL_DIR:-$HOME/yyb_backup}"
KEEP="${YYB_PULL_KEEP:-7}"
LOG="$DST/pull.log"
SSHOPT=(-i "$KEY" -o BatchMode=yes -o ConnectTimeout=10)

mkdir -p "$DST" || exit 1
log() { printf '%s %s\n' "$(date '+%F %T')" "$1" >> "$LOG"; }

latest() {
    ssh "${SSHOPT[@]}" "$SRV" "ls -t $RDIR/youyibang_*.sql.gz 2>/dev/null | head -1" 2>/dev/null
}

# 加密一份副本并做解密回验——加密口径只此一份，主流程与存量加密都调它（口径不能有两份）。
# $1 明文路径，$2 期望的明文哈希（空则不比对），$3 密钥文件。
# 成功返回 0 并设置 ENC_OK/ENC_SHA，明文已被删除；失败返回 1 且明文原样保留。
CIPHER="aes-256-cbc"
encrypt_one() {
    local plain="$1" want="${2:-}" keyf="$3"
    local enc="$plain.enc" tmpd sha2
    ENC_OK=false; ENC_SHA=""
    if ! openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass file:"$keyf" -in "$plain" -out "$enc" 2>>"$LOG"; then
        log "FAIL 加密失败：$(basename "$plain")（明文保留）"; return 1
    fi
    tmpd=$(mktemp /tmp/yyb_dec.XXXXXX 2>/dev/null) || tmpd="/tmp/yyb_dec_$$"
    if ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:"$keyf" -in "$enc" -out "$tmpd" 2>>"$LOG"; then
        rm -f "$tmpd" "$enc"; log "FAIL 解密回验失败：$(basename "$plain")（明文保留）"; return 1
    fi
    sha2=$(sha256sum "$tmpd" | awk '{print $1}'); rm -f "$tmpd"
    # 解出来的必须跟原文一致：加完不能解回来，等于把副本变成了不可恢复的垃圾
    if [ -n "$want" ] && [ "$sha2" != "$want" ]; then
        rm -f "$enc"; log "FAIL 解密回验哈希不一致：$(basename "$plain")（明文保留）"; return 1
    fi
    ENC_SHA=$(sha256sum "$enc" | awk '{print $1}')
    ENC_OK=true
    rm -f "$plain"
    return 0
}

if [ "${1:-}" = "--list" ]; then
    ssh "${SSHOPT[@]}" "$SRV" "ls -lh $RDIR/*.sql.gz 2>/dev/null | tail -8"
    exit 0
fi

if [ "${1:-}" = "--decrypt" ]; then
    # 灾备还原：把本机密文解回明文并校验。
    # 这一步是加密的配套——只加不解等于把副本锁死。密钥不在就用不了，这是加密的代价，不藏着。
    F="${2:-}"
    if [ -z "$F" ]; then F=$(ls -1t "$DST"/[0-9]*/*.enc 2>/dev/null | head -1); fi
    if [ -z "$F" ] || [ ! -f "$F" ]; then echo "没有找到密文副本（${F}）"; exit 1; fi
    KEYFILE="${YYB_PULL_KEY:-$HOME/.yyb_backup_key}"
    if [ ! -r "$KEYFILE" ]; then echo "密钥读不到：${KEYFILE}（没有密钥就打不开副本）"; exit 1; fi
    OUT="${3:-$PWD/$(basename "${F%.enc}")}"
    if ! openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass file:"$KEYFILE" -in "$F" -out "$OUT" 2>/dev/null; then
        rm -f "$OUT"; echo "FAIL 解密失败（密钥不对或文件损坏）"; exit 1
    fi
    SHA=$(sha256sum "$OUT" | awk '{print $1}')
    EXP=""
    # 哈希文件是服务器给的明文哈希，名字对的是去掉 .enc 的那份
    [ -f "${F%.enc}.sha256" ] && EXP=$(awk '{print $1}' "${F%.enc}.sha256" 2>/dev/null)
    if [ -n "$EXP" ] && [ "$SHA" = "$EXP" ]; then
        echo "OK 解密成功且哈希一致 → ${OUT}（${SHA}）"
    elif [ -z "$EXP" ]; then
        echo "WARN 解密完成，但没找到哈希文件无从比对 → ${OUT}（${SHA}）"
    else
        echo "WARN 解密完成但哈希对不上（记录 ${EXP:0:16}… / 实得 ${SHA:0:16}…）→ $OUT"
    fi
    gzip -t "$OUT" 2>/dev/null && echo "OK 压缩包完整（可解压）" || echo "FAIL 解出来的不是完整 gzip"
    exit 0
fi

if [ "${1:-}" = "--encrypt-existing" ]; then
    # 存量加密：把以前拉下来的明文副本补加密，口径统一成"本机不留明文"。
    # 幂等：已加密的没有明文可找，自然跳过；重复跑不会重复加。
    KEYFILE="${YYB_PULL_KEY:-$HOME/.yyb_backup_key}"
    if [ ! -r "$KEYFILE" ]; then echo "密钥读不到：${KEYFILE}"; exit 1; fi
    n=0; fail=0
    for f in "$DST"/[0-9]*/*.sql.gz; do
        [ -f "$f" ] || continue
        want=""
        # 明文哈希以服务器给的 .sha256 为准（那是拉取时校验过的同一个值）
        [ -f "$f.sha256" ] && want=$(awk '{print $1}' "$f.sha256" 2>/dev/null)
        if encrypt_one "$f" "$want" "$KEYFILE"; then
            n=$((n + 1)); echo "OK $(basename "$f") → $(basename "$f").enc（${ENC_SHA}）"
        else
            fail=$((fail + 1)); echo "FAIL $(basename "$f")（明文保留）"
        fi
    done
    echo "存量加密：成功 ${n} 份，失败 ${fail} 份"
    [ "$fail" = "0" ] && exit 0 || exit 1
fi

F=$(latest)
if [ -z "$F" ]; then
    log "FAIL 服务器上没有备份文件（${RDIR}）"
    exit 1
fi
N=$(basename "$F")
DAY=$(date '+%F')
mkdir -p "$DST/$DAY" || exit 1

if ! scp "${SSHOPT[@]}" "$SRV:$F" "$DST/$DAY/$N" >/dev/null 2>&1; then
    log "FAIL 拉取失败：${N}"
    exit 1
fi
scp "${SSHOPT[@]}" "$SRV:$F.sha256" "$DST/$DAY/$N.sha256" >/dev/null 2>&1 || true

# 校验必须过：拉回来的是不是完整的备份，靠哈希对，不靠文件大小看着差不多。
# 注意服务器那份 .sha256 里存的是服务器全路径（/www/backup/yyb/xxx.sql.gz），
# 直接 `sha256sum -c` 在本地必然失败——所以取出哈希值自己比，不用 -c。
SHA=$(sha256sum "$DST/$DAY/$N" | awk '{print $1}')
EXP=""
if [ -f "$DST/$DAY/$N.sha256" ]; then
    EXP=$(awk '{print $1}' "$DST/$DAY/$N.sha256" 2>/dev/null)
fi
if [ -z "$EXP" ]; then
    log "FAIL 校验不通过：${N}（服务器没给哈希文件）"
    exit 1
fi
if [ "$SHA" != "$EXP" ]; then
    log "FAIL 校验不通过：${N}（哈希对不上，可能是传输中断）"
    exit 1
fi
# 用 wc 取大小：macOS 的 stat 是 BSD 版，不认 -c%s（会静默返回空，回执里就成了 0B）
SIZE=$(wc -c < "$DST/$DAY/$N" 2>/dev/null | tr -d " ")
[ -n "$SIZE" ] || SIZE=0
log "OK ${N} ${SIZE}B 校验通过 → ${DST}/${DAY}"

# 留存：只留最近 KEEP 天，本机磁盘别被撑满
ls -1dt "$DST"/[0-9]* 2>/dev/null | tail -n +$((KEEP + 1)) | xargs -r rm -rf 2>/dev/null || true

# 回执写回服务器：安全中心要能看见"异地副本最近一次是什么时候、拉的哪份、哈希是多少"。
# 回执是自述，服务器侧再比对"最近备份是不是同一份"，对不上就说明拉的是旧的。
# 链锚也留一份：把备份里 audit_chain_anchor 那一行（第几行、哈希）记进回执。
# 为什么：审计链的链尾锚存在库里，有库权限的人可以连锚一起改、甚至把整段历史重算一遍——链仍自洽，
# 光看库看不出来。异地留一份"那一刻第 N 行的哈希"，事后拿它跟库里第 N 行比：
# 对不上就说明这段历史被重算过（或那行被删了）。锚自己也能被改，所以锚要存在**库外面**才有用。
ANCHOR_ID=0; ANCHOR_HASH=""
ALINE=$(gunzip -c "$DST/$DAY/$N" 2>/dev/null | grep -m1 '^INSERT INTO `audit_chain_anchor`' || true)
if [ -n "$ALINE" ]; then
    ANCHOR_ID=$(printf '%s' "$ALINE" | sed -n "s/.*VALUES (1,\([0-9]*\),'\([0-9a-f]*\)'.*/\1/p")
    ANCHOR_HASH=$(printf '%s' "$ALINE" | sed -n "s/.*VALUES (1,\([0-9]*\),'\([0-9a-f]*\)'.*/\2/p")
fi

# ===== 副本加密（等保：存储保密性）=====
# 异地副本里全是患者姓名/电话/身份证，明文摊在运营者电脑上等于把病历放在桌上。
# 加密只在本机做、密钥只在运营者电脑且**不在备份目录里**——密钥和数据放一起等于没加密。
# 服务器那份保持明文：它在数据库同一台机器上，本来就要给恢复演练直接读，另管一把服务器
# 密钥收益不大；这条边界在文档里如实写明，不假装"全都加密了"。
# 关键一步是**解密回验**：加完必须能解回来、且哈希与拉取时一致，否则等于把副本变成了不可恢复的垃圾。
CIPHER="aes-256-cbc"
ENC_OK=false; ENC_SHA=""
KEYFILE="${YYB_PULL_KEY:-$HOME/.yyb_backup_key}"
if [ ! -f "$KEYFILE" ]; then
    # 32 字节随机密钥，600 权限。用 umask 防"先建 644 再 chmod"的那个窗口。
    ( umask 077; head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$KEYFILE" )
    chmod 600 "$KEYFILE" 2>/dev/null || true
    log "OK 已生成副本密钥 ${KEYFILE}（600）——别放进备份目录，别丢，丢了副本就打不开"
fi
ENCNAME="$N.enc"
if [ ! -r "$KEYFILE" ]; then
    log "FAIL 密钥读不到：${KEYFILE}（明文保留，本次副本不加密）"
elif encrypt_one "$DST/$DAY/$N" "$SHA" "$KEYFILE"; then
    log "OK ${N} 已加密（${CIPHER}，解密回验通过）→ ${ENCNAME} ${ENC_SHA}"
fi

REC=$(printf '{"ts":"%s","file":"%s","sha256":"%s","size":%s,"host":"%s","dir":"%s","anchor_id":%s,"anchor_hash":"%s","encrypted":%s,"cipher":"%s","enc_sha256":"%s"}' \
    "$(date '+%F %T')" "$N" "$SHA" "$SIZE" "$(hostname)" "$DST/$DAY" "${ANCHOR_ID:-0}" "${ANCHOR_HASH:-}" \
    "${ENC_OK:-false}" "${CIPHER:-}" "${ENC_SHA:-}")
if ssh "${SSHOPT[@]}" "$SRV" "printf '%s' '$REC' > $RDIR/offsite_receipt.json && chmod 644 $RDIR/offsite_receipt.json" 2>/dev/null; then
    log "OK 回执已写回服务器"
else
    log "WARN 回执写回失败（本地副本仍在，只是服务器侧看不到）"
fi
exit 0
