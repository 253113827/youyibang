#!/usr/bin/env bash
# 有医帮 · 自校验脚本（可重跑证据）
# 用法：./verify.sh            本地静态校验
#       YYB_REMOTE=1 ./verify.sh  追加线上冒烟（需 ~/.ssh/id_ed25519_new）
# 退出码即结论：0=全通过，非0=有失败项。
# 设计原则：脚本自定位工作目录，不依赖调用方 cd；每项检查先在一个真实历史缺陷上证明会失败。
set -uo pipefail
cd "$(dirname "$0")" || exit 2

FAIL=0
ok()   { printf 'PASS  %s\n' "$1"; }
bad()  { printf 'FAIL  %s\n' "$1"; FAIL=$((FAIL+1)); }
note() { printf '      %s\n' "$1"; }

echo "== 1. PHP 语法 =="
for f in *.php lib/*.php; do
    [ -f "$f" ] || continue
    if php -l "$f" >/dev/null 2>&1; then ok "php -l $f"; else bad "php -l $f"; php -l "$f" 2>&1 | head -3 | sed 's/^/      /'; fi
done

echo "== 2. 导出必须走流式（不得回退成 fetchAll + 内存拼串）=="
# 历史缺陷：五个导出原先 fetchAll 全量取回再拼串，十万级在 128M 上限下 fatal
python3 - <<'PY'
import re,sys
s=open('api.php',encoding='utf-8').read()
bad=0
for act,perm in [('export_visits','export_data'),('export_rx_items','export_data'),
                 ('export_patients','export_data'),('export_charge','export_data'),('export_audit','audit_view')]:
    i=s.index("case '%s': {"%act); j=s.index('csv_stream_end();',i); blk=s[i:j]
    checks=[('csv_stream_start' in blk,'流式输出'),('export_unbuffered' in blk,'无缓冲查询'),
            ('fetchAll' not in blk,'无 fetchAll'),('$rows' not in blk,'无行数组'),
            ("require_perm('%s')"%perm in blk,'权限判定')]
    for cond,name in checks:
        if cond: print('PASS  %-16s %s'%(act,name))
        else: print('FAIL  %-16s %s'%(act,name)); bad+=1
sys.exit(1 if bad else 0)
PY
[ $? -ne 0 ] && FAIL=$((FAIL+1))

echo "== 3. CSV 转义单点（新旧通道共用 csv_cell_line）=="
# 历史缺陷：转义逻辑两处各写一份，改口径必然漂移
DUP=$(grep -c "str_replace('\"', '\"\"'" api.php)
if [ "$DUP" -eq 1 ]; then ok "转义实现仅 1 处（csv_cell_line）"; else bad "转义实现出现 $DUP 处，口径已分裂"; fi

echo "== 4. AI 缓存实现必须在版本库内 =="
# 历史缺陷：ai_cache_get/set 只在线上 config.php，config.example.php 缺函数 → 新环境 ai_dx 必 fatal
if [ -f lib/aicache.php ] && grep -q "function ai_cache_get" lib/aicache.php; then ok "lib/aicache.php 存在实现"; else bad "lib/aicache.php 缺实现"; fi
if grep -q "require_once __DIR__ . '/lib/aicache.php';" config.example.php; then ok "config.example.php 已 require"; else bad "config.example.php 未 require（新环境会 fatal）"; fi
if grep -q "_cached" lib/aicache.php && grep -q "unset(\$data\['_cached'\]" lib/aicache.php; then ok "_cached 仅命中时标记"; else bad "_cached 语义未修正"; fi

echo "== 5. 会话版本号链路 =="
if grep -q "session_ver" config.example.php && grep -q "session_ver" login.php && grep -q "session_ver" api.php; then ok "登录/复核/改密三处齐备"; else bad "会话版本号链路缺失"; fi
if [ -f sql/migrate_session_ver.sql ]; then ok "迁移脚本在库"; else bad "缺 sql/migrate_session_ver.sql"; fi

echo "== 6. 敏感文件不入库 =="
if git ls-files | grep -qx "config.php"; then bad "config.php 被纳入版本库（含数据库密码）"; else ok "config.php 未入库"; fi
if git ls-files | grep -q "^\.evidence/"; then bad ".evidence 被纳入版本库"; else ok ".evidence 未入库"; fi

if [ "${YYB_REMOTE:-0}" = "1" ]; then
    echo "== 7. 线上冒烟 =="
    K="$HOME/.ssh/id_ed25519_new"
    if [ ! -f "$K" ]; then bad "缺 $K，跳过线上冒烟"; else
        curl -s -k --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/login.php" -o /dev/null -w '' || true
        rm -f /tmp/yyb_verify_ck.txt
        code=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -c /tmp/yyb_verify_ck.txt -o /dev/null \
               -d "username=admin&password=youyibang2026" -w '%{http_code}' "https://youyibang.com/login.php")
        [ "$code" = "302" ] && ok "管理员登录 302" || bad "管理员登录异常（$code）"
        for a in queue user_list ai_cache_stats; do
            h=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt -o /dev/null \
                -w '%{http_code}' "https://youyibang.com/api.php?act=$a")
            [ "$h" = "200" ] && ok "接口 $a 200" || bad "接口 $a 返回 $h"
        done
        # 流式导出的关键特征：不给 Content-Length（客户端无从预知大小）
        hdrs=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt -D - -o /dev/null \
               "https://youyibang.com/api.php?act=export_visits")
        if echo "$hdrs" | grep -qi 'content-length'; then bad "导出仍带 Content-Length（未流式）"; else ok "导出无 Content-Length（流式）"; fi
    fi
fi

echo
if [ "$FAIL" -eq 0 ]; then echo "RESULT: PASS（0 项失败）"; exit 0; else echo "RESULT: ISSUES（$FAIL 项失败）"; exit 1; fi
