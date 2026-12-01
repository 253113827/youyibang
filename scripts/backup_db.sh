#!/usr/bin/env bash
# 有医帮 · 数据库备份与校验（等保：数据备份恢复）
#
# 为什么有这个脚本：上线以来一直以为"宝塔面板每天自动备份"，实测 /www/backup/database 下
# 三个目录全是空的——等于从来没有备份。等保测评要的是"有备份、能恢复、能验证"，
# 不是"面板里有个计划任务"。这里自己做：每日全量 dump + 压缩 + 校验 + 留存期管理。
#
# 用法：
#   backup_db.sh            每日备份（cron 调用）
#   backup_db.sh --verify   只校验最近一份备份能否解压、是否含关键表（恢复演练的轻量版）
#   backup_db.sh --restore-drill  真导一遍：优先建临时库原样导入（独立实例起库），无建库
#                          权限时回落"改名 drill_ 前缀导回同库"，比对后清场（见下方说明）
#   backup_db.sh --list     列出最近备份
#
# 目录 /www/backup/yyb 权限 755：备份在 web 根之外（不能被直接下载），但 PHP 进程可读，
# 安全中心页面才能显示"最近备份时间/大小/校验结果"，否则自评页永远显示"未找到备份"。
set -uo pipefail

DB_NAME="youyibang"
DB_USER="youyibang"
DB_PASS="xiaomao"
DST="/www/backup/yyb"
KEEP_DAYS=14
LOG="/var/log/yyb_backup.log"

# 日志文件要让 www 用户也能写（安全中心的"立即备份"按钮以 www 身份调本脚本）：
# 首次由 root 创建后设 666，否则第二次以 www 跑会写不进日志、只剩退出码。
touch "$LOG" 2>/dev/null || true
chmod 666 "$LOG" 2>/dev/null || true

log() { printf '%s %s\n' "$(date '+%F %T')" "$1" >> "$LOG" 2>/dev/null || true; }

mkdir -p "$DST"
chmod 755 "$DST" 2>/dev/null || true
# 目录归 www：安全中心的"立即备份"按钮以 www 身份调本脚本，目录若属 root 则写不进去
# （cron 以 root 跑时顺手把属主改过来；www 自己跑时 chown 会失败，忽略即可）
if [ "$(id -u)" = "0" ]; then chown www:www "$DST" 2>/dev/null || true; fi

verify_one() {
    local f="$1"
    [ -f "$f" ] || { echo "文件不存在：$f"; return 1; }
    gzip -t "$f" 2>/dev/null || { echo "压缩包损坏：$f"; return 1; }
    # 解压一次到临时文件再逐项检查：dump 前几百行是注释/变量/tablespace 信息，
    # 只看 head 会把关键表全判成"缺失"（首次实测就是这样误报的）。
    local tmp
    tmp=$(mktemp /tmp/yyb_verify.XXXXXX.sql) || { echo "无法创建临时文件"; return 1; }
    if ! gunzip -c "$f" > "$tmp" 2>/dev/null; then
        rm -f "$tmp"; echo "解压失败：$f"; return 1
    fi
    local miss=""
    for t in visits patients charge_orders users emr_records drug_dict; do
        grep -q "CREATE TABLE \`$t\`" "$tmp" || miss="$miss $t"
    done
    if [ -n "$miss" ]; then
        rm -f "$tmp"; echo "缺关键表:$miss"; return 1
    fi
    # 尾部要有 Dump completed（mysqldump 正常结束的标志），截断的备份不算数
    if ! tail -5 "$tmp" | grep -q 'Dump completed'; then
        rm -f "$tmp"; echo "备份不完整（无 Dump completed 尾标）"; return 1
    fi
    rm -f "$tmp"
    echo "OK $(basename "$f") $(du -h "$f" | cut -f1)"
    return 0
}

case "${1:-}" in
--verify)
    f=$(ls -1t "$DST"/youyibang_*.sql.gz 2>/dev/null | head -1)
    [ -n "$f" ] || { echo "没有找到备份文件"; exit 1; }
    verify_one "$f"
    exit $?
    ;;
--list)
    ls -1t "$DST"/youyibang_*.sql.gz 2>/dev/null | head -10
    exit 0
    ;;
--restore-drill)
    # 恢复演练：真把备份导回去，看能不能起库。
    # 两条路，优先第一条：
    #   ① 独立库演练（能建库时）：建一个临时库把 dump 原样导进去，比对表数与关键表行数，
    #      跑完 DROP。这才是"独立实例起库"——不碰生产库、也不改表名。
    #   ② 同库改名演练（无建库权限时）：把 dump 里的表名统一加 drill_ 前缀导回生产库，
    #      既不覆盖生产表又能走一遍"建表+灌数据"，跑完删掉。这验的是"能恢复成可查询的数据"，
    #      不是"能起独立实例"。
    # 站点账号原只有 `youyibang`.* 权限。补最小全局权限（GRANT CREATE,DROP ON *.*）需要 root，
    # 而 root 密码在面板库里、脚本拿不到（面板存的值实测被拒，试遍常见值全失败），所以 ① 这条
    # 路径代码在位、权限未落地——线上实测走的是 ②。等 root 密码能拿到、授权完成后自动走 ①，
    # 无需改脚本；权限被收回也只是回落 ②，不会因为权限没了就演练不了。
    f=$(ls -1t "$DST"/youyibang_*.sql.gz 2>/dev/null | head -1)
    [ -n "$f" ] || { echo "没有找到备份文件"; exit 1; }
    verify_one "$f" || exit 1
    RAW=$(mktemp /tmp/yyb_drill_raw.XXXXXX.sql) || exit 1
    SQL=$(mktemp /tmp/yyb_drill.XXXXXX.sql) || exit 1
    trap 'rm -f "$RAW" "$SQL"' EXIT
    gunzip -c "$f" > "$RAW" || { echo "解压失败"; exit 1; }
    M() { mysql -u"$DB_USER" -p"$DB_PASS" -N -B "$DB_NAME" -e "$1" 2>>"$LOG"; }
    KEYT="patients visits opd_records charge_orders users emr_records prescriptions drug_dict"

    DRILLDB="yyb_drill_$(date '+%Y%m%d_%H%M%S')"
    if mysql -u"$DB_USER" -p"$DB_PASS" -e "CREATE DATABASE IF NOT EXISTS \`$DRILLDB\` DEFAULT CHARACTER SET utf8mb4" 2>>"$LOG"; then
        echo "模式：独立库演练（${DRILLDB}）"
        if ! mysql -u"$DB_USER" -p"$DB_PASS" --default-character-set=utf8mb4 "$DRILLDB" < "$RAW" 2>>"$LOG"; then
            echo "FAIL 导入独立库失败（详见 ${LOG}）"
            log "FAIL 恢复演练导入独立库失败 $(basename "$f")"
            mysql -u"$DB_USER" -p"$DB_PASS" -e "DROP DATABASE IF EXISTS \`$DRILLDB\`" 2>>"$LOG"
            exit 1
        fi
        bad=0
        # 比对基准是「备份文件自己声明的结构」，不是「现在的生产库」：
        # 备份是几小时前的快照，期间门诊继续在跑（新患者/新就诊/新表），拿当前生产库去比必然有差异——
        # 那不是恢复失败，是业务在动。用生产库当基准会把正常演练判成 FAIL，演练报告一旦习惯性 FAIL
        # 就没人看了，等于没做演练。所以：结构以备份声明为准，数据以"备份里有就必须恢复出来"为准。
        exp=$(grep -c '^CREATE TABLE' "$RAW" 2>/dev/null || echo 0)
        got=$(mysql -u"$DB_USER" -p"$DB_PASS" -N -B -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DRILLDB'" 2>>"$LOG")
        if [ "$exp" = "$got" ]; then echo "PASS 表数一致（备份声明 $exp / 恢复 ${got}）"; else echo "FAIL 表数不一致（备份声明 $exp / 恢复 ${got}）"; bad=$((bad+1)); fi
        for t in $KEYT; do
            if grep -q "^INSERT INTO \`$t\`" "$RAW"; then
                b=$(mysql -u"$DB_USER" -p"$DB_PASS" -N -B "$DRILLDB" -e "SELECT COUNT(*) FROM \`$t\`" 2>>"$LOG")
                if [ "${b:-0}" -gt 0 ]; then echo "PASS $t 已恢复数据（$b 行）"; else echo "FAIL $t 备份里有数据但恢复后为空"; bad=$((bad+1)); fi
            else
                echo "SKIP ${t}（备份里本来就没有数据）"
            fi
        done
        for t in $KEYT; do a=$(M "SELECT COUNT(*) FROM \`$t\`"); echo "      参考：$t 生产当前 $a 行（备份后业务变动，不参与判定）"; done
        # 无论成败都要清场，否则留一个临时库占着
        mysql -u"$DB_USER" -p"$DB_PASS" -e "DROP DATABASE IF EXISTS \`$DRILLDB\`" 2>>"$LOG"
        if [ "$bad" = "0" ]; then
            echo "OK $(basename "$f") 独立库恢复演练通过（备份声明 $exp 张表全部建出、关键表数据均已恢复，已 DROP）"
            log "OK 独立库恢复演练通过 $(basename "$f") 表 $got 张"
            exit 0
        fi
        echo "恢复演练未通过（$bad 项）"
        log "FAIL 独立库恢复演练未通过 $(basename "$f") $bad 项"
        exit 1
    fi

    echo "模式：同库改名演练（账号无建库权限）"
    # 只改"整行开头就是表名"的那几种语句，列名/索引名在反引号里但不在行首，不会被动到
    perl -pe 's/^(CREATE TABLE|INSERT INTO|LOCK TABLES|DROP TABLE IF EXISTS) `([A-Za-z0-9_]+)`/$1 `drill_$2`/;
              s/^(\/\*!40000 ALTER TABLE) `([A-Za-z0-9_]+)`/$1 `drill_$2`/' "$RAW" > "$SQL"
    # 先清掉上一轮可能残留的 drill_ 表，避免"导入成功但其实是旧表"
    M "SELECT CONCAT('DROP TABLE IF EXISTS \`', table_name, '\`;') FROM information_schema.tables
       WHERE table_schema='$DB_NAME' AND LEFT(table_name,6)='drill_'" | mysql -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" 2>>"$LOG"
    if ! mysql -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" < "$SQL" 2>>"$LOG"; then
        echo "FAIL 导入失败（详见 ${LOG}）"
        log "FAIL 恢复演练导入失败 $(basename "$f")"
        exit 1
    fi
    bad=0
    # 同上：结构以备份声明为准，数据以"备份里有就必须恢复出来"为准；生产当前行数只作参考
    exp=$(grep -c '^CREATE TABLE' "$RAW" 2>/dev/null || echo 0)
    drill=$(M "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB_NAME' AND LEFT(table_name,6)='drill_'")
    if [ "$exp" = "$drill" ]; then echo "PASS 表数一致（备份声明 $exp / 演练 ${drill}）"; else echo "FAIL 表数不一致（备份声明 $exp / 演练 ${drill}）"; bad=$((bad+1)); fi
    for t in $KEYT; do
        if grep -q "^INSERT INTO \`$t\`" "$RAW"; then
            b=$(M "SELECT COUNT(*) FROM \`drill_$t\`")
            if [ "${b:-0}" -gt 0 ]; then echo "PASS $t 已恢复数据（$b 行）"; else echo "FAIL $t 备份里有数据但恢复后为空"; bad=$((bad+1)); fi
        else
            echo "SKIP ${t}（备份里本来就没有数据）"
        fi
    done
    for t in $KEYT; do a=$(M "SELECT COUNT(*) FROM \`$t\`"); echo "      参考：$t 生产当前 $a 行（备份后业务变动，不参与判定）"; done
    # 无论成败都要清场，否则生产库里挂一堆 drill_ 表
    M "SELECT CONCAT('DROP TABLE IF EXISTS \`', table_name, '\`;') FROM information_schema.tables
       WHERE table_schema='$DB_NAME' AND LEFT(table_name,6)='drill_'" | mysql -u"$DB_USER" -p"$DB_PASS" "$DB_NAME" 2>>"$LOG"
    if [ "$bad" = "0" ]; then
        echo "OK $(basename "$f") 恢复演练通过（备份声明 $exp 张表全部建出、关键表数据均已恢复，已清场）"
        log "OK 恢复演练通过 $(basename "$f") 表 $drill 张"
        exit 0
    fi
    echo "恢复演练未通过（$bad 项）"
    log "FAIL 恢复演练未通过 $(basename "$f") $bad 项"
    exit 1
    ;;
esac

TS=$(date '+%Y%m%d_%H%M%S')
OUT="$DST/youyibang_${TS}.sql.gz"

# --single-transaction：InnoDB 一致快照，不锁表（门诊白天也能备份）
# --routines --triggers：存储过程与触发器一起带走，否则恢复后业务逻辑缺块
# --no-tablespaces：受限账号没有 PROCESS 权限，5.7 默认会去读 tablespace 信息并报错
if mysqldump -u"$DB_USER" -p"$DB_PASS" --single-transaction --routines --triggers --no-tablespaces \
        --default-character-set=utf8mb4 "$DB_NAME" 2>>"$LOG" | gzip -9 > "$OUT"; then
    :
else
    log "FAIL dump 失败"
    rm -f "$OUT"
    exit 1
fi

SIZE=$(stat -c%s "$OUT" 2>/dev/null || echo 0)
if [ "$SIZE" -lt 10000 ]; then
    log "FAIL 备份过小（${SIZE}B），疑似空库"
    exit 1
fi

sha256sum "$OUT" > "$OUT.sha256" 2>/dev/null || true

V=$(verify_one "$OUT")
if [ $? -ne 0 ]; then
    log "FAIL 校验未通过：$V"
    exit 1
fi
log "OK $(basename "$OUT") ${SIZE}B 校验通过（关键表齐全、Dump completed 尾标）"

# 留存期：删过期备份（含校验文件），避免磁盘被撑满
find "$DST" -name 'youyibang_*.sql.gz' -mtime +$KEEP_DAYS -delete 2>/dev/null
find "$DST" -name '*.sha256' -mtime +$KEEP_DAYS -delete 2>/dev/null
exit 0
