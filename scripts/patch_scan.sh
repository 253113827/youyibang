#!/usr/bin/env bash
# 有医帮 · 补丁状态采集 v2（cron 每日一次，结果给安全中心读）
#
# 为什么要有这个脚本：web 模式跑不了 dnf（一条 check-update 要拉元数据、好几秒，
# 而且 exec 在别的环境可能被禁），所以补丁状态不能"点一下页面现算"。
#
# 口径三条，每条都是踩出来的：
#
# 1) 采集而非自动安装：本机是 OpenCloudOS 9.6（腾讯云内网镜像源；升级前 os-release 上
#    写着 "CentOS Stream 9"，那是旧 release 包的残留值，`centos-stream-release` 根本没装，
#    实装的是 opencloudos-release-9.6）——滚动更新的发行版，dnf upgrade 可能把 PHP/MySQL
#    一起动掉，自动装的风险大于收益——所以只报"有多少个待更新"，装不装由人定。
#
# 2) 不信 dnf 的 --security。本机仓库是 OpenCloudOS 9 镜像（AppStream/BaseOS/EPOL/extras），
#    repodata 里根本没有 updateinfo 公告元数据，于是 `dnf check-update --security` 恒报
#    "No security updates needed, but 216 updates available" —— 缺数据不等于没漏洞，
#    这是个**假干净信号**：运维看到这句话会以为补丁打完了，实际一个都没打。
#    故安全公告改用 RPM changelog 提取：可更新版本的 changelog 里的 CVE 集合，减去
#    已装版本 changelog 里的 CVE 集合，差值就是"这台机器装了、但还没打上的 CVE"。
#    这个口径只依赖包自带的变更记录，不需要发行版公告元数据，也不需要联网扫描器。
#    （实测 openssl-libs 差集出 CVE-2026-54874/63072/63076，glibc 出 CVE-2026-6368/6791，
#      sudo 出 CVE-2026-96512 —— 都是能在 changelog 里逐条对上的真漏洞号。）
#
# 3) 业务组件不在 dnf 体系内。PHP/nginx/MySQL 都是宝塔源码编译装的（/www/server/php/82、
#    /www/server/nginx、/www/server/mysql），`rpm -q php nginx` 直接报"未安装"，
#    dnf 计数永远不含它们——旧版脚本的"核心组件"清单写着 php/nginx/mysql 前缀，
#    实际只匹配到 mysql-common/mysql-libs 这两个客户端库，真正的服务端一个没覆盖。
#    故单列 biz 字段采真实版本，并写明升级路径是面板/源码，不是 dnf。
#
# 输出 /www/backup/yyb/patch_state.json（在 web 根之外，PHP 只读）：
#   {"at":…,"total":145,"samples":[…],"os":…,"rc":100,"core_total":3,"core":[…],
#    "updateinfo":0,"cve_pkgs":41,"cve_total":62,"cve_samples":[…],
#    "sec_pkgs":[{"n":"openssl-libs","i":…,"a":…,"cve":3,"cves":[…]}],
#    "biz":{"php":"8.2.33","nginx":"1.30.4","mysql":"5.7.44","panel":"11.8.0"}}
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

# 核心组件单列：216 个待更新这个数字本身没有可操作性——真正会动到门诊系统的只有那几个
# （PHP/MySQL/nginx/内核/SSH/glibc）。把它们挑出来单独报，运维才知道"该不该今天动"。
# 口径是包名前缀匹配（去掉 .架构后缀），不猜依赖关系——猜依赖会漏掉真正被拉动的底层库。
CORE_PAT='^(php|php-fpm|php-cli|php-common|mysql|mysql-server|mysql-community|nginx|kernel|glibc|openssl|openssh|systemd|bash|curl|libcurl|ca-certificates|cronie|rsyslog|logrotate|mariadb)([-.]|$)'
CORE=$(printf '%s\n' "$PKGS" | sed 's/\.\(x86_64\|i686\|noarch\|aarch64\)$//' | grep -E "$CORE_PAT" | sort -u || true)
CORE_TOTAL=$(printf '%s\n' "$CORE" | grep -c . || true)
# 清单排序：把"直接跑业务"的那几个（PHP/nginx/MySQL）排最前，其余（内核/glibc/curl…）排后。
# 不排序的话按字母序 head 会只留下 ca-certificates/glibc/kernel 一串，恰好把 PHP 挤掉了——
# 而 PHP 才是门诊系统最该盯的那个（实测踩过）。
WEB=$(printf '%s\n' "$CORE" | grep -E '^(php|php-fpm|php-cli|php-common|nginx|mysql|mysql-server|mariadb)' | sort -u || true)
OTHER=$(printf '%s\n' "$CORE" | grep -vE '^(php|php-fpm|php-cli|php-common|nginx|mysql|mysql-server|mariadb)' | sort -u || true)
CORE_LIST=$(printf '%s\n%s\n' "$WEB" "$OTHER" | grep . | head -12)

# updateinfo 公告元数据在不在：0 = 不在（此时 dnf --security 的结论不可信，必须按 changelog 口径算）。
# 探法：`updateinfo list --available` 只有公告条目时才出行，缺元数据时连表头都没有。
UI_LINES=$(dnf -q updateinfo list --available 2>/dev/null | grep -c . || true)
UPDATEINFO=$([ "$UI_LINES" -gt 0 ] && echo 1 || echo 0)

OS=$(grep -m1 '^PRETTY_NAME=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
if [ -z "$OS" ]; then
    # 精简版 os-release 可能没有 PRETTY_NAME（线上这台就是），回退到 NAME + VERSION_ID
    N=$(grep -m1 '^NAME=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
    V=$(grep -m1 '^VERSION_ID=' /etc/os-release 2>/dev/null | cut -d'"' -f2)
    OS="${N}${V:+ $V}"
fi
[ -z "$OS" ] && OS="未知"

# ---- 业务组件（dnf 管不到的那几个）真实版本 ----------------------------------------
# 取的是"正在跑的那份二进制"报的版本，不是 rpm 数据库里的（rpm 里没有它们）。
biz_pick() {  # $1=类型 输出 版本号
    local v="" b=""
    case "$1" in
        php)
            b=$(ls -1 /www/server/php/*/bin/php 2>/dev/null | sort -V | tail -1)
            [ -n "$b" ] && v=$("$b" -v 2>/dev/null | head -1 | awk '{print $2}')
            ;;
        nginx)
            b=/www/server/nginx/sbin/nginx
            [ -x "$b" ] && v=$("$b" -v 2>&1 | awk -F/ '{print $NF}')
            ;;
        mysql)
            b=/www/server/mysql/bin/mysqld
            [ -x "$b" ] && v=$("$b" --version 2>/dev/null | awk '{for(i=1;i<=NF;i++) if($i=="Ver"){print $(i+1); exit}}')
            ;;
        panel)
            # 宝塔把面板版本写在 class/common.py 的 g.version（老版本另有 data/version.pl，
            # 这台机器上那份不存在，实测只有 common.py 里这一处），两处都试。
            v=$(grep -m1 -oE "g\.version *= *'[0-9.]+'" /www/server/panel/class/common.py 2>/dev/null | grep -oE '[0-9]+\.[0-9]+(\.[0-9]+)?')
            [ -z "$v" ] && v=$(cat /www/server/panel/data/version.pl 2>/dev/null | tr -d ' \n')
            ;;
    esac
    printf '%s' "$v"
}
BIZ_PHP=$(biz_pick php); BIZ_NGX=$(biz_pick nginx); BIZ_MY=$(biz_pick mysql); BIZ_BT=$(biz_pick panel)

# ---- 未打 CVE：全量扫，不用"安全敏感包"白名单 ------------------------------------
# 为什么不用白名单：白名单是按包名前缀猜的，猜漏了就是漏报。实测这台机器白名单外的
# mysql-common/mysql-libs 各有 1 个未打 CVE、rsyslog 5 个、bind-libs 6 个——白名单会把
# 它们全漏掉。安全项上漏报比误报严重得多（误报只是多看一眼，漏报是"以为打完了"），
# 所以对全部待更新包做 changelog 差集，有多少算多少，口径完整。
# 代价是慢：每包约 0.9 秒（两条 rpm/repoquery 查询 + 一次 changelog 抓取），145 个包约
# 2 分钟。cron 一天一次，这个代价换"不漏报"值得；web 侧只读结果文件，不受影响。
CVE_PKGS=0; SEC_DETAIL=""; ALL_CVES=""
T0=$(date +%s)
while IFS= read -r p; do
    [ -z "$p" ] && continue
    # 装了没？没装就跳过（rpm -q 失败返回非 0）——没装的包谈不上"没打"
    IV=$(rpm -q --qf '%{version}-%{release}' "$p" 2>/dev/null)
    [ -z "$IV" ] && continue
    AV=$(dnf -q repoquery --latest-limit 1 --qf '%{version}-%{release}' "$p" 2>/dev/null | head -1)
    [ -z "$AV" ] && continue
    # 已装版 changelog 里的 CVE（= 已经打上的）
    HAVE=$(rpm -q --changelog "$p" 2>/dev/null | grep -oE 'CVE-[0-9]{4}-[0-9]+' | sort -u)
    # 可更新版 changelog 里的 CVE（= 打上以后会修掉的）
    WANT=$(dnf -q repoquery --latest-limit 1 --changelog "$p" 2>/dev/null | grep -oE 'CVE-[0-9]{4}-[0-9]+' | sort -u)
    # 差集：WANT 有而 HAVE 没有的，就是"装了但没打上"的漏洞
    NEW=$(comm -23 <(printf '%s\n' "$WANT" | grep . | sort -u) <(printf '%s\n' "$HAVE" | grep . | sort -u) 2>/dev/null || true)
    NC=$(printf '%s\n' "$NEW" | grep -c . || true)
    if [ "$NC" -gt 0 ]; then
        CVE_PKGS=$((CVE_PKGS + 1))
        ALL_CVES=$(printf '%s\n%s\n' "$ALL_CVES" "$NEW" | grep . | sort -u)
        CL=$(printf '%s' "$NEW" | tr '\n' ',' | sed 's/,$//')
        [ -n "$SEC_DETAIL" ] && SEC_DETAIL="${SEC_DETAIL},"
        SEC_DETAIL="${SEC_DETAIL}{\"n\":\"${p}\",\"i\":\"${IV}\",\"a\":\"${AV}\",\"cve\":${NC},\"cves\":[\"${CL//,/\",\"}\"]}"
    fi
    # 时间闸：万一仓库元数据慢，别把 cron 拖成十几分钟（超时就停在已采到的部分，日志标截断）
    if [ $(( $(date +%s) - T0 )) -gt 300 ]; then log "WARN CVE 提取超时截断（已处理 ${p}）"; break; fi
done <<<"$(printf '%s\n' "$PKGS" | sed 's/\.\(x86_64\|i686\|noarch\|aarch64\)$//' | sort -u)"

CVE_UNIQUE=$(printf '%s\n' "$ALL_CVES" | grep . | sort -u | grep -c . || true)
CVE_SAMPLES=$(printf '%s\n' "$ALL_CVES" | grep . | sort -u | head -10)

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
    printf '{"at":"%s","total":%s,"samples":%s,"os":"%s","rc":%s,"core_total":%s,"core":%s,' \
        "$(date '+%F %T')" "$TOTAL" "$(json_list "$SAMPLES")" "$OS" "$RC" "$CORE_TOTAL" "$(json_list "$CORE_LIST")"
    printf '"updateinfo":%s,"cve_pkgs":%s,"cve_total":%s,"cve_samples":%s,"sec_pkgs":[%s],' \
        "$UPDATEINFO" "$CVE_PKGS" "$CVE_UNIQUE" "$(json_list "$CVE_SAMPLES")" "$SEC_DETAIL"
    printf '"biz":{"php":"%s","nginx":"%s","mysql":"%s","panel":"%s"}}\n' \
        "$BIZ_PHP" "$BIZ_NGX" "$BIZ_MY" "$BIZ_BT"
} >"$TMP" && mv -f "$TMP" "$OUT" || { log "FAIL 写状态文件失败"; exit 1; }
# 状态文件是给 web 进程（php-fpm 的 www）读的，不是 root 私有：必须 0644。
# 写成 0600 的症状不是报错，而是页面永远显示"未采集"——文件在、内容对，
# www 就是读不到（同目录 0711 只保证能穿过去，读文件靠文件自己的读位）。
chmod 644 "$OUT" 2>/dev/null || true

log "OK total=${TOTAL} core=${CORE_TOTAL} cve_pkgs=${CVE_PKGS} cves=${CVE_UNIQUE} updateinfo=${UPDATEINFO} biz=php${BIZ_PHP}/nginx${BIZ_NGX}/mysql${BIZ_MY}"
exit 0
