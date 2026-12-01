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
