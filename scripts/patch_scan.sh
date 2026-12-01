#!/usr/bin/env bash
# 有医帮 · 补丁状态采集（cron 每日一次，结果给安全中心读）
#
# 为什么要有这个脚本：web 模式跑不了 dnf（一条 check-update 要拉元数据、好几秒，
# 而且 exec 在别的环境可能被禁），所以补丁状态不能"点一下页面现算"。
# 口径是采集而非自动安装：CentOS Stream 是滚动发行版，dnf upgrade 可能把 PHP/MySQL
# 一起动掉，自动装的风险大于收益——所以只报"有多少个待更新"，装不装由人定。
#
# 输出 /www/backup/yyb/patch_state.json（在 web 根之外，PHP 只读）：
#   {"at":"2026-12-01 22:40:00","total":216,"samples":["a","b"],"os":"CentOS Stream 9"}
# 采集失败不写假数据：保留上一份并在日志里记 FAIL，页面按"过期"处理。
set -uo pipefail

# cron 的 PATH 只有 /usr/bin:/bin，缺 /usr/sbin 等目录；手工能跑、cron 里找不到命令，
# 这类"环境依赖"最容易骗人，所以一律在这里补全。
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH

OUT=/www/backup/yyb/patch_state.json
LOG=/var/log/yyb_patch.log
mkdir -p "$(dirname "$OUT")" 2>/dev/null

log() { printf '%s %s\n' "$(date '+%F %T')" "$1" >>"$LOG"; }

command -v dnf >/dev/null 2>&1 || { log "FAIL 无 dnf（非 RHEL 系？）"; exit 1; }

# dnf check-update 有待更新时退出码是 100，无更新是 0；其它退出码=采集失败
RAW=$(dnf -q check-update 2>>"$LOG")
RC=$?
if [ "$RC" -ne 0 ] && [ "$RC" -ne 100 ]; then
    log "FAIL check-update 退出码 ${RC}（保留上一份状态）"
    exit 1
fi

# 有效行：包名.架构  版本  仓库  —— 过滤掉空行、缩进行、提示行
PKGS=$(printf '%s\n' "$RAW" | awk 'NF>=3 && $1 !~ /^[[:space:]]/ && $1 ~ /\./ {print $1}' | sort -u)
TOTAL=$(printf '%s\n' "$PKGS" | grep -c . || true)
SAMPLES=$(printf '%s\n' "$PKGS" | head -8)
OS=$(grep -m1 '^PRETTY_NAME=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
if [ -z "$OS" ]; then
    # 精简版 os-release 可能没有 PRETTY_NAME（线上这台就是），回退到 NAME + VERSION_ID
    N=$(grep -m1 '^NAME=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
    V=$(grep -m1 '^VERSION_ID=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
    OS="${N}${V:+ $V}"
fi
[ -z "$OS" ] && OS="未知"

# 手写 JSON（不依赖 jq：服务器不一定装）
json_list() {
    local first=1 out="["
    while IFS= read -r s; do
        [ -z "$s" ] && continue
        [ "$first" -eq 1 ] || out="${out},"
        first=0
        out="${out}\"${s}\""
    done <<<"$1"
    printf '%s]' "$out"
}

TMP="${OUT}.tmp"
{
    printf '{"at":"%s","total":%s,"samples":%s,"os":"%s","rc":%s}\n' \
        "$(date '+%F %T')" "$TOTAL" "$(json_list "$SAMPLES")" "$OS" "$RC"
} >"$TMP" && mv -f "$TMP" "$OUT" || { log "FAIL 写状态文件失败"; exit 1; }

log "OK total=${TOTAL} os=${OS}"
exit 0
