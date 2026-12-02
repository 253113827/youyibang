#!/bin/bash
# 修密钥目录与文件的权限（幂等，可反复跑）
#
# 为什么要有这个脚本：密钥是 web 进程（php-fpm 的 www）要读的东西，不是 root 私有的东西。
# 权限一旦被改成"只有 root 读得到"，症状不是报错，而是全站加密字段一起变成
# "［密文无法解密］"——接口 200、统计数字全绿、只有页面看着满屏占位符。
# 更阴的是：CLI 自检（verify.sh 线上段、cron 巡检）都以 root 跑，root 读什么都成功，
# 所以那些自检永远报"密钥正常"，看不出这个问题。本次就是这样埋进去的。
#
# 正确形态（三个条件缺一个就解不开）：
#   1) 密钥目录可穿越：0711（other 有 x、没有 r）——www 能穿过目录取文件，但列不了目录
#   2) 密钥文件属组可读：0640 + 属组 www——www 靠组权限读，其他用户读不到
#   3) 属主仍是 root——www 不能改密钥，只能读
#
# 用法：
#   bash scripts/fix_key_perm.sh          # 修（默认）
#   bash scripts/fix_key_perm.sh --check  # 只检查，不改；不合规退出码 1
set -u

KEYDIR=/www/backup/yyb_keys
WEBGROUP=www
FILES="data.key audit.key audit_anchor.json ofd_sign.key"
CHECK=0
[ "${1:-}" = "--check" ] && CHECK=1

if [ ! -d "$KEYDIR" ]; then
    echo "密钥目录不存在：${KEYDIR}（首次使用时会自动生成，无需修）"
    exit 0
fi

bad=0
# 目录：必须有 other-x（或组 x），否则 www 穿不过去
dmode=$(stat -c '%a' "$KEYDIR" 2>/dev/null)
case "$dmode" in
    711|755|750|751|701) : ;;   # 有 other-x 或有组 x（750/751 靠组 x，前提是目录属组=www）
    *) bad=1; echo "目录权限不合规：$KEYDIR 是 ${dmode}（需要 0711：可穿越、不可列）" ;;
esac
# 目录属组也必须是 www（750/751 那种靠组 x 的形态才成立）
dgrp=$(stat -c '%G' "$KEYDIR" 2>/dev/null)
if [ "$dmode" != "711" ] && [ "$dmode" != "755" ] && [ "$dgrp" != "$WEBGROUP" ]; then
    bad=1; echo "目录属组不合规：$KEYDIR 属组是 ${dgrp}（$dmode 这种形态需要属组 ${WEBGROUP}）"
fi

for f in $FILES; do
    p="$KEYDIR/$f"
    [ -f "$p" ] || continue
    fmode=$(stat -c '%a' "$p" 2>/dev/null)
    fgrp=$(stat -c '%G' "$p" 2>/dev/null)
    fown=$(stat -c '%U' "$p" 2>/dev/null)
    if [ "$fgrp" != "$WEBGROUP" ]; then
        bad=1; echo "文件属组不合规：$p 属组是 ${fgrp}（应为 ${WEBGROUP}，web 进程靠组权限读）"
    fi
    if [ "$fown" != "root" ]; then
        bad=1; echo "文件属主不合规：$p 属主是 ${fown}（应为 root，web 只能读不能改）"
    fi
    # 组读位必须有；other 读位最好没有（密钥不该给"其他用户"看）
    # 注意：stat -c '%a' 输出的是八进制串（"640"），直接 $(( fmode & 040 )) 会把它当十进制
    # 算（640 & 32 = 0），于是每个文件都被判成"缺组读位"——这是本脚本自己踩过的坑。
    fmode_num=$(( 8#$fmode ))
    if [ $(( fmode_num & 040 )) -eq 0 ]; then
        bad=1; echo "文件缺组读位：$p 是 ${fmode}（需要 0640）"
    fi
done

if [ "$CHECK" = "1" ]; then
    if [ "$bad" = "1" ]; then echo "结论：不合规（跑 bash scripts/fix_key_perm.sh 修）"; exit 1; fi
    echo "结论：合规"
    exit 0
fi

if [ "$bad" = "0" ]; then
    echo "已是合规形态，无需修改（目录 ${dmode}，文件 0640 属组 ${WEBGROUP}）"
    exit 0
fi

chmod 711 "$KEYDIR" || exit 1
for f in $FILES; do
    p="$KEYDIR/$f"
    [ -f "$p" ] || continue
    chown root:"$WEBGROUP" "$p" || exit 1
    chmod 640 "$p" || exit 1
done

echo "已修：$KEYDIR → 711，密钥文件 → 640 root:$WEBGROUP"
echo "验证（按 web 用户视角）："
php -r 'require "/www/wwwroot/youyibang.com/lib/crypt.php";
$p = crypt_key_perm_web();
echo "  verdict=", $p["verdict"], " readable=", var_export($p["readable"], true), "\n";
if ($p["verdict"] !== "ok") { echo "  仍未合规：", $p["hint"], "\n"; exit(1); }' 2>/dev/null || true
