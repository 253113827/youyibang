#!/usr/bin/env bash
# 有医帮 · 监听端口采集（cron 每 10 分钟，结果给安全中心读）
#
# 为什么不让 PHP 自己读 /proc/net/tcp：站点 open_basedir 是宝塔面板管的
# （/www/server/panel/vhost/open_basedir/nginx/youyibang.com.conf），白名单里没有 /proc，
# 面板保存站点设置时会重写那个文件——手工加 /proc 迟早被冲掉，不能当成长期方案。
# 也不能指望 ss 从 PHP 里跑（exec 现在可用，但换台机器可能被 disable_functions 禁）。
#
# 用 cron + root 采集的好处：ss -lntp 在 root 下能拿到进程名（PHP 的 www 用户拿不到），
# 页面显示"哪个进程占了这个端口"而不是"未知服务"。
#
# 输出 /www/backup/yyb/port_state.json（web 根之外、但在站点 open_basedir 白名单里，PHP 只读）：
#   {"at":"...","ports":[{"port":3306,"bind":"127.0.0.1","proc":"mysqld"}]}
# 采集失败保留上一份，页面按"过期"处理。
set -uo pipefail

# cron 的 PATH 只有 /usr/bin:/bin，而 ss 在 /usr/sbin——不补这一句，
# 手工跑得好好的脚本一进 cron 就报"无 ss"（实测 23:20 那次就是这样失败的）。
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH

OUT=/www/backup/yyb/port_state.json
LOG=/var/log/yyb_port.log
mkdir -p "$(dirname "$OUT")" 2>/dev/null

log() { printf '%s %s\n' "$(date '+%F %T')" "$1" >>"$LOG"; }

command -v ss >/dev/null 2>&1 || { log "FAIL 无 ss（iproute2 未装）"; exit 1; }

RAW=$(ss -lntp 2>>"$LOG") || { log "FAIL ss 执行失败"; exit 1; }

# 只取 LISTEN 行；端口取 $4 最后一段；绑定地址去掉方括号（[::] → ::，* → 0.0.0.0）；
# 进程名从 users:(("NAME",pid=.. 里取
PORTS=$(printf '%s\n' "$RAW" | awk '
NR > 1 {
    split($4, a, ":")
    port = a[length(a)]
    bind = a[1]
    gsub(/[\[\]]/, "", bind)
    if (bind == "*") bind = "0.0.0.0"
    proc = "-"
    if (match($0, /users:\(\("/)) {
        # users:((" 正好 9 个字符，偏移必须取 9——取 10 会把进程名首字母吃掉（sshd→shd）
        s = substr($0, RSTART + 9)
        split(s, b, "\"")
        proc = b[1]
    }
    if (port ~ /^[0-9]+$/ && port + 0 > 0) printf "%s\t%s\t%s\n", port, bind, proc
}' | sort -u -k1,1 | sort -n -k1,1)

[ -z "$PORTS" ] && { log "FAIL 未解析到任何监听端口（保留上一份状态）"; exit 1; }

TMP="${OUT}.tmp"
{
    printf '{"at":"%s","ports":[' "$(date '+%F %T')"
    FIRST=1
    while IFS=$'\t' read -r port bind proc; do
        [ -z "$port" ] && continue
        [ "$FIRST" -eq 1 ] || printf ','
        FIRST=0
        printf '{"port":%s,"bind":"%s","proc":"%s"}' "$port" "$bind" "$proc"
    done <<<"$PORTS"
    printf ']}\n'
} >"$TMP" && mv -f "$TMP" "$OUT" || { log "FAIL 写状态文件失败"; exit 1; }
# 同理：状态文件给 web 读，必须 0644（0600 会让页面永远显示"未采集"）
chmod 644 "$OUT" 2>/dev/null || true

log "OK ports=$(printf '%s\n' "$PORTS" | grep -c .)"
exit 0
