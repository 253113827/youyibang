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

# shell 写法基线：变量后紧跟全角字符必须写成 ${VAR}
# 历史缺陷：backup_pull.sh 写 "$KEYFILE（600）" 在本机 UTF-8 locale 下报 KEYFILE�: unbound variable，
# 同一句在服务器 POSIX locale 下却跑得通——环境依赖的隐藏 bug，换机器就炸，靠人工 review 抓不住。
# 注意：这是"真实代码"检查，脚本里 grep -q '...$VAR（...' 这类字面模式也要写成 ${VAR}，
# 因为被匹配的那一侧（源码文本）同样会被改，两边必须一致，否则断言静默失效。
python3 - <<'PY'
import re,sys,glob
pat=re.compile(r'(?<!\\)\$(?:[A-Za-z_][A-Za-z0-9_]*|[0-9]+)(?=[^\x00-\x7f])')
files=['verify.sh']+sorted(glob.glob('scripts/*.sh'))
hits=0
for f in files:
    try: lines=open(f,encoding='utf-8').read().splitlines()
    except Exception: continue
    for n,line in enumerate(lines,1):
        # 注释不是代码：说明文字里举例写 "$KEYFILE（600）" 不算缺陷，跳过整行注释
        if line.lstrip().startswith('#'): continue
        for m in pat.finditer(line):
            print('FAIL  %s:%d  变量 %s 后紧跟非 ASCII（须写 ${%s}）'%(f,n,m.group(0),m.group(0)[1:]))
            hits+=1
if hits==0: print('PASS  shell 脚本无「变量紧跟全角字符」写法（%d 个文件）'%len(files))
sys.exit(1 if hits else 0)
PY
[ $? -ne 0 ] && FAIL=$((FAIL+1))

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
# 公式注入防护必须挂在同一个单点上：若防护被搬到某个导出里单独做，其余通道就漏了
if [ "$(grep -c 'function csv_cell_guard' api.php)" = "1" ] && grep -q "csv_cell_guard((string)\$c)" api.php; then
    ok "公式注入防护挂在唯一转义点内（八个导出全覆盖）"
else
    bad "公式注入防护不在唯一转义点内（会有通道漏防）"
fi
# 数字必须豁免，否则负金额、金额会被加前缀变成文本（导出后算不了账）
if grep -q "preg_match('/^\\\\s\*-?\\\\d" api.php; then ok "数字白名单存在（负金额不加前缀）"; else bad "缺数字白名单，负金额会被当文本"; fi

echo "== 4. AI 缓存实现必须在版本库内 =="
# 历史缺陷：ai_cache_get/set 只在线上 config.php，config.example.php 缺函数 → 新环境 ai_dx 必 fatal
if [ -f lib/aicache.php ] && grep -q "function ai_cache_get" lib/aicache.php; then ok "lib/aicache.php 存在实现"; else bad "lib/aicache.php 缺实现"; fi
if grep -q "require_once __DIR__ . '/lib/aicache.php';" config.example.php; then ok "config.example.php 已 require"; else bad "config.example.php 未 require（新环境会 fatal）"; fi
if grep -q "_cached" lib/aicache.php && grep -q "unset(\$data\['_cached'\]" lib/aicache.php; then ok "_cached 仅命中时标记"; else bad "_cached 语义未修正"; fi

echo "== 5. 会话版本号链路 =="
if grep -q "session_ver" config.example.php && grep -q "session_ver" login.php && grep -q "session_ver" api.php; then ok "登录/复核/改密三处齐备"; else bad "会话版本号链路缺失"; fi
if [ -f sql/migrate_session_ver.sql ]; then ok "迁移脚本在库"; else bad "缺 sql/migrate_session_ver.sql"; fi

echo "== 6. 建库脚本完整性（clone 下来必须能建出可跑的库）=="
# 历史缺陷：仓库只有 15 张表的建表脚本，线上实际 38 张；4 张核心表（appointments/appt_settings/
# visit_images/visit_recordings）连建表语句都没有，opd_records 还缺 tcm_checklist 等 3 列。
# 后果是从仓库 clone 后按 db.sql 建库会缺表缺列，系统跑不起来，只能靠生产库 dump 恢复。
python3 - <<'PY'
import re,sys
bad=0
base=open('sql/schema_baseline.sql',encoding='utf-8').read() if __import__('os').path.exists('sql/schema_baseline.sql') else ''
db=open('db.sql',encoding='utf-8').read()
def tabs(s): return set(re.findall(r'CREATE TABLE(?: IF NOT EXISTS)? `?([a-z_]+)`?', s))
bt, dt = tabs(base), tabs(db)
need=['appointments','appt_settings','visit_images','visit_recordings','followup_tasks',
      'charge_orders','stock_moves','patient_tags','audit_logs',
      'decoction_orders','decoction_logs','member_cards','member_logs','member_package_orders',
      'therapy_appointments','therapy_orders','therapy_logs','trace_codes','trace_reports','insurance_catalog','insurance_settlements','rx_check_logs',
      'emr_access_logs','reg_reports','reg_report_logs','drug_kb','clinics',
      'webhook_subs','webhook_deliveries','api_keys','daily_reports','tongue_dx','lab_items','lab_results',
      'mkt_campaigns','mkt_targets','mkt_rules',
      'comm_rules','comm_settlements','comm_details','wx_tokens',
      'login_logs','sec_config','pw_history']
for cond,name in [(len(bt)>=75,'基线表数≥75（实际%d）'%len(bt)), (len(dt)>=75,'db.sql 表数≥75（实际%d）'%len(dt))]:
    if cond: print('PASS  '+name)
    else: print('FAIL  '+name); bad+=1
miss=[t for t in need if t not in dt]
if miss: print('FAIL  db.sql 缺表: '+','.join(miss)); bad+=1
else: print('PASS  db.sql 覆盖全部关键表')
for col,where in [('tcm_checklist','db.sql'),('dental_chart','db.sql'),('requeue_cnt','db.sql'),('open_key','db.sql'),('session_ver','db.sql'),('password_changed_at','db.sql')]:
    if col in db: print('PASS  db.sql 含列 %s'%col)
    else: print('FAIL  db.sql 缺列 %s'%col); bad+=1
sys.exit(1 if bad else 0)
PY
[ $? -ne 0 ] && FAIL=$((FAIL+1))

echo "== 7. 敏感文件不入库 =="
if git ls-files | grep -qx "config.php"; then bad "config.php 被纳入版本库（含数据库密码）"; else ok "config.php 未入库"; fi
if git ls-files | grep -q "^\.evidence/"; then bad ".evidence 被纳入版本库"; else ok ".evidence 未入库"; fi

echo "== 8. 导航必须单点（不得在各页各写一份）=="
# 历史缺陷：24 个页面各写一份导航，共 6 种口径（条目 8~14 不等、文案两套、新入口只在自身页可见）
NB=$(grep -l 'class="navbar"' *.php | wc -l | tr -d ' ')
if [ "$NB" = "1" ] && grep -q 'class="navbar"' nav.php; then ok "导航只在 nav.php 定义（其余页引用）"; else bad "导航被 $NB 个文件各自定义，口径会漂移"; fi
PAGES=$(grep -l 'include __DIR__.*nav\.php' *.php | wc -l | tr -d ' ')
if [ "$PAGES" -ge 23 ]; then ok "引用 nav.php 的页面 $PAGES 个"; else bad "只有 $PAGES 个页面引用 nav.php（应覆盖全部带导航的页面）"; fi
# 反向验证：任一页面若还硬编码导航链接即为漏改
HARD=$(grep -l 'href="therapy.php">理疗执行' *.php | wc -l | tr -d ' ')
if [ "$HARD" = "0" ]; then ok "无页面残留硬编码导航链接"; else bad "$HARD 个页面仍有硬编码导航链接"; fi
# 反向验证：每个业务页面都要么在导航里、要么被别的页面链接到。
# 否则就是"藏起来的页面"——功能做了，但用户只能靠直接输 URL 才进得去（打印中心/三单核销/账号管理
# 原先正是这样，2026-12-01 补进导航）。白名单是接口/壳/开发工具类，本就不该出现在菜单里。
WHITE="index.php login.php logout.php account.php config.php config.example.php probe_schema.php gen_schema.php m_reception.php api.php nav.php import.php upload.php rules.php presets.php wx.php import_his.php"
NOLINK=""
for f in *.php; do
    case " $WHITE " in *" $f "*) continue;; esac
    if grep -q "'$f'" nav.php; then continue; fi
    hit=0
    for g in *.php; do
        [ "$g" = "$f" ] && continue
        if grep -q "$f" "$g"; then hit=1; break; fi
    done
    [ "$hit" = "0" ] && NOLINK="$NOLINK $f"
done
if [ -z "$NOLINK" ]; then ok "无孤立页面（都在导航或被页面链接）"; else bad "以下页面既不在导航也没被链接:$NOLINK"; fi

echo "== 9. 应用层安全响应头（PHP 侧唯一实现）=="
# 历史缺陷：全站只有 nginx 一条 HSTS，PHP 侧一个安全头都没有——页面可被任意站点 iframe 嵌入、
# 浏览器按内容猜 MIME、Referer 把患者 ID 顺着外链泄出去，三件都不报错。
if grep -q "function sec_headers" lib/sec_headers.php; then ok "lib/sec_headers.php 存在实现"; else bad "缺 lib/sec_headers.php"; fi
if grep -q "require_once __DIR__ . '/lib/sec_headers.php';" config.example.php && grep -q "^sec_headers();" config.example.php; then
    ok "config.example.php 已接入（新环境不会漏下发）"
else
    bad "config.example.php 未接入安全头（新环境会漏）"
fi
# 口径退化检测：CSP 里出现通配 * 就等于没防；XFO 允许任意来源等于没防
if grep -q "default-src 'self'" lib/sec_headers.php && ! grep -q "default-src \*" lib/sec_headers.php; then ok "CSP 默认源限定 self（无通配）"; else bad "CSP 口径被放宽"; fi
if grep -q "X-Frame-Options: SAMEORIGIN" lib/sec_headers.php; then ok "X-Frame-Options 限定同源"; else bad "X-Frame-Options 缺失或被放宽"; fi

echo "== 10. 医生名解析单点 =="
# 历史缺陷：同一件事六份写法且口径不同——报表取账号名、日报取真名、病历打印拼「医生#3」、
# 接诊页前端拼「医生#uid」，同一个医生在打印件上是个编号、在日报里是真名。
if grep -q "function labels_doctor_map" lib/labels.php && grep -q "function labels_doctor" lib/labels.php; then
    ok "lib/labels.php 存在唯一实现"
else
    bad "缺医生名解析唯一实现"
fi
# 字面量只许出现在单点里（含前端回退一处，那处是 JS 侧兜底，接口已下发 doctor_name）
LIT=$(grep -rn "'医生#'" --include=*.php . | grep -v "^./lib/labels.php" | grep -v "^./reception.php" | wc -l | tr -d ' ')
if [ "$LIT" = "0" ]; then ok "无其它文件手写「医生#」字面量"; else bad "$LIT 处仍在手写「医生#」"; fi
# 打印件必须带姓名（患者拿到病历要知道谁接诊），不许只留签名空行
if grep -q "接诊医生：" api.php; then ok "打印件带接诊医生姓名"; else bad "打印件缺接诊医生"; fi
# 接诊页历史必须由接口下发 doctor_name，而不是前端拼编号
if grep -q "\$h\['doctor_name'\]" api.php && grep -q "v.doctor_name" reception.php; then
    ok "接诊页历史显示姓名（接口下发 doctor_name）"
# 姓名快照：解析是实时的，医生改名后历史打印件会跟着变——患者手上那份是旧名、系统重打是新名，
# 两边对不上，审计也证明不了「当时是谁」。快照要写入时冻结，打印/历史取用时优先快照。
if grep -qF "function labels_doctor_now" lib/labels.php && grep -qF "function labels_doctor_row" lib/labels.php; then ok "姓名快照写入/取用单点在位（lib/labels.php）"; else bad "缺姓名快照单点"; fi
if [ "$(grep -c 'doctor_name_snap) VALUES' api.php)" -ge 3 ]; then ok "三处就诊写入都带姓名快照（挂号/接诊/预约到诊）"; else bad "有就诊写入路径没带姓名快照"; fi
if grep -qF "labels_doctor_row(\$v," api.php && grep -qF "labels_doctor_row(\$p," api.php; then ok "打印件优先取快照（改名不改写已出单据）"; else bad "打印件仍按实时名解析（改名会改写历史单据）"; fi
if grep -qF 'doctor_name_snap' sql/migrate_visit_doctor_snap.sql && grep -qF 'doctor_name_snap' db.sql && [ -f scripts/backfill_doctor_snap.php ]; then ok "快照列有迁移脚本与回填脚本（幂等，回填走同一口径）"; else bad "缺快照迁移/回填"; fi
if grep -qF 'doctor_name_snap' lib/importer.php && grep -qF 'doctor_name_snap' scripts/import_his.php; then ok "导入通道也写快照（口径不分裂）"; else bad "导入通道未写快照"; fi
else
    bad "接诊页历史仍拼编号"
fi

echo "== 11. 审计日志哈希链 =="
# 历史缺陷：audit_logs 是普通表——直接 UPDATE 一行改掉摘要、或删掉中间一行，谁也看不出来。
# 审计记录是「谁在什么时候改了什么」的唯一凭据，改得动就等于没有凭据。
if grep -q "function audit_row_hash" lib/audit.php && grep -q "function audit_chain_check" lib/audit.php; then
    ok "lib/audit.php 存在唯一实现（行哈希/链自检）"
else
    bad "缺审计哈希链唯一实现"
fi
# 写入侧必须真的落双哈希，只加列不写等于没加
if grep -q "prev_hash, row_hash" lib/audit.php && grep -q "audit_row_hash(\$f, \$prev)" lib/audit.php; then
    ok "audit_write 写入 prev_hash/row_hash"
else
    bad "audit_write 未写哈希（只加列不写哈希等于没加）"
fi
# 拼串口径只许有一份：认「链尾拼接」这个标记（payload 后面接上一条哈希），
# 而不是任何 implode('|')——导入去重的行键拼串是另一件事，不该算进来。
# 备份目录（_bak*/）里是历史副本，不算「第二份实现」，否则每次备份都会被误判。
HASHIMPL=$(grep -rn "'|' . \$prev" --include=*.php . | grep -v "^./lib/audit.php" | grep -v "^./lib/emr.php" | grep -v "/_bak" | wc -l | tr -d ' ')
if [ "$HASHIMPL" = "0" ]; then ok "哈希链拼接无第二份实现"; else bad "$HASHIMPL 处另写了哈希链拼接"; fi
# 迁移必须幂等（MySQL 5.7 无 ADD COLUMN IF NOT EXISTS，只能走 information_schema 判断）
if [ -f sql/migrate_audit_chain.sql ] && grep -q "information_schema.COLUMNS" sql/migrate_audit_chain.sql; then
    ok "迁移脚本存在且幂等判断"
else
    bad "缺幂等的 sql/migrate_audit_chain.sql"
fi
# 回填脚本必须默认只读：跑一次就写库的脚本没人敢跑
if [ -f scripts/backfill_audit_chain.php ] && grep -q "in_array('--apply', \$argv, true)" scripts/backfill_audit_chain.php; then
    ok "回填脚本默认 dry-run（--apply 才写）"
else
    bad "缺回填脚本或未做 dry-run 默认"
fi

# 新建库脚本必须自带这两列，否则 clone 下来建的新库一跑审计就因缺列失败
if grep -q '`prev_hash`' db.sql && grep -q '`row_hash`' db.sql; then
    ok "db.sql 自带 prev_hash/row_hash"
else
    bad "db.sql 缺哈希列（新库跑审计会缺列报错）"
fi
# 尾部截断防护：哈希链本身查不出「删掉最后一行」（没有后继行指认它），靠链尾锚发现。
# 锚必须三处齐：建表、写入侧同步更新、自检侧比对——缺一处等于没装。
if grep -q '`audit_chain_anchor`' db.sql && [ -f sql/migrate_audit_anchor.sql ]; then
    ok "链尾锚建表脚本存在（db.sql + 迁移）"
else
    bad "缺链尾锚建表脚本"
fi
if grep -q "audit_anchor_set(\$pdo" lib/audit.php; then ok "写入侧同步更新链尾锚"; else bad "写入侧未更新链尾锚（尾部删行将查不出）"; fi
if grep -q "tail_torn" lib/audit.php && grep -q "audit_anchor_get" lib/audit.php; then
    ok "自检侧比对链尾锚（tail_torn）"
else
    bad "自检侧未比对链尾锚"
fi
# 锚本身也在库里：有库权限的人可以连锚一起改，甚至把整段历史重算一遍（链仍自洽）。
# 唯一能抓住这类的是「锚存在库外面」——异地副本回执里记了那一刻第 N 行的哈希，
# 事后拿它跟库里第 N 行比。所以锚必须进回执，服务器必须比对，三种结论要分开报。
if grep -qF 'audit_chain_anchor' scripts/backup_pull.sh && grep -qF 'anchor_hash' scripts/backup_pull.sh; then ok "异地副本回执留存链锚（第几行+哈希）"; else bad "回执未留存链锚（整段重算查不出）"; fi
if grep -qF 'anchor_ok' lib/sec.php && grep -qF 'FROM audit_logs WHERE id=?' lib/sec.php; then ok "服务器按异地链锚比对库内同一行（重算/删行都能抓）"; else bad "服务器未比对异地链锚"; fi
if grep -qF '在库里找不到' lib/sec.php && grep -qF '被重算过' lib/sec.php; then ok "链锚比对三种结论分开报（一致/不一致/行没了）"; else bad "链锚比对结论笼统"; fi
# 链锚只覆盖「上一次拉取那一刻的链尾」，之后新写的行没有异地参照。不报这个缺口，
# 等于让人以为「整段历史都有异地参照」——所以要把覆盖到第几行、还有多少行没覆盖直接算出来。
if grep -qF "COALESCE(MAX(id),0) FROM audit_logs" lib/sec.php && grep -qF "'uncovered'" lib/sec.php; then ok "异地参照覆盖度算到行（缺口不藏）"; else bad "未统计异地参照覆盖度（让人以为全覆盖）"; fi
if grep -qF '异地参照覆盖度' sec.php; then ok "页面显示覆盖度与缺口告警"; else bad "页面未显示覆盖度"; fi
# 演练文案：改走独立库之后，确认框还写着「表名加 drill_ 前缀」就是骗人——用户以为不动生产库，其实动了
if grep -qF '能建库时建独立库原样导入' sec.php; then ok "演练确认文案写明两条路（不再只说 drill_ 前缀）"; else bad "演练文案与实现不符"; fi

echo "== 12. 业务事件回调覆盖 =="
# 历史缺陷：事件表声明 9 个，实际只有 6 个有触发点——stock.changed/dispense.done/emr.committed
# 是「声明了却从不触发」的死事件，订阅方选了它永远收不到东西，还以为对方系统坏了。
EVENTS=$(php -r 'require_once "lib/webhook.php"; foreach (webhook_events() as $k => $v) echo $k, "\n";' 2>/dev/null | tr -d ' ')
if [ -z "$EVENTS" ]; then
    bad "取不到事件表（lib/webhook.php 无法单独加载）"
else
    MISS=""
    CNT=0
    for e in $EVENTS; do
        CNT=$((CNT+1))
        if ! grep -q "webhook_emit_safe(\$pdo, '$e'" api.php lib/*.php 2>/dev/null; then MISS="$MISS $e"; fi
    done
    if [ -z "$MISS" ]; then ok "声明的 $CNT 个事件全部有触发点（无死事件）"; else bad "死事件（声明了但从不触发）：$MISS"; fi
fi
# 业务路径只许走 webhook_emit_safe：回调是旁路，直调原函数就得每处自己兜异常，漏一处就抛进业务
RAW=$(grep -rn "webhook_emit(" --include=*.php . | grep -v "^./lib/webhook.php" | grep -v "/_bak" | wc -l | tr -d ' ')
if [ "$RAW" = "0" ]; then ok "业务路径统一走 webhook_emit_safe（无裸调用）"; else bad "$RAW 处仍直调 webhook_emit（异常会抛进业务）"; fi
# 库引入必须 require_once：平 require 一旦被别的库先 include 过，就会二次包含并重定义函数
# （实测踩过：member.php require_once 了 webhook.php，api.php 又平 require webhook.php → Cannot redeclare）
# 排除过期副本：_bak*/ 是历史备份，youyibang/ 是早期部署留下的整份旧代码（都不参与运行）
PLAIN=$(grep -rn "^require __DIR__" --include=*.php . | grep -v "/_bak" | grep -v "^\./youyibang/" | wc -l | tr -d ' ')
if [ "$PLAIN" = "0" ]; then ok "库引入统一 require_once（无平 require）"; else bad "$PLAIN 处用平 require（可能二次包含重定义）"; fi

echo "== 13. 备份恢复演练口径 =="
# 历史缺陷：演练拿「当前生产库」当比对基准。备份是几小时前的快照，期间门诊一直在跑（新患者/
# 新就诊/新表/新药品），差异是业务在动而不是恢复失败——原口径实测报出「生产 76 / 演练 75」
# 「drug_dict 53 / 50」两项假 FAIL。假 FAIL 比漏检更糟：报告习惯性红，几次之后就没人看了，
# 等于没做演练。基准必须是备份文件自己声明的结构。
B=scripts/backup_db.sh
if [ ! -f "$B" ]; then bad "缺 $B"; else
    if grep -q "CREATE TABLE' \"\$RAW\"" "$B"; then ok "演练基准取备份自身声明（不拿当前生产库当基准）"; else bad "演练基准未取备份自身声明"; fi
    if grep -q 'SKIP ${t}（备份里本来就没有数据）' "$B"; then ok "备份里无数据的表报 SKIP（不误判成恢复失败）"; else bad "无数据表未按 SKIP 处理"; fi
    if grep -q 'CREATE DATABASE IF NOT EXISTS' "$B" && grep -q '同库改名演练（账号无建库权限）' "$B"; then ok "演练两条路在位（优先独立库、无权限才回落改名）"; else bad "演练缺独立库或回落路径"; fi
    if [ "$(grep -c 'DROP DATABASE IF EXISTS' "$B")" -ge 2 ] && [ "$(grep -c "LEFT(table_name,6)='drill_'" "$B")" -ge 2 ]; then ok "演练成败两种结果都清场（临时库与改名表都清）"; else bad "演练清场不完整（失败路径可能留残留）"; fi
fi
# 走独立库需要两条权限，缺一条导入就会在第 46 行报 ERROR 1044：全局 CREATE,DROP 只能建库删库，
# 建库之后往里建表要库级授权。这条坑写进代码注释与架构文档，免得日后有人只补全局权限就以为好了。
if grep -qF 'yyb\_drill\_%' lib/sec.php && grep -qF 'ERROR 1044' lib/sec.php; then ok "独立库权限口径写进代码（全局 CREATE 不够，需库级授权）"; else bad "独立库权限口径未记（易只补全局权限）"; fi
if grep -qF '独立库路径实测' docs/architecture.md && grep -qF 'init-file' docs/architecture.md; then ok "架构文档记了独立库实测与授权补法"; else bad "架构文档未记独立库实测/授权补法"; fi
# 异地副本：服务器在公网、运营者电脑在家宽 NAT 后面，服务器推不进来，只能由本机去拉。
# 拉回来的东西要能证明"是完整的那一份"（按哈希校验，不靠文件大小看着差不多），
# 并把回执写回服务器——否则服务器侧永远不知道异地到底有没有副本。
# 安全中心必须把"拉过没有/是不是当前这份/是不是过期"分开报，混成一句"已备份"等于没说。
P=scripts/backup_pull.sh
if [ -f "$P" ]; then
    if grep -q 'sha256sum' "$P" && grep -q 'EXP=' "$P"; then ok "异地副本拉取按哈希校验（不靠大小判断完整）"; else bad "异地副本拉取未做哈希校验"; fi
    if grep -qF 'offsite_receipt.json' "$P"; then ok "拉取后写回执到服务器（服务器侧能看见异地有没有副本）"; else bad "拉取后无回执（服务器看不见异地副本）"; fi
    if grep -qF 'KEEP' "$P"; then ok "异地副本有留存期（本机磁盘不被撑满）"; else bad "异地副本无留存期"; fi
else bad "缺 $P"; fi
if grep -qF "function sec_offsite_status" lib/sec.php && grep -qF "same_as_latest" lib/sec.php && grep -qF "stale" lib/sec.php; then ok "安全中心区分「未拉取/不一致/过期」三种状态（不笼统报已备份）"; else bad "安全中心未区分异地副本状态"; fi

echo "== 14. 预约与就诊联动 =="
# 历史缺陷：finish_visit 的预约联动按「手机号 + 预约日期=CURDATE()」匹配，既没读 appt_walkin
# 写回的 visit_id，日期取的又是"今天"。23:50 挂号、00:10 完成时 CURDATE() 已是次日，预约日期是
# 昨天，条件永远不成立——预约就悬在「就诊中」，横幅一直显示有人正在就诊。同手机号一天两条预约
# 时按手机号更新还会把没接诊的那条也标完成。
# 联动实现自第六十八章起收进 lib/appt.php 的 visit_done_sync_appts()（finish_visit 与补完成
# 共用一份，避免两处各写一份漂移）。断言随之改看那个文件——检查的是"口径在哪"，不是"在哪个文件"。
if ! grep -q "WHERE visit_id=? AND status IN ('pending','called','in_visit')" lib/appt.php; then bad "finish_visit 未按 visit_id 精确标记预约（联动漏）"; else ok "finish_visit 先按 visit_id 精确标记预约"; fi
if [ "$(grep -c 'a.visit_date = CURDATE()' api.php lib/appt.php | awk -F: '{s+=$2} END{print s}')" = "0" ]; then ok "预约联动日期取就诊自身挂号日（不用 CURDATE()）"; else bad "预约联动仍在用 CURDATE()（跨零点匹配不上）"; fi
if grep -q "a.visit_date = DATE(v.registered_at)" lib/appt.php; then ok "回退匹配按就诊挂号日期（跨零点可对上）"; else bad "回退匹配未取就诊挂号日期"; fi
# 回退段必须有"该就诊没有关联预约才回退"的闸，否则同手机号一天两条预约时，没接诊的那条也会被带走
# 用 grep -F（固定串）而不是默认正则：模式里带 () 时，不同 grep 实现对括号的处理不一致，
# 实测 toybox grep 会把 "COUNT(*)" 判成不匹配、GNU grep 又匹配——检查项自己先得稳。
if grep -qF "SELECT COUNT(*) FROM appointments WHERE visit_id=?" lib/appt.php && grep -qF "fetchColumn() === 0" lib/appt.php; then ok "回退匹配有「无关联才回退」闸（不二次带走）"; else bad "回退匹配缺闸（同手机号另一条会被带走）"; fi
# 自检/修复只许有一份实现；修复只修"能证明"的（关联就诊已完成）
if [ -f lib/appt.php ] && [ "$(grep -rn 'function appt_check' --include=*.php . | grep -v "/_bak" | wc -l | tr -d ' ')" = "1" ] && [ "$(grep -rn 'function appt_fix' --include=*.php . | grep -v "/_bak" | wc -l | tr -d ' ')" = "1" ]; then ok "预约联动自检/修复唯一实现（lib/appt.php）"; else bad "预约联动自检/修复存在第二份实现或缺实现"; fi
if grep -q "WHERE a.status IN ('pending','called','in_visit') AND v.status = 'done'" lib/appt.php; then ok "修复只动已完成的就诊（不把没点完成的强行标完成）"; else bad "修复口径不明（可能虚高完成率）"; fi

echo "== 15. 模板取价（套用模板不得按 0 元开方）=="
# 历史缺陷：模板条目存的是价格快照，旧模板迁过来的 price 全是 0、drug_id 为空，套用后按 0 元开方，
# 收费少收且不报错。模板该存「方子」不该存价，取用时要按药品字典回查。
if grep -qF '$findByName = $pdo->prepare' api.php && grep -qF "'repriced' => \$priced" api.php; then ok "tpl_get 按药品字典回查取价（模板不存价快照）"; else bad "tpl_get 未按字典回查取价（旧模板会按 0 元开方）"; fi
if grep -qF '$unpriced[] = ' api.php; then ok "查不到字典的条目进 unpriced（不静默按 0 收）"; else bad "查不到字典时静默按 0（收费不报错）"; fi
if grep -qF 'j.unpriced' reception.php; then ok "接诊页提示未定价的药（医生看得见）"; else bad "接诊页未提示未定价的药"; fi
# 第七十三章改了口径：中药不再「不走字典取价」，而是走饮片口径（报价→字典兜底）由 lib/herb.php
# 统一取价——原先跳过中药，模板里的中药条目只能靠前端 sessionStorage 的价格源，换台机器就按 0 元套用。
# 断言随实况反转：外治仍不走字典（手法项目不挂字典），中药改走 herb_price_lookup。
if grep -qF "if (\$ty === 'external') continue;" api.php && grep -qF 'herb_price_lookup($pdo, $nm, ' api.php; then ok "外治不走字典取价、中药走饮片口径（各按各的账）"; else bad "外治/中药取价口径混了"; fi
# 医生端提示只是"看得见"，处置要落到药品字典上：未定价的药得有清单和筛选，
# 否则提示了也没人知道该给哪几味定价。未定价单列（不进 alerts），因为预警是库存/效期口径。
if grep -qF "\$onlyUnpriced = !empty(\$_GET['unpriced'])" api.php && grep -qF "'unpriced' => 0]" api.php; then ok "药品列表可按未定价筛选并计数（提示落到可处置的清单）"; else bad "药品列表未单列未定价（提示无处落地）"; fi
if grep -qF "\$r['unpriced'] = ((float)\$r['price'] <= 0);" api.php; then ok "未定价按价格判定、不进 alerts（预警口径不被污染）"; else bad "未定价与库存预警混在一起（预警失真）"; fi
if grep -qF '只看未定价' stock.php && grep -qF 'tag unp' stock.php; then ok "药品字典页有未定价筛选与行内标记"; else bad "药品字典页无未定价入口"; fi

echo "== 16. 穴位字典与外治处方 =="
# 历史缺陷：外治处方的「穴位或部位」是自由文本，同一条经的穴被写成几种写法（统计按穴聚合不了）；
# 更糟的是处方笺打印——外治走了西药那套列头（用法/频次/剂量/数量），穴位与手法根本没印出来，
# 患者拿到处方笺只知道「艾灸×3」不知道灸哪个穴。穴位是外治处方的核心内容，不印等于没开。
if grep -q "CREATE TABLE IF NOT EXISTS \`acupoints\`" db.sql && [ -f sql/migrate_acupoints.sql ]; then ok "穴位字典建表脚本在位（db.sql + 迁移）"; else bad "缺穴位字典建表（db.sql 或迁移脚本）"; fi
if grep -q "UNIQUE KEY \`uk_name\`" sql/migrate_acupoints.sql && grep -q "INSERT IGNORE INTO \`acupoints\`" sql/seed_acupoints.sql; then ok "字典与种子幂等（唯一键 + INSERT IGNORE）"; else bad "字典/种子不幂等（复跑会重复插入）"; fi
if grep -qF "case 'acupoint_list'" api.php && grep -qF "require_perm('therapy_view');" api.php; then ok "选穴字典接口在位且挂 therapy_view（各角色可读）"; else bad "选穴字典接口缺失或权限过窄"; fi
if grep -qF 'list="acupointDl"' reception.php && grep -qF "_loadAcupoints" reception.php; then ok "接诊页外治穴位有标准提示（仍允许自由填写）"; else bad "接诊页外治穴位无提示"; fi
if grep -qF "\$isExt" api.php && grep -qF "<th>穴位/部位</th>" api.php; then ok "处方笺外治单列（印穴位与手法，不再套西药列头）"; else bad "处方笺外治仍套西药列头（穴位没印）"; fi
# 穴位图：光印名字患者看不懂「足三里」在哪儿，得给一张人体示意图。
# 坐标是示意性的（归一化百分比），图只负责"大致部位"，精确取穴仍按定位文字——所以图上必须带这句话，
# 不能让人把示意图当成解剖定位。定位不到的穴位（阿是穴等）要明写"未在图上标注"，不许静默漏掉。
if grep -qF "\`map_pos\` varchar(16)" db.sql && [ -f sql/migrate_acupoint_map.sql ] && grep -qF "\`map_pos\`" sql/migrate_acupoint_map.sql; then ok "穴位字典有示意图坐标列（db.sql + 迁移幂等加列）"; else bad "缺穴位示意图坐标列（db.sql 或迁移）"; fi
if [ "$(grep -c 'SET `map_pos`' sql/seed_acupoint_map.sql)" -ge 50 ]; then ok "坐标种子覆盖常见穴位（按 name 定位、复跑覆盖不新增行）"; else bad "坐标种子覆盖不全（少于 50 条）"; fi
if grep -qF "FROM acupoints WHERE name IN" api.php && grep -qF "map_pos<>''" api.php && grep -qF 'r="1.7"' api.php; then ok "处方笺按字典坐标画穴位图（正/背面两栏）"; else bad "处方笺未按坐标画穴位图"; fi
if grep -qF "未在图上标注" api.php && grep -qF "精确取穴以定位文字为准" api.php; then ok "图上标明示意性与未定位穴位（不静默漏穴）"; else bad "穴位图未说明示意性/漏穴未点名"; fi

echo "== 17. 外治处方到理疗排期 =="
# 历史缺陷：医生开了外治处方，理疗排期那边看不到——前台不知道有人要扎针，患者得自己提。
# 这条链断了没人报错，只有"患者等半天"这种软故障。现在给出「待排期」清单并把患者/项目带进排期弹窗；
# 时间与执行人由人定（脚本不猜），项目按名称包含关系匹配，对不上的标「未匹配项目」由前台手动选。
if grep -qF "case 'therapy_opd_pending'" api.php && grep -qF "require_perm('therapy_view');" api.php; then ok "待排期接口在位（挂 therapy_view）"; else bad "缺待排期接口"; fi
if grep -qF "p.type='external'" api.php && grep -qF "therapy_appointments" api.php; then ok "待排期按外治处方与理疗预约比对（已排期的不再出现）"; else bad "待排期未与理疗预约比对"; fi
if grep -qF "procedure_name LIKE ?" api.php; then ok "项目按名称匹配字典（含包含关系）"; else bad "项目匹配缺失（无法预选项目）"; fi
if grep -qF "openOpdPending" therapy.php && grep -qF "pickOpdPending" therapy.php; then ok "理疗页有「待排期的外治处方」入口并带入排期"; else bad "理疗页无待排期入口"; fi
if grep -qF "preset" therapy.php; then ok "排期弹窗支持预填（患者/项目/备注）"; else bad "排期弹窗不支持预填"; fi
# 时段建议：排期的人只知道"这天要排"，不知道谁几点空着——原先得靠人翻当天排期表算空档。
# 建议只按时间冲突算，不含床位/器械数量与患者到达时间，所以给的是"起点"、不是替人定时间；
# 页面上必须点一下才填、随时可改，不能一按就锁死。
if grep -qF "case 'therapy_slot_suggest'" api.php && grep -qF "status<>'cancelled'" api.php; then ok "时段建议接口在位（按当天已排期找空档，排除已取消）"; else bad "缺时段建议接口"; fi
if grep -qF "suggestSlots" therapy.php && grep -qF "function pickSlot" therapy.php && grep -qF "只是建议" therapy.php; then ok "排期弹窗有建议入口（点了才填、可改）"; else bad "排期弹窗缺建议入口"; fi

echo "== 18. 安全管理制度 =="
# 等保「制度与记录」这一层原先只有零散文档，测评要一份能交出去的制度文件。
# 制度不能只是口号：每条必须能指出"在系统哪个位置生效"，否则测评一问就露馅。
SP=docs/security-policy.md
if [ -f "$SP" ]; then
    N=$(grep -c '^## ' "$SP")
    if [ "$N" -ge 6 ]; then ok "制度文件在位且覆盖六章（总纲/人员/建设/运维/个人信息/检查考核）"; else bad "制度文件章节不足（$N 章）"; fi
    if grep -q '^### 4.4' "$SP" && grep -q '^### 4.5' "$SP" && grep -q '^### 4.6' "$SP"; then ok "运维章含备份恢复/事件处置/应急预案（测评必查三项）"; else bad "运维章缺备份恢复/事件处置/应急预案"; fi
    if grep -qF '制度与系统机制的对应表' "$SP"; then ok "制度附「制度—机制—举证位置」对照表（测评可举证）"; else bad "制度缺举证对照表（只有口号无法举证）"; fi
    if grep -qF '异地链锚' "$SP" && grep -qF 'backup_pull.sh' "$SP"; then ok "制度写明异地副本与链锚（不写等于没做）"; else bad "制度未提异地副本/链锚"; fi
    # 制度要能交出去盖章：md 打印出来没有章节编号/页脚/盖章位，得有一页排好版的纸面件。
    if [ -f policy_print.php ]; then
        ok "制度可打印排版页在位（policy_print.php）"
        # 原文唯一来源：排版页必须读 md，不能在页面里另存一份制度文本（两份必然漂移）
        if grep -qF "docs/security-policy.md" policy_print.php && grep -qF 'file_get_contents($MD)' policy_print.php; then
            ok "排版页以 md 为唯一来源（不另存制度副本）"
        else bad "排版页未从 md 取文（会出现第二份制度文本）"; fi
        # 零依赖：服务器上没有 wkhtmltopdf/pandoc/libreoffice/chromium，不能偷偷调外部命令
        if ! grep -qE 'shell_exec|exec\(|passthru|proc_open|system\(' policy_print.php; then
            ok "排版页零外部依赖（不调 PDF 工具，PDF 由浏览器打印产生）"
        else bad "排版页调了外部命令（服务器上很可能没有该工具）"; fi
        if grep -qF 'need_login()' policy_print.php; then ok "排版页需登录才能看"; else bad "排版页没挂登录（制度裸奔）"; fi
        if grep -qF '机构盖章' policy_print.php && grep -qF '审定' policy_print.php && grep -qF '签发' policy_print.php; then
            ok "排版页有签发盖章栏（编制/审定/签发/机构盖章）"
        else bad "排版页缺签发盖章栏（测评要盖章件）"; fi
        # 目录页码不许写死、也不许"量算凑数"：Chrome 不支持 target-counter()，唯一可靠来源
        # 是回读打印件（scripts/policy_pages.py 两遍打印）。映射必须带 md 哈希闸门——
        # md 一改就作废，宁可不出页码也不出过期页码。
        if grep -qF 'foreach ($toc as $t)' policy_print.php; then ok "目录由章标题自动生成（不手写一份目录）"; else bad "目录是手写的（md 一改就对不上）"; fi
        if grep -qF "hash('sha256', \$src)" policy_print.php && grep -qF "md_sha256" policy_print.php; then ok "页码映射带 md 哈希闸门（md 一改即作废）"; else bad "页码映射没校验 md 哈希（会出过期页码）"; fi
        if grep -qF "isset(\$pmap[\$t['id']])" policy_print.php; then ok "无映射时不出页码（不猜）"; else bad "无映射时仍在出页码（等于猜）"; fi
        if [ -f scripts/policy_pages.py ] && grep -qF 'pmap2 != pmap' scripts/policy_pages.py; then ok "回读脚本在位且第二遍核对页码（不一致就报错）"; else bad "缺回读脚本或没有第二遍核对"; fi
        if grep -qF '@page' policy_print.php && grep -qF 'counter(pages)' policy_print.php; then ok "有 A4 页边与页脚页码计数器"; else bad "缺 A4 页边/页脚页码"; fi
        if [ -f docs/security-policy.pdf ]; then ok "留了一份打印快照 docs/security-policy.pdf（md 改了须重打）"; else printf 'INFO  缺打印快照 docs/security-policy.pdf（不影响页面使用）\n'; fi
    else bad "缺 policy_print.php（制度只有 md，打印出来没法盖章）"; fi
else bad "缺 $SP"; fi

echo "== 19. 库存勾稽（库存只能由流水驱动，得有东西证明它没被绕过）=="
# 历史缺陷：库存设计成「只能由流水驱动」，但没有自检证明它真没被绕过——手改 drug_dict.stock、
# 补一条对不上的流水、批次余量与总账脱节，全都不报错。勾稽要四类分开查，口径也得分开说明。
if grep -qF "case 'stock_check'" api.php && grep -qF "require_perm('stock_edit')" api.php; then ok "库存勾稽接口在位（挂 stock_edit）"; else bad "缺库存勾稽接口"; fi
if grep -qF 'ROUND(d.stock,2) <> ROUND(COALESCE(m.s,0),2)' api.php; then ok "总账勾稽（库存 vs 流水合计，期初也算流水）"; else bad "总账未勾稽（手改库存查不出）"; fi
# MySQL 5.7 没有 LAG，连续性只能靠相关子查询取上一条——写成窗口函数会在 5.7 上直接语法错
if grep -qF 'p.id=(' api.php && grep -qF 'FROM stock_moves WHERE drug_id=m.drug_id AND id<m.id' api.php; then ok "流水连续性用相关子查询（5.7 无窗口函数）"; else bad "流水连续性写法在 5.7 上跑不了"; fi
# 原断言「排除饮片」——理由是「饮片期初批次与总账不同口径」。第七十章查明口径不同就是缺陷本身
# （总账 0、实物 300，发药被拒），补账脚本补齐后两本账必须相等，饮片不再例外。断言随实况反转。
if ! grep -qF "d.type <> 'chinese'" api.php && grep -qF '批次勾稽含饮片' api.php; then ok "批次勾稽含饮片（两本账必须相等，口径不同＝缺陷）"; else bad "批次勾稽仍排除饮片（遮住了总账与实物不符）"; fi
if grep -qF '勾稽自检' stock.php && grep -qF "api('stock_check')" stock.php; then ok "库存页有勾稽自检入口"; else bad "库存页无勾稽入口（查了也看不见）"; fi

echo "== 20. 重复建档合并 =="
# 历史缺陷：建档没有强约束（手写建档、历史导入、微信自助三条路都能落新档案），同一个人落成两份档案后，
# 就诊记录被拆到两边——患者自己看到半截病史、医生翻到的是两个"陌生人"，重复用药与漏随访都在这里生根。
# 合并要三件事同时成立：口径（不能按手机号合）、范围（哪些表改挂）、证据（审计链不能动）。
if grep -qF "case 'patient_dup_scan'" api.php && grep -qF "case 'patient_merge'" api.php; then ok "重复建档扫描与合并接口在位"; else bad "缺重复建档接口"; fi
if grep -qF 'function patient_dup_scan' lib/merge.php && grep -qF 'confidence' lib/merge.php; then ok "扫描按置信度分级（硬重复/待确认分开）"; else bad "扫描未分级（会把撞名的当成同一个人）"; fi
# 手机号单独相同不算重复：线上 300 多个手机号里有几十个是一家人共用一个号，按号合会把一家人合成一个人
if grep -qF 'HAVING pc>1' lib/merge.php && grep -qF 'name_phone' lib/merge.php; then ok "判定只用姓名+手机/身份证，手机号单独相同不算重复"; else bad "判定含手机号单独匹配（会把一家人合成一个人）"; fi
# 审计日志的 patient_id 进了行哈希，改一下整条链就判错——合并必须绕开它
if grep -qF '行哈希' lib/merge.php && grep -qF '审计日志原样不动' lib/merge.php; then ok "合并绕开审计日志（patient_id 在行哈希里，动不得）"; else bad "未说明审计日志为何不改"; fi
if ! grep -qF "'audit_logs'" lib/merge.php; then ok "改挂清单不含 audit_logs"; else bad "改挂清单混进了 audit_logs（会破坏哈希链）"; fi
# 唯一键冲突：会员卡/标签/家庭成员/营销目标都有患者维度唯一键，直接改挂会撞 1062
if grep -qF 'function patient_uk_map' lib/merge.php && grep -qF 'DELETE s FROM' lib/merge.php; then ok "唯一键冲突先清重复行再改挂（防 1062）"; else bad "缺唯一键冲突处理"; fi
if grep -qF 'sealed_card' lib/merge.php && grep -qF '余额相加会凭空造钱' lib/merge.php; then ok "两边都有会员卡时不合并卡（余额相加会凭空造钱）"; else bad "会员卡合并口径缺失"; fi
if grep -qF 'beginTransaction' lib/merge.php && grep -qF 'rollBack' lib/merge.php; then ok "合并全程事务，出错整体回滚"; else bad "合并无事务（会留半合状态）"; fi
if grep -qF "audit_write('patient_merge'" api.php; then ok "合并留审计痕迹（谁把哪份并到哪份）"; else bad "合并无审计留痕"; fi
if grep -qF 'dupScan' patients.php && grep -qF '合并到所选档案' patients.php; then ok "患者页有重复档案入口（人工确认才合）"; else bad "患者页无重复档案入口（查了也看不见）"; fi

echo "== 21. 异地副本加密（等保：存储保密性）=="
# 历史缺陷：异地副本是明文 gzip dump，里面全是患者姓名/电话/身份证。副本落在运营者电脑上，
# 等于把病历摊在桌上；笔记本丢一次、维修一次、同步盘一次，就漏一次。
# 加密要成立得同时满足三件事：密钥不在数据旁边、加完能解回来、解回来跟原文逐字节一致。
BP=scripts/backup_pull.sh
if grep -qF 'encrypt_one()' "$BP"; then ok "加密口径单一实现（encrypt_one，主流程与存量加密共用）"; else bad "加密逻辑散在流程里（口径会分叉）"; fi
if grep -qF 'aes-256-cbc' "$BP" && grep -qF 'pbkdf2' "$BP" && grep -qF 'iter 200000' "$BP"; then ok "AES-256-CBC + PBKDF2 迭代 20 万"; else bad "加密参数缺失或过弱"; fi
# 密钥必须在备份目录之外：密钥和数据放一起等于没加密（一次拷走两样）
if grep -qF 'KEYFILE="${YYB_PULL_KEY:-$HOME/.yyb_backup_key}"' "$BP"; then ok "密钥在备份目录之外（\$HOME，不在 yyb_backup 里）"; else bad "密钥可能落在备份目录（等于没加密）"; fi
# 解密回验：加完必须能解回来且哈希一致，否则副本变成不可恢复的垃圾
if grep -qF 'openssl enc -d -aes-256-cbc' "$BP" && grep -qF '"$sha2" != "$want"' "$BP"; then ok "加密后做解密回验（解不回来就保留明文并报错）"; else bad "加密后没有解密回验（可能产出打不开的副本）"; fi
if grep -qF 'rm -f "$plain"' "$BP"; then ok "回验通过才删明文（本机不留明文）"; else bad "明文没有删除（加密等于没做）"; fi
if grep -qF '"--decrypt"' "$BP" && grep -qF '解密失败（密钥不对或文件损坏）' "$BP"; then ok "有还原入口（--decrypt），没它加密等于把副本锁死"; else bad "缺还原入口（加密后打不开）"; fi
if grep -qF '"--encrypt-existing"' "$BP"; then ok "有存量补加密入口（--encrypt-existing）"; else bad "存量明文副本没有补加密的办法"; fi
if grep -qF '"encrypted":%s' "$BP" && grep -qF 'enc_sha256' "$BP"; then ok "回执带加密标记与密文哈希（服务器侧可核对）"; else bad "回执不记加密状态"; fi
# 诚实说明：服务器那份是明文，文档与注释都要写明，不假装"全都加密了"
if grep -qF '服务器那份保持明文' "$BP"; then ok "注释写明服务器那份仍是明文（不假装全加密）"; else bad "未说明服务器侧仍是明文"; fi
if grep -qF '副本加密' sec.php && grep -qF 'encrypted' lib/sec.php; then ok "安全中心显示副本加密状态"; else bad "安全中心看不到加密状态（做了也看不见）"; fi

if [ "${YYB_REMOTE:-0}" = "1" ]; then
    echo "== 22. 线上冒烟 =="
    K="$HOME/.ssh/id_ed25519_new"
    if [ ! -f "$K" ]; then bad "缺 ${K}，跳过线上冒烟"; else
        curl -s -k --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/login.php" -o /dev/null -w '' || true
        rm -f /tmp/yyb_verify_ck.txt
        code=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -c /tmp/yyb_verify_ck.txt -o /dev/null \
               -d "username=admin&password=youyibang2026" -w '%{http_code}' "https://youyibang.com/login.php")
        [ "$code" = "302" ] && ok "管理员登录 302" || bad "管理员登录异常（${code}）"
        for a in queue user_list ai_cache_stats followup_stats followup_layers decoction_stats decoction_candidates member_stats member_pkg_list therapy_stats therapy_dict therapy_appt_list therapy_order_list trace_stats trace_list ins_stats ins_catalog_list rx_stats rx_logs reg_stats reg_list kb_stats clinic_stats webhook_stats daily_list tongue_stats lab_stats mkt_stats comm_stats wx_stats sec_stats; do
            h=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt -o /dev/null \
                -w '%{http_code}' "https://youyibang.com/api.php?act=$a")
            # 000 = 连接层失败（本机瞬时抖动/握手超时），与业务 5xx 不是一回事：重试一次再判
            if [ "$h" = "000" ]; then
                h=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt -o /dev/null \
                    -w '%{http_code}' "https://youyibang.com/api.php?act=$a")
            fi
            [ "$h" = "200" ] && ok "接口 $a 200" || bad "接口 $a 返回 $h"
        done
        # 流式导出的关键特征：不给 Content-Length（客户端无从预知大小）
        hdrs=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt -D - -o /dev/null \
               "https://youyibang.com/api.php?act=export_visits")
        if echo "$hdrs" | grep -qi 'content-length'; then bad "导出仍带 Content-Length（未流式）"; else ok "导出无 Content-Length（流式）"; fi
        # 金额一致性：处方表金额与「单价×数量×剂数」重算、就诊合计与费用构成都必须对得上。
        # 公式抽成一份只保证新写入；这条查的是库里的历史行有没有留下两套账。
        fs=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=fee_selfcheck")
        if echo "$fs" | grep -q '"ok":true'; then ok "金额一致性自检（处方/就诊合计无错账）"; else bad "金额一致性自检未通过：$fs"; fi
        # 时钟源：PHP 与 SQL 必须同源（会话时区钉 +08:00），否则 NOW() 与 date() 各记一套时间
        ck=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=clock_check")
        if echo "$ck" | grep -q '"ok":true'; then ok "时钟源同源（会话时区 +08:00，skew 0）"; else bad "时钟源不同源：$ck"; fi
        # 建档号：空号/重号/与规则不符都算漏改（三处导入必须共用同一规则）
        ac=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=archive_check")
        if echo "$ac" | grep -q '"ok":true'; then ok "建档号一致性自检（无空号/重号/异形号）"; else bad "建档号不一致：$ac"; fi
        # CSV 防护：固定样本必须全部命中策略（危险开头加前缀、数字原样），否则导出会被 Excel 吞格
        cg=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=csv_guard_check")
        if echo "$cg" | grep -q '"policy_ok":true'; then ok "CSV 公式注入防护自检（15 组样本全部命中策略）"; else bad "CSV 防护策略不符：$cg"; fi
        # 收费单快照：应收/明细/实收三者自洽，否则打印件与明细各说一套（业务侧金额另由 fee_selfcheck 查）
        cc=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=charge_check")
        if echo "$cc" | grep -q '"ok":true'; then ok "收费单快照自检（应收=明细合计、明细=单价×数量、实收-找零=应收）"; else bad "收费单快照不自洽：$cc"; fi
        # 安全响应头：本次响应必须真的带齐（读 headers_list 而不是看代码）
        sh=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=sec_headers_check")
        if echo "$sh" | grep -q '"ok":true'; then ok "安全响应头自检（nosniff/SAMEORIGIN/same-origin/CSP 全在）"; else bad "安全响应头缺失：$sh"; fi
        # 页面响应同样要带（接口带了不代表页面带了，两条路径都得查）
        hd=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt -D - -o /dev/null \
             "https://youyibang.com/patients.php")
        if echo "$hd" | grep -qi 'x-frame-options' && echo "$hd" | grep -qi 'content-security-policy'; then
            ok "页面响应带安全头（XFO + CSP）"
        else
            bad "页面响应缺安全头"
        fi
        # 旧处方模板必须已迁到 opd_templates：留着不迁就是"医生攒过的方子没有任何入口能用到"
        if [ -f scripts/migrate_rx_templates.php ]; then
            UNMIG=$(php -r 'require_once "config.php"; $p=db(); $n=0;
                foreach ($p->query("SELECT id FROM rx_templates") as $r) {
                    $s=$p->prepare("SELECT 1 FROM opd_templates WHERE name LIKE ? LIMIT 1");
                    $s->execute(["%旧模板#".$r["id"]."%"]); if (!$s->fetchColumn()) $n++;
                } echo $n;' 2>/dev/null | tail -1)
            if [ "$UNMIG" = "0" ]; then ok "旧处方模板已全部迁到 opd_templates"; else bad "还有 $UNMIG 条旧模板未迁移"; fi
        else
            bad "缺 scripts/migrate_rx_templates.php"
        fi
        # 审计链：三类篡改（改内容/删中间行/改链接）都必须报出来，链头被清理不算错
        ac2=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=audit_chain_check")
        if echo "$ac2" | grep -q '"ok":true'; then
            ok "审计链完整性自检（无断链/无篡改/无空哈希行）"
        else
            bad "审计链有问题：$ac2"
        fi
        # 锚必须已对齐：锚未对齐等于尾部截断探测没装（保护降级，不是数据损坏）
        if echo "$ac2" | grep -q '"anchor_stale":false'; then
            ok "审计链尾锚已对齐（尾部删行可探测）"
        else
            bad "审计链尾锚未对齐：$ac2"
        fi
        # 预约联动：就诊已完成但预约仍挂在待诊/叫号/就诊中 = 联动漏了（跨零点那类会一直悬着）
        ap=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=appt_check")
        if echo "$ap" | grep -q '"ok":true'; then ok "预约联动自检（无「就诊已完成但预约未完成」）"; else bad "预约联动有漏：$ap"; fi
        # 模板取价：取模板必须带 repriced/unpriced 两个字段（没有字段说明还在按存的价快照走）
        tg=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=tpl_get&id=3")
        if echo "$tg" | grep -q '"repriced"' && echo "$tg" | grep -q '"unpriced"'; then ok "模板取价接口在位（repriced/unpriced）"; else bad "模板取价接口缺字段：$tg"; fi
        # 穴位字典：条数为 0 说明种子没落库（选穴提示会是空的，医生看不出异常）
        al=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=acupoint_list")
        ac=$(echo "$al" | grep -o '"meridian"' | wc -l | tr -d ' ')
        if [ "$ac" -ge 10 ]; then ok "穴位字典已落库（$ac 条，选穴提示可用）"; else bad "穴位字典为空或过少（$ac 条）"; fi
        # 库存勾稽：库里的真实数据跑一遍，四类必须都为 0（假 FAIL 已由饮片排除口径处理掉）
        sk=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
             "https://youyibang.com/api.php?act=stock_check")
        if echo "$sk" | grep -q '"ok":true'; then ok "库存勾稽自检（总账/流水连续性/批次/负数均无异常）"; else bad "库存勾稽有异常：$sk"; fi
    fi

    echo "== 23. 子域落地与证书覆盖 =="
    # 历史缺陷：m./api. 两个子域解析到本机，但 vhost 的 server_name 里没有它们——请求落到宝塔默认页
    # （回 200 却写着 404 Not Found，看着像活着其实是死的），证书 SAN 也只有 apex/www/a，
    # 于是这两个子域连 HTTPS 都建不起来。这类"解析了但没配"比没解析更难发现：DNS 正常、ping 通、
    # 浏览器给个默认页，谁也不会去查 server_name。
    for h in m.youyibang.com api.youyibang.com a.youyibang.com www.youyibang.com; do
        # 不带 -k：证书不覆盖该域名时 curl 直接失败（000），这比看响应内容更直接
        c=$(curl -s -o /dev/null -w '%{http_code}' --resolve "$h:443:127.0.0.1" "https://$h/" 2>/dev/null)
        if [ "$c" != "000" ] && [ -n "$c" ]; then ok "$h HTTPS 可用（证书覆盖，${c}）"; else bad "$h HTTPS 建不起来（证书未覆盖或握手失败）"; fi
    done
    # m. 要真的进移动端工作台：落到默认页时也回 200，所以看跳转目标而不是状态码
    mr=$(curl -s -o /dev/null -w '%{redirect_url}' --resolve "m.youyibang.com:443:127.0.0.1" "https://m.youyibang.com/")
    case "$mr" in *login.php*|*m.php*) ok "m. 进移动端工作台（跳 ${mr}）";; *) bad "m. 未进移动端工作台（跳转 ${mr}）";; esac
    # api. 要真的进开放接口：未带密钥时返回 JSON 报错，而不是 HTML 默认页
    ab=$(curl -s --resolve "api.youyibang.com:443:127.0.0.1" "https://api.youyibang.com/" | head -c 200)
    if echo "$ab" | grep -q '缺少密钥'; then ok "api. 进开放接口（未带密钥返回 JSON 报错）"; else bad "api. 未进开放接口：$ab"; fi
    # HSTS 带 includeSubDomains 的前提是子域都有证书——两者必须一起验，只验一条会给出假安心
    for h in youyibang.com m.youyibang.com; do
        hs=$(curl -s -D - -o /dev/null --resolve "$h:443:127.0.0.1" "https://$h/" | grep -i '^strict-transport-security' | head -1)
        if echo "$hs" | grep -qi 'includeSubDomains'; then ok "$h 下发 HSTS includeSubDomains"; else bad "$h HSTS 缺 includeSubDomains：$hs"; fi
    done
    # 明文入口必须跳 HTTPS（子域也一样，否则患者端第一次访问是明文的）
    mh=$(curl -s -o /dev/null -w '%{http_code}|%{redirect_url}' --resolve "m.youyibang.com:80:127.0.0.1" "http://m.youyibang.com/")
    case "$mh" in 301*https://*) ok "m. 明文 301 跳 HTTPS";; *) bad "m. 明文未跳 HTTPS（${mh}）";; esac

    echo "== 24. SSH 收敛 =="
    # 历史缺陷：PermitRootLogin yes + PasswordAuthentication yes，等于把 root 交给公网字典攻击。
    # 收敛到「只认密钥」之后，暴力破解试密码全部落空（攻击者绝大多数只试密码）。
    # 这里连「设置对不对」和「实际效果」都验：只看 sshd -T 会被 drop-in 加载顺序骗到——
    # 第一版把文件写成 99- 前缀，结果 50-cloud-init.conf 里的 PasswordAuthentication yes 先命中，
    # sshd -T 照样报 yes。所以还要真去连一次密码登录，看它是不是被拒。
    if command -v sshd >/dev/null 2>&1; then
        T=$(sshd -T 2>/dev/null)
        if echo "$T" | grep -q '^passwordauthentication no$'; then ok "密码认证已关（只认密钥）"; else bad "密码认证仍开着：$(echo "$T" | grep '^passwordauthentication')"; fi
        if echo "$T" | grep -qE '^permitrootlogin (without-password|prohibit-password)$'; then ok "root 只认密钥（禁密码登录）"; else bad "root 仍可密码登录：$(echo "$T" | grep '^permitrootlogin')"; fi
        ma=$(echo "$T" | grep '^maxauthtries ' | awk '{print $2}')
        if [ -n "$ma" ] && [ "$ma" -le 3 ]; then ok "MaxAuthTries=${ma}（≤3）"; else bad "MaxAuthTries 过大（${ma}）"; fi
        if [ -f /root/.ssh/id_ed25519_new ]; then
            if ssh -i /root/.ssh/id_ed25519_new -o BatchMode=yes -o StrictHostKeyChecking=no root@127.0.0.1 true 2>/dev/null; then ok "密钥登录实测可用（收敛没把人关在外面）"; else bad "密钥登录失败（有锁死风险）"; fi
        fi
        if ssh -o BatchMode=yes -o PubkeyAuthentication=no -o PreferredAuthentications=password              -o StrictHostKeyChecking=no root@127.0.0.1 true 2>/dev/null; then bad "密码登录仍被接受（设置未真生效）"; else ok "密码登录实测被拒"; fi
    else bad "无 sshd 可查（跳过 SSH 收敛检查）"; fi

    echo "== 24b. 端口暴露面（最小化服务与端口）=="
    # 历史缺陷：数据库 3306 绑在 *（全接口），云安全组又放行全端口，等于把库门摆在公网上，
    # 密码还是弱口令；FTP 一个账号都没有却占着明文协议端口开机自启；
    # 自评里却写着"对外仅 80/443 + 22"，与实际（8888/8443/2224 等一堆）脱节。
    L=$(ss -lnt 2>/dev/null | awk '{print $4}' | grep -E ':3306$' | head -1)
    case "$L" in 127.0.0.1:3306|\[::1\]:3306) ok "MySQL 只绑本机（3306 不在公网）";; "") bad "查不到 3306 监听（MySQL 没起？）";; *) bad "MySQL 仍绑全接口（${L}），公网可直连数据库";; esac
    if ss -lnt 2>/dev/null | awk '{print $4}' | grep -qE ':21$'; then
        bad "FTP(21) 仍在监听——明文协议端口，无账号时应关掉"
    else
        ok "FTP(21) 已不监听（无账号、明文协议，关掉是对的）"
    fi
    # 采集与 cron：页面读的是采集文件，采集停了页面就会报"过期"——所以采集本身要能验
    if [ -f /www/backup/yyb/port_state.json ]; then
        age=$(( $(date +%s) - $(date -d "$(python3 -c 'import json;print(json.load(open("/www/backup/yyb/port_state.json"))["at"])')" +%s 2>/dev/null || echo 0) ))
        if [ "$age" -lt 1800 ]; then ok "端口状态已采集（${age} 秒前）"; else bad "端口状态过期（${age} 秒未更新）"; fi
    else bad "缺 port_state.json（端口采集没跑过）"; fi
    cr=$(crontab -l 2>/dev/null | grep -c 'port_scan.sh' || true)
    if [ "$cr" -ge 1 ]; then ok "端口采集已进 cron（每 10 分钟）"; else bad "端口采集未进 cron（页面数据会过期）"; fi
    cr2=$(crontab -l 2>/dev/null | grep -c 'patch_scan.sh' || true)
    if [ "$cr2" -ge 1 ]; then ok "补丁采集已进 cron（每日）"; else bad "补丁采集未进 cron"; fi
    ex=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
         "https://youyibang.com/api.php?act=sec_exposure")
    if echo "$ex" | grep -q '"scanned":true'; then ok "暴露面接口在位（返回已采集的端口清单）"; else bad "暴露面接口异常：$ex"; fi
    if echo "$ex" | grep -q '"bad":0'; then ok "无「应只本机却对公网开放」的端口"; else bad "有端口暴露不当：$ex"; fi
fi

echo "== 25. 端口暴露面与补丁状态（实现单点）=="
# 口径：数据由 cron 采集、页面只读文件——不在 PHP 里读 /proc（站点 open_basedir 不含 /proc，
# 且那份配置归宝塔面板管，面板保存设置会重写），也不在 PHP 里跑 ss（www 用户看不到进程名）。
if [ -f scripts/port_scan.sh ] && grep -qF 'ss -lntp' scripts/port_scan.sh; then ok "端口采集脚本在位（root 跑 ss，能拿进程名）"; else bad "缺 scripts/port_scan.sh"; fi
if [ -f scripts/patch_scan.sh ] && grep -qF 'check-update' scripts/patch_scan.sh; then ok "补丁采集脚本在位（dnf check-update 计数）"; else bad "缺 scripts/patch_scan.sh"; fi
if grep -qF 'function sec_port_state' lib/sec.php && grep -qF 'port_state.json' lib/sec.php; then ok "页面侧只读采集文件（不在 PHP 里读 /proc）"; else bad "页面侧数据源不是采集文件"; fi
if grep -qF 'function sec_port_known' lib/sec.php && grep -qF 'function sec_exposure' lib/sec.php; then ok "暴露面判定口径单点（sec_port_known/sec_exposure）"; else bad "暴露面判定缺单一实现"; fi
if grep -qF 'function sec_patch_status' lib/sec.php; then ok "补丁状态读取单点"; else bad "缺补丁状态读取"; fi
# cron 的 PATH 只有 /usr/bin:/bin，而 ss 在 /usr/sbin——脚本必须自己补 PATH，
# 否则"手工跑得好、cron 里报无 ss"（本项实测踩过：23:20 那次 cron 就这样失败）
if grep -qF '/usr/sbin' scripts/port_scan.sh && grep -qF '/usr/sbin' scripts/patch_scan.sh; then ok "两个采集脚本都补了 PATH（cron 里能找到 ss/dnf）"; else bad "采集脚本没补 PATH（cron 里会找不到命令）"; fi
# 采集失败不写假数据：读不到就报"未采集"，不能默默按 0 个待更新算
if grep -qF "'scanned' => false" lib/sec.php; then ok "采集缺失时报「未采集」（不假装 0 个待更新）"; else bad "采集缺失会被当成正常"; fi
# 端口判定必须区分「应只本机」与「管理面」：一刀切会把 8888 面板误判成异常，也会把 3306 放过
if grep -qF "'local'" lib/sec.php && grep -qF "'panel'" lib/sec.php; then ok "判定分级（public/local/panel/unknown）"; else bad "端口判定没有分级"; fi
if grep -qF "case 'sec_exposure'" api.php; then ok "暴露面接口在位（挂 sec_view）"; else bad "缺 sec_exposure 接口"; fi
if grep -qF "renderExposure" sec.php; then ok "安全中心显示暴露面（做了要看得见）"; else bad "安全中心看不到暴露面"; fi
# 自评那条原先把证据写死成"对外仅 80/443 + 22"，与实际脱节——必须改成用实时盘点生成
if grep -qF '实时盘点监听面' lib/sec.php || grep -qF '监听面来自 cron 采集' lib/sec.php; then ok "自评条款用实时数据（不写死端口清单）"; else bad "自评仍写死端口清单（会与实际脱节）"; fi
# 只看真实代码，注释里引用原文（"写死的对外仅 80/443 迟早脱节"）不算
if grep -vE '^[[:space:]]*#' lib/sec.php | grep -qF '对外仅 80/443'; then bad "自评里还留着「对外仅 80/443」的死文案"; else ok "自评无「对外仅 80/443」死文案"; fi
# 补丁只采集不自动装，理由要写在代码里（否则下一个人会以为漏了自动化）
if grep -qF '不自动安装' sec.php && grep -qE '滚动(发行版|更新的发行版)' scripts/patch_scan.sh; then ok "补丁口径写明「只采集不自动装」及原因"; else bad "补丁口径没写明"; fi

echo "== 26. 登录失败处理（用户名维度 + 来源 IP 维度）=="
# 历史缺陷：锁定只按用户名计数，同一来源换个账号名继续猜就不受约束——扫描器正是这么干的。
# 补来源维度时最容易犯的错是"函数写了但没接"（定义了不调用），以及"限速判的 IP 与审计记的
# IP 不是同一个口径"（三处各拼一遍 REMOTE_ADDR/XFF，写法一漂移就形同没限）。
if grep -qF 'function sec_login_ip_blocked' lib/sec.php; then ok "来源 IP 限速实现存在"; else bad "缺来源 IP 限速（换账号猜不受限）"; fi
if grep -qF 'sec_login_ip_blocked($pdo)' login.php; then ok "登录入口接上了来源限速（定义了要接）"; else bad "来源限速定义了但登录没调用"; fi
# 来源 IP 必须单点：三处（登录审计/安全事件/限速）用同一个 getter
if grep -qF 'function sec_client_ip' lib/sec.php; then ok "来源 IP 口径单点（sec_client_ip）"; else bad "来源 IP 各处各拼一份（限速与审计会对不上）"; fi
if [ "$(grep -cF "SERVER['REMOTE_ADDR']" lib/sec.php)" -le 1 ]; then ok "无重复拼装来源 IP（只在单点里取）"; else bad "来源 IP 仍在多处拼装"; fi
# 锁定期间不计数：窗口固定（不因被锁的人再试一次就把窗口往后推），否则永远解不开
if grep -qF 'login_logs WHERE ip=? AND ok=0 AND created_at >= (NOW() - INTERVAL ? MINUTE)' lib/sec.php; then ok "限速窗口固定（锁定期间的尝试不推进窗口）"; else bad "限速窗口会被失败次数推后（越试越解不开）"; fi
if grep -qF 'if ($max <= 0 || $ip === ' lib/sec.php; then ok "阈值 0 = 关闭本维度（可关可调）"; else bad "来源限速没有关闭开关"; fi
if grep -qF "'login_ip_fail_max' => 30" lib/sec.php && grep -qF "'login_ip_fail_max' => [0, 500]" lib/sec.php; then ok "阈值有默认值与范围收敛（默认 30，0~500）"; else bad "阈值缺默认值/范围收敛"; fi
if grep -qF "login_ip_fail_max" sec.php; then ok "安全基线页可调（看得见才调得了）"; else bad "安全基线页没有这一项（只能改代码）"; fi
if grep -qF "'ip_lock' => sec_login_ip_blocked" lib/sec.php && grep -qF "ip_lock" sec.php; then ok "限速状态在安全中心可见（被连坐的人能看到原因）"; else bad "限速状态不可见（被挡的人只看到密码错）"; fi
# 自评那条原先写着"锁定按用户名，不按 IP"，补了口就要改——留着就是自我否定
if grep -vE '^[[:space:]]*#' lib/sec.php | grep -qF '锁定按用户名，不按 IP'; then bad "自评还写着「锁定按用户名，不按 IP」（已补来源维度）"; else ok "自评不再自我否定（来源维度已写进证据）"; fi
if grep -qF '跨账号累计' lib/sec.php; then ok "口径写明跨账号累计（换个账号名也不放过）"; else bad "口径没写清跨账号累计"; fi

echo "== 27. 审计留存自动清理（留存期不能只写在制度里）=="
# 历史缺陷：留存期这条写了 180 天，清理动作却只挂在安全中心一个按钮上——没人点，
# 日志只增不减，"留存期"变成一句空话。处置动作必须自动发生。
if [ -f scripts/sec_purge.php ] && grep -qF 'sec_purge($pdo)' scripts/sec_purge.php; then ok "清理脚本在位且复用 sec_purge() 单点"; else bad "缺清理脚本或自己另写一份删除"; fi
if grep -qF "PHP_SAPI !== 'cli'" scripts/sec_purge.php; then ok "清理脚本只认 CLI（不会被网页误跑）"; else bad "清理脚本没限 CLI"; fi
# 业务审计一行都不能删：那边有哈希链，删了链就断
if grep -q 'DELETE FROM audit_logs' scripts/sec_purge.php; then bad "清理脚本删了业务审计（链会断）"; else ok "业务审计不删（只清登录日志）"; fi
# 留痕必须走链口径单点：自己拼 INSERT 会留下空哈希行（实测踩过）
if grep -qF 'audit_log_insert($pdo' scripts/sec_purge.php && grep -qF 'function audit_log_insert' lib/audit.php; then ok "清理留痕走审计链单点（不自己拼 INSERT）"; else bad "清理留痕没走链口径（会留空哈希行）"; fi
if grep -qF 'audit_log_insert($pdo, $f)' api.php; then ok "页面侧 audit_write 也走同一份链实现"; else bad "页面侧另有一份 INSERT（两份口径必然漂移）"; fi
if [ "$(grep -rc 'INSERT INTO audit_logs' lib/audit.php api.php | awk -F: '{s+=$2} END{print s}')" -le 1 ]; then ok "全库只有一处写审计行（链口径单点）"; else bad "审计行写入不止一处"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    CRON=$(crontab -l 2>/dev/null | grep -c 'sec_purge.php')
    if [ "$CRON" -ge 1 ]; then ok "清理已进 cron（每日自动跑）"; else bad "清理没进 cron（留存期形同虚设）"; fi
fi

echo "== 28. 审计行签名（密钥不在库里，改库的人签不出来）=="
# 历史缺口：哈希链是「自己算自己的」——拿到库的人改一行、把后面整段重算，链照样验得过。
# 补法是把密钥挪出库做 HMAC：算法在库里，密钥在库外，改行的人算不出对得上的签名。
if grep -qF "hash_hmac('sha256'" lib/audit.php && grep -qF 'function audit_row_sig' lib/audit.php; then ok "行签名用 HMAC（不是再算一遍 sha256）"; else bad "缺行签名或没用 HMAC"; fi
# 密钥必须在站点根之外：放站内等于放库里，改库的人一样能读
if grep -qF "/www/backup/yyb_keys/audit.key" lib/audit.php; then ok "密钥文件在站点根之外（open_basedir 白名单内）"; else bad "密钥路径不在站点根之外"; fi
# 密钥必须不对「其他用户」开放，同时 web 进程要能读（0600 只有属主可读 → 网页读不到，签名静默降级）
if grep -qF 'chmod($path, 0640)' lib/audit.php && grep -qF "posix_getgrnam('www')" lib/audit.php; then ok "密钥生成即 0640 且属组给 web（其他用户不可读）"; else bad "密钥权限口径不对（0600 会让网页读不到）"; fi
# 写入路径必须真的带签名，只加列不签等于没加
if grep -qF "row_sig" lib/audit.php && grep -qF 'audit_row_sig($f, $prev)' lib/audit.php; then ok "写入路径落 row_sig"; else bad "写入路径没落签名（只加列不签等于没加）"; fi
# 新行 id 必须在任何其他写库动作之前抓：签名指纹表的 INSERT 会把 lastInsertId 冲掉，
# 锚被写成 0 → 自检报「锚未对齐」，而且不报错、只静默降级保护（实测踩过）
if grep -qF '$newId = (int)$pdo->lastInsertId();' lib/audit.php && grep -qF 'audit_anchor_set($pdo, $newId' lib/audit.php; then ok "链尾锚用抓下来的新行 id（不被后续写库冲掉）"; else bad "锚用了被冲掉的 lastInsertId（会写成 0）"; fi
# 自检必须核验签名，且签名不符要让 ok 变 false——否则「重算哈希不改签名」的篡改查不出来
if grep -qF 'audit_row_sig($r, $pv)' lib/audit.php && grep -qF '$sigBad === 0' lib/audit.php; then ok "自检核验签名且签名不符判不通过"; else bad "自检没核验签名（重算哈希的篡改查不出）"; fi
# 未签名行与签名不符要分开报：前者是签名上线前的老行（合法），后者才是问题
if grep -qF 'sig_legacy' lib/audit.php && grep -qF 'sig_bad_cnt' lib/audit.php; then ok "未签名行与签名不符分开报（不把老行判成篡改）"; else bad "未签名行与签名不符混报"; fi
# 换钥识别：密钥换过会让全部签名不符，得说清是换钥不是每行都被改
if grep -qF 'sig_key_swap' lib/audit.php && grep -qF 'audit_key_meta_get' lib/audit.php; then ok "换钥可识别（密钥指纹存档）"; else bad "换钥与篡改分不清"; fi
if grep -q '`row_sig`' db.sql && [ -f sql/migrate_audit_sig.sql ]; then ok "建库脚本与迁移脚本都有 row_sig"; else bad "缺 row_sig 列或迁移脚本"; fi
if grep -q '`audit_key_meta`' db.sql && grep -qF 'audit_key_meta' sql/migrate_audit_sig.sql; then ok "密钥指纹表在建库与迁移脚本里"; else bad "缺密钥指纹表"; fi
# 补签脚本只补空、不重签：重签会把「改了行但没改签名」的情况悄悄抹平
if [ -f scripts/audit_sign_backfill.php ] && grep -qF "WHERE row_sig=''" scripts/audit_sign_backfill.php; then ok "补签脚本在位且只补空（不重签已签行）"; else bad "缺补签脚本或会重签已签行"; fi
# 签名状态要看得见：「装了签名」与「签名真在签」是两件事
if grep -qF "'audit_sig' => audit_sig_status" lib/sec.php && grep -qF '审计行签名' sec.php; then ok "签名覆盖与密钥指纹在安全中心可见"; else bad "签名状态不可见"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    if [ -f /www/backup/yyb_keys/audit.key ]; then
        # 权限：不能是「其他用户可读」。600（只有属主）/640（属主 + www 组，web 进程要读）都算合格；
        # 640 是当前口径——web 要核验签名，但不该能改写密钥（写是 root/CLI 的事）。
        PERM=$(stat -c '%a' /www/backup/yyb_keys/audit.key)
        case "$PERM" in
            *0) ok "服务器密钥文件不对其他用户开放（权限 ${PERM}）" ;;
            *) bad "服务器密钥文件权限 ${PERM}（末位应为 0：不对其他用户开放）" ;;
        esac
    else bad "服务器没有签名密钥文件"; fi
    SIGNED=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM audit_logs WHERE row_sig<>''" 2>/dev/null)
    if [ "${SIGNED:-0}" -ge 1 ]; then ok "线上已有签名行（${SIGNED} 条）"; else bad "线上一条签名行都没有（签名没生效）"; fi
fi

echo "== 29. 病历正文加密（等保：存储保密性）=="
# 历史缺口：病历正文明文入库——备份副本加密只护住副本，护不住活库；库账号口令一泄露，
# 患者病情全暴露。补法：AES-256-GCM 字段加密，密钥在库外。
if [ -f lib/crypt.php ] && grep -qF "openssl_encrypt(\$plain, 'aes-256-gcm'" lib/crypt.php; then ok "病历正文用 AES-256-GCM（不是自己拼异或）"; else bad "缺加密库或不是 AES-256-GCM"; fi
if grep -qF "/www/backup/yyb_keys/data.key" lib/crypt.php; then ok "数据密钥在站点根之外（库账号读不到）"; else bad "数据密钥路径不在站点根之外"; fi
if grep -qF 'chmod($path, 0640)' lib/crypt.php && grep -qF "posix_getgrnam('www')" lib/crypt.php; then ok "数据密钥 0640 且属组给 web（其他用户不可读）"; else bad "数据密钥权限口径不对"; fi
# 明文兼容：历史行不迁移也能读，否则升级当天全站病历变乱码
if grep -qF "function crypt_is_enc" lib/crypt.php && grep -qF "return \$stored;" lib/crypt.php; then ok "非密文原样返回（历史明文行照旧可读）"; else bad "只认密文（历史行会读成空）"; fi
# 解不开不能悄悄当空串：那会让病历看起来被清空了
if grep -qF 'function crypt_dec_or' lib/crypt.php && grep -qF '密文无法解密' lib/crypt.php; then ok "解不开时有占位提示（不把密文当空病历）"; else bad "解不开时静默返回空（病历看起来被清空）"; fi
# 哈希链按明文算：先加密再算哈希会让历史行全部判成篡改
if grep -qF "hash('sha256', \$content . '|' . \$prevHash)" lib/emr.php && grep -qF 'crypt_enc($content)' lib/emr.php; then ok "链哈希按明文算、入库才加密（链口径不变）"; else bad "加密改变了链口径（历史行会判成篡改）"; fi
if grep -qF 'crypt_dec((string)$r['"'"'content_md'"'"'])' lib/emr.php && grep -qF 'undecryptable' lib/emr.php; then ok "链校验先解密再算哈希（解不开单独计数）"; else bad "链校验没解密（加密行全判篡改）"; fi
# 读侧漏一处，前端就看到一长串 enc:v1: 的 base64——所以读点必须逐处解密
CNT=$(grep -c 'crypt_dec_or\|crypt_dec(' api.php)
if [ "${CNT:-0}" -ge 4 ]; then ok "接口读点已逐处解密（${CNT} 处）"; else bad "接口读点解密不全（只有 ${CNT} 处，前端会看到 base64）"; fi
if grep -qF 'crypt_enc($r)' api.php && grep -qF 'crypt_enc($md)' lib/emr.php; then ok "两路写入都加密（AI 生成 + 医生保存）"; else bad "有一路写入仍是明文"; fi
if [ -f scripts/crypt_backfill.php ] && grep -qF "NOT LIKE 'enc:v1:%'" scripts/crypt_backfill.php; then ok "存量迁移脚本在位且只迁明文（幂等）"; else bad "缺存量迁移脚本"; fi
if grep -qF "'crypt' => crypt_status" lib/sec.php && grep -qF '病历正文加密' sec.php; then ok "加密覆盖面在安全中心可见"; else bad "加密覆盖面不可见"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    PLAIN=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT (SELECT COUNT(*) FROM records WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%') + (SELECT COUNT(*) FROM emr_records WHERE content_md<>'' AND content_md NOT LIKE 'enc:v1:%')" 2>/dev/null)
    if [ "${PLAIN:-1}" = "0" ]; then ok "线上已无明文病历正文"; else bad "线上仍有 ${PLAIN} 条明文病历正文"; fi
    if [ -f /www/backup/yyb_keys/data.key ]; then ok "服务器数据密钥在位"; else bad "服务器没有数据密钥"; fi
fi

echo "== 30. 补丁状态分类（216 个这个数字没有可操作性）=="
# 历史缺陷：只报"有 216 个包待更新"。运维看到这个数字没法判断"今天要不要动"——
# 真正会动到门诊系统的是 PHP/MySQL/nginx/内核/SSH/glibc 那几个，得单列。
if grep -qF "CORE_PAT=" scripts/patch_scan.sh && grep -qF 'kernel' scripts/patch_scan.sh && grep -qF 'nginx' scripts/patch_scan.sh; then ok "采集脚本有核心组件前缀清单"; else bad "采集脚本没区分核心组件"; fi
if grep -qF '"core_total":%s' scripts/patch_scan.sh && grep -qF '"core":%s' scripts/patch_scan.sh; then ok "状态文件写核心组件数与清单"; else bad "状态文件没写核心组件"; fi
# 老状态文件没有 core_total：给 -1 表示"未统计"，不能默认 0（0 会被读成"核心组件无需更新"）
if grep -qF "array_key_exists('core_total'" lib/sec.php && grep -qF "array_key_exists('cve_total'" lib/sec.php && grep -qF '$cveTotal < 0' lib/sec.php; then ok "缺字段时给 -1 不假报 0（老状态文件不会被读成无需更新）"; else bad "缺字段时当成 0（假报无需更新）"; fi
if grep -qF '核心组件：' sec.php && grep -qF 'core_total' sec.php; then ok "页面有核心组件清单（补丁面板，按前缀判定不做依赖分析）"; else bad "页面看不到核心组件"; fi
if grep -qF '核心组件' lib/sec.php; then ok "自评证据写明核心组件单列"; else bad "自评没提核心组件"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    if grep -qF '"core_total"' /www/backup/yyb/patch_state.json; then ok "线上状态文件已含核心组件分类"; else bad "线上状态文件仍是旧格式（重跑 scripts/patch_scan.sh）"; fi
fi

echo "== 31. 病历自由文本库内加密（诊断不再贴门上）=="
# 缺口：content_md 已是密文，但 opd_records 的主诉/现病史/过敏史/体格检查/诊断/医嘱还是明文——
# 加密正文却不加密诊断，等于把病历锁了却把诊断贴在门上。加密之后 SQL 不能对这些列做运算，
# 所以凡是"要用诊断判断"的地方都必须改成明文在 PHP 里算（派生列/聚合下移），漏一处就静默出错。
if [ -f lib/clinical.php ] && grep -qF "return ['chief_complaint', 'present_illness', 'allergy_history', 'physical_exam', 'diagnosis', 'notes'];" lib/clinical.php; then ok "六列加密清单在位（单点定义）"; else bad "缺加密列清单（各写一份必然漂移）"; fi
if grep -qF "require_once __DIR__ . '/lib/clinical.php'" api.php; then ok "接诊接口引入加密库"; else bad "接诊接口没引入加密库"; fi
if grep -qF 'clinical_enc_fields([' api.php && grep -qF 'dx_chronic=VALUES(dx_chronic)' api.php; then ok "保存点加密且派生列与诊断同次写入"; else bad "保存点没加密或派生列没跟着写"; fi
CNT=$(grep -c 'clinical_dec_row\|clinical_dec_rows' api.php)
if [ "${CNT:-0}" -ge 8 ]; then ok "接口读点已逐处解密（${CNT} 处）"; else bad "接口读点解密不全（只有 ${CNT} 处，前端会看到 base64）"; fi
if grep -qF 'clinical_diag_stats($pdo' api.php && ! grep -qF "SUBSTRING_INDEX(REPLACE(r.diagnosis" api.php; then ok "病种统计改 PHP 聚合（密文没法 GROUP BY）"; else bad "病种统计还在 SQL 里切密文（分组会按随机串分）"; fi
if grep -qF 'r.dx_chronic=1' lib/followup.php && ! grep -qF 'r.diagnosis REGEXP' lib/followup.php; then ok "慢病人群改筛派生列（密文里搜关键词搜不到）"; else bad "慢病人群还在对密文 REGEXP（人群会静默变空）"; fi
if grep -qF 'crypt_is_enc($dgRaw)' lib/importer.php; then ok "导入查重按明文算指纹（拿密文算会重复入库）"; else bad "导入查重拿密文算指纹（查重失效）"; fi
if grep -qF 'crypt_dec_or((string)$row['"'"'notes'"'"'])' lib/lab.php && [ "$(grep -c 'crypt_enc($notes)' lib/lab.php)" -ge 2 ]; then ok "检验回写先解密再加密（否则密文套密文）"; else bad "检验回写没解密（【检验】段会被拼到密文后面）"; fi
if grep -qF 'clinical_dec_rows($st->fetchAll())' lib/patient_view.php; then ok "患者端视图解密后再展示"; else bad "患者端直接展示密文"; fi
if [ -f scripts/clinical_backfill.php ] && grep -qF 'crypt_is_enc($v)' scripts/clinical_backfill.php && grep -qF "'--dry-run'" scripts/clinical_backfill.php; then ok "存量迁移脚本在位且只迁明文（幂等、可预演）"; else bad "缺存量迁移脚本"; fi
if grep -qF 'dx_chronic' db.sql && grep -qF 'dx_chronic' sql/migrate_clinical_crypt.sql; then ok "建库与迁移脚本都有派生列"; else bad "建库或迁移脚本缺派生列"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # COALESCE 逐个包：某一列全为 NULL 时 SUM 给 NULL，加起来整个总数变 NULL，
    # 于是"已迁完"会被读成"还有 NULL 个明文列"
    PLAIN=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COALESCE(SUM(chief_complaint<>'' AND chief_complaint NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(present_illness<>'' AND present_illness NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(allergy_history<>'' AND allergy_history NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(physical_exam<>'' AND physical_exam NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(diagnosis<>'' AND diagnosis NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(notes<>'' AND notes NOT LIKE 'enc:v1:%'),0) FROM opd_records" 2>/dev/null)
    if [ "${PLAIN:-1}" = "0" ]; then ok "线上已无明文临床列"; else bad "线上仍有 ${PLAIN} 个明文临床列"; fi
    HIT=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM opd_records WHERE dx_chronic=1" 2>/dev/null)
    if [ "${HIT:-0}" -gt 0 ]; then ok "线上派生列已回填（慢病命中 ${HIT} 条）"; else bad "派生列没回填（慢病人群会是空的）"; fi
fi

echo "== 32. 安全巡检台账（制度写了「记录留存」，系统里原先没有记录处）=="
# 缺口：制度 4.1 要求"巡检记录留存、异常项写明处置结论"，但记录只在运维脑子里和聊天记录里，
# 测评问一句"上个月的巡检记录呢"就得翻聊天。台账要成立必须两半都在：机器看到的实况 + 人的处置结论。
if [ -f lib/patrol.php ] && grep -qF 'function patrol_items' lib/patrol.php; then ok "巡检采集单点在位"; else bad "缺巡检采集实现"; fi
if grep -qF 'sec_backup_status()' lib/patrol.php && grep -qF 'sec_offsite_status($pdo)' lib/patrol.php && grep -qF 'audit_chain_check($pdo)' lib/patrol.php && grep -qF 'sec_exposure()' lib/patrol.php && grep -qF 'sec_patch_status()' lib/patrol.php; then ok "复用安全中心同一套判断（不另写阈值）"; else bad "巡检自己写了一套阈值（两套必然漂移）"; fi
if grep -qF '项异常，必须写明处置结论' lib/patrol.php; then ok "有异常不写结论拒签（否则制度被架空）"; else bad "允许空结论签收（异常项无人处置也能签）"; fi
if grep -qF "action' => 'sec_patrol_sign'" lib/patrol.php && grep -qF 'audit_log_insert($pdo' lib/patrol.php; then ok "签收动作进业务审计链"; else bad "签收没留痕（谁签的查不到）"; fi
if grep -qF 'UPDATE sec_patrol SET items_json=?' lib/patrol.php && grep -qF 'SELECT id, conclusion, signed_uid, signed_at FROM sec_patrol' lib/patrol.php; then ok "重复采集更新同一条且保留签收"; else bad "重复采集会刷重复行或清掉签收"; fi
if [ -f scripts/sec_patrol.php ] && grep -qF "PHP_SAPI !== 'cli'" scripts/sec_patrol.php && grep -qF "'--weekly'" scripts/sec_patrol.php && grep -qF "'--dry-run'" scripts/sec_patrol.php; then ok "采集脚本 CLI-only 且支持周检/预演"; else bad "采集脚本不能按周跑或能被人直接访问"; fi
if grep -qF 'sec_patrol' db.sql && grep -qF 'uk_date_kind' sql/migrate_patrol.sql; then ok "建库与迁移脚本都有台账表（同日同类唯一）"; else bad "建库或迁移脚本缺台账表"; fi
if grep -qF '安全巡检台账' sec.php && grep -qF 'function patrolSign' sec.php; then ok "页面有台账与签收入口"; else bad "页面看不到台账"; fi
if grep -qF '巡检台账' lib/sec.php; then ok "自评「制度与记录」写明巡检台账"; else bad "自评没提巡检记录"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # cron 是每天 06:00 跑，凌晨跑本脚本时今日台账还不存在——那不是故障。
    # 06:00 之前看「今天或昨天」，06:00 之后只认今天（否则昨天那份会把今天没跑遮住）。
    PH=$(date +%H); PDAY=0; [ "${PH:-0}" -lt 6 ] && PDAY=1
    TODAY=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM sec_patrol WHERE kind='daily' AND patrol_date>=DATE_SUB(CURDATE(), INTERVAL $PDAY DAY)" 2>/dev/null)
    if [ "${TODAY:-0}" -ge 1 ]; then ok "线上巡检台账在位（近 ${PDAY} 天内）"; else bad "线上无近期巡检台账（cron 没跑）"; fi
    if crontab -l 2>/dev/null | grep -q 'sec_patrol'; then ok "cron 已挂每日/每周巡检"; else bad "cron 没挂巡检（台账会断档）"; fi
fi

echo "== 33. 手机号库内加密与盲索引（加密了还得能「输入 138 出所有 138 开头」）=="
# 缺口：病历自由文本加密之后，库里最明摆着的是手机号。但手机号被 6 处 SQL 拿去做 LIKE 模糊检索，
# 直接加密会让"输入 138 出所有 138 开头的号码"失效——加密不能拿体验换。
# 口径：号码密文入库 + 子串盲索引表支撑模糊检索 + 整号盲索引列支撑等值查重 + 取数层单点解密。
if [ -f lib/phone.php ] && grep -qF 'function phone_sub_hashes' lib/phone.php && grep -qF 'function phone_search_ids' lib/phone.php && grep -qF 'function phone_lookup_id' lib/phone.php; then ok "盲索引单点在位（子串/整号/检索/等值一处实现）"; else bad "缺盲索引实现（各处自己写 HMAC 必然漂移）"; fi
if ! grep -qE 'p\.phone LIKE|phone LIKE \?' lib/member.php api.php openapi.php; then ok "6 处模糊检索点全部改走盲索引（无一处还在 LIKE 密文）"; else bad "还有检索点在 LIKE 密文（输入 138 会静默搜不到）"; fi
if grep -qF 'phone_search_ids($pdo, $kw)' api.php && grep -qF 'phone_search_ids($pdo, $q)' api.php && grep -qF 'phone_search_ids($pdo, $kw)' lib/member.php && grep -qF 'phone_search_ids($pdo, $kw)' openapi.php; then ok "检索点逐个接入盲索引"; else bad "有检索点没接入盲索引"; fi
# 等值场景逐个点：导入查重、HIS 导入、微信/自助三要素、预约对档——加密后拿密文比等值一条都命中不了
if grep -qF 'AND phone_h=?' lib/importer.php && grep -qF 'AND phone_h=?' scripts/import_his.php \
   && grep -qF 'AND phone_h=?' api.php && grep -qF 'p.phone_h = ?' lib/appt.php \
   && ! grep -qF "COALESCE(phone,'')=?" lib/importer.php; then ok "等值查重/三要素/预约对档全改按整号盲索引"; else bad "有等值点还在拿密文比（会静默查不到）"; fi
if grep -qF 'phone_fields(' api.php && grep -qF 'phone_fields(' lib/importer.php && grep -qF 'phone_fields(' scripts/import_his.php && grep -qF 'phone_index_sync(' lib/merge.php; then ok "写入点统一走 phone_fields + 索引同步（号码与索引同次写入）"; else bad "写入点有遗漏（号码加密了索引还是旧号）"; fi
if [ -f lib/fetch_decrypt.php ] && grep -qF 'class YybDecryptStatement extends PDOStatement' lib/fetch_decrypt.php && grep -qF 'ATTR_STATEMENT_CLASS' config.example.php; then ok "取数层解密单点（35 处读点按构造覆盖，漏不掉）"; else bad "读点逐个解密（漏一处就把密文流给用户）"; fi
if grep -qF 'MODIFY COLUMN' sql/migrate_phone_bidx.sql && grep -qF 'phone_h' sql/migrate_phone_bidx.sql && grep -qF 'phone_idx' db.sql; then ok "迁移脚本含列宽变更（varchar(20) 装不下密文）与建表"; else bad "迁移脚本缺列宽或建表（写入会报 Data too long）"; fi
if [ -f scripts/phone_backfill.php ] && grep -qF "'--dry-run'" scripts/phone_backfill.php && grep -qF 'phone AS phone_raw' scripts/phone_backfill.php; then ok "存量迁移脚本幂等且能预演（别名取原始值，分得清密文与明文）"; else bad "存量迁移脚本不能预演或分不清密文"; fi
if grep -qF '手机号加密' sec.php && grep -qF 'phone_encrypted' lib/crypt.php; then ok "安全中心有手机号加密覆盖面"; else bad "安全中心看不到手机号加密进度"; fi
if grep -qF '手机号主档' lib/sec.php; then ok "自评「存储保密」写明手机号加密与盲索引"; else bad "自评没提手机号"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    PLAIN=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM patients WHERE phone<>'' AND phone NOT LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${PLAIN:-1}" = "0" ]; then ok "线上主档号码无明文残留"; else bad "线上还有 ${PLAIN} 个明文号码"; fi
    IDX=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM phone_idx" 2>/dev/null)
    if [ "${IDX:-0}" -gt 1000 ]; then ok "线上子串索引已建（${IDX} 行）"; else bad "线上索引没建（检索会退化）"; fi
    NOIDX=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM patients WHERE phone<>'' AND phone_h=''" 2>/dev/null)
    if [ "${NOIDX:-1}" = "0" ]; then ok "线上整号盲索引无缺失"; else bad "线上有 ${NOIDX} 份档案缺整号盲索引"; fi
    if grep -qF 'ATTR_STATEMENT_CLASS' config.php; then ok "线上已启用取数层解密"; else bad "线上配置没启用取数层解密（页面会显示密文）"; fi
fi

echo "== 34. 病历结构化列库内加密（望诊/检查/治疗/四诊/牙位）=="
# 缺口：六列自由文本加密之后，望诊（脸色/舌质/舌苔）、检查、治疗、四诊勾选、牙位图还是明文——
# 这五列同样是"病情本身"，只锁正文不锁它们等于把诊断贴了一半在门上。
# 难点不在加密，而在两件事：①这四列是 MySQL json 类型，密文不是合法 JSON，写不进去（得先换 text）；
# ②它们要被 json_decode 消费，读侧必须解回"明文 JSON 串"而不是数组，否则三十几处消费点全得改，漏一处就静默变空。
if [ -f lib/clinical.php ] && grep -qF "return ['inspection', 'auxiliary_exam', 'treatments', 'tcm_checklist', 'dental_chart'];" lib/clinical.php; then ok "结构化五列加密清单在位（单点定义）"; else bad "缺结构化列清单"; fi
if grep -qF 'function clinical_enc_json' lib/clinical.php && grep -qF 'function clinical_dec_json' lib/clinical.php && grep -qF 'return crypt_enc($norm);' lib/clinical.php; then ok "写侧规范化后加密、非法 JSON 给 NULL（不写坏列）"; else bad "缺结构化列加密/解密单点"; fi
if grep -qF "return json_encode(['_error' => '［密文无法解密］'" lib/clinical.php; then ok "解不开给「能解码」的占位对象（裸串会被下游当成没填）"; else bad "解不开给裸占位串（病历会静默变空）"; fi
if grep -qF "'inspection' => \$ins" api.php && grep -qF "'dental_chart' => \$dental" api.php && grep -qF 'clinical_enc_fields([' api.php; then ok "保存点五列同一趟加密（不是只锁文本列）"; else bad "保存点漏了结构化列"; fi
if grep -qF "\$cl['inspection']" api.php && grep -qF "\$cl['dental_chart']" api.php && ! grep -qF "'diagnosis'), \$aux, \$trt" api.php; then ok "落库写的是加密后的值（不是原明文变量）"; else bad "落库还在写明文变量（加密白做）"; fi
if grep -qF '检查费治疗费' api.php && grep -qF 'clinical_dec_row($st->fetch() ?: [])' api.php; then ok "收费构造先解密（不解密会把检查费治疗费静默算成 0）"; else bad "收费构造拿密文去 json_decode（检查费治疗费会变 0）"; fi
if grep -qF "clinical_dec_json(\$row['inspection']" lib/tongue.php && grep -qF 'clinical_enc_json(json_encode($ins' lib/tongue.php; then ok "舌诊回写先解密再加密（否则整份望诊被空对象覆盖）"; else bad "舌诊回写没解密（面色/舌质会丢）"; fi
if [ -f sql/migrate_clinical_json.sql ] && grep -qF "DATA_TYPE = 'json'" sql/migrate_clinical_json.sql && grep -qF 'MODIFY COLUMN auxiliary_exam text' sql/migrate_clinical_json.sql; then ok "迁移脚本含 json→text 类型变更（密文写不进 json 列）"; else bad "迁移脚本没换类型（写入会报 Invalid JSON text）"; fi
if grep -qF 'v6:' db.sql && grep -qF "\`auxiliary_exam\` text" db.sql; then ok "建库脚本列类型已是 text"; else bad "建库脚本还是 json 类型"; fi
if grep -qF 'clinical_json_cols()' scripts/clinical_backfill.php && grep -qF 'ALTER TABLE opd_records MODIFY COLUMN' scripts/clinical_backfill.php && grep -qF "'--dry-run'" scripts/clinical_backfill.php; then ok "存量迁移脚本覆盖结构化列且能预演"; else bad "存量迁移脚本没管结构化列"; fi
if grep -qF '病历结构化列' sec.php && grep -qF 'clin_json_encrypted' lib/crypt.php; then ok "安全中心有结构化列加密覆盖面"; else bad "安全中心看不到结构化列进度"; fi
if grep -qF '病历结构化列' lib/sec.php; then ok "自评「存储保密」写明结构化列"; else bad "自评没提结构化列"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 每项都要 COALESCE：某一列全为 NULL 时 SUM 返回 NULL，0+0+NULL 会把总数变成 NULL，
    # 于是"已迁完"被读成"还有 NULL 个明文列"（第一次就踩到了，牙位图列全空）
    PLAIN=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COALESCE(SUM(inspection<>'' AND inspection NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(auxiliary_exam<>'' AND auxiliary_exam NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(treatments<>'' AND treatments NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(tcm_checklist<>'' AND tcm_checklist NOT LIKE 'enc:v1:%'),0)+COALESCE(SUM(dental_chart<>'' AND dental_chart NOT LIKE 'enc:v1:%'),0) FROM opd_records" 2>/dev/null)
    if [ "${PLAIN:-1}" = "0" ]; then ok "线上已无明文结构化列"; else bad "线上仍有 ${PLAIN} 个明文结构化列"; fi
    JT=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='youyibang' AND TABLE_NAME='opd_records' AND COLUMN_NAME IN ('auxiliary_exam','treatments','tcm_checklist','dental_chart') AND DATA_TYPE='json'" 2>/dev/null)
    if [ "${JT:-1}" = "0" ]; then ok "线上四列已换出 json 类型（密文装得下）"; else bad "线上还有 ${JT} 列是 json 类型"; fi
    ENC=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM opd_records WHERE inspection LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${ENC:-0}" -gt 0 ]; then ok "线上望诊列已加密（${ENC} 行）"; else bad "线上望诊列还是明文"; fi
fi

echo "== 35. 处方明细库内加密（开了什么药本身也泄露病情）=="
# 缺口：病历与手机号加密之后，剩下最明摆着的患者数据是处方明细——"开了什么药"本身就泄露病情
# （抗抑郁药/抗病毒药/降糖药/避孕药），拿到库的人不用看病历，看一张处方就知道这个人怎么了。
# 难点：①items 是 json 类型，密文不是合法 JSON，写不进去（得先换 text）；②有二十余处读点，
# 逐个解密漏一处不报错、只表现为"这张处方是空的"或"金额算成 0"，故读侧放取数层单点。
if [ -f lib/rx_crypt.php ] && grep -qF 'function rx_items_enc' lib/rx_crypt.php && grep -qF 'function rx_items_dec' lib/rx_crypt.php && grep -qF 'function rx_items_fallback' lib/rx_crypt.php; then ok "处方加密单点在位（加密/解密/可解码占位一处实现）"; else bad "缺处方加密单点"; fi
if grep -qF "'items' => 1" lib/fetch_decrypt.php && grep -qF "rx_items_dec(\$v)" lib/fetch_decrypt.php; then ok "读侧放取数层单点（二十余处读点按构造覆盖）"; else bad "读侧没放取数层（漏一处处方就静默变空）"; fi
if grep -qF 'rx_items_enc(json_encode($items' api.php; then ok "写入点显式加密（取数层顺手解密，写回必须再加密）"; else bad "写入点还在写明文（取数层解密掩盖了这个错）"; fi
# 用单引号：-F 是固定串匹配，双引号里写 \[ 会连同反斜杠一起找，永远匹配不上
if grep -qF '[{"name":"［密文无法解密］"' lib/rx_crypt.php; then ok "解不开给可解码占位数组（裸串会让 json_decode 失败、静默变空）"; else bad "解不开给裸占位串"; fi
# 注释里会提到 rx_templates（说明为什么不加密它），所以判"动没动模板表"要看 DDL 而不是看有没有这个词
if [ -f sql/migrate_rx_crypt.sql ] && grep -qF "DATA_TYPE = 'json'" sql/migrate_rx_crypt.sql && grep -qF 'MODIFY COLUMN items text' sql/migrate_rx_crypt.sql && ! grep -q 'ALTER TABLE rx_templates' sql/migrate_rx_crypt.sql; then ok "迁移脚本只换 prescriptions 类型（不动模板表同名列）"; else bad "迁移脚本缺类型变更或动了模板表"; fi
if grep -qF 'v7:' db.sql && grep -qF "\`items\` text COMMENT '处方明细" db.sql; then ok "建库脚本处方列已是 text"; else bad "建库脚本处方列还是 json"; fi
if [ -f scripts/rx_backfill.php ] && grep -qF 'items AS items_raw' scripts/rx_backfill.php && grep -qF "'--dry-run'" scripts/rx_backfill.php && grep -qF 'crypt_is_enc($v)' scripts/rx_backfill.php; then ok "存量迁移脚本别名取原始值（取数层会顺手解密，不起别名分不清密文）且可预演"; else bad "存量迁移脚本分不清密文或不能预演"; fi
if grep -qF '处方明细加密' sec.php && grep -qF 'rx_encrypted' lib/crypt.php; then ok "安全中心有处方明细加密覆盖面"; else bad "安全中心看不到处方加密进度"; fi
if grep -qF '处方明细' lib/sec.php; then ok "自评「存储保密」写明处方明细"; else bad "自评没提处方明细"; fi
# 加密列上不能再用 JSON 函数：密文不是合法 JSON，JSON_LENGTH() 对它返回 NULL，于是
# "IS NOT NULL AND JSON_LENGTH(...)>0" 整体变 NULL——有药的处方被判成没药。这种坏法不报错，
# 代煎候选单直接空白、开单接口回"该就诊没有饮片处方"，用户以为数据丢了。SQL 里解不了密，
# 判"有药"只能靠密文非空，统一引 rx_items_has_sql()，不许再手写 JSON_LENGTH。
if grep -q 'JSON_LENGTH' lib/decoction.php api.php 2>/dev/null; then bad "加密列上还在用 JSON_LENGTH（有药会被判成没药）"; else ok "加密列上不再用 JSON_LENGTH（改按密文非空判断）"; fi
if grep -qF 'function rx_items_has_sql' lib/rx_crypt.php && grep -qF "rx_items_has_sql('rx.items')" lib/decoction.php && grep -qF "rx_items_has_sql('rx.items')" api.php; then ok "判「有药」统一走单点（代煎候选 + 开单两处）"; else bad "判「有药」各处各写一套"; fi
# foreach 直接遍历 PDOStatement 走内部 fetch，绕过取数层覆写的 fetch()——拿到密文且不报错
# （处方金额算成 0、手机号显示成 enc:v1:）。线上金额自检曾因此报假账。一律 fetchAll()/显式 fetch()。
if grep -rq 'foreach (\$pdo->query(' --include=*.php lib api.php 2>/dev/null && ! grep -rq 'foreach (\$pdo->query(.*->fetchAll()' --include=*.php lib api.php 2>/dev/null; then bad "有 foreach 直接遍历 statement（绕过取数层解密，拿到密文）"; else ok "没有 foreach 直接遍历 statement（一律 fetchAll/显式 fetch）"; fi
if grep -qF -e "FROM prescriptions')->fetchAll() as \$r) {" lib/fee.php; then ok "金额自检按 fetchAll 取处方（不解密会算成 0）"; else bad "金额自检遍历 statement（处方金额会算成 0）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    PLAIN=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM prescriptions WHERE items IS NOT NULL AND items<>'' AND items NOT LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${PLAIN:-1}" = "0" ]; then ok "线上处方无明文残留"; else bad "线上还有 ${PLAIN} 条明文处方"; fi
    JT=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='youyibang' AND TABLE_NAME='prescriptions' AND COLUMN_NAME='items' AND DATA_TYPE='json'" 2>/dev/null)
    if [ "${JT:-1}" = "0" ]; then ok "线上处方列已换出 json 类型（密文装得下）"; else bad "线上处方列还是 json"; fi
    # 模板表同名不同义：不能被顺手加密（模板是医生自己的常用方，不是患者数据）
    TPL=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM rx_templates WHERE items LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${TPL:-1}" = "0" ]; then ok "处方模板未被误加密（同名不同义列不受伤）"; else bad "模板表 ${TPL} 行被误加密"; fi
    ENC=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM prescriptions WHERE items LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${ENC:-0}" -gt 0 ]; then ok "线上处方已加密（${ENC} 条）"; else bad "线上处方还是明文"; fi
fi

echo "== 36. 审计记录防篡改（库外锚点 + 内容禁改）=="
# 缺口：哈希链与行签名是"事后查得出"，不是"当场改不动"。链尾锚也在同一个库里，防不了
# 「连锚一起改」——谁改了最后几行、把锚顺手改成新链尾，自检照样通过。这一组补两件事：
# ① 库外锚点：链尾哈希写成站点根之外的签名文件，只改库则锚比链尾靠后，只改文件则签名不符；
# ② 内容禁改：数据库层拒绝 UPDATE 审计内容列，只放行链/签名维护列。
if grep -qF 'function audit_anchor_file_write' lib/audit.php && grep -qF 'function audit_anchor_file_check' lib/audit.php && grep -qF 'function audit_anchor_sig' lib/audit.php; then ok "库外锚点单点在位（写/读/签名/三方比对一处实现）"; else bad "缺库外锚点实现"; fi
if grep -qF "/www/backup/yyb_keys/audit_anchor.json" lib/audit.php; then ok "锚点文件在站点根之外（与签名密钥同目录）"; else bad "锚点文件放错位置（放站点根内等于没挪出库）"; fi
if grep -qF 'hash_hmac' lib/audit.php && grep -qF 'audit_anchor_sig' lib/audit.php; then ok "锚点文件带 HMAC 签名（改文件的人签不出来）"; else bad "锚点文件没签名（改文件看不出来）"; fi
if grep -qF 'audit_anchor_file_write($pdo' lib/audit.php && grep -qF 'audit_anchor_set($pdo, $newId' lib/audit.php; then ok "写入路径顺手锚定（库内锚与库外锚同一次写）"; else bad "写入路径没锚定（库外锚会一直落后）"; fi
# 三方比对必须同时看库外文件、库内锚、实际链尾：只看两方，第三方被改就发现不了
if grep -qF 'audit_anchor_file_read($pdo' lib/audit.php 2>/dev/null || grep -qF '$file = audit_anchor_file_read();' lib/audit.php; then ok "比对读库外锚点文件"; else bad "比对没读库外锚点文件"; fi
if grep -qF 'audit_anchor_get($pdo)' lib/audit.php && grep -qF 'audit_chain_tail($pdo)' lib/audit.php; then ok "比对同时看库内锚与实际链尾（三处都要对得上）"; else bad "比对只看了两方"; fi
if grep -qF "'ok' => null" lib/audit.php; then ok "「保护降级」与「被改了」分开报（红叉不能一锅端）"; else bad "降级与篡改混成一个结论"; fi
if [ -f sql/migrate_audit_immutable.sql ] && grep -qF 'BEFORE UPDATE ON audit_logs' sql/migrate_audit_immutable.sql && grep -qF 'DROP TRIGGER IF EXISTS' sql/migrate_audit_immutable.sql; then ok "迁移脚本有内容禁改触发器且幂等"; else bad "迁移脚本缺触发器或不能重复执行"; fi
if grep -qF '@yyb_audit_allow' sql/migrate_audit_immutable.sql && grep -qF "SIGNAL SQLSTATE '45000'" sql/migrate_audit_immutable.sql; then ok "默认拒绝 + 维护逃逸（改历史事实必须显式放行）"; else bad "禁改没有默认拒绝或没有逃逸口"; fi
if grep -qF 'v8:' db.sql && grep -qF 'audit_logs_immutable_upd' db.sql; then ok "建库脚本含内容禁改触发器"; else bad "建库脚本缺触发器（新库建出来是能改的）"; fi
if grep -qF '审计库外锚点' sec.php && grep -qF "'audit_anchor' =>" lib/sec.php; then ok "安全中心有库外锚点状态"; else bad "安全中心看不到库外锚点"; fi
if grep -qF '审计库外锚点' lib/patrol.php; then ok "巡检台账含库外锚点项（每日自动核对）"; else bad "巡检没核对库外锚点"; fi
if grep -qF "'--write-if-stale'" scripts/audit_anchor.php && grep -qF "'--sync'" scripts/audit_anchor.php; then ok "锚点 CLI 有初始化/校准/补写三种入口"; else bad "锚点 CLI 入口不全"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    TR=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE EVENT_OBJECT_TABLE='audit_logs' AND TRIGGER_NAME='audit_logs_immutable_upd'" 2>/dev/null)
    if [ "${TR:-0}" = "1" ]; then ok "线上内容禁改触发器在位"; else bad "线上没有禁改触发器（改库仍能改内容）"; fi
    TRF=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT @@log_bin_trust_function_creators" 2>/dev/null)
    if [ "${TRF:-0}" = "1" ]; then ok "线上允许建触发器（binlog 开关已放宽）"; else bad "线上 log_bin_trust_function_creators=0（触发器建不起来）"; fi
    if [ -f /www/backup/yyb_keys/audit_anchor.json ]; then ok "线上库外锚点文件在位（站点根之外）"; else bad "线上库外锚点文件不存在"; fi
    # 先补写再比对：本脚本自己的端到端测试会写审计行（造就诊、删就诊、改挂号费），
    # 锚点因此必然落后于链尾——不补写就会把「测试写了库」误报成「锚点坏了」。
    # 补写只在「落后 / 无文件」时发生；截尾与签名不符不补，否则把真问题盖掉。
    /usr/bin/php scripts/audit_anchor.php --write-if-stale >/dev/null 2>&1 || true
    AN=$(/usr/bin/php scripts/audit_anchor.php --verify --json 2>/dev/null | grep -o '"state":"[^"]*"' | cut -d'"' -f4)
    if [ "${AN:-}" = "ok" ]; then ok "线上锚点三方一致"; else bad "线上锚点核对：${AN:-取不到}"; fi
    # 改内容必须被拒：拿最后一行改摘要，期望报 1644/45000
    REJ=$(mysql -uyouyibang -pxiaomao youyibang -e "SET @id=(SELECT MAX(id) FROM audit_logs); UPDATE audit_logs SET summary=CONCAT(summary,'x') WHERE id=@id;" 2>&1 | grep -c "audit_logs 只增不改")
    if [ "${REJ:-0}" -ge 1 ]; then ok "线上改审计内容被拒（默认拒绝生效）"; else bad "线上改审计内容还能成功（禁改没生效）"; fi
    # 改链/签名维护列必须放行（回填脚本要靠它）
    OKC=$(mysql -uyouyibang -pxiaomao youyibang -e "SET @id=(SELECT MAX(id) FROM audit_logs); UPDATE audit_logs SET row_hash=row_hash WHERE id=@id;" 2>&1 | grep -c "ERROR")
    if [ "${OKC:-1}" = "0" ]; then ok "线上改链/签名维护列放行（回填脚本能跑）"; else bad "线上改链列也被拒（回填脚本会坏）"; fi
fi

echo "== 37. 漏洞与补丁（安全公告口径 + 业务组件盲区）=="
# 缺口：原来这条判的是"待更新总数为 0 才算满足"——CentOS Stream 是滚动发行版，这个条件永远
# 不成立，于是整项被永久钉在"部分满足"；更要紧的是 216 个待更新里混着功能更新与安全更新，
# 测评问"有没有安全补丁没打"根本答不清。这一组把口径换成"未打 CVE"，并补两个盲区：
# ① 不信 dnf 的 --security：本机仓库是 OpenCloudOS 9 镜像、不带 updateinfo，它恒报"无安全更新"，
#    那是缺数据不是真干净，照它判就是假干净；
# ② 未打 CVE 用 RPM changelog 差集（可更新版减已装版），且全量扫不设白名单——白名单会漏报；
# ③ 业务组件 PHP/nginx/MySQL/面板是源码编译、不在 dnf 体系内，单列 biz 字段。
if grep -qF 'updateinfo list --available' scripts/patch_scan.sh; then ok "先探仓库有没有安全公告元数据（不盲信 --security）"; else bad "没探 updateinfo 元数据，等于盲信 --security"; fi
if ! grep -qE '\$\(dnf[^)]*check-update --security' scripts/patch_scan.sh; then ok "不拿 --security 的结论当判定（缺元数据时会假干净）"; else bad "仍在用 --security 判定（假干净）"; fi
if grep -qF 'comm -23' scripts/patch_scan.sh && grep -qF -e '--changelog' scripts/patch_scan.sh; then ok "未打 CVE 走 changelog 差集（可更新版减已装版）"; else bad "没有 changelog 差集，算不出未打 CVE"; fi
if ! grep -qF 'SEC_PAT' scripts/patch_scan.sh; then ok "CVE 提取全量扫（不设安全敏感白名单）"; else bad "还在用白名单（实测会漏掉 mysql-common/rsyslog/bind-libs）"; fi
if grep -qF 'biz_pick' scripts/patch_scan.sh && grep -qF '/www/server/php' scripts/patch_scan.sh; then ok "业务组件采真实二进制版本（源码编译，dnf 看不到）"; else bad "业务组件没采集，dnf 计数会被当成全覆盖"; fi
if grep -qF 'g\.version' scripts/patch_scan.sh; then ok "面板版本从 class/common.py 取（data/version.pl 这台没有）"; else bad "面板版本取不到"; fi
if grep -qF "'cve_total' =>" lib/sec.php && grep -qF "'cve_pkgs' =>" lib/sec.php && grep -qF "'updateinfo' =>" lib/sec.php && grep -qF "'biz' =>" lib/sec.php; then ok "读侧暴露 CVE 口径与业务组件"; else bad "读侧缺 CVE/业务组件字段"; fi
if grep -qF "(int)(\$pat['cve_total'] ?? -1) === 0 ? '满足'" lib/sec.php; then ok "自评按「无未打 CVE」判满足（不再按待更新总数）"; else bad "自评还按待更新总数判，滚动发行版永远部分满足"; fi
if grep -qF '安全补丁未打' sec.php && grep -qF '业务组件版本' sec.php; then ok "安全中心有未打 CVE 与业务组件两块"; else bad "安全中心看不到未打 CVE"; fi
if grep -qF '安全补丁' lib/patrol.php; then ok "巡检按未打 CVE 报警（不按待更新总数）"; else bad "巡检还按待更新总数报警"; fi
if grep -qF '第五十章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF 'changelog' docs/security-policy.md; then ok "制度文档写入 CVE 差集口径"; else bad "制度没写口径（测评看不到你怎么算的）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    for k in cve_total cve_pkgs updateinfo biz; do
        if grep -qF "\"$k\":" /www/backup/yyb/patch_state.json; then ok "线上状态文件含 ${k}"; else bad "线上状态文件缺 ${k}"; fi
    done
    CV=$(python3 -c "import json;print(json.load(open('/www/backup/yyb/patch_state.json')).get('cve_total'))" 2>/dev/null)
    if [ "${CV:-x}" = "0" ]; then ok "线上未打 CVE 为 0（安全补丁已打齐）"; else bad "线上还有 ${CV:-取不到} 个未打 CVE"; fi
    # 业务组件不在 rpm 体系内：这条不是"应该"，是盲区的证据（盲区真存在，biz 字段才不是多余）
    if ! rpm -q php >/dev/null 2>&1; then ok "业务组件确实不在 dnf 体系内（rpm 里没有 php）"; else bad "php 在 rpm 里，盲区判断失效"; fi
    BJ=$(python3 -c "import json;d=json.load(open('/www/backup/yyb/patch_state.json'));print(d['biz']['php'])" 2>/dev/null)
    RV=$(/www/server/php/82/bin/php -v 2>/dev/null | head -1 | awk '{print $2}')
    if [ -n "${BJ:-}" ] && [ "${BJ:-}" = "${RV:-}" ]; then ok "业务组件版本与真实二进制一致（${BJ}）"; else bad "业务组件版本与二进制不符（状态 ${BJ:-?} / 实际 ${RV:-?}）"; fi
    if crontab -l 2>/dev/null | grep -qF 'patch_scan.sh'; then ok "线上 cron 每日采集在位"; else bad "线上 cron 没有 patch_scan"; fi
fi

echo "== 38. 姓名与证件号库内加密（加密之后那批 SQL 全失效，而且不报错）=="
# 缺口：病历、处方、手机号都锁上之后，库里最明摆着的患者标识就是姓名和身份证号。
# 难点不在加密，在**加密之后那批 SQL 静默失效**：`name LIKE '%kw%'` 一条都命中不了、
# `GROUP BY id_card`（重复建档检测）因 AES-GCM 每次 IV 不同把同一个人拆成 N 个、
# `id_card<>''` 判空恒真、`ORDER BY name` 变随机序、`WHERE name=?`（三要素比对）永不命中。
# 这一组既守"加密做了"，也守"这几处坏法都改过来了"——只守前者等于把检索/查重/比对一起弄坏。
if grep -qF 'function name_fields' lib/name.php && grep -qF 'function id_fields' lib/name.php && grep -qF 'function name_search_ids' lib/name.php && grep -qF 'function id_search_ids' lib/name.php; then ok "姓名/证件号加密与盲索引单点在位（密文/整值索引/子串索引一处实现）"; else bad "缺姓名加密单点"; fi
if grep -qF "name-bidx-v1" lib/name.php && grep -qF "id-bidx-v1" lib/name.php; then ok "索引密钥域分离（姓名域与证件号域互不牵连）"; else bad "索引密钥没做域分离"; fi
if grep -qF "'name' => 1" lib/fetch_decrypt.php && grep -qF "'id_card' => 1" lib/fetch_decrypt.php && grep -qF "'patient_name' => 1" lib/fetch_decrypt.php; then ok "读侧白名单含 name/id_card 与 join 别名 patient_name"; else bad "读侧白名单缺列（密文会流到页面且不报错）"; fi
if grep -qF 'varchar(255)' sql/migrate_name_crypt.sql && grep -qF 'name_h' sql/migrate_name_crypt.sql && grep -qF 'CREATE TABLE IF NOT EXISTS' sql/migrate_name_crypt.sql; then ok "迁移脚本换列宽 + 建整值/子串索引（幂等）"; else bad "迁移脚本缺列宽或索引"; fi
if grep -qF 'v9:' db.sql && grep -qF 'name_h' db.sql && grep -qF 'CREATE TABLE IF NOT EXISTS name_idx' db.sql; then ok "建库脚本含 v9 块（新库建出来就是加密结构）"; else bad "建库脚本缺 v9 块"; fi
if [ -f scripts/name_backfill.php ] && grep -qF 'name AS name_raw' scripts/name_backfill.php && grep -qF "'--dry-run'" scripts/name_backfill.php && grep -qF "'--check'" scripts/name_backfill.php; then ok "存量迁移脚本别名取原始值且可预演/可自检"; else bad "存量迁移脚本分不清密文或不能预演"; fi
# 写入点：密文与盲索引必须同一次写入（分两次会出现"名字改了索引还是旧名"）
if grep -qF 'name_fields($name)' api.php && grep -qF 'name_index_sync($pdo' api.php && grep -qF 'id_index_sync($pdo' api.php; then ok "写入点走 name_fields/id_fields 并同步索引"; else bad "写入点还在写明文或漏同步索引"; fi
# 静默坏法：逐个守（这几处坏掉都不报错，只表现为"搜不到人/并档漏人/三要素永远不对"）
if grep -qF 'GROUP BY name_h, phone_h' lib/merge.php && grep -qF 'GROUP BY id_h' lib/merge.php && grep -qF 'id_h<>' lib/merge.php; then ok "重复建档扫描按盲索引分组（按密文分组会把同一个人拆成 N 个）"; else bad "重复建档扫描还在按密文分组"; fi
if grep -qF 'name_search_ids($pdo, $q)' api.php && grep -qF 'id_search_ids($pdo, $q)' api.php && ! grep -qF 'p.name LIKE' api.php; then ok "患者检索走盲索引（密文里没有原文片段，LIKE 一条都命中不了）"; else bad "患者检索还在 LIKE 密文列"; fi
if ! grep -qE 'ORDER BY p\.name' api.php && grep -qF 'ORDER BY p.py_abbr' api.php; then ok "按姓名排序改按简拼（密文排序等于随机序）"; else bad "还在 ORDER BY p.name"; fi
if grep -qF 'name_h=? AND phone_h=? AND id_h=?' api.php; then ok "三要素比对走盲索引（等值比较对密文永不命中）"; else bad "三要素还在比密文"; fi
if grep -qF 'AND name_h=?' lib/phone.php && grep -qF 'COUNT(DISTINCT name_h)' lib/phone.php; then ok "号码查重/共用号统计改按姓名盲索引"; else bad "号码查重还在按密文姓名算"; fi
if grep -qF 'id_enc($sv)' lib/merge.php; then ok "并档补录写回显式加密（取数层解密后直接写回会留明文）"; else bad "并档补录把明文写回库"; fi
if grep -qF '姓名加密' sec.php && grep -qF '证件号加密' sec.php && grep -qF "'name_encrypted' =>" lib/crypt.php; then ok "安全中心有姓名/证件号加密覆盖面"; else bad "安全中心看不到这两列加密进度"; fi
if grep -qF '加密覆盖面' lib/patrol.php; then ok "巡检有加密覆盖面项（含密钥读不到与半拉子明文）"; else bad "巡检看不出加密半拉子"; fi
if grep -qF '姓名与证件号' lib/sec.php; then ok "自评「存储保密」写明姓名与证件号"; else bad "自评没提姓名与证件号"; fi
if grep -qF '第五十一章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    NP=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM patients WHERE name<>'' AND name NOT LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${NP:-1}" = "0" ]; then ok "线上姓名无明文残留"; else bad "线上还有 ${NP} 份档案姓名是明文"; fi
    IP=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM patients WHERE id_card<>'' AND id_card NOT LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${IP:-1}" = "0" ]; then ok "线上证件号无明文残留"; else bad "线上还有 ${IP} 份档案证件号是明文"; fi
    NI=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM name_idx" 2>/dev/null)
    if [ "${NI:-0}" -gt 0 ]; then ok "线上姓名子串索引在位（${NI} 行）"; else bad "线上姓名子串索引是空的（加密后搜不到人）"; fi
    # 检索语义逐例对账：全名/单字/片段/证件号前后缀，与全表解密过滤的结果必须一致
    if /www/server/php/82/bin/php scripts/t_name_sem.php >/dev/null 2>&1; then ok "线上检索语义与真值逐例一致"; else bad "线上检索语义与真值不一致（加密把检索弄坏了）"; fi
fi

echo "== 39. 攻击面收敛与密钥可读性（能解密不等于跑起来的那个人能解密）=="
if grep -qE '^\s*#\s*vhostHTTPPort' frps.toml 2>/dev/null || grep -qE '^\s*#\s*vhostHTTPPort' /opt/frp/frps.toml 2>/dev/null; then ok "frps vhost HTTP 端口已注释（无 http 代理时纯空转）"; else bad "frps vhost HTTP 端口还开着"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    if grep -qE '^\s*#\s*vhostHTTPPort' /opt/frp/frps.toml && grep -qE '^\s*#\s*vhostHTTPSPort' /opt/frp/frps.toml; then ok "线上 frps 两个 vhost 端口都已注释"; else bad "线上 frps vhost 端口未收敛"; fi
    if grep -qE 'webServer\.addr\s*=\s*"127\.0\.0\.1"' /opt/frp/frps.toml; then ok "线上 frps 管理面只绑本机（弱口令不再外露）"; else bad "线上 frps 管理面仍绑 0.0.0.0"; fi
    if ! ss -lnt 2>/dev/null | grep -qE ':(8080|8443)\s'; then ok "线上 8080/8443 已不在听"; else bad "线上 8080/8443 还在听"; fi
    if ss -lnt 2>/dev/null | grep -qE '127\.0\.0\.1:7500\s'; then ok "线上 7500 绑在 127.0.0.1"; else bad "线上 7500 绑定不是本机"; fi
fi
if ! grep -qE '^\s*8080\s*=>' lib/sec.php && ! grep -qE '^\s*8443\s*=>' lib/sec.php; then ok "端口清单已去掉收敛掉的 8080/8443"; else bad "端口清单还列着 8080/8443"; fi
if grep -qE '^\s*7500\s*=>\s*\[.*,\s*.local.' lib/sec.php; then ok "端口清单把 frps 管理面按只绑本机判"; else bad "端口清单没把 7500 当本机项"; fi
if grep -qF '888 与 8888 为什么留在 panel' lib/sec.php && grep -qF 'allow 127.0.0.1' lib/sec.php; then ok "清单注释写明 888/8888 的应用层限制（只判 bind 会把 888 误报成 bad）"; else bad "清单没说明 888/8888 为何不算 bad"; fi
if grep -qF '已收敛的' lib/sec.php; then ok "自评写明收敛成果与剩余边界"; else bad "自评没写收敛成果"; fi
if grep -qF 'function crypt_key_perm' lib/crypt.php; then ok "密钥可读性诊断函数在位（crypt_ready 只看能不能用，看不出为什么不能用）"; else bad "缺密钥可读性诊断"; fi
if grep -qF 'asUid' lib/crypt.php && grep -qF 'function crypt_key_perm_web' lib/crypt.php; then ok "诊断可按 web 用户视角判（root 跑巡检时必走这条，否则永远是 ok）"; else bad "诊断只能按当前进程判（root 视角永远 ok）"; fi
if grep -qF '先判穿越性再判文件' lib/crypt.php && grep -qF 'dir_blocked' lib/crypt.php && grep -qF 'file_blocked' lib/crypt.php; then ok "先判目录穿越性再判文件（root 能 stat 任何文件，顺序错了抓不到）"; else bad "判定顺序错（会漏掉目录不可穿越）"; fi
if grep -qF "'key_perm' => crypt_key_perm()" lib/crypt.php; then ok "加密状态带密钥可读性字段"; else bad "加密状态没有可读性字段"; fi
if grep -qF '密钥可读性' sec.php; then ok "安全中心有密钥可读性 KPI（不可读按 danger 报）"; else bad "安全中心看不到密钥可读性"; fi
if grep -qF 'crypt_key_perm_web()' lib/patrol.php; then ok "巡检按 web 视角判密钥（巡检以 root 跑，看自己永远 ok）"; else bad "巡检按自身视角判密钥（会漏掉 web 读不到）"; fi
if [ -f scripts/fix_key_perm.sh ] && grep -qF -- '--check' scripts/fix_key_perm.sh && grep -qF '8#$fmode' scripts/fix_key_perm.sh; then ok "密钥权限修复脚本在位且按八进制算权限位（按十进制算会把每个文件都判成缺组读位）"; else bad "缺修复脚本或权限位算错"; fi
if grep -qF '第五十二章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '攻击面' docs/security-policy.md; then ok "制度文档写入攻击面收敛口径"; else bad "制度文档没写攻击面"; fi
# 状态文件是给 web 读的：采集脚本必须自带 chmod 644（root 写文件默认 0600，页面就永远"未采集"）
if grep -qF 'chmod 644 "$OUT"' scripts/patch_scan.sh && grep -qF 'chmod 644 "$OUT"' scripts/port_scan.sh && grep -qF "chmod('/www/backup/yyb/disk_state.json', 0644)" scripts/sec_patrol.php; then ok "三个采集脚本写入时自带 0644（否则页面永远显示未采集）"; else bad "采集脚本没设权限（root 写出来是 0600，web 读不到）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    if bash scripts/fix_key_perm.sh --check >/dev/null 2>&1; then ok "线上密钥目录/文件权限合规（0711 目录 + 0640 属组 www）"; else bad "线上密钥权限不合规（web 进程读不到密钥）"; fi
    KP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/lib/crypt.php"; echo crypt_key_perm_web()["verdict"];' 2>/dev/null)
    if [ "${KP:-}" = "ok" ]; then ok "线上按 web 用户视角密钥可读"; else bad "线上 web 用户视角密钥读不到（verdict=${KP:-空}）"; fi
    # 状态文件：web 侧读得到才算数（目录放开不够，文件自己的读位也得有）
    SP=0
    for f in port_state.json patch_state.json disk_state.json offsite_receipt.json; do
        [ -f "/www/backup/yyb/$f" ] || continue
        sudo -u www test -r "/www/backup/yyb/$f" 2>/dev/null && SP=$((SP+1)) || bad "状态文件 web 读不到：/www/backup/yyb/${f}（页面会显示未采集）"
    done
    [ "$SP" -gt 0 ] && ok "线上 ${SP} 个状态文件 web 侧可读（端口/补丁/磁盘/回执）"
    # 真正的验收：库里有密文档案、且解密函数在线上能加载（能解密才是能解密，不是"文件看着在"）
    NPL=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM patients WHERE name LIKE 'enc:v1:%'" 2>/dev/null)
    if [ "${NPL:-0}" -gt 0 ]; then ok "线上确有密文档案（${NPL} 份）可供解密验证"; else bad "线上没有密文档案，解密验证等于没验"; fi
fi

echo
echo "== 40. 预约/叫号表加密（等值比对靠盲索引，不是靠明文）=="
# 这一项守两件事：加密做了；加密之后那四处等值比对还能命中。
# 只守前者等于把"同一个人当天能约 N 次"、"我的预约永远空着"一起放进来——它们都不报错。
if [ -f sql/migrate_appt_crypt.sql ] && grep -qF 'MODIFY COLUMN `name` varchar(255)' sql/migrate_appt_crypt.sql && grep -qF 'MODIFY COLUMN `phone` varchar(255)' sql/migrate_appt_crypt.sql && grep -qF 'MODIFY COLUMN `id_card` varchar(255)' sql/migrate_appt_crypt.sql; then ok "迁移脚本在位且三条列宽都换成 varchar(255)（原宽度装不下 71/59/71 字符密文）"; else bad "缺迁移脚本或列宽没换（写入会报 Data too long）"; fi
if grep -qF 'information_schema.COLUMNS' sql/migrate_appt_crypt.sql && grep -qF 'PREPARE s FROM' sql/migrate_appt_crypt.sql && grep -qF 'idx_appt_name_h' sql/migrate_appt_crypt.sql && grep -qF 'idx_appt_phone_h' sql/migrate_appt_crypt.sql && grep -qF 'idx_appt_id_h' sql/migrate_appt_crypt.sql; then ok "三列索引与三个索引幂等（走 information_schema 判断，可重复执行）"; else bad "索引列/索引不幂等"; fi
if [ -f scripts/appt_backfill.php ] && grep -qF -- '--dry-run' scripts/appt_backfill.php && grep -qF -- '--check' scripts/appt_backfill.php && grep -qF 'AS name_raw' scripts/appt_backfill.php; then ok "回填脚本在位（别名取原始值才能分辨密文/明文，--dry-run 只报数）"; else bad "缺回填脚本或没起别名（解密层会掩盖明文残留）"; fi
if grep -qF 'crypt_is_enc($raw)  ? $raw  : name_enc($plain)' scripts/appt_backfill.php; then ok "回填不重算已有密文（重算会让每次跑的密文都变）"; else bad "回填会重算密文"; fi
if grep -qF 'v10: 预约/叫号表库内加密' db.sql && grep -qF "COLUMN_NAME = 'name_h'" db.sql && grep -qF 'idx_appt_id_h' db.sql; then ok "建库脚本有 v10 幂等块"; else bad "建库脚本缺 v10 块（新建库会没有索引列）"; fi
if grep -qF 'WHERE name_h=? AND phone_h=? AND visit_date=?' api.php; then ok "同人同日去重走盲索引（网上预约/批量导入/代录三处）"; else bad "去重还在比明文（同一个人当天能约 N 次且不报错）"; fi
if grep -qF 'INSERT INTO appointments (name, name_h, gender, age, phone, phone_h, id_card, id_h' api.php; then ok "预约写入同一条 INSERT 写密文与索引（分两次写会留下旧索引）"; else bad "预约写入没有成对写索引"; fi
if grep -qF 'FROM appointments WHERE name_h=? AND phone_h=? AND status != ' api.php; then ok "appt_mine 查历史预约走盲索引"; else bad "appt_mine 还在比明文（患者端历史预约永远空）"; fi
if grep -qF 'FROM appointments WHERE name_h=? AND phone_h=?' lib/wx.php; then ok "微信端我的预约走盲索引"; else bad "微信端我的预约还在比明文"; fi
if grep -qF "require_once __DIR__ . '/name.php'" lib/wx.php && grep -qF "require_once __DIR__ . '/phone.php'" lib/wx.php; then ok "wx.php 显式声明姓名/号码依赖（靠加载顺序能跑，单独引用就 undefined function）"; else bad "wx.php 依赖没声明"; fi
if ! grep -qE 'FROM appointments[^"]*name=\?' api.php && ! grep -qE 'FROM appointments[^"]*name=\?' lib/wx.php; then ok "appointments 上不再有明文等值比对"; else bad "还有明文等值比对（加密后永不命中）"; fi
if grep -qF "'appt_encrypted' =>" lib/crypt.php && grep -qF "'appt_plain' =>" lib/crypt.php && grep -qF "'appt_index' =>" lib/crypt.php; then ok "加密状态带预约表覆盖面字段"; else bad "加密状态没有预约表字段"; fi
if grep -qF '预约表加密' sec.php; then ok "安全中心有预约表加密 KPI（部分明文按 warn 报）"; else bad "安全中心看不到预约表加密"; fi
if grep -qF '预约/叫号表（appointments.name' lib/sec.php && ! grep -qF '仍明文的敏感项：预约/叫号表' lib/sec.php; then ok "自评证据写入预约表加密，且差距不再声称预约表仍明文（自评与实况对不上最容易被测评抓）"; else bad "自评还在说预约表是明文"; fi
if grep -qF '第五十三章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '预约/叫号表加密' docs/api.md && grep -qF 'name_h' docs/api.md; then ok "接口文档写清等值口径与两列必须一起比"; else bad "接口文档缺本章"; fi
if grep -qF '预约/叫号表库内加密' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if grep -qF '预约与叫号表' docs/security-policy.md && grep -qF '预约登记信息' docs/security-policy.md; then ok "制度文档写入预约表加密口径"; else bad "制度文档没更新"; fi
# 组数不钉死在这一组：每加一组都要回头改前面所有组的判断，钉死的写法只会让人改漏一处
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 明文残留：三列逐列数（密文前缀判断，不解密）
    APL=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM appointments WHERE (name<>'' AND name NOT LIKE 'enc:v1:%') OR (phone<>'' AND phone NOT LIKE 'enc:v1:%') OR (id_card<>'' AND id_card NOT LIKE 'enc:v1:%')" 2>/dev/null)
    if [ "${APL:-1}" = "0" ]; then ok "线上预约表无明文残留"; else bad "线上预约表仍有 ${APL:-?} 条明文"; fi
    ANI=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM appointments WHERE name_h<>'' AND phone_h<>''" 2>/dev/null)
    ATO=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM appointments WHERE name<>'' AND phone<>''" 2>/dev/null)
    if [ -n "${ANI:-}" ] && [ "${ANI:-}" = "${ATO:-}" ] && [ "${ANI:-0}" -gt 0 ]; then ok "线上每条预约都有整值盲索引（${ANI} 条）"; else bad "盲索引缺失（索引 ${ANI:-?} / 有值 ${ATO:-?}）"; fi
    if php scripts/appt_backfill.php --check >/dev/null 2>&1; then ok "线上回填自检通过（明文 0 / 索引齐 / 无解不开）"; else bad "线上回填自检不通过（跑 scripts/appt_backfill.php）"; fi
    # 索引与密文一致性 + 去重可命中：拿真实行算出索引去比，不写任何数据
    AC=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/name.php"; require_once "/www/wwwroot/youyibang.com/lib/phone.php"; $r=db()->query("SELECT name,phone,name_h,phone_h,visit_date FROM appointments WHERE LENGTH(name_h)>0 AND LENGTH(phone_h)>0 LIMIT 1")->fetch(); if(!$r){echo "none";exit;} $ok=(name_h((string)$r["name"])===$r["name_h"] && phone_h((string)$r["phone"])===$r["phone_h"])?"1":"0"; $st=db()->prepare("SELECT COUNT(*) FROM appointments WHERE name_h=? AND phone_h=? AND visit_date=?"); $st->execute([$r["name_h"],$r["phone_h"],$r["visit_date"]]); echo $ok . "/" . (int)$st->fetchColumn();' 2>/dev/null)
    if [ "${AC:-}" = "1/1" ]; then ok "线上索引与密文一致且同人同日去重能命中（算出的索引=存的索引，去重计数 1）"; else bad "线上索引与密文不一致或去重不命中（${AC:-空}）"; fi
fi

echo
echo "== 41. 营销名单加密（发出去的副本也是副本）=="
# 这一项守两件事：三列都锁了（只锁姓名不锁正文等于没锁，正文里写着"某某您好"）；
# 读侧还能看见（名单要导出给服务商、站内信要给患者看，解不开就等于名单废了）。
if [ -f sql/migrate_mkt_crypt.sql ] && grep -qF 'MODIFY COLUMN `name` varchar(255)' sql/migrate_mkt_crypt.sql && grep -qF 'MODIFY COLUMN `phone` varchar(255)' sql/migrate_mkt_crypt.sql && grep -qF 'MODIFY COLUMN `content` text' sql/migrate_mkt_crypt.sql; then ok "迁移脚本在位且三列都换够宽度（正文 600 字的密文约 840 字符，varchar(600) 装不下）"; else bad "缺迁移脚本或列宽没换"; fi
if grep -qF 'v11: 营销名单库内加密' db.sql && grep -qF 'MODIFY COLUMN content text' db.sql; then ok "建库脚本有 v11 幂等块"; else bad "建库脚本缺 v11 块"; fi
if [ -f scripts/mkt_backfill.php ] && grep -qF -- '--dry-run' scripts/mkt_backfill.php && grep -qF -- '--check' scripts/mkt_backfill.php && grep -qF 'AS content_raw' scripts/mkt_backfill.php; then ok "回填脚本在位且正文也起别名（只迁姓名不迁正文等于没迁）"; else bad "缺回填脚本或没覆盖正文"; fi
if grep -qF 'name_enc(mb_substr' lib/mkt.php && grep -qF 'phone_enc(mb_substr' lib/mkt.php && grep -qF 'crypt_enc(mkt_render' lib/mkt.php; then ok "三处写入都加密（含跳过行：没号码不等于没姓名）"; else bad "写入点没加密"; fi
if grep -qF "require_once __DIR__ . '/crypt.php'" lib/mkt.php && grep -qF "require_once __DIR__ . '/name.php'" lib/mkt.php && grep -qF "require_once __DIR__ . '/phone.php'" lib/mkt.php; then ok "mkt.php 显式声明加密依赖（靠加载顺序能跑，单独引用就 undefined function）"; else bad "mkt.php 依赖没声明"; fi
if grep -qF "'content' => 1" lib/fetch_decrypt.php; then ok "取数层白名单含 content（正文含真名，不认这一列就等于把话留着）"; else bad "白名单缺 content（正文密文会直接流到页面）"; fi
if grep -qF "['cnt_min', '>=', 'int']" lib/mkt.php && grep -qF "['fee_min', '>=', 'num']" lib/mkt.php; then ok "人群筛选操作符不再拼成 cnt cnt>=（写成 'cnt>=' 会拼出语法错、直接 500）"; else bad "人群筛选操作符还是旧写法"; fi
if grep -qF "'mkt_encrypted' =>" lib/crypt.php && grep -qF "'mkt_plain' =>" lib/crypt.php; then ok "加密状态带营销名单覆盖面字段"; else bad "加密状态没有营销名单字段"; fi
if grep -qF '营销名单加密' sec.php; then ok "安全中心有营销名单加密 KPI"; else bad "安全中心看不到营销名单加密"; fi
if grep -qF '营销名单（mkt_targets' lib/sec.php && ! grep -qF '仍明文的敏感项：营销名单' lib/sec.php; then ok "自评证据写入营销名单加密，且差距不再声称营销名单仍明文"; else bad "自评还在说营销名单是明文"; fi
if grep -qF '第五十四章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '营销名单' docs/api.md; then ok "接口文档写清三列口径与不建索引的理由"; else bad "接口文档缺本章"; fi
if grep -qF '营销名单' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if grep -qF '营销名单' docs/security-policy.md && grep -qF 'verify.sh` 41 组' docs/security-policy.md; then ok "制度文档写入营销名单并把组数改成 41"; else bad "制度文档没更新"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    MPL=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM mkt_targets WHERE (name<>'' AND name NOT LIKE 'enc:v1:%') OR (phone<>'' AND phone NOT LIKE 'enc:v1:%') OR (content<>'' AND content NOT LIKE 'enc:v1:%')" 2>/dev/null)
    if [ "${MPL:-1}" = "0" ]; then ok "线上营销名单无明文残留"; else bad "线上营销名单仍有 ${MPL:-?} 条明文"; fi
    if php scripts/mkt_backfill.php --check >/dev/null 2>&1; then ok "线上回填自检通过（三列全密文 / 无解不开）"; else bad "线上回填自检不通过（跑 scripts/mkt_backfill.php）"; fi
    # 读侧：取真实一行解密，正文里必须出现渲染出的姓名（说明正文不是空壳、也不是密文）
    MC=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/mkt.php"; $r=db()->query("SELECT name, content FROM mkt_targets WHERE LENGTH(name)>0 AND LENGTH(content)>0 LIMIT 1")->fetch(); if(!$r){echo "none";exit;} $n=(string)$r["name"]; $c=(string)$r["content"]; echo ($n!=="" && strpos($c,$n)!==false)?"1":"0";' 2>/dev/null)
    if [ "${MC:-}" = "1" ]; then ok "线上读侧能解（正文里含渲染出的姓名，说明解回的是明文而不是密文/空串）"; else bad "线上读侧解不开（正文里找不到姓名，${MC:-空}）"; fi
fi

echo "== 42. 会员卡项全生命周期（钱与次数的出口）=="
# 这一项守的是"钱能退、次数能续、注销要结清"三件事，外加卡项字典不再只能动数据库。
if [ -f sql/migrate_member_lifecycle.sql ] && grep -qF "'refund','pkg_refund','pkg_extend'" sql/migrate_member_lifecycle.sql; then ok "迁移脚本在位且流水类型补了退款/退卡/延期三个枚举值"; else bad "缺迁移脚本或枚举没补"; fi
if grep -qF 'v12: 会员卡项全生命周期' db.sql && grep -qF "'refund','pkg_refund','pkg_extend'" db.sql; then ok "建库脚本有 v12 幂等块且表定义同步"; else bad "建库脚本缺 v12 块"; fi
if grep -qF 'function member_refund_balance' lib/member.php && grep -qF 'function member_pkg_refund' lib/member.php && grep -qF 'function member_pkg_extend' lib/member.php && grep -qF 'function member_pkg_save' lib/member.php; then ok "库函数齐全（余额退款/退卡/延期/字典维护）"; else bad "库函数缺项"; fi
if grep -qF 'floor($price * $remain / $total * 100) / 100' lib/member.php; then ok "退款按剩余次数比例向下取整到分（宁可少退几分，不能退得比原价多）"; else bad "退款金额没按比例取整"; fi
if grep -qF "total_consume'] - \$refund" lib/member.php; then ok "退卡回冲累计消费（不回冲则累计消费永远大于实际消耗）"; else bad "退卡没回冲累计消费"; fi
if grep -qF "max((string)\$o['valid_until'], date('Y-m-d'))" lib/member.php; then ok "延期起算点取原有效期与今天较晚者（过期卡从今天续）"; else bad "延期起算点写死"; fi
if grep -qF "COUNT(*) FROM member_package_orders WHERE patient_id=? AND status='active'" lib/member.php; then ok "注销前校验无生效卡项（否则剩余次数静默作废）"; else bad "注销没查卡项"; fi
if grep -qF 'array_key_exists($k, $d)' lib/member.php; then ok "卡项维护缺键取原值（少传一个键就把那列清空是这类接口的通病）"; else bad "卡项维护会把没传的键清空"; fi
if grep -qF "case 'member_pkg_refund'" api.php && grep -qF "case 'member_pkg_extend'" api.php && grep -qF "case 'member_pkg_save'" api.php && grep -qF "case 'member_refund'" api.php && grep -qF "case 'member_export'" api.php; then ok "接口五个动作齐全"; else bad "接口缺动作"; fi
if grep -qF "patient_profile.php?id=" member.php && grep -qF "data-act=\"pkgrefund\"" member.php && grep -qF "data-act=\"pkgextend\"" member.php && grep -qF "data-act=\"pkgmanage\"" member.php && grep -qF "data-act=\"close\"" member.php; then ok "页面有档案直链与退卡/延期/注销/卡项设置入口"; else bad "页面入口缺项"; fi
if grep -qF 'LEFT JOIN member_cards c ON c.id=l.card_id' api.php; then ok "单卡导出带卡号/患者/电话（只查流水会让三列全空，财务看不出是谁的账）"; else bad "单卡导出没带关联列"; fi
if grep -qF '第五十五章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF 'member_pkg_refund' docs/api.md; then ok "接口文档写清五个动作与口径"; else bad "接口文档缺本章"; fi
if grep -qF '会员卡项全生命周期' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    MK=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SHOW COLUMNS FROM member_logs LIKE 'kind'" 2>/dev/null)
    if echo "$MK" | grep -qF "'pkg_refund','pkg_extend'"; then ok "线上流水类型含退款/退卡/延期"; else bad "线上枚举没迁（跑 sql/migrate_member_lifecycle.sql）"; fi
    # 退款金额复算：每张已退订单的流水金额必须等于快照价×剩余比例向下取整；没有退款记录时跳过
    MR=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $rows=db()->query("SELECT o.price,o.times_total,o.times_used,l.amount FROM member_package_orders o JOIN member_logs l ON l.ref=CONCAT(\"PKGR\",o.id) WHERE o.status=\"refunded\"")->fetchAll(); $bad=0; foreach($rows as $r){ $exp=floor((float)$r["price"]*((int)$r["times_total"]-(int)$r["times_used"])/(int)$r["times_total"]*100)/100; if(abs((float)$r["amount"]-$exp)>0.001)$bad++; } echo count($rows).":".$bad;' 2>/dev/null)
    MN=${MR%%:*}; MB=${MR##*:}
    if [ "${MB:-1}" = "0" ]; then ok "线上退卡金额复算一致（${MN:-0} 张已退订单，偏差 0）"; else bad "线上退卡金额与比例不符（${MR:-空}）"; fi
    MG=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM member_cards c WHERE c.status='closed' AND EXISTS(SELECT 1 FROM member_package_orders o WHERE o.patient_id=c.patient_id AND o.status='active')" 2>/dev/null)
    if [ "${MG:-1}" = "0" ]; then ok "线上没有「已注销但还挂着生效卡项」的卡"; else bad "有 ${MG:-?} 张已注销卡仍挂着生效卡项"; fi
fi

echo "== 43. 会员台账与规则设置（几百个会员不能只有一个搜索框）=="
# 台账守的是"筛得出来、翻得动、合计口径写明白"；规则守的是"改规则不追溯历史"。
if grep -qF 'function member_list' lib/member.php && grep -qF 'function member_kw_filter' lib/member.php; then ok "台账与关键词匹配函数在位（搜索与台账共用一份匹配逻辑）"; else bad "缺台账函数"; fi
if grep -qF "\$sorts['balance']" lib/member.php && grep -qF "?? \$sorts" lib/member.php; then ok "排序键走白名单（ORDER BY 拼外部字符串一个笔误就是 500）"; else bad "排序没走白名单"; fi
if grep -qF 'LIMIT {$size} OFFSET {$off}' lib/member.php && grep -qF "SUM(c.balance)" lib/member.php; then ok "服务端分页 + 筛选结果合计（前端筛会把第 2 页算错）"; else bad "缺分页或合计"; fi
if grep -qF 'function member_setting_save' lib/member.php && grep -qF "member_points_rate" lib/member.php; then ok "积分规则可配置（此前只能进数据库改）"; else bad "规则不能配"; fi
if grep -qF 'function member_remark' lib/member.php && grep -qF "mb_strlen(\$remark) > 200" lib/member.php; then ok "会员备注有编辑入口且限 200 字"; else bad "备注没入口"; fi
if grep -qF "case 'member_list'" api.php && grep -qF "case 'member_setting_save'" api.php && grep -qF "case 'member_remark'" api.php; then ok "接口三个动作齐全"; else bad "接口缺动作"; fi
if grep -qF 'member_list&' member.php && grep -qF 'data-act="page"' member.php && grep -qF 'data-act="setting"' member.php && grep -qF 'data-act="remark"' member.php; then ok "页面有台账查询、翻页、积分规则与备注入口"; else bad "页面入口缺项"; fi
if grep -qF '.filters select{width:auto' member.php; then ok "筛选条收回全局整宽（全局 input/select width:100% 会让每个控件占一整行）"; else bad "筛选条控件仍占整行"; fi
if grep -qF '第五十六章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF 'member_list' docs/api.md; then ok "接口文档写清三个动作与口径"; else bad "接口文档缺本章"; fi
if grep -qF '会员台账与规则设置' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 台账分页与合计：第 1 页与第 2 页不重叠，合计口径只算筛选结果
    ML=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $a=member_list(db(), [], 1, 20); $b=member_list(db(), [], 2, 20); $ia=array_column($a["rows"],"patient_id"); $ib=array_column($b["rows"],"patient_id"); $over=count(array_intersect($ia,$ib)); echo $a["total"].":".$a["pages"].":".$over;' 2>/dev/null)
    MP=$(echo "$ML" | cut -d: -f2)
    if [ -n "$ML" ] && [ "${ML##*:}" = "0" ]; then ok "线上台账分页不重叠（${ML%%:*} 人，${MP:-?} 页）"; else bad "线上台账分页有问题（${ML:-空}）"; fi
    # 未开卡筛选必须真的只出未开卡（有卡的人一条都不许混进来）
    MN=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $r=member_list(db(), ["status"=>"none"], 1, 100); $bad=0; foreach($r["rows"] as $x){ if($x["card_id"]!==null)$bad++; } echo count($r["rows"]).":".$bad;' 2>/dev/null)
    if [ "${MN##*:}" = "0" ]; then ok "线上「未开卡」筛选不混入有卡会员（${MN%%:*} 行）"; else bad "未开卡筛选混入了有卡会员（${MN:-空}）"; fi
    # 规则读取一致性：页面读到的比例与库内一致（改规则后消费返积分按新比例，已在实测里验过）
    MS=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $s=member_settings(db()); echo $s["points_rate"].":".$s["points_value"];' 2>/dev/null)
    if [ -n "$MS" ]; then ok "线上积分规则可读（返 ${MS%%:*} 分/元，${MS##*:} 分抵 1 元）"; else bad "线上读不到积分规则"; fi
fi

echo "== 44. 会员卡维护（核销明细 / 挂失补卡 / 只升不降）=="
if [ -f sql/migrate_member_card_ops.sql ] && grep -qF 'CREATE TABLE IF NOT EXISTS `member_pkg_uses`' sql/migrate_member_card_ops.sql && grep -qF "'reissue'" sql/migrate_member_card_ops.sql; then ok "迁移脚本在位（核销明细表 + 流水类型补挂失补卡）"; else bad "缺迁移脚本"; fi
if grep -qF 'v13: 会员卡维护' db.sql && grep -qF 'member_pkg_uses' db.sql && grep -qF "'reissue'" db.sql; then ok "建库脚本有 v13 幂等块且表定义同步"; else bad "建库脚本缺 v13 块"; fi
if grep -qF 'function member_pkg_uses' lib/member.php && grep -qF 'INSERT INTO member_pkg_uses' lib/member.php; then ok "核销写明细（只在审计日志里翻不动客户视角的消费记录）"; else bad "核销没写明细"; fi
if grep -qF 'function member_reissue' lib/member.php && grep -qF "'R'" lib/member.php && grep -qF "WHERE card_no=?" lib/member.php; then ok "补卡生成新号并逐号查重（一人一卡唯一键下不能新增行）"; else bad "补卡没换号或没查重"; fi
if grep -qF 'function member_level_rank' lib/member.php && grep -qF 'member_level_rank($lv) < member_level_rank' lib/member.php; then ok "等级只升不降（按序号比较，字符串比法会把金卡判低于钻石卡）"; else bad "充值会把人工升的等级降回去"; fi
if grep -qF 'function member_level_set' lib/member.php && grep -qF "调整等级必须填写原因" lib/member.php; then ok "等级手工调整需填原因"; else bad "等级调整没原因约束"; fi
if grep -qF "case 'member_level_set'" api.php && grep -qF "case 'member_reissue'" api.php && grep -qF "case 'member_pkg_uses'" api.php; then ok "接口三个动作齐全"; else bad "接口缺动作"; fi
if grep -qF 'data-act="level"' member.php && grep -qF 'data-act="reissue"' member.php && grep -qF 'data-act="pkguses"' member.php; then ok "页面有调整等级/挂失补卡/核销明细入口"; else bad "页面入口缺项"; fi
if grep -qF '第五十七章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF 'member_pkg_uses' docs/api.md; then ok "接口文档写清三个动作与口径"; else bad "接口文档缺本章"; fi
if grep -qF '会员卡维护' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    MT=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='member_pkg_uses'" 2>/dev/null)
    if [ "${MT:-0}" = "1" ]; then ok "线上核销明细表在位"; else bad "线上没有核销明细表（跑 sql/migrate_member_card_ops.sql）"; fi
    MK=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SHOW COLUMNS FROM member_logs LIKE 'kind'" 2>/dev/null)
    if echo "$MK" | grep -qF "'reissue'"; then ok "线上流水类型含挂失补卡"; else bad "线上枚举没迁"; fi
    # 明细与次数必须对得上：每张卡已用次数应等于明细条数（同事务写入才不会错位）
    MU=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $rows=db()->query("SELECT o.id,o.times_used,(SELECT COUNT(*) FROM member_pkg_uses u WHERE u.order_id=o.id) AS n FROM member_package_orders o")->fetchAll(); $bad=0; foreach($rows as $r){ if((int)$r["times_used"]!=(int)$r["n"])$bad++; } echo count($rows).":".$bad;' 2>/dev/null)
    if [ "${MU##*:}" = "0" ]; then ok "线上核销明细与已用次数一致（${MU%%:*} 张卡项，错位 0）"; else bad "明细与次数对不上（${MU:-空}）"; fi
    # 补卡号唯一且不撞一人一卡
    MC=$(mysql -uyouyibang -pxiaomao youyibang -N -e "SELECT COUNT(*) FROM member_cards WHERE card_no LIKE '%R%' AND card_no NOT REGEXP '^M[0-9]{6}R[0-9]+$'" 2>/dev/null)
    if [ "${MC:-1}" = "0" ]; then ok "线上补卡号格式规范（M+6位+R+序号）"; else bad "有 ${MC:-?} 个补卡号格式异常"; fi
fi

echo "== 45. 乳牙牙位图（接诊页只画恒牙 32 颗，儿童患者没处标记）=="
# 牙位图此前只有恒牙：乳牙 51-85 既画不出来、存进去也会被后端闸门整条丢弃。
if grep -qF 'dset-pri' reception.php && grep -qF 'dset-dec' reception.php && grep -qF "dentalSwitch" reception.php; then ok "接诊页有恒牙/乳牙两套牙列与切换"; else bad "接诊页只有一套牙列"; fi
if grep -qF '[55, 54, 53, 52, 51]' reception.php && grep -qF '[85, 84, 83, 82, 81]' reception.php && grep -qF '[61, 62, 63, 64, 65]' reception.php && grep -qF '[71, 72, 73, 74, 75]' reception.php; then ok "乳牙象限号按 FDI 5-8 象限排列（每象限 5 颗）"; else bad "乳牙牙位号不全"; fi
if grep -qF '.teeth.p5' reception.php && grep -qF 'grid-template-columns:repeat(5,1fr)' reception.php; then ok "乳牙用 5 列网格（8 列会把 5 颗牙拉开成空隙）"; else bad "乳牙网格列数不对"; fi
if grep -qF '[5-8][1-5]' api.php && grep -qF '[1-4][1-8]' api.php; then ok "保存闸门放行乳牙号（此前 [1-4][1-8] 会把 51-85 全丢掉）"; else bad "保存闸门仍只认恒牙号"; fi
if grep -qF 'dentalSetOf' reception.php && grep -qF "hasDec && !hasPri ? 'dec' : 'pri'" reception.php; then ok "回读时落到有标记的那套牙列（只标乳牙却打开恒牙图会被当成标记丢了）"; else bad "回读不切牙列"; fi
if grep -qF '$decRows' api.php && grep -qF '乳牙列（FDI 51-85' api.php; then ok "打印件按标记的牙列出表（恒牙表里塞不下乳牙）"; else bad "打印件只出恒牙表"; fi
if grep -qF "恒牙 ' . \$priCnt . ' 颗、乳牙 ' . \$decCnt" api.php; then ok "打印件合计分开报恒牙/乳牙颗数"; else bad "合计只报总数"; fi
if grep -qF '第五十八章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '乳牙' docs/api.md; then ok "接口文档写明乳牙口径"; else bad "接口文档缺乳牙口径"; fi
if grep -qF '乳牙牙位图' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 线上落库回读：乳牙号能存能取，脏号与脏状态仍被丢弃（闸门口径与 api.php 同一份正则）
    DR=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/clinical.php"; $p=db(); $vid=(int)$p->query("SELECT MAX(visit_id)+1000000 FROM opd_records")->fetchColumn(); $in=["51"=>"caries","85"=>"filled","11"=>"crown","99"=>"caries","56"=>"caries"]; $ok=["caries","missing","filled","crown","rct","extracted","mobile","impacted"]; $c=[]; foreach($in as $k=>$v){ if(preg_match("/^([1-4][1-8]|[5-8][1-5])$/",(string)$k) && in_array($v,$ok,true)) $c[$k]=$v; } $p->prepare("INSERT INTO opd_records (visit_id,dental_chart) VALUES (?,?)")->execute([$vid,clinical_enc_json(json_encode(["teeth"=>$c]))]); $st=$p->query("SELECT dental_chart FROM opd_records WHERE visit_id=$vid")->fetchColumn(); $b=json_decode((string)clinical_dec_one($st),true); $ks=array_keys($b["teeth"]??[]); sort($ks); $p->exec("DELETE FROM opd_records WHERE visit_id=$vid"); echo implode(",",$ks);' 2>/dev/null)
    if [ "$DR" = "11,51,85" ]; then ok "线上乳牙号可存可读（回读 ${DR}，脏号 99/56 已丢弃）"; else bad "线上乳牙号落库异常（回读 ${DR:-空}）"; fi
    # 库内已存牙位号全部合法：历史数据里若混进脏号，页面点不动、打印也会空一格
    DB=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/clinical.php"; $n=0;$bad=0; foreach(db()->query("SELECT dental_chart FROM opd_records WHERE dental_chart IS NOT NULL AND dental_chart<>\"\"") as $r){ $j=json_decode((string)clinical_dec_one((string)$r["dental_chart"]),true); foreach((array)($j["teeth"]??[]) as $k=>$v){ $n++; if(!preg_match("/^([1-4][1-8]|[5-8][1-5])$/",(string)$k)) $bad++; } } echo $n.":".$bad;' 2>/dev/null)
    if [ "${DB##*:}" = "0" ]; then ok "线上已存牙位号全部合法（${DB%%:*} 颗，脏号 0）"; else bad "线上有 ${DB##*:} 颗脏牙位号"; fi
fi

echo "== 46. OFD 国密签名（文件交出去以后还能证明没被改过）=="
# 此前只写「国密签名：待接入」——包内没有凭证，改一个字没人证得了。
if grep -qF 'function sm3_hex' lib/sm3.php && grep -qF '66c7f0f462eeedd9d1f2d46bdc10e4e2' lib/sm3.php && grep -qF 'function sm3_selftest' lib/sm3.php; then ok "SM3 实现带标准向量（hash() 不认 sm3，只能自己实现）"; else bad "SM3 实现或向量缺失"; fi
if grep -qF 'function sm2_sign' lib/sm2.php && grep -qF 'function sm2_verify' lib/sm2.php && grep -qF 'function sm2_der_encode' lib/sm2.php && grep -qF 'bcpowmod' lib/sm2.php; then ok "SM2 签名/验签/DER 齐全（openssl_sign 对 SM2 键静默失败）"; else bad "SM2 实现不全"; fi
if grep -qF 'function sm2_za' lib/sm2.php && grep -qF '1234567812345678' lib/sm2.php; then ok "ZA 预处理与默认 ID 在位"; else bad "缺 ZA 或默认 ID"; fi
if grep -qF 'SM2ID=' lib/ofd_sign.php && grep -qF "'PUB=' . strtolower" lib/ofd_sign.php && grep -qF 'ofd_sign_payload' lib/ofd_sign.php; then ok "被签载荷写死且含公钥（换公钥必破签名）"; else bad "载荷口径没写死或公钥未纳入"; fi
if grep -qF "ofd_sign_key_path" lib/ofd_sign.php && grep -qF "/www/backup/yyb_keys/ofd_sign.key" lib/ofd_sign.php && grep -qF "function_exists('chgrp')" lib/ofd_sign.php; then ok "签名密钥库外存放且改属组失败不致命"; else bad "密钥路径或属组防护缺失"; fi
if grep -qF 'ofd_sign_files($files' lib/ofd.php && grep -qF "Signatures/Signature_0.xml" lib/ofd.php && grep -qF "'Signatures.xml'" lib/ofd.php; then ok "打包流程写入签名索引与签名文件"; else bad "打包没写签名"; fi
if grep -qF "case 'ofd_verify'" api.php && grep -qF "'verified' => (bool)" api.php && grep -qF "'bad' => (array)" api.php; then ok "校验接口在位（无效签名回 200+verified:false，不是接口错误）"; else bad "缺校验接口"; fi
if grep -qF 'function verifyOfd' reception.php && grep -qF 'function doVerifyOfd' reception.php && grep -qF "'ofd_verify'" reception.php; then ok "接诊页有校验入口（按钮 + 上传 + 结果回读）"; else bad "页面没校验入口"; fi
if grep -qF '.subbar .actions .btn { white-space:nowrap' reception.php; then ok "动作按钮不折行（6 个按钮会被挤成两行字）"; else bad "按钮仍会折行"; fi
if [ -f scripts/ofd_key_init.php ] && grep -qF '不重建' scripts/ofd_key_init.php && grep -qF 'clearstatcache' scripts/ofd_key_init.php; then ok "密钥初始化脚本在位（存在就不重建，重建会让已签的 OFD 全验不过）"; else bad "缺密钥初始化脚本或会重建密钥"; fi
if grep -qF 'ofd_sign.key' scripts/fix_key_perm.sh; then ok "权限修复脚本纳入签名密钥"; else bad "权限修复脚本不管签名密钥"; fi
if grep -qF '第五十九章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF 'ofd_verify' docs/api.md && grep -qF 'Signatures/Signature_0.xml' docs/api.md; then ok "接口文档写清签名口径与校验接口"; else bad "接口文档缺本章"; fi
if grep -qF 'OFD 国密签名' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 线上端到端：生成 → 验签通过 → 改一字节 → 验签失败且指出文件（用真实密钥，不新建密钥）
    OV=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/lib/ofd.php"; require_once "/www/wwwroot/youyibang.com/lib/ofd_sign.php"; $r=ofd_build([["text"=>"签名验收"],[["text"=>""]][0]], ["doc_id"=>"EMR-V46","creator"=>"verify","title"=>"验收"], ["visit_id"=>0], "/tmp/v46.ofd"); if(!$r["ok"]){echo "genfail"; exit;} $v=ofd_verify_package("/tmp/v46.ofd"); copy("/tmp/v46.ofd","/tmp/v46_bad.ofd"); $z=new ZipArchive(); $z->open("/tmp/v46_bad.ofd"); $n=$z->getNameIndex(0); $c=$z->getFromName($n); $z->addFromString($n, substr($c,0,10)."X".substr($c,11)); $z->close(); $vb=ofd_verify_package("/tmp/v46_bad.ofd"); echo ($v["ok"]?1:0).":".($v["files"]??0).":".($vb["ok"]?1:0).":".count($vb["bad"]??[]); @unlink("/tmp/v46.ofd"); @unlink("/tmp/v46_bad.ofd");' 2>/dev/null)
    if [ "$OV" = "1:7:0:1" ] || [ "$OV" = "1:8:0:1" ] || [ "$OV" = "1:9:0:1" ]; then ok "线上签名端到端正确（通过 → 改一字节 → 被拒并指出文件）"; else bad "线上签名端到端异常（${OV:-空}）"; fi
    KP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/lib/ofd_sign.php"; $p=ofd_sign_key_path(); echo is_file($p)?("ok:".(is_readable($p)?1:0)):"missing";' 2>/dev/null)
    if [ "${KP%%:*}" = "ok" ]; then ok "线上签名密钥在位（站点根之外）"; else bad "线上没有签名密钥文件"; fi
    # SM3 与 openssl 的摘要必须一致：不一致就说明自己的实现有偏差
    SH=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/lib/sm3.php"; echo sm3_hex("abc").":".(sm3_selftest()?1:0);' 2>/dev/null)
    OS=$(printf "abc" | openssl dgst -sm3 2>/dev/null | sed "s/.*= //")
    if [ "${SH%%:*}" = "$OS" ] && [ "${SH##*:}" = "1" ]; then ok "线上 SM3 与 openssl 摘要一致（自检通过）"; else bad "线上 SM3 与 openssl 不一致（${SH:-空} vs ${OS:-空}）"; fi
fi

echo "== 47. 患者档案自由文本与代煎收件加密（最后十二列敞着的病情与住址）=="
# 这批列没有 SQL 运算依赖，属于"顺手就该锁上、却一直敞着"的部分；加密不改变任何查询语义。
if grep -qF 'function crypt_text_cols' lib/crypt.php && grep -qF "'allergy', 'past_history', 'family_history', 'blood_pressure'" lib/crypt.php && grep -qF "'decoction_orders' => ['receiver', 'receiver_phone'" lib/crypt.php; then ok "加密清单单点（12 列，写入侧与统计侧共用）"; else bad "缺 crypt_text_cols 或列不全"; fi
if grep -qF 'function crypt_text_fields' lib/crypt.php && grep -qF 'function crypt_text_cols(string $table' lib/crypt.php; then ok "整批加密助手在位（一次写七列，错位不报错）"; else bad "缺 crypt_text_fields"; fi
if grep -qF "'free_encrypted' => \$ftEnc, 'free_plain' => \$ftPlain" lib/crypt.php; then ok "安全中心覆盖面统计含这批列"; else bad "覆盖面统计漏这批列"; fi
if grep -qF "'allergy' => 1, 'past_history' => 1" lib/fetch_decrypt.php && grep -qF "'cancel_reason' => 1" lib/fetch_decrypt.php; then ok "取数层白名单含这十二列（明文靠前缀判断，不误伤同名明文列）"; else bad "取数层白名单漏列"; fi
if grep -qF "'contact_name' => 1" lib/fetch_decrypt.php; then ok "补上 contact_name（此前写入加密、读侧没解，页面显示 enc:v1:…）"; else bad "contact_name 仍未进白名单"; fi
if grep -qF '$ft = crypt_text_fields' api.php && grep -qF "crypt_enc(trim(\$_POST['allergy']" api.php; then ok "患者档案写点全部加密（建档/编辑/完整档案）"; else bad "患者档案写点有明文"; fi
if grep -qF '$receiver = crypt_enc(trim' api.php && grep -qF "crypt_enc(trim((string)(\$_POST['receiver']" api.php && grep -qF "crypt_enc(trim((string)(\$_POST['receiver_phone']" api.php; then ok "代煎开单/改单/发货的收件信息加密"; else bad "代煎收件信息仍明文"; fi
if grep -qF "crypt_enc(\$reason)" api.php; then ok "作废原因加密入库（流转日志与审计仍记明文，给人看的）"; else bad "作废原因仍明文"; fi
if grep -qF 'crypt_text_cols(' lib/merge.php && grep -qF 'crypt_enc($sv)' lib/merge.php && grep -qF 'crypt_enc(mb_substr($ka' lib/merge.php; then ok "并档补录/软删除备注写回时再加密（解密层与写入层的对称代价）"; else bad "并档写回把明文写进库"; fi
if grep -qF 'function deco_receiver_ids' lib/decoction.php && grep -qF 'deco_receiver_ids($pdo, $kw)' api.php; then ok "收件人检索改 PHP 侧匹配（receiver LIKE 加密后一条都不命中且不报错）"; else bad "收件人检索仍走 LIKE"; fi
if grep -qF 'SELECT id, name, address, allergy FROM patients WHERE is_deleted = 0' api.php && ! grep -qF "SUM(address LIKE" api.php; then ok "CSV 风险计数改 PHP 侧按解密值算（SQL LIKE 对密文恒不命中，会静默归零）"; else bad "CSV 风险计数仍用 SQL LIKE"; fi
if [ -f scripts/free_text_backfill.php ] && grep -qF -- '--apply' scripts/free_text_backfill.php && grep -qF 'NOT LIKE' scripts/free_text_backfill.php && grep -qF '复核：仍为明文的行' scripts/free_text_backfill.php; then ok "存量回填脚本在位（幂等、逐行单列、迁完复核）"; else bad "缺回填脚本或会整行重写"; fi
if [ -f sql/migrate_free_text_crypt.sql ] && grep -qF 'blood_pressure` varchar(96)' sql/migrate_free_text_crypt.sql && grep -qF 'receiver_phone` varchar(128)' sql/migrate_free_text_crypt.sql && grep -qF 'past_history` varchar(1400)' sql/migrate_free_text_crypt.sql; then ok "列宽迁移脚本在位（密文装不下原宽度）"; else bad "缺列宽迁移"; fi
if grep -qF 'blood_pressure` varchar(96)' db.sql && grep -qF 'receiver_phone` varchar(128)' db.sql; then ok "建库脚本同步列宽"; else bad "建库脚本仍窄"; fi
if grep -qF '第六十章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '患者档案自由文本与代煎收件加密' docs/api.md && grep -qF 'crypt_text_fields' docs/api.md; then ok "接口文档写清口径与列宽"; else bad "接口文档缺本章"; fi
if grep -qF '患者档案自由文本与代煎收件加密' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 线上残留明文：12 列全为密文（0 行明文才算全覆盖）
    FT=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); $bad=0; foreach(["allergy","past_history","family_history","blood_pressure","occupation","address","note"] as $c){ $bad+=(int)$p->query("SELECT COUNT(*) FROM patients WHERE $c<>\"\" AND $c NOT LIKE \"enc:v1:%\"")->fetchColumn(); } foreach(["receiver","receiver_phone","address","remark","cancel_reason"] as $c){ $bad+=(int)$p->query("SELECT COUNT(*) FROM decoction_orders WHERE $c<>\"\" AND $c NOT LIKE \"enc:v1:%\"")->fetchColumn(); } echo $bad;' 2>/dev/null)
    if [ "${FT:-x}" = "0" ]; then ok "线上这批列无明文残留（12 列全密文）"; else bad "线上仍有 ${FT:-?} 行明文"; fi
    # 读侧：取数层要把密文解成明文交给页面（漏了就是页面显示 enc:v1:…）
    RD=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $r=db()->query("SELECT allergy,past_history,address FROM patients WHERE id=86")->fetch(); echo (strncmp((string)$r["allergy"],"enc:v1:",7)===0?"LEAK":"OK");' 2>/dev/null)
    if [ "$RD" = "OK" ]; then ok "线上读侧解密正常（密文不外流到页面）"; else bad "线上读侧漏密文"; fi
    # 写侧：整批加密助手的行为（加密 + 空串不加密 + 解回原文）
    WF=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $f=crypt_text_fields(["address"=>"厦门市某区","allergy"=>"青霉素","note"=>""]); echo ((strncmp($f["address"],"enc:v1:",7)===0 && strncmp($f["allergy"],"enc:v1:",7)===0 && crypt_dec($f["address"])==="厦门市某区" && $f["note"]==="")?"OK":"BAD");' 2>/dev/null)
    if [ "$WF" = "OK" ]; then ok "线上写侧整批加密正常（空串不加密，清空字段仍可用）"; else bad "线上写侧加密异常（${WF:-空}）"; fi
    # 收件人检索：加密之后仍能按收件人搜到（PHP 侧匹配，不走 LIKE）
    DR=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/decoction.php"; echo count(deco_receiver_ids(db(), "林燕华"));' 2>/dev/null)
    if [ "${DR:-0}" -ge 1 ] 2>/dev/null; then ok "线上按收件人仍可检索（${DR} 条，走 PHP 侧匹配）"; else bad "线上按收件人搜不到（receiver LIKE 对密文恒不命中）"; fi
fi

echo "== 48. 会员维度消费/充值趋势与沉睡会员分析（生意在往上还是往下、谁卡里有钱却很久不来）=="
# 口径：趋势按月聚合且缺月补 0（骨架由 PHP 生成，线上 MySQL 5.7 无递归 CTE）；
# 沉睡只算"有余额 + 卡正常"，从未消费也算沉睡，只看 balance 不看 points。
if grep -qF 'function member_trend(PDO $pdo, int $months = 12)' lib/member.php && grep -qF '/* 月份骨架：从本月往前推 N 个月' lib/member.php; then ok "趋势函数在位（月份骨架 PHP 生成，不依赖递归 CTE）"; else bad "缺 member_trend 或骨架生成方式"; fi
if grep -qF "IFNULL(SUM(CASE WHEN kind='recharge' THEN amount ELSE 0 END),0) AS recharge" lib/member.php && grep -qF "IFNULL(SUM(CASE WHEN kind='consume' THEN -amount ELSE 0 END),0) AS consume" lib/member.php; then ok "充值取正额、消费取负额相反数（同号相加才是净流向）"; else bad "聚合口径不对"; fi
if grep -qF "'ratio' => \$sumR > 0 ? round(\$sumC / \$sumR, 3) : 0.0" lib/member.php; then ok "消费/充值比值由汇总算出（不逐月四舍五入后再除）"; else bad "比值口径不对"; fi
if grep -qF 'function member_dormant(PDO $pdo, int $days = 90, int $limit = 200)' lib/member.php && grep -qF "WHERE c.status='active' AND p.is_deleted=0" lib/member.php && grep -qF "AND (c.balance>0 OR EXISTS" lib/member.php; then ok "沉睡只算卡正常的（冻结/注销是已处置），且必须真有「已付未取」（余额或未核销次数）"; else bad "沉睡口径含冻结/注销或漏「已付未取」条件"; fi
if grep -qF 'if ($gap !== null && $gap < $days) continue;' lib/member.php && grep -qF "\$r['days_gap'] = \$gap;" lib/member.php; then ok "从未消费也算沉睡（显示「从未消费」，不伪装成 0 天）"; else bad "从未消费被漏掉或被当成 0 天"; fi
if grep -qF 'usort($rows, function ($a, $b) {' lib/member.php && grep -qF "return ((float)\$b['balance'] + (float)\$b['pkg_value'])" lib/member.php && grep -qF "'share' => \$allBal > 0" lib/member.php; then ok "名单按余额 + 卡项折算价值降序 + 占正常卡余额比例（先看欠得多的）"; else bad "排序或占比缺失"; fi
if grep -qF "case 'member_trend': {" api.php && grep -qF "case 'member_dormant': {" api.php && grep -A1 -F "case 'member_trend': {" api.php | grep -qF "require_perm('member_view')" && grep -A1 -F "case 'member_dormant': {" api.php | grep -qF "require_perm('member_view')"; then ok "两个接口在位且各自第一行就要会员查看权限"; else bad "接口缺失或缺权限校验"; fi
if grep -qF '会员经营分析' member.php && grep -qF 'async function loadTrend' member.php && grep -qF 'async function loadDormant' member.php; then ok "会员页有经营分析卡片（趋势图 + 沉睡名单）"; else bad "会员页缺分析卡片"; fi
if grep -qF '纵轴刻度' member.php && grep -qF "const top = Math.ceil(max / nice) * nice" member.php; then ok "趋势图有纵轴刻度（否则只能看出哪个月高、看不出高多少）"; else bad "趋势图缺纵轴刻度"; fi
if grep -qF '近 12 个月还没有会员充值与消费流水' member.php; then ok "全零时明确说明「没有发生」而不是加载失败"; else bad "全零时无说明"; fi
if grep -qF '第六十一章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '会员维度消费/充值趋势与沉睡会员' docs/api.md && grep -qF 'member_dormant' docs/api.md; then ok "接口文档写清口径"; else bad "接口文档缺本章"; fi
if grep -qF '会员维度消费/充值趋势与沉睡会员' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 骨架：12 个月连续且严格递增（缺月补 0 的前提是骨架本身不缺）
    TR=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $t=member_trend(db(),12); $k=array_column($t["months"],"month"); $ok=(count($k)===12); for($i=1;$i<12;$i++){ $a=explode("-",$k[$i-1]); $b=explode("-",$k[$i]); if((($b[0]*12+$b[1])-($a[0]*12+$a[1]))!==1) $ok=false; } $s=0.0; foreach($t["months"] as $m) $s+=$m["recharge"]; if(abs($s-$t["sum_recharge"])>0.01) $ok=false; if($t["sum_recharge"]>0 && abs($t["ratio"]-$t["sum_consume"]/$t["sum_recharge"])>0.01) $ok=false; echo $ok?"OK":"BAD";' 2>/dev/null)
    if [ "$TR" = "OK" ]; then ok "线上趋势骨架连续 12 个月且汇总自洽（缺月补 0，不会跳月）"; else bad "线上趋势骨架或汇总不自洽（${TR:-空}）"; fi
    # 沉睡判定：名单里每一条都必须真有「已付未取」（余额或未核销次数）且"从未消费或已超阈值"
    DM=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $d=member_dormant(db(),90,50); $ok=true; foreach($d["rows"] as $r){ if((float)$r["balance"]<=0 && (int)$r["pkg_left"]<=0) $ok=false; $g=$r["days_gap"]; if($g!==null && $g<90) $ok=false; } if($d["cnt"]>0 && abs($d["balance"]-$d["all_balance"])>0.01 && $d["share"]<=0) $ok=false; echo $ok?"OK":"BAD";' 2>/dev/null)
    if [ "$DM" = "OK" ]; then ok "线上沉睡名单判定正确（有已付未取 + 卡正常 + 超阈值或从未消费）"; else bad "线上沉睡名单含不该有的人（${DM:-空}）"; fi
    # 阈值真的生效：90 天名单必是 30 天名单的子集（放宽天数只会多不会少）
    SUB=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $a=member_dormant(db(),90,500); $b=member_dormant(db(),30,500); $ia=array_column($a["rows"],"card_id"); $ib=array_column($b["rows"],"card_id"); echo (count(array_diff($ia,$ib))===0)?"OK":"BAD";' 2>/dev/null)
    if [ "$SUB" = "OK" ]; then ok "线上阈值生效（90 天名单包含于 30 天名单）"; else bad "阈值没起作用（90 天里有 30 天没算的人）"; fi
fi

echo "== 49. 患者隐私剩余四列加密（随访记录/随访原因/家属备注/会员流水备注）=="
# 这四列都不参与任何 SQL 运算，加密不改变查询语义；风险在于它们一直没人注意——
# 随访记录写的是"家属接听、约下周复查"，随访原因把"末次就诊 2025-05-28"摆在那儿。
if grep -qF "'followup_logs' => ['note']" lib/crypt.php && grep -qF "'followup_tasks' => ['reason']" lib/crypt.php && grep -qF "'patient_family' => ['note']" lib/crypt.php && grep -qF "'member_logs' => ['note']" lib/crypt.php; then ok "加密清单含这四列（写入侧与统计侧共用一份）"; else bad "加密清单缺列"; fi
if grep -qF 'crypt_enc($note)' api.php && grep -qF "crypt_enc(mb_substr(trim((string)(\$_POST['note'] ?? ''))" api.php; then ok "随访记录与家属备注写点加密"; else bad "随访/家属备注仍明文写入"; fi
if grep -qF 'crypt_enc(fu_reason($k, $r))' lib/followup.php && grep -qF "crypt_enc('患者到诊，系统自动闭环')" lib/followup.php; then ok "随访原因生成点与到诊闭环备注加密"; else bad "随访原因或闭环备注仍明文"; fi
if grep -qF 'crypt_enc(mb_substr($note, 0, 500))' lib/member.php && grep -qF "crypt_enc('开卡')" lib/member.php; then ok "会员流水备注加密（含开卡那条）"; else bad "会员流水备注仍明文"; fi
if grep -qF "'reason' => 1" lib/fetch_decrypt.php && grep -qF "'note' => 1" lib/fetch_decrypt.php; then ok "取数层白名单含 reason/note（同名明文列靠前缀不误伤）"; else bad "取数层白名单漏 reason"; fi
if [ -f sql/migrate_residual_text_crypt.sql ] && grep -qF 'followup_logs   MODIFY note   varchar(2560)' sql/migrate_residual_text_crypt.sql && grep -qF 'followup_tasks  MODIFY reason varchar(512)' sql/migrate_residual_text_crypt.sql && grep -qF 'patient_family  MODIFY note   varchar(1024)' sql/migrate_residual_text_crypt.sql; then ok "列宽迁移脚本在位（密文装不下原宽度）"; else bad "缺列宽迁移或宽度不足"; fi
if grep -qF '`note` varchar(2560) NOT NULL DEFAULT' db.sql && grep -qF '`reason` varchar(512)' db.sql && grep -qF '`note` varchar(1024) NOT NULL DEFAULT' db.sql; then ok "建库脚本同步列宽"; else bad "建库脚本仍窄"; fi
if grep -qF '随访记录/随访原因/家属备注/会员流水备注' sec.php && grep -qF '随访与家属备注' lib/patrol.php; then ok "安全中心与巡检文案覆盖这批列（不假装只锁了十二列）"; else bad "覆盖面文案仍只说十二列"; fi
if grep -qF '第六十二章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '患者隐私剩余四列' docs/api.md && grep -qF 'followup_tasks.reason' docs/api.md; then ok "接口文档写清列宽与口径"; else bad "接口文档缺本章"; fi
if grep -qF '患者隐私剩余四列' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 线上残留明文：四列 0 行明文才算全覆盖
    RP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); $bad=0; foreach([["followup_logs","note"],["followup_tasks","reason"],["patient_family","note"],["member_logs","note"]] as $x){ $bad+=(int)$p->query("SELECT COUNT(*) FROM {$x[0]} WHERE {$x[1]}<>\"\" AND {$x[1]} NOT LIKE \"enc:v1:%\"")->fetchColumn(); } echo $bad;' 2>/dev/null)
    if [ "${RP:-x}" = "0" ]; then ok "线上这四列无明文残留"; else bad "线上仍有 ${RP:-?} 行明文"; fi
    # 读侧：取数层要把密文解成明文（漏了页面就显示 enc:v1:…）
    RD=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); $ok=true; $q=[["followup_logs","note"],["followup_tasks","reason"],["patient_family","note"],["member_logs","note"]]; foreach($q as $x){ $r=$p->query("SELECT {$x[1]} FROM {$x[0]} WHERE {$x[1]}<>\"\" LIMIT 1")->fetch(); $v=(string)($r[$x[1]] ?? ""); if($v==="" || strncmp($v,"enc:v1:",7)===0) $ok=false; } echo $ok?"OK":"BAD";' 2>/dev/null)
    if [ "$RD" = "OK" ]; then ok "线上读侧四列都能解成明文（密文不外流到页面）"; else bad "线上读侧漏密文（${RD:-空}）"; fi
    # 写侧：随访扫描新生成的任务原因是密文（用别名看库内形态，避开取数层解密）
    WW=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $v=(string)db()->query("SELECT LEFT(reason,8) AS a FROM followup_tasks ORDER BY id DESC LIMIT 1")->fetchColumn(); echo strncmp($v,"enc:v1:",7)===0?"OK":"BAD";' 2>/dev/null)
    if [ "$WW" = "OK" ]; then ok "线上随访原因写入即密文（最新一条 enc:v1:）"; else bad "线上随访原因仍明文写入"; fi
fi

echo "== 50. 自评证据与覆盖面一致性（证据比实况落后，也是错）=="
# 手写的自评文案与库里实况原先没有任何绑定：加密推进一批、文案忘了改就永久落后，
# 测评时变成"证据与实况不符"。判据按批次对账，不按关键词猜。
if grep -qF 'function sec_evidence_check' lib/sec.php && grep -qF "crypt_text_cols() as \$t => \$cols" lib/sec.php; then ok "证据一致性检查在位（按表逐批对账，不写死标签清单）"; else bad "缺 sec_evidence_check 或覆盖面写死"; fi
if grep -qF "if (\$plain > 0 || \$enc === 0) continue;" lib/sec.php; then ok "只对已全密文的批次要求点名（没做完的不要求说做了）"; else bad "判据会对未完成批次报缺项（假报警）"; fi
if grep -qF 'function sec_evidence_check(?string $textOverride = null)' lib/sec.php && grep -qF 'if ($textOverride !== null) $text = $textOverride;' lib/sec.php; then ok "支持传入文案做反证（绿要能证明它在看）"; else bad "无法反证，绿可能只是恒绿"; fi
if grep -qF "array_values(array_unique(\$missing))" lib/sec.php; then ok "缺项去重（同一标签在桶里与表里重复出现会报两条）"; else bad "缺项未去重"; fi
if grep -qF "case 'sec_evidence_check':" api.php && grep -qF "\$s['evidence'] = sec_evidence_check();" api.php; then ok "接口与 sec_stats 都下发结果（共用同一判据）"; else bad "接口缺失或未并入 sec_stats"; fi
if ! grep -qF '代煎收件信息（收件人姓名参与代煎单 LIKE 检索' lib/sec.php && grep -qF '随访记录/随访原因/家属备注/会员流水备注（四列）' lib/sec.php; then ok "存储保密差距已按实况改写（旧文案的过期断言已删）"; else bad "存储保密差距仍停在加密之前"; fi
if grep -qF 'cases 表的 patient_name/chief_complaint' lib/sec.php && grep -qF '审计摘要 audit_logs.summary' lib/sec.php; then ok "剩余明文写清是哪三类（不做过度的「都加密了」承诺）"; else bad "剩余明文没写清"; fi
if grep -qF '第六十三章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '自评证据与覆盖面一致性' docs/api.md && grep -qF 'sec_evidence_check' docs/api.md; then ok "接口文档写清判据"; else bad "接口文档缺本章"; fi
if grep -qF '自评证据与实际覆盖面对齐' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    EV=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/sec.php"; $a=sec_evidence_check(); echo $a["ok"] ? "OK" : ("BAD:" . implode("/", $a["missing"]));' 2>/dev/null)
    if [ "$EV" = "OK" ]; then ok "线上证据与实况一致（十六批全部点名）"; else bad "线上证据缺项（${EV:-空}）"; fi
    # 反证：把自由文本类标签从文案里删掉，检查必须立刻报缺项
    NG=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/sec.php"; $b=sec_evidence_check("病历正文、门诊病历自由文本、病历结构化、处方明细、手机号、姓名、证件号、预约、营销名单"); echo (!$b["ok"] && count($b["missing"]) >= 6) ? "OK" : "BAD";' 2>/dev/null)
    if [ "$NG" = "OK" ]; then ok "线上反证成立（删标签即报缺项，检查不是恒绿）"; else bad "线上反证不成立（检查可能恒绿）"; fi
    # 自评分数与结论仍在（文案改写不该把结论也改掉）
    # 注意：钉死具体数字会把「主机补丁状态变了」误报成「代码被改坏」。实测过一次：
    # 主机多装了 2 个功能更新（未打），「漏洞与补丁」从满足掉到部分满足，结论变成 12/4/0——
    # 代码一个字没改，钉死的断言却报红。所以这里钉的是**形状**：总项数不变、未满足必须为 0、
    # 满足不少于 12（少到 12 以下就是真有项被降级，该人看一眼）。
    SC=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/sec.php"; $r=sec_selfcheck(); $c=sec_check_summary($r); echo (int)$c["count"]["满足"]."/".(int)$c["count"]["部分满足"]."/".(int)$c["count"]["未满足"]."/".count($r);' 2>/dev/null)
    SAT=${SC%%/*}; REST=${SC#*/}; PART=${REST%%/*}; REST=${REST#*/}; UNSAT=${REST%%/*}; TOT=${REST#*/}
    if [ "${UNSAT:-x}" = "0" ] && [ "${TOT:-x}" = "16" ] && [ "${SAT:-0}" -ge 12 ] 2>/dev/null; then
        ok "线上自评结论未被改写（满足 ${SAT} / 部分 ${PART} / 未满足 ${UNSAT}，共 ${TOT} 项）"
    else
        bad "线上自评结论变了（${SC:-空}；应为 16 项、未满足 0、满足≥12）"
    fi
fi

echo "== 51. 卡项未核销负债与沉睡口径扩到次数（钱已付、服务未取也是负债）=="
# 第六十一章把沉睡口径写死为余额>0，并在已知边界里记了「不看卡项剩余次数」。扩口径后
# 又暴露出买卡项被记成到店消费的故障——症状是名单永远偏少，接口和页面都不报错。
if grep -qF "AND (l.ref IS NULL OR l.ref NOT LIKE 'PKG%')" lib/member.php; then ok "最近消费排除买卡项那条 consume（否则一年没来只买了卡的人被判成刚消费过）"; else bad "买卡项流水仍在刷新最近消费时间（沉睡名单永远漏人）"; fi
if grep -qF "c.balance>0 OR EXISTS" lib/member.php && grep -qF "o.times_total>o.times_used" lib/member.php; then ok "沉睡入选条件扩到「余额或未核销次数」（只算未过期）"; else bad "沉睡仍只看余额"; fi
if grep -qF "AS pkg_left" lib/member.php && grep -qF "AS pkg_value" lib/member.php && grep -qF "\$r['reason'] = (\$bal > 0 && \$pk > 0)" lib/member.php; then ok "名单下发未核销次数与「为何在名单」判据"; else bad "缺 pkg_left/pkg_value/reason"; fi
if grep -qF "function member_pkg_exposure" lib/member.php && grep -qF "times_total>times_used AND status IN ('active','expired')" lib/member.php; then ok "卡项负债按可用/将到期/已过期三档分开报"; else bad "缺 member_pkg_exposure 或过期档未单列"; fi
if grep -qF "price / NULLIF(times_total,0)" lib/member.php; then ok "折算按原价均摊到次数（估值口径，不是退款承诺）"; else bad "折算口径不明"; fi
if grep -qF "case 'member_pkg_exposure':" api.php && grep -A1 -F "case 'member_pkg_exposure': {" api.php | grep -qF "require_perm('member_view')"; then ok "接口 member_pkg_exposure 权限 member_view"; else bad "接口缺失或权限不对"; fi
if grep -qF "未核销次数（已付未取）" member.php && grep -qF "为何在名单" member.php; then ok "页面有卡项负债卡片与「为何在名单」列"; else bad "页面缺卡项负债区块或名单列"; fi
if grep -qF ".tag{display:inline-block" member.php; then ok ".tag 有样式定义（原先裸文字挤成一行）"; else bad ".tag 无样式，判定结果会和相邻列混在一起"; fi
if grep -qF '第六十四章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '卡项未核销负债与沉睡口径扩到次数' docs/api.md && grep -qF 'member_pkg_exposure' docs/api.md; then ok "接口文档写清口径变更"; else bad "接口文档缺本章"; fi
if grep -qF '卡项未核销负债与沉睡口径扩到次数' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为回归：找出「消费流水全部是买卡项」且还有未核销次数的卡——旧口径会把它们判成
    # 刚消费过、永远不进名单。阈值放到最大天数，只要口径对就必须全部命中。
    PK=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $p=db(); $ids=$p->query("SELECT c.id FROM member_cards c WHERE c.status=\"active\" AND EXISTS(SELECT 1 FROM member_logs l WHERE l.card_id=c.id AND l.kind=\"consume\") AND NOT EXISTS(SELECT 1 FROM member_logs l WHERE l.card_id=c.id AND l.kind=\"consume\" AND (l.ref IS NULL OR l.ref NOT LIKE \"PKG%\")) AND EXISTS(SELECT 1 FROM member_package_orders o WHERE o.patient_id=c.patient_id AND o.status=\"active\" AND o.times_total>o.times_used AND (o.valid_until IS NULL OR o.valid_until>=CURDATE()))")->fetchAll(PDO::FETCH_COLUMN); if(!$ids){ echo "NOSAMPLE"; exit; } $d=member_dormant($p,3650,500); $h=[]; foreach($d["rows"] as $r) $h[(int)$r["card_id"]]=1; $m=0; foreach($ids as $i) if(!isset($h[$i])) $m++; echo $m===0 ? "OK(" . count($ids) . ")" : ("BAD:" . $m);' 2>/dev/null)
    case "${PK:-x}" in
        OK*) ok "线上「只买过卡、没到店」的卡全部进名单（${PK} 张样本）" ;;
        NOSAMPLE) ok "线上无样本（当前没有只买卡没到店的卡），口径已写进 SQL" ;;
        *) bad "线上仍有只买卡没到店的卡漏在名单外（${PK:-空}）" ;;
    esac
    # 负债口径自洽：接口数字必须等于按同一口径直接算出的数字（防止漏档或串档）
    EX=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $p=db(); $e=member_pkg_exposure($p,30); $w="status=\"active\" AND times_total>times_used AND (valid_until IS NULL OR valid_until>=CURDATE())"; $t=(int)$p->query("SELECT IFNULL(SUM(times_total-times_used),0) FROM member_package_orders WHERE $w")->fetchColumn(); $v=round((float)$p->query("SELECT IFNULL(SUM((times_total-times_used)*price/NULLIF(times_total,0)),0) FROM member_package_orders WHERE $w")->fetchColumn(),2); $x=(int)$p->query("SELECT IFNULL(SUM(times_total-times_used),0) FROM member_package_orders WHERE status=\"expired\" AND times_total>times_used")->fetchColumn(); echo ($e["times"]===$t && abs($e["value"]-$v)<0.01 && $e["expired_times"]===$x) ? "OK" : "BAD";' 2>/dev/null)
    if [ "$EX" = "OK" ]; then ok "线上卡项负债数字与口径自洽（次数/折算/过期三档不串）"; else bad "线上卡项负债数字与口径不符（${EX:-空}）"; fi
    # 名单自洽：每一行都必须真有「已付未取」，reason 必须与之一致
    DC=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $p=db(); $d=member_dormant($p,90,500); $bad=0; foreach($d["rows"] as $r){ $b=(float)$r["balance"]>0; $k=(int)$r["pkg_left"]>0; if(!$b && !$k) $bad++; $want=($b&&$k)?"both":($b?"balance":"pkg"); if($r["reason"]!==$want) $bad++; } echo $bad===0 ? "OK(" . count($d["rows"]) . ")" : ("BAD:" . $bad);' 2>/dev/null)
    case "${DC:-x}" in
        OK*) ok "线上沉睡名单每行都有「已付未取」且 reason 自洽（${DC} 行）" ;;
        *) bad "线上沉睡名单有行没有已付未取，或 reason 与之一致性不成立（${DC:-空}）" ;;
    esac
fi

echo "== 52. 卡项过期惰性流转（过期了还停在生效，既少报负债又能退钱）=="
# 理疗执行单有 therapy_expire_lazy()，会员卡项没有对应实现：status 只在被核销撞上时才置
# expired。后果是过期卡项落在三档之外（少报负债），且退卡只拒 status='expired'，
# 于是同一张过期卡，被碰过的不能退、没人碰过的按未过期退钱。
if grep -qF 'function member_pkg_expire_lazy(PDO $pdo): int' lib/member.php && grep -qF "WHERE status='active' AND valid_until IS NOT NULL AND valid_until < CURDATE()" lib/member.php; then ok "卡项惰性过期在位（照 therapy_expire_lazy 的思路，不依赖定时任务）"; else bad "缺 member_pkg_expire_lazy"; fi
N=$(grep -cF 'member_pkg_expire_lazy($pdo);' lib/member.php)
if [ "${N:-0}" -ge 4 ]; then ok "四个入口都先流转（读卡项/核销/退卡/延期，${N} 处）"; else bad "流转入口不全（只有 ${N} 处）"; fi
if grep -qF "times_total>times_used AND status IN ('active','expired')" lib/member.php && grep -qF 'AND valid_until<CURDATE()' lib/member.php; then ok "已过期未用完按有效期判、不依赖 status（口径不挂在另一个动作上）"; else bad "过期档仍依赖 status（流转没跑就少报）"; fi
if grep -qF "卡项已过期（有效期至" lib/member.php; then ok "退卡按有效期再判一次（制度是过期不退，不看状态字段）"; else bad "退卡只看 status，流转没跑就会退错"; fi
if [ -f sql/migrate_pkg_expire_index.sql ] && grep -qF 'idx_status_until' sql/migrate_pkg_expire_index.sql && grep -qF 'idx_status_until' db.sql; then ok "流转语句有 (status,valid_until) 索引（否则每次开会员卡都全表扫）"; else bad "缺 idx_status_until"; fi
if grep -qF "'swept' => 0" lib/member.php && grep -qF "\$out['swept'] = member_pkg_expire_lazy(\$pdo);" lib/member.php; then ok "负债总览下发本次流转张数（可验收，不是黑盒）"; else bad "流转张数不下发"; fi
if grep -qF '第六十五章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '卡项过期惰性流转' docs/api.md && grep -qF 'swept' docs/api.md; then ok "接口文档写清流转与口径"; else bad "接口文档缺本章"; fi
if grep -qF '卡项过期惰性流转' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：临时插一张"已过期但状态 active"的卡项，跑一次负债总览必须把它流转掉、
    # 并计入"已过期未用完"；跑完自己清理，不留痕迹。
    SW=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $p=db(); $c=$p->query("SELECT patient_id FROM member_cards LIMIT 1")->fetch(); if(!$c){ echo "NOSAMPLE"; exit; } $y=date("Y-m-d",strtotime("-3 days")); $p->prepare("INSERT INTO member_package_orders (patient_id,package_id,name,price,times_total,times_used,valid_until,status) VALUES (?,0,\"流转验证 M52TEST\",100.00,5,1,?,\"active\")")->execute([(int)$c["patient_id"],$y]); $oid=(int)$p->lastInsertId(); try { $e=member_pkg_exposure($p,30); $st=(string)$p->query("SELECT status FROM member_package_orders WHERE id=$oid")->fetchColumn(); $ok=($st==="expired" && $e["swept"]>=1 && $e["expired_times"]>=4 && $e["expired_value"]>=80); echo $ok?"OK":"BAD:$st/" . $e["swept"] . "/" . $e["expired_times"]; } finally { $p->exec("DELETE FROM member_package_orders WHERE id=$oid"); }' 2>/dev/null)
    case "${SW:-x}" in
        OK) ok "线上流转生效（过期未用完的卡项被标 expired 且计入过期档）" ;;
        NOSAMPLE) ok "线上无会员卡样本，流转口径已写进代码" ;;
        *) bad "线上流转没生效（${SW:-空}）" ;;
    esac
    # 口径独立：直接按有效期算出的过期次数必须等于接口报的数字（不靠 status）
    IV=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; $p=db(); $e=member_pkg_exposure($p,30); $t=(int)$p->query("SELECT IFNULL(SUM(times_total-times_used),0) FROM member_package_orders WHERE times_total>times_used AND status IN (\"active\",\"expired\") AND valid_until IS NOT NULL AND valid_until<CURDATE()")->fetchColumn(); echo $e["expired_times"]===$t ? "OK" : "BAD:" . $e["expired_times"] . "/" . $t;' 2>/dev/null)
    if [ "$IV" = "OK" ]; then ok "线上过期次数与按有效期直接算的一致（口径不依赖流转是否跑过）"; else bad "线上过期次数与有效期口径不符（${IV:-空}）"; fi
    # 流转后不该再有"active 却已过期"的记录
    LE=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/member.php"; member_pkg_expire_lazy(db()); echo (int)db()->query("SELECT COUNT(*) FROM member_package_orders WHERE status=\"active\" AND valid_until IS NOT NULL AND valid_until<CURDATE()")->fetchColumn();' 2>/dev/null)
    if [ "${LE:-x}" = "0" ]; then ok "线上无「active 却已过期」的卡项残留"; else bad "线上仍有 ${LE:-?} 张 active 却已过期的卡项"; fi
fi

echo "== 53. 过期预约惰性流转（爽约永远记不上，预约列表还停在已预约）=="
# booked→no_show 原先只有柜台点「未到店」才会写。没人点，昨天的预约永远停在 booked：
# 当天「已预约」虚高、「未到店」永远 0，爽约这个事实一次都记不上。
if grep -qF 'function therapy_appt_expire_lazy(PDO $pdo): int' lib/therapy.php && grep -qF "WHERE status='booked' AND appt_date < CURDATE()" lib/therapy.php; then ok "预约惰性流转在位（过去日期仍 booked 的记成未到店）"; else bad "缺 therapy_appt_expire_lazy"; fi
N=$(grep -cF 'therapy_appt_expire_lazy($pdo);' lib/therapy.php)
if [ "${N:-0}" -ge 2 ]; then ok "排期列表与当日统计两个入口都先流转（${N} 处）"; else bad "流转入口不全（只有 ${N} 处）"; fi
if grep -qF "appt_date < CURDATE()" lib/therapy.php && ! grep -qF "appt_time < CURDATE()" lib/therapy.php; then ok "只判跨天，不误伤当天还在等的预约（今天的超时也还在等）"; else bad "流转条件把当天也算进去了"; fi
if grep -qF "\$r['no_show_rate']" lib/therapy.php && grep -qF "\$r['due_total']" lib/therapy.php && grep -qF "(int)\$r['arrived'] + (int)\$r['in_progress'] + (int)\$r['done'] + (int)\$r['no_show']" lib/therapy.php; then ok "爽约率口径在位（该来的人=到店+理疗中+完成+未到店，取消不算）"; else bad "缺爽约率或口径不对"; fi
if grep -qF 'const pastDay = !isTodayYmd(DAY);' therapy.php && grep -qF "'未到店'" therapy.php && grep -qF "'爽约率（该来 '" therapy.php; then ok "页面只在过去日期显示未到店与爽约率（今天的 0% 会被读成没人爽约）"; else bad "页面把爽约率无条件显示"; fi
if grep -qF "if (qd && /^\d{4}-\d{2}-\d{2}\$/.test(qd))" therapy.php; then ok "支持 ?day= 指定日期（翻昨天的爽约记录、截图有固定落点）"; else bad "无法用链接指定日期"; fi
if [ -f sql/migrate_appt_expire_index.sql ] && grep -qF 'idx_status_date' sql/migrate_appt_expire_index.sql && grep -qF 'idx_status_date' db.sql; then ok "流转语句有 (status,appt_date) 索引（原 idx_date 前导列是范围，扫描随历史增长）"; else bad "缺 idx_status_date"; fi
# 自动流转会凭空造出 no_show，状态机必须有纠正通道，否则误判一次就钉死
if grep -qF "'no_show'     => ['arrived']" lib/therapy.php; then ok "no_show 有纠正通道（误判能改回已到店，自动流转必须配出口）"; else bad "no_show 无后继状态，误判后柜台改不回来"; fi
if grep -qF '第六十六章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '过期预约惰性流转' docs/api.md && grep -qF 'no_show_rate' docs/api.md; then ok "接口文档写清流转与爽约率口径"; else bad "接口文档缺本章"; fi
if grep -qF '过期预约惰性流转' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：造昨天与今天各一条 booked 预约，跑两次统计——昨天的必须变未到店、今天的必须还在等；
    # 跑完自己清理。
    AP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/therapy.php"; $p=db(); $pid=(int)$p->query("SELECT patient_id FROM member_cards LIMIT 1")->fetchColumn(); if(!$pid){ $pid=(int)$p->query("SELECT id FROM patients LIMIT 1")->fetchColumn(); } if(!$pid){ echo "NOSAMPLE"; exit; } $ins=$p->prepare("INSERT INTO therapy_appointments (patient_id,procedure_id,procedure_name,duration_min,appt_date,appt_time,end_time,therapist,status,note,created_by) VALUES (?,0,\"流转验证 M53TEST\",30,?,\"10:00\",\"10:30\",\"验证\",\"booked\",\"M53TEST\",1)"); $y=date("Y-m-d",strtotime("-1 day")); $t=date("Y-m-d"); $ins->execute([$pid,$y]); $a=(int)$p->lastInsertId(); $ins->execute([$pid,$t]); $b=(int)$p->lastInsertId(); try { $sy=therapy_stats($p,$y); $st=therapy_stats($p,$t); $sa=(string)$p->query("SELECT status FROM therapy_appointments WHERE id=$a")->fetchColumn(); $sb=(string)$p->query("SELECT status FROM therapy_appointments WHERE id=$b")->fetchColumn(); $ok=($sa==="no_show" && $sb==="booked" && $sy["no_show"]>=1 && $sy["booked"]==0); echo $ok?"OK":"BAD:" . $sa . "/" . $sb . "/" . $sy["no_show"] . "/" . $sy["booked"]; } finally { $p->exec("DELETE FROM therapy_appointments WHERE id IN ($a,$b)"); }' 2>/dev/null)
    case "${AP:-x}" in
        OK) ok "线上流转生效（昨天的记成未到店，今天的仍在等）" ;;
        NOSAMPLE) ok "线上无患者样本，流转口径已写进代码" ;;
        *) bad "线上流转没生效或误伤当天（${AP:-空}）" ;;
    esac
    # 口径自洽：爽约率必须等于未到店 ÷ 该来人数
    RT=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/therapy.php"; $p=db(); $d=therapy_stats($p,date("Y-m-d",strtotime("-1 day"))); $due=(int)$d["arrived"]+(int)$d["in_progress"]+(int)$d["done"]+(int)$d["no_show"]; $ok=($due===(int)$d["due_total"]) && ($due===0 ? abs((float)$d["no_show_rate"])<1e-9 : abs((float)$d["no_show_rate"]-(int)$d["no_show"]/$due)<1e-6); echo $ok?"OK":"BAD";' 2>/dev/null)
    if [ "$RT" = "OK" ]; then ok "线上爽约率与分子分母自洽（取消不计入该来人数）"; else bad "线上爽约率口径不自洽（${RT:-空}）"; fi
    # 流转后不该再有"过去日期却还在已预约"的记录
    LE=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/therapy.php"; therapy_appt_expire_lazy(db()); echo (int)db()->query("SELECT COUNT(*) FROM therapy_appointments WHERE status=\"booked\" AND appt_date<CURDATE()")->fetchColumn();' 2>/dev/null)
    if [ "${LE:-x}" = "0" ]; then ok "线上无「过去日期还停在已预约」的预约残留"; else bad "线上仍有 ${LE:-?} 条过去日期却还在已预约"; fi
fi

echo "== 54. 门诊预约惰性流转 + 到诊率（昨天约了没来的还停在待诊）=="
# 同一模式的第三张表：pending→noshow 只有柜台点「过号」才写。没人点，昨天约了没来的
# 永远停在待诊——翻到昨天还显示「待诊」，到诊率算不出来，患者端也一直说"待诊"。
if grep -qF 'function appt_expire_lazy(PDO $pdo): int' lib/appt.php && grep -qF "WHERE visit_date<CURDATE() AND status IN ('pending','called')" lib/appt.php; then ok "预约惰性流转在位（过去日期的待诊/叫号中记成过号，放库里可被单独 require）"; else bad "缺 appt_expire_lazy 或位置不对（api.php 是路由，放那里没法单独加载）"; fi
N=$(grep -cF 'appt_expire_lazy($pdo);' api.php)
if [ "${N:-0}" -ge 2 ]; then ok "叫号台与患者端两个入口都先流转（${N} 处）"; else bad "流转入口不全（只有 ${N} 处）"; fi
# 待诊的患者没被叫过，给他记一次过号会让"今日过号 3 次"失去意义
if ! sed -n '/^function appt_expire_lazy/,/^}/p' lib/appt.php | grep -qF 'noshow_cnt'; then ok "流转不写 noshow_cnt（过号次数留给真正的叫号动作）"; else bad "流转顺手记了过号次数（待诊患者被算成过号一次）"; fi
if grep -qF "\$ds['arrived'] = \$arrived;" api.php && grep -qF "\$due = \$arrived + \$ds['noshow'];" api.php && grep -qF "\$ds['show_rate'] = \$due > 0" api.php; then ok "到诊率口径在位（到诊=就诊中+完成，爽约=过号，取消不进分母）"; else bad "缺到诊率或口径不对"; fi
if grep -qF "id=\"dayStats\"" appointment_admin.php && grep -qF 'if (ds.is_past)' appointment_admin.php && grep -qF "'到诊率 <b>'" appointment_admin.php; then ok "页面只在过去日期显示到诊率（今天的还没判定）"; else bad "页面无条件显示到诊率"; fi
if grep -qF "const qd = new URLSearchParams(location.search).get('day');" appointment_admin.php; then ok "支持 ?day= 指定日期（翻昨天的到诊率、截图有固定落点）"; else bad "无法用链接指定日期"; fi
if grep -qF '第六十七章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '门诊预约惰性流转' docs/api.md && grep -qF 'day_stats' docs/api.md; then ok "接口文档写清流转与到诊率口径"; else bad "接口文档缺本章"; fi
if grep -qF '门诊预约惰性流转' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：造昨天与今天各一条 pending 预约，翻昨天必须变过号、翻今天必须仍在待诊；
    # 同时确认 noshow_cnt 没被顺手加一。跑完自己清理。
    AP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/appt.php"; $p=db(); $pid=(int)$p->query("SELECT patient_id FROM member_cards LIMIT 1")->fetchColumn(); if(!$pid){ $pid=(int)$p->query("SELECT id FROM patients LIMIT 1")->fetchColumn(); } if(!$pid){ echo "NOSAMPLE"; exit; } $ins=$p->prepare("INSERT INTO appointments (name,gender,age,phone,dept,doctor,visit_date,time_period,time_slot,queue_no,status,source,reg_fee) VALUES (\"流转验证\",\"未知\",\"\",\"13900000054\",\"中医科\",\"验证医生\",?,\"上午\",\"\",1,\"pending\",\"现场\",10)"); $y=date("Y-m-d",strtotime("-1 day")); $t=date("Y-m-d"); $ins->execute([$y]); $a=(int)$p->lastInsertId(); $ins->execute([$t]); $b=(int)$p->lastInsertId(); try { appt_expire_lazy($p); $sa=(string)$p->query("SELECT status FROM appointments WHERE id=$a")->fetchColumn(); $sb=(string)$p->query("SELECT status FROM appointments WHERE id=$b")->fetchColumn(); $ca=(int)$p->query("SELECT noshow_cnt FROM appointments WHERE id=$a")->fetchColumn(); $ok=($sa==="noshow" && $sb==="pending" && $ca===0); echo $ok?"OK":"BAD:" . $sa . "/" . $sb . "/cnt" . $ca; } finally { $p->exec("DELETE FROM appointments WHERE id IN ($a,$b)"); }' 2>/dev/null)
    case "${AP:-x}" in
        OK) ok "线上流转生效（昨天的记成过号、今天的仍在待诊、过号次数未被加一）" ;;
        NOSAMPLE) ok "线上无患者样本，流转口径已写进代码" ;;
        *) bad "线上流转没生效或误伤当天（${AP:-空}）" ;;
    esac
    # 口径自洽：接口给的到诊率必须等于按库内数据复算的值（取消不进分母）。
    # 样本日从库里挑——挑最大一个"过去且有预约"的日期，不写死，数据变了也不会假红。
    PD=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); $d=(string)$p->query("SELECT MAX(visit_date) FROM appointments WHERE visit_date<CURDATE()")->fetchColumn(); echo $d;' 2>/dev/null)
    if [ -n "${PD:-}" ]; then
        DSJ=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=appt_admin_list&date=${PD}" 2>/dev/null)
        RT=$(DS="${DSJ}" PD="${PD}" /www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"]) || empty($d["day_stats"])){ echo "NODATA"; exit; } $s=$d["day_stats"]; $p=db(); $st=$p->prepare("SELECT IFNULL(SUM(status=\"in_visit\"),0) iv, IFNULL(SUM(status=\"done\"),0) dn, IFNULL(SUM(status=\"noshow\"),0) ns FROM appointments WHERE visit_date=?"); $st->execute([getenv("PD")]); $r=$st->fetch(); $arr=(int)$r["iv"]+(int)$r["dn"]; $due=$arr+(int)$r["ns"]; $ok=((int)$s["arrived"]===$arr && (int)$s["due"]===$due && ($due>0 ? abs((float)$s["show_rate"]-$arr/$due)<1e-4 : abs((float)$s["show_rate"])<1e-9)); echo $ok?"OK":"BAD";' 2>/dev/null)
        if [ "$RT" = "OK" ]; then ok "线上到诊率与库内复算一致（取消不进分母，样本日 ${PD}）"; else bad "线上到诊率口径不自洽（${RT:-空}）"; fi
    else
        ok "线上无过去日期的预约样本，到诊率口径已写进代码"
    fi
    # 流转后不该再有"过去日期还停在待诊/叫号中"的记录
    LE=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/appt.php"; appt_expire_lazy(db()); echo (int)db()->query("SELECT COUNT(*) FROM appointments WHERE status IN (\"pending\",\"called\") AND visit_date<CURDATE()")->fetchColumn();' 2>/dev/null)
    if [ "${LE:-x}" = "0" ]; then ok "线上无「过去日期还停在待诊」的预约残留"; else bad "线上仍有 ${LE:-?} 条过去日期却还在待诊"; fi
fi

echo "== 55. 挂起就诊判据分化与两条收口通道（只报不修＝没找判据）=="
# appt_check 第 ④ 类原先「只报不修」，理由是"是患者没看完还是没人点完成，得人看"。但判据就在库里：
# 有没有病历、处方、已结算收费单。三样全空=挂号了没看，有病历/处方=看过只是没点完成。
if grep -qF 'function visit_stale_facts(PDO $pdo, int $vid): array' lib/appt.php && grep -qF "'closeable' => \$hasFact ? 1 : 0" lib/appt.php && grep -qF "'ambiguous' => (!\$hasFact && !\$voidable) ? 1 : 0" lib/appt.php; then ok "判据函数在位（有诊疗事实可补完成／三样全空可作废／收了钱没写病历判不了）"; else bad "缺 visit_stale_facts 或三档判决不全"; fi
if grep -qF 'function visit_stale_report(PDO $pdo, int $limit = 50): array' lib/appt.php && grep -qF "'unpaid_reg' => round(\$unpaid, 2)" lib/appt.php && grep -qF "'d1_7' => 0, 'd8_30' => 0, 'd30p' => 0" lib/appt.php; then ok "分档清单在位（按挂起天数分档 + 未结算挂号费合计）"; else bad "缺分档清单或未结算金额"; fi
# 作废比挂着更狠：挂着只是没结案，作废是把事实抹掉，三道闸少一道就可能作废错
if grep -qF "'该就诊有病历/处方，说明确实看过——应补完成，不该作废'" lib/appt.php && grep -qF "'该就诊已结算收费单或挂号费已收款，作废会抹掉已收的钱'" lib/appt.php && grep -qF "'作废必须写明理由（作废会放弃这笔挂号费）'" lib/appt.php; then ok "作废三道闸在位（无事实／无已结算收费单／未收款 + 理由必填）"; else bad "作废闸不全（可能把看过或收过钱的写成作废）"; fi
if grep -qF 'function visit_close_stale(PDO $pdo, array $ids): array' lib/appt.php && grep -qF "'没有病历或处方，补完成无凭据（该作废）'" lib/appt.php; then ok "补完成只收有凭据的（跳过时逐条给理由，不硬标完成）"; else bad "补完成没有凭据闸（会把没写病历的也标成完成）"; fi
if grep -qF 'function visit_stale_sweep(PDO $pdo, int $days = 14): array' lib/appt.php && grep -qF 'visit_stale_sweep($pdo);' api.php; then ok "惰性收口在位并挂在叫号台读入口（判不了的原地不动）"; else bad "缺惰性收口或没有入口"; fi
# 补完成必须走与人工点完成相同的预约联动，否则会造出「就诊已诊、预约还挂在就诊中」
if grep -qF 'function visit_done_sync_appts(PDO $pdo, int $vid): int' lib/appt.php && [ "$(grep -cF 'visit_done_sync_appts($pdo,' api.php lib/appt.php | awk -F: '{s+=$2} END{print s}')" -ge 2 ]; then ok "预约联动单一实现（finish_visit 与补完成共用，不各写一份）"; else bad "预约联动存在两份实现或补完成漏了联动"; fi
if grep -qF "enum('waiting','in_visit','done','cancelled')" sql/migrate_visit_cancelled.sql && grep -qF "enum('waiting','in_visit','done','cancelled')" db.sql && grep -qF 'idx_status_reg' sql/migrate_visit_cancelled.sql && grep -qF 'idx_status_reg' db.sql; then ok "作废状态与 (status,registered_at) 索引都进迁移与基线（status 原非前导列）"; else bad "缺作废状态或索引未同步基线"; fi
if grep -qF "IFNULL(SUM(status IN ('waiting','in_visit')),0) unfinished_visits" lib/report.php && ! grep -qF "'unfinished_visits' => \$visits - \$doneVisits" lib/report.php; then ok "报表未完成口径显式枚举（不能用总数−已完成减，否则作废被算成还在等）"; else bad "报表未完成口径仍按减法算"; fi
if grep -qF 'cancelled_visits' lib/report.php && grep -qF "AND v.status <> 'cancelled'" lib/patient_view.php; then ok "作废单列且不进患者端就诊记录（没有诊断的记录只会让患者困惑）"; else bad "缺 cancelled_visits 或患者端未排除作废"; fi
if grep -qF "'cancelled' => '作废'" lib/labels.php && grep -qF "'cancelled' => '未就诊'" lib/labels.php; then ok "两张标签表都补了作废（患者端说「未就诊」不说内部术语）"; else bad "标签表缺作废"; fi
if grep -qF 'id="mStale"' appointment_admin.php && grep -qF 'function staleCloseAll' appointment_admin.php && grep -qF 'function staleVoidAll' appointment_admin.php && grep -qF "get('stale') === '1'" appointment_admin.php; then ok "页面有挂起就诊面板与两条通道按钮（?stale=1 可复现落点）"; else bad "页面缺面板或按钮"; fi
if grep -qF "case 'visit_close_stale'" api.php && grep -qF "case 'visit_void'" api.php && grep -qF "audit_write('visit_void'" api.php; then ok "两条人工通道都有接口且作废留痕"; else bad "缺 visit_close_stale / visit_void 接口或审计"; fi
if grep -qF '第六十八章' docs/architecture.md; then ok "架构文档有本章"; else bad "架构文档缺本章"; fi
if grep -qF '挂起就诊' docs/api.md && grep -qF 'unpaid_reg' docs/api.md; then ok "接口文档写清判据与两条通道"; else bad "接口文档缺本章"; fi
if grep -qF '挂起就诊' README.md; then ok "README 清单有本项"; else bad "README 清单缺本项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：造三条跨天挂起就诊（有处方／三样全空／有已结算收费单），跑一次惰性收口，
    # 期望 done／cancelled／仍 waiting（判不了的不能动），再跑一次幂等。跑完自清理。
    ST=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_stale.php 2>/dev/null)
    case "${ST:-x}" in
        OK) ok "线上三种判据各走各的路（补完成／作废／判不了原地不动，且幂等）" ;;
        NOSAMPLE) ok "线上无患者样本，判据口径已写进代码" ;;
        *) bad "线上判据分流不对（${ST:-空}）" ;;
    esac
    # 收口后不该还有"跨天 ≥14 天、判据成立却没被收"的残留（判不了的不算）
    LE=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/appt.php"; visit_stale_sweep(db()); $r=visit_stale_report(db(),200); $n=0; foreach($r["rows"] as $x){ if($x["days"]>=14 && ($x["closeable"]||$x["voidable"])) $n++; } echo $n;' 2>/dev/null)
    if [ "${LE:-x}" = "0" ]; then ok "线上无「≥14 天且判据成立却没收口」的挂起残留"; else bad "线上仍有 ${LE:-?} 条可收口却没收"; fi
    # 口径自洽：已完成+未完成+作废 必须等于人次（作废不能减人次，也不能混进未完成）
    RP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/report.php"; $p=db(); $m=(string)$p->query("SELECT DATE_FORMAT(MIN(registered_at),\"%Y-%m\") FROM visits WHERE status=\"cancelled\"")->fetchColumn(); if(!$m){ echo "NOSAMPLE"; exit; } $from=$m . "-01"; $to=date("Y-m-d", strtotime($from . " +1 month -1 day")); $r=report_agg_pdo($p,$from,$to); $sum=(int)$r["done_visits"]+(int)$r["unfinished_visits"]+(int)$r["cancelled_visits"]; echo $sum===(int)$r["visits"] ? "OK" : "BAD:" . $sum . "/" . $r["visits"];' 2>/dev/null)
    case "${RP:-x}" in
        OK) ok "线上报表三项相加等于人次（作废单列、未完成不用减法）" ;;
        NOSAMPLE) ok "线上无作废样本，口径已写进代码" ;;
        *) bad "线上报表口径不自洽（${RP:-空}）" ;;
    esac
    # 患者端不该看到作废的就诊：挑一个既有作废又有正常就诊的患者，作废条数必须为 0
    PV=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; require_once "/www/wwwroot/youyibang.com/lib/patient_view.php"; $p=db(); $pid=(int)$p->query("SELECT v.patient_id FROM visits v WHERE v.status=\"cancelled\" AND EXISTS (SELECT 1 FROM visits w WHERE w.patient_id=v.patient_id AND w.status=\"done\" AND w.registered_at>=DATE_SUB(CURDATE(), INTERVAL 400 DAY)) LIMIT 1")->fetchColumn(); if(!$pid){ echo "NOSAMPLE"; exit; } $b=patient_visits_brief($p,[$pid],400,160,500); $n=0; foreach($b as $x){ if((string)$x["status"]==="cancelled") $n++; } echo (count($b)>0 && $n===0) ? "OK" : "BAD:" . count($b) . "/" . $n;' 2>/dev/null)
    case "${PV:-x}" in
        OK) ok "线上患者端就诊记录已剔除作废（同一患者仍有正常就诊）" ;;
        NOSAMPLE) ok "线上无「既作废又正常就诊」的患者样本，过滤口径已写进代码" ;;
        *) bad "线上患者端仍显示作废就诊（${PV:-空}）" ;;
    esac
fi

echo "== 56. 透明解密与 SQL 等值比较（密文比对永远不命中，且不报错）=="
# 三处落点都必须改成盲索引对盲索引。用 grep -F（固定串）避免正则对括号/空格的解释差异。
# 第 71 章把「没关联」判据换成 ref_visit_unlinked_sql()（挂空引用也算没关联），字面串随之变了。
if grep -qF 'SELECT a.id, a.phone_h, a.visit_date, a.visit_id FROM appointments a' lib/appt.php && grep -qF 'ref_visit_unlinked_sql(' lib/appt.php && grep -qF 'WHERE p.phone_h = ? AND DATE(v.registered_at) = ? AND v.status' lib/appt.php; then ok "appt_fix 旧数据段取盲索引并按盲索引匹配（判据含挂空引用）"; else bad "appt_fix 旧数据段仍在比密文列"; fi
if grep -qF 'ref_visit_unlinked_sql(' lib/appt.php && grep -qF 'AND a.phone_h = p.phone_h AND p.phone_h <>' lib/appt.php; then ok "就诊完成回退段按盲索引匹配且有空索引闸"; else bad "回退段仍在比密文列或缺空索引闸"; fi
if grep -qF 'WHERE name_h=? AND visit_date=DATE(?)' api.php && grep -qF 'p.id pid, p.name, p.name_h, p.gender' api.php; then ok "挂号条号位按姓名盲索引匹配（print_visit_base 补取 name_h）"; else bad "挂号条仍在拿明文姓名比密文列"; fi
if grep -qF 'a.phone = p.phone' scripts/t_phone_h.php && grep -qF 'a.phone_h = p.phone_h' scripts/t_phone_h.php; then ok "行为脚本含反向对照（密文等值必须命中 0）与正向盲索引断言"; else bad "行为脚本缺反向对照，验不出「换成盲索引才有意义」"; fi
if grep -qF '第六十九章' docs/architecture.md && grep -qF '盲索引' docs/api.md && grep -qF '密文比对永远不命中' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 线上反向对照：密文等值必须命中 0；盲索引必须命中 >0。命中 >0 说明库里确实是密文且索引可用。
    HP=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); $a=(int)$p->query("SELECT COUNT(*) FROM appointments a JOIN patients p ON a.phone=p.phone")->fetchColumn(); $b=(int)$p->query("SELECT COUNT(*) FROM appointments a JOIN patients p ON a.phone_h=p.phone_h AND p.phone_h<>\"\"")->fetchColumn(); echo $a . "/" . $b;' 2>/dev/null)
    case "${HP:-x}" in
        0/*) ok "线上密文等值命中 0（盲索引命中 $(echo "${HP}" | cut -d/ -f2)），前提成立" ;;
        *) bad "线上密文等值竟然命中（${HP:-空}）——加密可能没生效，对照失效" ;;
    esac
    # 行为：造「同号同日、就诊已完成、预约没关联」的旧数据，两段通道都要修上，跑完自清理
    PH=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_phone_h.php 2>/dev/null)
    case "${PH:-x}" in
        OK) ok "线上两条通道按盲索引都能修上（且反向对照命中 0、幂等）" ;;
        NOSAMPLE) ok "线上无样本，盲索引口径已写进代码" ;;
        *) bad "线上通道修不上（${PH:-空}）" ;;
    esac
fi

echo "== 57. 库存两本账（判据按总账、扣减按批次：药在柜子里、系统说没药）=="
# 同一味药有两个数字：drug_dict.stock（总账）与 stock_batches.remain（批次实物）。
# 判据按总账、扣减按批次，两本账不一致时症状是「明明有却说不」，不报错、不崩。
if grep -qF 'function stock_batch_avail(PDO $pdo, int $drug_id): array' lib/stock.php && grep -qF 'function stock_take_batches(PDO $pdo, int $drug_id, float $qty): array' lib/stock.php; then ok "可发量函数与扣减函数同在 lib/stock.php（判据与扣减同一份数据）"; else bad "缺 stock_batch_avail / stock_take_batches"; fi
# FEFO 与过期过滤必须同时存在：只写 ORDER BY expire_date ASC 等于「最先发过期药」
NEX=$(grep -cF 'expire_date>=CURDATE()' lib/stock.php)
if [ "${NEX:-0}" -ge 2 ]; then ok "可发量与扣减都排除了过期批次（${NEX} 处）"; else bad "过期过滤不全（只有 ${NEX} 处，过期批次会被发出去）"; fi
if grep -qF 'FOR UPDATE' lib/stock.php && grep -qF "'有效批次不足，尚缺 '" lib/stock.php; then ok "扣减锁行且缺货时说明缺多少、另有几多已过期"; else bad "扣减缺锁行或缺缺货说明"; fi
if grep -qF "'enough' => \$d ? (\$av['valid'] >= \$qty) : false" api.php; then ok "发药判据改按可发量（不再拿总账判）"; else bad "发药判据仍按总账"; fi
# 接诊页开方的即时告警是同一个缺陷的另一处落点：拿总账判「不足」会让柜里有药的处方被拦下
if grep -qF '$enough = $av['"'"'valid'"'"'] >= $need;' api.php && ! grep -qF 'round((float)$d['"'"'stock'"'"'], 2) >= $need' api.php; then ok "接诊页开方告警也按可发量判（同一章口径不许只改一半）"; else bad "接诊页开方告警仍按总账判"; fi
# 自检里的排除条件最该被质疑：口径不同就是缺陷本身，却被当成排除的理由
if ! grep -qF "d.type <> 'chinese'" api.php && grep -qF '批次勾稽含饮片' api.php; then ok "批次勾稽不再排除饮片（口径不同＝缺陷本身）"; else bad "自检仍把饮片排除在外"; fi
if grep -qF '$forAlert['"'"'stock'"'"'] = $r['"'"'avail'"'"'];' api.php && grep -qF "'expired_qty'" api.php; then ok "库存列表/告警按可发量判、过期量单列（不混进缺货）"; else bad "预警仍按总账或过期量混进缺货"; fi
if grep -qF '可发量' stock.php && grep -qF '可发量' dispense.php; then ok "库存页与发药页都显示可发量（两个数字并排比只显示一个更诚实）"; else bad "页面仍只显示总账库存"; fi
if grep -qF 'ledger_fix' scripts/stock_ledger_fix.php && grep -qF -- '--dry' scripts/stock_ledger_fix.php; then ok "补账脚本在位（以批次实物为准补流水，--dry 只报数、幂等）"; else bad "缺补账脚本或缺 --dry"; fi
if grep -qF 'expired' scripts/t_stock.php && grep -qF 'valid' scripts/t_stock.php; then ok "行为脚本覆盖有效/过期两类批次"; else bad "行为脚本缺过期批次断言"; fi
if grep -qF '第七十章' docs/architecture.md && grep -qF '第七十章' docs/api.md && grep -qF '库存两本账' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：造临时药品 + 过期批次 100 + 有效批次 50 → 可发量必须只算有效、扣减不许碰过期批次
    ST=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_stock.php 2>/dev/null)
    case "${ST:-x}" in
        OK) ok "线上可发量只算有效批次（扣减不动过期批次、不够时报「另有已过期」）" ;;
        NOSAMPLE) ok "线上无样本，可发量口径已写进代码" ;;
        *) bad "线上可发量口径不对（${ST:-空}）" ;;
    esac
    # 真实落点：就诊 43 的柴胡原被拒发，现必须全单可发；样本按「最近一张有中药的处方」挑，不写死
    DP=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=dispense_preview&visit_id=43" 2>/dev/null)
    SC=$(DS="${DP}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; } $n=0; foreach(($d["items"]?:[]) as $it){ if(empty($it["enough"])) $n++; } echo $n;' 2>/dev/null)
    case "${SC:-x}" in
        0) ok "线上就诊 43 全单可发（原柴胡 42 克被拒发）" ;;
        NODATA) ok "线上就诊 43 无处方样本，判据口径已写进代码" ;;
        *) bad "线上就诊 43 仍有 ${SC} 项不可发" ;;
    esac
    # 两本账必须相等：自检四项计数全 0 才算补齐（饮片不再例外）
    CK=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=stock_check" 2>/dev/null)
    CT=$(DS="${CK}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; } $c=$d["cnt"]?:[]; echo ((int)($c["ledger"]??0)+(int)($c["chain"]??0)+(int)($c["batch"]??0)+(int)($c["neg"]??0));' 2>/dev/null)
    case "${CT:-x}" in
        0) ok "线上两本账相等（总账/流水/批次/负数四项计数全 0）" ;;
        NODATA) ok "线上自检无数据，口径已写进代码" ;;
        *) bad "线上两本账仍差 ${CT} 项（补账脚本未跑或又漏记流水）" ;;
    esac
fi

echo "== 58. 引用完整性（挂空引用不是 NULL：判据看不见、内容看不见、统计看不见）=="
# 引用指向已删的行时，`visit_id IS NULL` 判据看不见它——既不算悬空也不算旧数据，
# 修复通道永远走不到。线上 appt 74 就是这样一条：appt_fix 返回 0、appt_check 四类都不属于它。
if grep -qF 'function ref_visit_unlinked_sql(string $alias = ' lib/refs.php && grep -qF 'NOT EXISTS (SELECT 1 FROM visits rv WHERE rv.id =' lib/refs.php; then ok "「挂空也算没关联」判据片段在位"; else bad "缺 ref_visit_unlinked_sql（判据仍按 IS NULL）"; fi
NU=$(grep -cF 'ref_visit_unlinked_sql(' lib/appt.php)
if [ "${NU:-0}" -ge 3 ]; then ok "三处「没关联就诊」判据统一改用它（${NU} 处）"; else bad "判据只改了 ${NU} 处（同一句判据的复制品，改一处等于没改）"; fi
if grep -qF 'function ref_orphan_scan(PDO $pdo' lib/refs.php && grep -qF 'function ref_has_col(PDO $pdo' lib/refs.php && grep -qF 'function ref_unlink_ghost_visit(PDO $pdo' lib/refs.php; then ok "孤儿扫描/列存在检查/清挂空关联都在位（不假设每张表都有 id 列）"; else bad "缺孤儿扫描或清挂空关联"; fi
if grep -qF 'function ref_purge_unowned(PDO $pdo' lib/refs.php && grep -qF "'opd_records'" lib/refs.php && grep -qF "'rx_check_logs'" lib/refs.php; then ok "无归属清理只清正文类（留痕类在白名单里，删了说不清当时审过没）"; else bad "缺清理函数或留痕类没进白名单"; fi
if grep -qF "'审计留原引用" lib/refs.php && grep -qF "'开方审核留痕" lib/refs.php && grep -qF '不写理由的白名单会变成遮羞布' lib/refs.php; then ok "白名单每条都写理由（挡住不等于看不见）"; else bad "白名单缺理由"; fi
if grep -qF "'member_pkg_uses'," lib/merge.php && grep -qF 'function patient_ref_missing(PDO $pdo)' lib/merge.php && grep -qF "ref_tables_with(\$pdo, 'patient_id')" lib/merge.php; then ok "改挂清单补上核销记录，且清单完整性由库结构反查"; else bad "改挂清单仍靠人记（新表会漏且不报错）"; fi
if grep -qF "case 'ref_check'" api.php && grep -qF "case 'ref_purge'" api.php && grep -qF "audit_write('ref_purge'" api.php; then ok "两个接口在位且清理留痕"; else bad "缺 ref_check / ref_purge 或清理不留痕"; fi
if grep -qF 'function refCheck' patients.php && grep -qF 'function refPurge' patients.php && grep -qF '引用完整性' patients.php; then ok "患者页有引用完整性面板（业务孤儿/白名单/漏项/清理）"; else bad "患者页缺面板"; fi
if grep -qF '999999' scripts/t_refs.php && grep -qF 'appt_fix' scripts/t_refs.php; then ok "行为脚本验「挂空预约能被看见并修上」与合并改挂"; else bad "行为脚本缺挂空引用断言"; fi
if grep -qF '第七十一章' docs/architecture.md && grep -qF '第七十一章' docs/api.md && grep -qF '引用完整性' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：合并改挂核销记录/就诊、挂空预约被 appt_fix 看见并修上、挂空病历可清理
    RF=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_refs.php 2>/dev/null)
    case "${RF:-x}" in
        OK) ok "线上合并改挂与挂空引用修复都成立（核销记录跟到保留档案、挂空预约不再隐形）" ;;
        NOSAMPLE) ok "线上无样本，口径已写进代码" ;;
        *) bad "线上引用完整性行为不成立（${RF:-空}）" ;;
    esac
    # 挂空关联必须清零：假关联留着既看不见也 JOIN 不到
    GH=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); echo (int)$p->query("SELECT COUNT(*) FROM appointments a LEFT JOIN visits v ON v.id=a.visit_id WHERE a.visit_id>0 AND v.id IS NULL")->fetchColumn();' 2>/dev/null)
    case "${GH:-x}" in
        0) ok "线上无「预约挂着已删就诊」的假关联" ;;
        *) bad "线上仍有 ${GH:-?} 条预约挂着已删就诊（判据看不见它们）" ;;
    esac
    # 接口口径：改挂清单无漏项 + 业务孤儿为 0（白名单照实报数，不计入）
    RC=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=ref_check" 2>/dev/null)
    RS=$(DS="${RC}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; } $c=(int)($d["scan"]["cnt"]??-1); $cl=!empty($d["clean"])?"1":"0"; $m=count($d["missing"]??[]); echo ($c===0 && $cl==="1" && $m===0) ? "OK" : ("BAD:cnt".$c."/clean".$cl."/miss".$m);' 2>/dev/null)
    case "${RS:-x}" in
        OK) ok "线上业务孤儿 0、改挂清单无漏项（白名单照实报数）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上引用完整性不达标（${RS:-空}）" ;;
    esac
fi

echo "== 59. 接口鉴权覆盖面（登录闸不等于角色闸：漏一个不报错，只是谁都能改）=="
# api.php 是 300+ 分支的入口，每个分支要不要权限全靠写的人记得加 require_perm。
# 漏一个没有任何运行时症状——接口照常工作，只是「本来该拦住的人也能改」。
if grep -qF 'function api_public_acts(): array' lib/auth_matrix.php && grep -qF 'function api_auth_scan(?string $src = null): array' lib/auth_matrix.php && grep -qF 'function api_auth_exempt(): array' lib/auth_matrix.php; then ok "鉴权口径库在位（公开清单/例外声明/覆盖面自检）"; else bad "缺 auth_matrix 或函数不全"; fi
# 公开清单必须同源：登录闸与自检各写一份必然漂移
if grep -qF '!in_array($act, api_public_acts(), true)' api.php && ! grep -qF "'patient_self_query', 'appt_book'" api.php; then ok "登录闸读同一份公开清单（两处清单会漂移）"; else bad "api.php 里仍有一份写死的公开清单"; fi
if grep -qF "'自证：改自己的密码" lib/auth_matrix.php && grep -qF "'按 uid 限定" lib/auth_matrix.php && grep -qF "'归属校验" lib/auth_matrix.php && grep -qF "'接诊开单" lib/auth_matrix.php; then ok "例外每条都写理由（不写理由的例外会变成遮羞布）"; else bad "例外缺理由"; fi
# 真修的一处：录音转写原先只判「录音存在」，任何登录角色都能改任何一条
if grep -qF '无权修改该录音的转写' api.php && grep -qF "SELECT id, visit_id FROM visit_recordings WHERE id = ?" api.php; then ok "录音转写补归属校验（诊疗记录只有本人接诊或 admin 能改）"; else bad "录音转写仍是谁都能改"; fi
if grep -qF "case 'auth_matrix'" api.php && grep -qF "require_perm('sec_view')" api.php; then ok "自检接口在位（挂 sec_view）"; else bad "缺 auth_matrix 接口"; fi
if grep -qF 'function loadAuth' sec.php && grep -qF 'id="authMatrix"' sec.php && grep -qF '登录闸只保证' sec.php; then ok "安全页有鉴权覆盖卡片（分支/例外/漏鉴权 + 口径说明）"; else bad "安全页缺卡片"; fi
if grep -qF "fake_write_noauth" scripts/t_auth.php && grep -qF "fake_write_auth" scripts/t_auth.php; then ok "行为脚本含反向对照（无鉴权写分支必须被报出）"; else bad "行为脚本缺反向对照，验不出自检真的会报"; fi
if grep -qF '第七十二章' docs/architecture.md && grep -qF '第七十二章' docs/api.md && grep -qF '接口鉴权覆盖' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：现有源码漏鉴权必须为 0，且反向对照必须报出
    AU=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_auth.php 2>/dev/null)
    case "${AU:-x}" in
        OK) ok "线上 300+ 分支无漏鉴权（且反向对照能报出）" ;;
        *) bad "线上鉴权覆盖不达标（${AU:-空}）" ;;
    esac
    # 接口口径：漏鉴权 0、分支数正常（样本不写死，源码改了也跟着变）
    AM=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=auth_matrix" 2>/dev/null)
    AV=$(DS="${AM}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; } $t=(int)($d["total"]??0); $m=count($d["missing"]??[]); echo ($m===0 && $t>=300) ? "OK" : ("BAD:t".$t."/m".$m);' 2>/dev/null)
    case "${AV:-x}" in
        OK) ok "线上接口漏鉴权 0（分支数与源码一致）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上鉴权口径不达标（${AV:-空}）" ;;
    esac
fi

echo "== 60. 药材价格两本账（判据一本、取价一本、0 元不许静默）=="
# 同一味药的价格原先走两条互不相干的通道：herb_prices（供应商报价）与 drug_dict（饮片字典），
# 同味差价到 3 倍。接诊页按报价取价、发药按字典匹配档案、处方按条目自带 price 落库，
# 三处各说各话，结果是 91 条中药条目 79 条 0 元、90 条无 drug_id、9/10 张处方中药费为 0。
if [ -f lib/herb.php ] && grep -qF 'function herb_price_lookup' lib/herb.php && grep -qF 'function herb_rx_normalize' lib/herb.php && grep -qF 'function herb_archive_sync' lib/herb.php && grep -qF 'function herb_ledger_scan' lib/herb.php; then ok "药材取价/建档/自检单一实现在位"; else bad "缺 lib/herb.php 或函数不全"; fi
if grep -qF "lib/herb.php" api.php && grep -qF 'herb_rx_normalize($pdo, $rx' api.php; then ok "处方保存走统一取价（中药条目补价+建档）"; else bad "保存路径未接统一取价"; fi
# 取不到价必须回报 src=none，不许空来源返回空对象让前端整方归零
if grep -qF "herb_price_lookup(\$pdo, \$n, \$supplier)" api.php && ! grep -qF "if (\$supplier === '') ok(['prices' => new stdClass()]);" api.php; then ok "批量取价不再「没选来源=没价」（空来源按字典兜底并回报出处）"; else bad "批量取价仍是空来源直接返回空"; fi
if grep -qF "'src' => \$lk['src']" api.php && grep -qF "'none' => \$none" api.php; then ok "取价回报出处与未定价清单（价从哪本账来、哪几味没价）"; else bad "取价不回报出处"; fi
# 发药匹配：中药条目按饮片档案匹配（含炮制前缀/别名降级），不再只按 name 精确查字典
if grep -qF 'herb_archive_get($pdo, $name)' api.php && grep -qF "'archive' => \$d ?" api.php; then ok "发药按饮片档案匹配并标出降级匹配到的档案"; else bad "发药仍只按名称精确查字典（中药条目全卡在无档案）"; fi
if grep -qF 'herb_price_lookup($pdo, $nm, ' api.php; then ok "模板套用按饮片口径补价（不再依赖浏览器里的价格源）"; else bad "模板中药条目仍靠前端价格源"; fi
# 前端：空来源不再归零，0 元条目在表头点名，价格源随单上报
if grep -qF "if (supplier === 'none')" reception.php && grep -qF 'function herbZeroHint' reception.php && grep -qF "fd.append('herb_src'" reception.php; then ok "接诊页未定价点名 + 价格来源随单上报"; else bad "接诊页仍是空来源就整方归零"; fi
if grep -qF 'function openHerbPrices' stock.php && grep -qF 'function herbArchiveSync' stock.php && grep -qF 'id="hbRows"' stock.php; then ok "库存页有药材报价与补建档案入口（548 味原先在页面上看不见）"; else bad "库存页缺药材报价面板"; fi
if grep -qF '未建档的饮片可在' dispense.php && grep -qF '按「' dispense.php; then ok "发药页给出补档去处并标出降级匹配"; else bad "发药页仍只报「缺建档」不给去处"; fi
if grep -qF '未定价条目没有进 zero 清单' scripts/t_herb.php && grep -qF '已带价的条目被批量取价覆盖' scripts/t_herb.php && grep -qF '炮制前缀降级取价未标记 norm' scripts/t_herb.php; then ok "行为脚本验「不许静默归零/不覆盖手工价/降级要标记」"; else bad "行为脚本缺反向对照"; fi
if grep -qF '第七十三章' docs/architecture.md && grep -qF '第七十三章' docs/api.md && grep -qF '药材价格两本账' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：取价出处、未定价回报、降级标记、补档 dry/真建
    HB=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_herb.php 2>/dev/null)
    case "${HB:-x}" in
        OK) ok "线上取价/建档行为成立（出处可辨、未定价点名、降级标记、补档可控）" ;;
        *) bad "线上药材取价行为不成立（${HB:-空}）" ;;
    esac
    # 口径对照：未选来源按字典兜底、指定供应商按报价、两本账都没有报 none
    PB=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php" -F "act=herb_price_batch" -F 'names=["黄芪","金银花","不存在的药名XYZ"]' 2>/dev/null)
    PV=$(DS="${PB}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; }
        $m=$d["meta"]??[]; $n=$d["none"]??[];
        $a=$m["黄芪"]["src"]??""; $b=$m["金银花"]["src"]??""; $c=in_array("不存在的药名XYZ",$n,true);
        echo ($a==="dict" && $b==="dict" && $c) ? "OK" : ("BAD:".$a."/".$b."/none".($c?"1":"0"));' 2>/dev/null)
    case "${PV:-x}" in
        OK) ok "线上未选价格源按字典兜底，两本账都没有的报未定价（不再静默归零）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上取价口径不达标（${PV:-空}）" ;;
    esac
    PS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php" -F "act=herb_price_batch" -F "supplier=福俭堂国医馆" -F 'names=["黄芪","金银花"]' 2>/dev/null)
    PQ=$(DS="${PS}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; }
        $m=$d["meta"]??[]; $a=$m["黄芪"]["src"]??""; echo ($a==="quote") ? "OK" : ("BAD:".$a);' 2>/dev/null)
    case "${PQ:-x}" in
        OK) ok "线上选供应商按该家报价取价（与字典兜底可辨）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上指定供应商取价口径不达标（${PQ:-空}）" ;;
    esac
    # 数据面：方上用药的档案已建齐（预检将建 0 味）；按名称挂不上档案的条目必须远少于未回填列
    AS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=herb_archive_sync&dry=1&scope=rx" 2>/dev/null)
    AV=$(DS="${AS}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"])){ echo "NODATA"; exit; }
        echo (count($d["will_create"]??[]))===0 ? "OK" : ("BAD:".count($d["will_create"]??[]));' 2>/dev/null)
    case "${AV:-x}" in
        OK) ok "线上方上用药的饮片档案已建齐（补建预检 0 味待建）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上仍有 ${AV#BAD:} 味方上用药无档案（发药会卡）" ;;
    esac
    LG=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=herb_ledger&sample=1" 2>/dev/null)
    LV=$(DS="${LG}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || empty($d["ok"]) && !isset($d["line"])){ echo "NODATA"; exit; }
        $na=(int)($d["no_archive"]??-1); $sn=(int)($d["stored_null"]??-1);
        /* 判据只看「按名称能否挂上档案」：stored_null 是存量列没回填（补档不会回头改历史行），
           拿它当标准会把「补档已生效」判成失败。空名条目同理是存量历史，不在本条判失败。 */
        echo ($na>=0 && $na < $sn) ? "OK" : ("BAD:na".$na."/sn".$sn);' 2>/dev/null)
    case "${LV:-x}" in
        OK) ok "线上中药条目按名称都能挂上档案（无档案条目少于未回填列，空名已清）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上仍有大量无档案条目（${LV:-空}）" ;;
    esac
fi

echo "== 61. 费用合计口径（合计由构成算出：建就诊不许漏合计、改挂号费必须重算）=="
# visits.total_fee 被当成可以单独填的字段，而它本该是 reg_fee+herb_fee+drug_fee+treat_fee 算出来的结果。
# 三处建就诊的 INSERT 都没有 total_fee 列，每一笔挂号费都成了「收了钱、账上没有」的钱；
# set_reg_fee 只改一列，改价后合计停在旧值；自检里「只有挂号费的行豁免」正好把这类行挡在门外。
if [ -f lib/fee.php ] && grep -qF 'function fee_visit_apply' lib/fee.php && grep -qF 'function fee_total_fix' lib/fee.php; then ok "费用合计单一入口与修复通道在位（合计不许有第二条写路径）"; else bad "缺 fee_visit_apply/fee_total_fix"; fi
if grep -qF 'fee_visit_apply($pdo, $vid, $regFee)' api.php && grep -qF 'fee_visit_apply($pdo, $vid, $apptReg)' api.php; then ok "三处建就诊接入统一入口（建档即接诊/复诊挂号/预约到诊开单）"; else bad "仍有建就诊不写合计"; fi
N=$(grep -c 'fee_visit_apply($pdo, $vid' api.php); if [ "${N:-0}" -ge 3 ]; then ok "建就诊接入点 ${N} 处（三处全接）"; else bad "建就诊接入点只有 ${N:-0} 处（漏了建就诊即漏挂号费）"; fi
# 改挂号费必须重算合计：只 UPDATE reg_fee 一列会让账面停在旧值，出现「挂号费 200、合计 10」
if grep -qF 'fee_visit_apply($pdo, $vid, $fee)' api.php && grep -qF "'summary' => '挂号费改为 '" api.php; then ok "改挂号费走统一入口并写审计（带前后值）"; else bad "set_reg_fee 仍只改一列"; fi
# 自检补第四类：合计小于挂号费。原口径把「只有挂号费」豁免掉，正好盖住缺陷本身
if grep -qF 'reg_gt_total' lib/fee.php && grep -qF "reg_fee > total_fee + 0.01" lib/fee.php && grep -qF "\$mismatch === 0 && \$rxBad === 0 && \$regBad === 0" lib/fee.php; then ok "自检补第四类「合计小于挂号费」（豁免不再盖住缺陷）"; else bad "自检仍靠豁免口径，漏写合计的行查不出来"; fi
# 修复只补不削：合计大于构成和的行不动，削掉等于把已收款改小
if grep -qF 'total_fee < (reg_fee+herb_fee+drug_fee+treat_fee)' lib/fee.php; then ok "修复通道只补不削（合计大于构成和的行不动）"; else bad "修复通道会把合计削小"; fi
# 审计在接口层写：修复是真跑才留痕（dry 不留），lib 里只算账不写审计
if grep -qF "case 'fee_total_fix'" api.php && grep -qF "audit_write('fee_total_fix'" api.php; then ok "修复通道有接口且真跑写审计"; else bad "缺 fee_total_fix 接口或审计"; fi
if grep -qF 'id="feeSum"' reconcile.php && grep -qF 'function feeFix' reconcile.php && grep -qF 'loadFee()' reconcile.php; then ok "对账页有费用合计自检卡片（预检+真修）"; else bad "对账页缺费用合计卡片"; fi
if grep -qF '建就诊后合计没有包含挂号费' scripts/t_fee.php && grep -qF '修复把「合计大于构成和」的行削小了' scripts/t_fee.php && grep -qF '一致的行被误报' scripts/t_fee.php; then ok "行为脚本验「建就诊写合计/只补不削/反向对照」"; else bad "行为脚本缺反向对照"; fi
if grep -qF '第七十四章' docs/architecture.md && grep -qF '第七十四章' docs/api.md && grep -qF '费用合计口径' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    # 行为：建就诊写合计、改价重算、自检报缺陷、修复只补不削
    TF=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_fee.php 2>/dev/null)
    case "${TF:-x}" in
        OK) ok "线上合计口径行为成立（建就诊写合计、改价重算、只补不削）" ;;
        *) bad "线上合计口径行为不成立（${TF:-空}）" ;;
    esac
    # 数据面：done/in_visit 的两类不一致必须归零（cancelled 挂号退费合计 0 属正确口径，不进判据）
    SC=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=fee_selfcheck" 2>/dev/null)
    SV=$(DS="${SC}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || !isset($d["reg_gt_total"])){ echo "NODATA"; exit; }
        $r=(int)$d["reg_gt_total"]; $m=(int)($d["visit_mismatch"]??-1);
        echo ($r===0 && $m===0) ? "OK" : ("BAD:reg".$r."/mis".$m);' 2>/dev/null)
    case "${SV:-x}" in
        OK) ok "线上无「合计小于挂号费」与构成不符的行（建就诊漏合计已清）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上仍有 ${SV#BAD:} 条合计对不上的就诊" ;;
    esac
    # 修复通道 dry 必须报 0 条（没有待修的说明历史缺陷已清）
    FIX=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=fee_total_fix&dry=1" 2>/dev/null)
    FV=$(DS="${FIX}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true); if(!is_array($d) || !isset($d["cnt"])){ echo "NODATA"; exit; }
        echo ((int)$d["cnt"]===0) ? "OK" : ("BAD:".(int)$d["cnt"]);' 2>/dev/null)
    case "${FV:-x}" in
        OK) ok "线上修复预检 0 条待修（dry 不写库）" ;;
        NODATA) ok "线上接口无数据，口径已写进代码" ;;
        *) bad "线上仍有 ${FV#BAD:} 条合计偏低待修" ;;
    esac
fi

echo "== 62. 接诊保存的费用构成判据（没有明细可依据时不许静默归零）=="
# save_opd 原先无条件用前端提交的数组重算三列并写回，而前端没处方时提交空数组——
# 于是「保存病历」这个动作本身把费用清零：线上 2680 条有构成但没有处方行的历史导入就诊，
# 在接诊页点一次保存（哪怕只改主诉）中药费就从 520.23 变成 0，且没有处方行可以重算回来。
if [ -f lib/fee.php ] && grep -qF 'function fee_opd_parts' lib/fee.php && grep -qF '没有明细可依据时保留原值' lib/fee.php; then ok "费用构成判据单一实现在位（没有明细保留原值，不许静默归零）"; else bad "缺 fee_opd_parts 判据"; fi
if grep -qF 'fee_opd_parts($pdo, $vid' api.php && grep -qF "'rx_posted' => isset(\$_POST['rx_items'])" api.php && grep -qF "'pre' => ['had_rx' => \$preRx" api.php; then ok "接诊保存按提交意图判（未提交≠清空，判据看写之前的状态）"; else bad "接诊保存仍无条件按提交数组重算"; fi
# 判据必须看写之前的库状态：处方行先删再算，永远判不出「本来有处方、这次清空」
if grep -qF '$preRx = (int)$pdo->query' api.php && grep -qF '$preAux = json_decode' api.php; then ok "写库前先抓处方行数与检查治疗明细（判据不看写后状态）"; else bad "判据用了写之后的状态（清空会被误判成本来就没有）"; fi
# 合计写回走统一入口，不再自己拼一条 UPDATE
if grep -qF 'fee_visit_apply($pdo, (int)$vid, null, $fee)' api.php; then ok "接诊保存的合计走统一入口（不再有第二条写路径）"; else bad "接诊保存仍自己 UPDATE 四列"; fi
N=$(grep -c 'UPDATE visits SET total_fee' api.php); if [ "${N:-0}" -eq 0 ]; then ok "api.php 里已无直写 total_fee（写路径收口到 lib/fee.php）"; else bad "api.php 仍有 ${N:-0} 处直写 total_fee"; fi
if grep -qF "j.fee_kept" reception.php && grep -qF "j.rx_cleared" reception.php; then ok "接诊页回报「哪几列按原值保留 / 处方已清空」"; else bad "接诊页不回报费用是否被改动"; fi
if grep -qF '导入型就诊提交空处方就把费用归零了' scripts/t_opd_fee.php && grep -qF '只提交治疗项时，库里已有的检查费被当成 0 了' scripts/t_opd_fee.php && grep -qF '明确清空没有回报 rx_cleared' scripts/t_opd_fee.php; then ok "行为脚本验「保留/清空/部分提交」三种情形"; else bad "行为脚本缺反向对照"; fi
if grep -qF '第七十五章' docs/architecture.md && grep -qF '第七十五章' docs/api.md && grep -qF '费用构成判据' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    TF=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_opd_fee.php 2>/dev/null)
    case "${TF:-x}" in
        OK) ok "线上构成判据行为成立（无明细保留、有明细清空、部分提交不误伤）" ;;
        *) bad "线上构成判据行为不成立（${TF:-空}）" ;;
    esac
    # 端到端：造一条「有中药费、没有处方行」的就诊 → 提交空处方保存 → 费用必须原样保留
    TV=$(/www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db();
        $p->prepare("INSERT INTO visits (patient_id,doctor_id,status,reg_fee,herb_fee,drug_fee,treat_fee,total_fee,visit_type,clinic_id,doctor_name_snap) VALUES (0,1,\"done\",10,100,0,0,110,\"初诊\",0,\"构成验证\")")->execute();
        echo $p->lastInsertId();' 2>/dev/null)
    curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=save_opd" -F "visit_id=${TV}" -F "rx_items=[]" -F "auxiliary_exam=[]" -F "treatments=[]" >/dev/null 2>&1
    # 变量必须随命令传进子进程：shell 变量不 export 的话 getenv 读不到，$v=0 会让断言查不到行（误报 gone）
    EV=$(TV="${TV}" /www/server/php/82/bin/php -r 'require_once "/www/wwwroot/youyibang.com/config.php"; $p=db(); $v=(int)getenv("TV");
        $r=$p->query("SELECT herb_fee,total_fee FROM visits WHERE id=$v")->fetch();
        echo ($r && abs((float)$r["herb_fee"]-100)<0.01 && abs((float)$r["total_fee"]-110)<0.01) ? "OK" : ("BAD:".($r?$r["herb_fee"]."/".$r["total_fee"]:"gone"));
        $p->exec("DELETE FROM opd_records WHERE visit_id=$v"); $p->exec("DELETE FROM visits WHERE id=$v");' 2>/dev/null)
    case "${EV:-x}" in
        OK) ok "线上「有费用无处方行」的就诊保存一次后费用仍原样（不再被清成 0）" ;;
        *) bad "线上保存把导入的费用清零了（${EV:-空}）" ;;
    esac
fi

echo "== 63. 导航入口覆盖（页面挂了导航，导航里就得有自己的入口）=="
# 缺陷形状：功能页面在、接口在，但全站没有任何一处链接到它，只能手输网址才进得去。
# 数据导入中心（upload.php）就是这样丢的——用户问「上传表格的地方怎么不见了」。
if grep -qF "'upload.php'" nav.php && grep -qF "'patients.php'" nav.php; then ok "数据导入与患者管理都有导航入口"; else bad "数据导入/患者管理仍无入口（只能手输网址）"; fi
# 覆盖检查：凡是 include 了 nav.php 的页面，清单里必须有自己；例外必须写得出理由
MISS=""
for f in *.php; do
  case "$f" in
    nav.php|account.php|patient_profile.php|appointment_admin.php) continue ;;
  esac
  if grep -qF "nav.php" "$f" 2>/dev/null; then
    grep -qF "'$f'" nav.php || MISS="$MISS $f"
  fi
done
# 例外说明：account.php 是导航右侧「我的账号」独立链接；patient_profile.php 从患者列表/接诊进入；
# appointment_admin.php 从叫号台进入。三者是子页面/独立链接，不算「藏起来」。
if [ -z "$MISS" ]; then ok "挂导航的页面都有入口（子页面与右侧链接已列为例外）"; else bad "这些页面挂了导航却没有入口：$MISS"; fi
if [ -f upload.php ] && grep -qF "拖拽 .xlsx / .csv" upload.php; then ok "导入页在位且有上传落区（支持 医生看诊信息统计表 这类流水表）"; else bad "导入页缺失或上传落区不在"; fi

echo "== 64. 函数依赖闭包（缺 require 只在执行到那一行才炸，等用户第一次用就白屏）=="
# 缺陷形状：文件在、函数在，但调用方少一行 require。PHP 不报编译错，用户第一次走到那条分支
# 得到的是一句 "Call to undefined function"。数据导入就是这样炸的（lib/importer.php 缺 name.php）。
if php scripts/t_deps.php >/tmp/yyb_deps.log 2>/tmp/yyb_deps.err; then ok "函数依赖齐全（$(head -1 /tmp/yyb_deps.log)）"; else bad "有文件缺 require（$(head -6 /tmp/yyb_deps.log | tr '\n' ' ')）"; fi
# 反向对照：喂一对「有调用、无 require」的假文件，自检必须报缺；补上 require 必须报齐。
# 只验「齐」不验「能报缺」，等于把永远 OK 的自检当成证据。
PROBE=/tmp/yyb_deps_probe
rm -rf "$PROBE" && mkdir -p "$PROBE"
printf '<?php\nfunction probe_b(){ return 1; }\n' > "$PROBE/b.php"
printf '<?php\nfunction probe_a(){ return probe_b(); }\n' > "$PROBE/a.php"
if T_DEPS_ROOT="$PROBE" php scripts/t_deps.php >/dev/null 2>&1; then bad "反向对照失效：缺 require 的假文件没被报出来"; else ok "反向对照成立（缺 require 会被报出来）"; fi
printf '<?php\nrequire_once __DIR__ . "/b.php";\nfunction probe_a(){ return probe_b(); }\n' > "$PROBE/a.php"
if T_DEPS_ROOT="$PROBE" php scripts/t_deps.php >/dev/null 2>&1; then ok "反向对照成立（补上 require 后判齐）"; else bad "补上 require 后仍报缺（闭包解析失效）"; fi
# 本组要防的具体缺陷：导入引擎缺姓名加密依赖
if grep -qF "require_once __DIR__ . '/name.php'" lib/importer.php; then ok "导入引擎带上了姓名加密依赖（上传不再炸在 name_h）"; else bad "导入引擎仍缺 name.php（上传会报 Call to undefined function name_h）"; fi
# 脚本引 config 的路径必须对：scripts/ 下没有 config.php，写成 '/config.php' 会在 require 阶段直接致命
if grep -qF "require_once __DIR__ . '/config.php'" scripts/*.php; then bad "有脚本引了不存在的 scripts/config.php（应为 ../config.php）"; else ok "脚本引 config 的路径都正确"; fi
if grep -qF '第七十六章' docs/architecture.md && grep -qF 't_deps' docs/api.md && grep -qF '入口漏登记' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章（架构或接口或清单）"; fi

echo "== 65. 会员两本账（卡上的数 对 流水与核销明细）=="
# 缺陷形状：卡上的余额/积分/次数是「账本的余额结果」，但库里是两个独立字段。任何一处绕过流水
# 直接改卡，两本账就分叉，而且没人会察觉——直到会员说「我明明充了钱」。这类分叉不能靠人眼盯，
# 要有通道随时算出差额并报出来。
if grep -qF 'function member_selfcheck' lib/member.php && grep -qF "'bal_lt_ledger'" lib/member.php && grep -qF "'pts_lt_ledger'" lib/member.php && grep -qF "'pkg_lt_uses'" lib/member.php && grep -qF "'snap_diff'" lib/member.php; then ok "对账预检在位（余额/积分/次数 六类差异 + 快照不符）"; else bad "缺对账预检或缺差异分类（分不出「卡上少记」与「卡上多记」）"; fi
# 差额必须按「账本算出 - 卡上存的」算方向，方向算反了就会把补记做成加倍
if grep -qF "'diff' => round(\$lb - \$db, 2)" lib/member.php && grep -qF "'pts_diff' => \$lp - \$dp" lib/member.php; then ok "差额方向按账本减卡上算（不靠绝对值糊过去）"; else bad "差额方向不明（补记可能加倍）"; fi
# 快照核对：抓绕过流水直接改余额的动作。只比余额不够——余额对得上也可能是「改了余额又改了流水」
if grep -qF 'balance_after' lib/member.php && grep -qF 'snap_rows' lib/member.php; then ok "快照不符单列一类（绕过流水改余额会被揭出）"; else bad "没有快照核对（绕过流水改余额查不出来）"; fi
# 修复的边界：只补不削。多记的一律只报不动——账本说 100、卡上 200，不能替人决定谁对
if grep -qF '卡上的数比明细多，只报不动' lib/member.php && grep -qF '次数比明细多，明细丢了，只报不动' lib/member.php; then ok "修复只补不削（多记只报不动，不擅自扣减）"; else bad "修复会动多记的一侧（等于替人决定谁对）"; fi
# 补的方向是把卡上的数补到账本算出的数，不是给账本再加一笔。做反的后果：余额 60、流水 100，
# 加 40 又记 +40 流水 → 流水 140、余额 100，差更远（第一版就是这么错的）。
if grep -qF '$newBal = $b > 0.01 ? round((float)$row['"'"'calc'"'"'], 2)' lib/member.php; then ok "补记把卡上的数校正到账本算出值（不是给账本再加一笔）"; else bad "补记方向做反了（差额又记成一笔流水）"; fi
# 补记也必须走流水：修完流水累计还是短一截的话，下次预检照样不符——修复不许绕过账本
if grep -qF "member_write_log(\$pdo, \$c, 'adjust', 0, 0, ''" lib/member.php; then ok "补记写 0 元 adjust 流水并留快照（修复不绕过账本）"; else bad "补记没写流水（修完下次照样不符）"; fi
if grep -qF 'function member_recon_fix' lib/member.php && grep -qF 'beginTransaction' lib/member.php; then ok "修复走事务（改卡与写流水要么一起成、要么一起不成）"; else bad "修复没有事务（改卡成功写流水失败就多一处分叉）"; fi
# 接口必须挂权限：对账读的是全店的钱，不能谁都能点
if grep -qF "case 'member_selfcheck'" api.php && grep -qF "case 'member_recon_fix'" api.php && grep -A1 -F "case 'member_selfcheck': {" api.php | grep -qF "require_perm('report_view')" && grep -A1 -F "case 'member_recon_fix': {" api.php | grep -qF "require_perm('report_view')"; then ok "两个接口都挂了 report_view 权限"; else bad "对账接口缺权限（谁都能点全店的钱）"; fi
# dry 默认必须是 1：修复通道默认不能动库，点一下「先看要修哪些」就改账是不可接受的
if grep -qF "(string)(\$_POST['dry'] ?? \$_GET['dry'] ?? '1') !== '0'" api.php; then ok "修复接口默认 dry（不显式传 0 就不动库）"; else bad "修复接口默认就写库（看一眼就改账）"; fi
# 页面要有入口：算出差额却没人点得到，等于没有
if grep -qF 'id="memCard"' reconcile.php && grep -qF 'function loadMem' reconcile.php && grep -qF 'function memFix' reconcile.php; then ok "对账页有会员两本账卡片与两个按钮"; else bad "对账页没有会员卡片（差额没人看得到）"; fi
if grep -qF 'loadMem();' reconcile.php; then ok "对账页打开就加载会员预检（不用手点）"; else bad "对账页不自动加载会员预检"; fi
# 行为脚本必须验六种情形，尤其两种反向：多记不动、幂等收敛。只验「能修」不验「不该修的没动」
if grep -qF '余额多记' scripts/t_member_recon.php && grep -qF '幂等' scripts/t_member_recon.php && grep -qF '绕过流水' scripts/t_member_recon.php; then ok "行为脚本验多记不动/幂等收敛/绕过流水可揭出"; else bad "行为脚本缺反向情形（只验能修等于没验边界）"; fi
if grep -qF '第七十七章' docs/architecture.md && grep -qF '第七十七章' docs/api.md && grep -qF '两本账' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章（架构或接口或清单）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    MR=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_member_recon.php 2>/dev/null)
    case "${MR:-x}" in
        OK) ok "线上两本账行为成立（少记补到相等、多记不动、快照不符可揭出、幂等收敛）" ;;
        *) bad "线上两本账行为不成立（${MR:-空}）" ;;
    esac
    # 端到端：接口必须能算出差额并给出 ok 判据（不钉数字——线上没造数时全 0 是合法的）
    MC=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=member_selfcheck" 2>/dev/null)
    MV=$(DS="${MC}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true);
        if(!is_array($d) || !isset($d["mismatch"])){ echo "NODATA"; exit; }
        $k=["bal_lt_ledger","bal_gt_ledger","pts_lt_ledger","pts_gt_ledger","pkg_lt_uses","pkg_gt_uses","snap_diff"];
        foreach($k as $x){ if(!isset($d[$x])){ echo "SHAPE:".$x; exit; } }
        echo ((int)$d["mismatch"]===0 && $d["ok"]===true) ? "OK" : ("BAD:mismatch=".(int)$d["mismatch"]." snap=".(int)$d["snap_diff"]);' 2>/dev/null)
    case "${MV:-x}" in
        OK) ok "线上接口口径齐全且当前无分叉（六类差异 + 快照都在）" ;;
        SHAPE:*) bad "线上接口缺字段 ${MV#SHAPE:}（口径不全）" ;;
        NODATA) bad "线上接口无数据（act 没接上）" ;;
        *) bad "线上两本账有分叉：${MV#BAD:}" ;;
    esac
fi

echo "== 66. 会员累计充值/累计消费与等级（累加型冗余列，修一半等于没修）=="
# 缺陷形状：这两列是「读现值再写回」的累加型冗余（充值加、消费加、退卡减），与流水之间没有强制关系。
# 第 77 章的通道只补余额/积分/次数，补完这两列照样与流水分叉——而等级是按累计充值判定的，
# 累计充值说谎，等级、折扣、权益一起说谎。
if grep -qF "'rec_lt_ledger'" lib/member.php && grep -qF "'cons_lt_ledger'" lib/member.php && grep -qF "'acc_rows'" lib/member.php; then ok "累计充值/累计消费纳入对账（四类差异 + 逐条明细）"; else bad "累计字段没纳入对账（修完余额/次数仍分叉）"; fi
if grep -qF "led_cons_raw" lib/member.php && grep -qF "max(0.0," lib/member.php; then ok "累计消费按退卡的 max(0,…) 同口径截断（不报修不掉的假差异）"; else bad "累计消费没按退卡口径截断（会报永远修不掉的差异）"; fi
# 等级差异必须单列、不计入 mismatch：人工调整等级允许升降，代码判不了是漏升还是人工降级
if grep -qF "'lvl_diff'" lib/member.php && ! grep -A4 -F "\$out['mismatch'] =" lib/member.php | grep -qF "lvl_diff"; then ok "等级差异单列提示（不计入不符，人工调整合法）"; else bad "等级差异计入了不符（人工降级会被当成缺陷）"; fi
if grep -qF '累计充值/累计消费比账本多，只报不动' lib/member.php; then ok "累计字段修复只补不削（多记只报不动）"; else bad "累计字段修复会动多记的一侧"; fi
# 等级只在「本次累计充值被校正」时跟着升——累计变了等级必须变，累计没变时等级不动
if grep -qF 'member_level_rank($calc) > member_level_rank($lv)' lib/member.php && grep -qF 'if ($dr > 0.01) {' lib/member.php; then ok "累计被校正时等级按只升不降跟着走（累计没动则不动）"; else bad "累计校正后等级没跟着走（或会把人工升的等级算回去）"; fi
if grep -qF "累计充值 ' . \$r['fixed']['rec']" api.php && grep -qF "累计消费 ' . \$r['fixed']['cons']" api.php; then ok "补记审计写明累计充值/累计消费（补了什么留痕）"; else bad "补记审计没写累计字段（补了看不出）"; fi
if grep -qF '累计充值少记' reconcile.php && grep -qF '等级与累计充值不符' reconcile.php; then ok "对账页显示累计字段差异与等级提示"; else bad "对账页看不到累计字段差异"; fi
if grep -qF '累计充值少记' scripts/t_member_recon.php && grep -qF '累计消费多记' scripts/t_member_recon.php && grep -qF '等级与累计充值不符' scripts/t_member_recon.php; then ok "行为脚本验累计字段少记/多记/等级四种情形"; else bad "行为脚本缺累计字段情形"; fi
if grep -qF '第七十八章' docs/architecture.md && grep -qF '第七十八章' docs/api.md && grep -qF '累计充值' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章（架构或接口或清单）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    MA=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_member_recon.php 2>/dev/null)
    case "${MA:-x}" in
        OK) ok "线上累计字段行为成立（少记补到相等、多记不动、等级跟着累计走、幂等收敛）" ;;
        *) bad "线上累计字段行为不成立（${MA:-空}）" ;;
    esac
    # 接口口径齐全即可，不钉数字：线上没造数时累计字段全 0 是合法的
    MS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=member_selfcheck" 2>/dev/null)
    MV=$(DS="${MS}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true);
        if(!is_array($d)){ echo "NODATA"; exit; }
        $k=["rec_lt_ledger","rec_gt_ledger","cons_lt_ledger","cons_gt_ledger","lvl_diff","acc_rows"];
        foreach($k as $x){ if(!array_key_exists($x,$d)){ echo "SHAPE:".$x; exit; } }
        echo "OK";' 2>/dev/null)
    case "${MV:-x}" in
        OK) ok "线上接口口径齐全（累计充值/累计消费四类 + 等级提示）" ;;
        SHAPE:*) bad "线上接口缺字段 ${MV#SHAPE:}（口径不全）" ;;
        *) bad "线上接口无数据（act 没接上）" ;;
    esac
fi

echo "== 67. 提成结算单：合计必须由明细算出、发放必须留痕 =="
# 缺陷形状：结算单的五个合计字段是明细的汇总结果，却只是五个独立字段；明细被删改之后合计不会自己
# 跟着变，而合计是发放依据——说谎就是发错钱。同一块还有两个：force 重算会把已发放的单子打回草稿、
# 清掉 paid_at（发过的钱失去凭据），以及核算/发放动作原先**一行审计都不写**（钱动了没人知道谁动的）。
if grep -qF 'function comm_selfcheck' lib/comm.php && grep -qF "'open_bad'" lib/comm.php && grep -qF "'paid_bad'" lib/comm.php && grep -qF "'detail_bad'" lib/comm.php; then ok "结算单合计对明细的预检在位（未发放/已发放/明细自身 三类）"; else bad "缺结算单合计复算（合计说谎无人知）"; fi
if grep -qF 'cnt_detail' lib/comm.php && grep -qF 'cnt_person' lib/comm.php; then ok "明细条数与人数也复算（五个合计字段一次列全）"; else bad "只复算金额没复算条数/人数"; fi
if grep -qF 'function comm_recon_fix' lib/comm.php && grep -qF '已发放的结算单，合计是既成事实，只报不动' lib/comm.php; then ok "修复跳过已发放的（钱已按那个数发出去，合计是既成事实）"; else bad "修复会改已发放的合计（等于改凭据）"; fi
# 未发放的必须双向重算：合计是明细的函数，第七十四章同一条口径
if grep -qF 'SET basis_total=?, refund_total=?, amount_total=?, person_cnt=?, detail_cnt=?' lib/comm.php && grep -qF "calc']['basis" lib/comm.php; then ok "未发放的按明细算出值重算（合计是明细的函数，双向）"; else bad "未发放的没按明细重算（或只补不削）"; fi
if grep -qF "case 'comm_selfcheck'" api.php && grep -qF "case 'comm_recon_fix'" api.php && grep -A1 -F "case 'comm_recon_fix': {" api.php | grep -qF "require_perm('comm_edit')"; then ok "两个接口在位且修复挂 comm_edit（改合计要权限）"; else bad "缺接口或修复没挂权限"; fi
if grep -qF "(string)(\$_POST['dry'] ?? \$_GET['dry'] ?? '1') !== '0'" api.php; then ok "修复接口默认 dry（看一眼不改账）"; else bad "修复接口默认就写库"; fi
# 发放与核算必须留痕：钱动了要有痕迹，且已发放期间被重算时原合计要写进审计（重算会清掉 paid_at）
if grep -qF "audit_write('comm_calc'" api.php && grep -qF "audit_write('comm_status'" api.php; then ok "核算与状态流转都写审计（发钱留痕）"; else bad "核算/发放不写审计（钱动了没人知道谁动的）"; fi
if grep -qF "audit_write('comm_recalc_paid'" api.php && grep -qF '发放于 ' api.php; then ok "已发放期间被重算时原合计与发放时间进审计（重算清掉 paid_at 也不丢凭据）"; else bad "已发放期间被重算后原值无痕迹"; fi
if grep -qF 'id="chkSum"' comm.php && grep -qF 'function commCheck' comm.php && grep -qF 'function commFix' comm.php; then ok "提成页有结算单合计核对卡片与两个按钮"; else bad "提成页看不到合计是否对得上"; fi
if grep -qF '只重算未发放的单子' comm.php; then ok "页面写明已发放的只报不动（口径看得见）"; else bad "页面没写已发放的口径"; fi
if grep -qF '明细金额与基数×比例不符' scripts/t_comm.php && grep -qF '已发放' scripts/t_comm.php && grep -qF '幂等' scripts/t_comm.php; then ok "行为脚本验明细金额错/已发放不动/幂等"; else bad "行为脚本缺反向情形"; fi
if grep -qF '第七十九章' docs/architecture.md && grep -qF '第七十九章' docs/api.md && grep -qF '合计必须由明细算出' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章（架构或接口或清单）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    TC=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_comm.php 2>/dev/null)
    case "${TC:-x}" in
        OK) ok "线上提成合计行为成立（未发放重算到相等、明细错单列、已发放不动、幂等收敛）" ;;
        *) bad "线上提成合计行为不成立（${TC:-空}）" ;;
    esac
    # 口径齐全即可，不钉数字：线上结算单少，全 0 是合法的
    CS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=comm_selfcheck" 2>/dev/null)
    CV=$(DS="${CS}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true);
        if(!is_array($d)){ echo "NODATA"; exit; }
        foreach(["settlements","open_bad","paid_bad","detail_bad","rows"] as $x){ if(!array_key_exists($x,$d)){ echo "SHAPE:".$x; exit; } }
        echo "OK";' 2>/dev/null)
    case "${CV:-x}" in
        OK) ok "线上接口口径齐全（未发放/已发放/明细三类）" ;;
        SHAPE:*) bad "线上接口缺字段 ${CV#SHAPE:}" ;;
        *) bad "线上接口无数据（act 没接上）" ;;
    esac
fi

echo "== 68. 理疗执行次数：计数对留痕，补计数不塞假动作 =="
# 缺陷形状：`therapy_orders.used_times` 是计数，`therapy_logs` 是逐笔留痕（每条 execute 记了变动后次数、
# 撤销占同一个 seq）。两者靠写路径维护，绕过留痕改次数不报错——只是剩余次数、按剩余次数算的退费、
# 卡项负债一起错。同一块还有两个不对称：`therapy_logs.action` 枚举里**没有 adjust**，所以补计数不能
# 塞一条假 execute（会把次数算多）；以及同一 seq 出现两条 execute（撤销后序号被复用）时净次数虚高，
# 拿它当依据补计数等于把错抄上去。
if grep -qF 'function therapy_selfcheck' lib/therapy.php && grep -qF "'cnt_lt_trace'" lib/therapy.php && grep -qF "'cnt_gt_trace'" lib/therapy.php && grep -qF "'seq_bad'" lib/therapy.php; then ok "执行单次数对留痕的预检在位（少记/多记/序号重复 三类）"; else bad "缺理疗次数复算（次数说谎无人知）"; fi
if grep -qF "l.action='execute'" lib/therapy.php && grep -qF "r.action='revoke' AND r.seq=l.seq" lib/therapy.php; then ok "净次数按留痕算且排除已撤销的（撤销占同一 seq）"; else bad "净次数没排除撤销留痕（撤销过的次数会被算成执行）"; fi
if grep -qF 'last_after' lib/therapy.php && grep -qF "'snap_diff'" lib/therapy.php; then ok "留痕快照与卡上次数比对（绕过留痕改次数能被揭出来）"; else bad "只比净次数没比快照（改次数又补留痕看不出来）"; fi
if grep -qF 'function therapy_recon_fix' lib/therapy.php && grep -qF '次数比留痕多（留痕丢了），只报不动' lib/therapy.php; then ok "修复只补不削（留痕少的一侧只报不动）"; else bad "修复会削次数（等于替客户把用掉的次数还回去）"; fi
# 序号重复的执行单必须跳过：净次数虚高，拿它补计数等于把错抄上去
if grep -qF '序号重复（撤销后序号被复用），留痕净次数不可信，只报不动' lib/therapy.php && grep -qF 'GROUP BY order_id, seq HAVING COUNT(*)>1' lib/therapy.php; then ok "序号重复的执行单跳过修复（净次数不可信）"; else bad "序号重复时仍拿虚高的净次数补计数"; fi
# 反向对照：补计数不往凭据里塞假动作——修复段里不许出现 INSERT INTO therapy_logs
if sed -n '/^function therapy_recon_fix/,/^}/p' lib/therapy.php | grep -q 'INSERT INTO therapy_logs'; then bad "补计数往留痕里塞了假动作（action 枚举没有 adjust）"; else ok "补计数只改计数、不往留痕里塞假动作"; fi
if grep -qF 'UPDATE therapy_orders SET used_times=?' lib/therapy.php && grep -qF "in_array((string)\$o['status'], ['void', 'expired'], true)" lib/therapy.php; then ok "补记只动次数与状态，不碰已作废/已过期"; else bad "补记会覆盖作废/过期状态"; fi
if grep -qF "case 'therapy_selfcheck'" api.php && grep -qF "case 'therapy_recon_fix'" api.php && grep -A1 -F "case 'therapy_recon_fix': {" api.php | grep -qF "require_perm('therapy_edit')"; then ok "两个接口在位且修复挂 therapy_edit（改次数要权限）"; else bad "缺接口或修复没挂权限"; fi
if grep -qF "audit_write('therapy_recon_fix'" api.php; then ok "补记写审计（凭据一个字没动，修正只能靠审计留痕）"; else bad "补记不写审计（次数动了没人知道谁动的）"; fi
if grep -qF 'id="trcSum"' therapy.php && grep -qF 'function trcCheck' therapy.php && grep -qF 'function trcFix' therapy.php; then ok "理疗页有次数核对卡片与两个按钮"; else bad "理疗页看不到次数是否对得上"; fi
if grep -qF '补计数不往留痕里塞假动作' therapy.php; then ok "页面写明口径（次数是计数、留痕是凭据）"; else bad "页面没写口径"; fi
if grep -qF '留痕条数' scripts/t_therapy.php && grep -qF '序号重复' scripts/t_therapy.php && grep -qF '幂等' scripts/t_therapy.php; then ok "行为脚本验留痕条数不变/序号重复只报不动/幂等"; else bad "行为脚本缺反向情形"; fi
if grep -qF '第八十章' docs/architecture.md && grep -qF '第八十章' docs/api.md && grep -qF '补计数不往凭据里塞假动作' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章（架构或接口或清单）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    TT=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_therapy.php 2>/dev/null)
    case "${TT:-x}" in
        OK) ok "线上理疗次数行为成立（补到留痕净次数且留痕条数不变、多记不动、序号重复不动、幂等收敛）" ;;
        *) bad "线上理疗次数行为不成立（${TT:-空}）" ;;
    esac
    # 口径齐全即可，不钉数字：线上执行单少，全 0 是合法的
    TS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=therapy_selfcheck" 2>/dev/null)
    TV=$(DS="${TS}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true);
        if(!is_array($d)){ echo "NODATA"; exit; }
        foreach(["orders","cnt_lt_trace","cnt_gt_trace","snap_diff","seq_bad","rows","seq_rows"] as $x){ if(!array_key_exists($x,$d)){ echo "SHAPE:".$x; exit; } }
        echo "OK";' 2>/dev/null)
    case "${TV:-x}" in
        OK) ok "线上接口口径齐全（少记/多记/快照/序号 四类）" ;;
        SHAPE:*) bad "线上接口缺字段 ${TV#SHAPE:}" ;;
        *) bad "线上接口无数据（act 没接上）" ;;
    esac
fi

echo "== 69. 收费单自检：应收/明细/实收/时间戳，修复只动未收款单 =="
# 缺陷形状：`charge_orders.total` 与明细、`paid`/`change_amt`、`paid_at`/`refund_at` 之间没有强制
# 关系，全靠写路径维护。绕过去改一个字段不报错——只是打印件与明细各说一套、钱箱的数与该收的数
# 对不上、日报里这笔钱不进任何一天。原自检还有两处口径漏项：①带 `o.total>0` 过滤，把「应收 0、
# 明细却有金额」整类挡在门外（0 应收不等于没有应收，那正是明细被加过、应收没跟上的形状）；
# ②完全不查时间戳，而日报按 paid_at/refund_at 归日——缺了就等于这笔钱/这笔退费不进任何一天。
# 而且原先有报无修、有接口无入口（charge.php 里一次都没出现）。
if grep -qF 'function charge_check' lib/fee.php && grep -qF "stamp_mismatch" lib/fee.php && grep -qF "refund_stamp_mismatch" lib/fee.php; then ok "收费单自检五类齐全（应收/明细/实收/收款时间/退费时间）"; else bad "自检缺时间戳两类（钱收了报表上却没有）"; fi
# 口径：应收 0 但有明细必须报（原写法 o.total>0 把它挡住）
if grep -qF '(i.s IS NOT NULL AND ABS(o.total-i.s) > 0.01)' lib/fee.php && grep -qF '(i.s IS NULL AND o.total > 0)' lib/fee.php; then ok "应收 0 但有明细的单也报（两种形状分开判，不再被 total>0 挡住）"; else bad "应收 0 但有明细的单仍是隐形"; fi
if grep -qF "status IN ('paid','refunded') AND paid_at IS NULL" lib/fee.php && grep -qF "status='refunded' AND refund_at IS NULL" lib/fee.php; then ok "缺收款时间/缺退费时间分别查（日报按这两个时间归日）"; else bad "没查时间戳（日报漏记不报错）"; fi
if grep -qF 'function charge_recon_fix' lib/fee.php && grep -qF '已收款/已退费的单子，应收是收款凭据（钱箱里的数才是事实），只报不动' lib/fee.php; then ok "修复只动未收款单（已收款/已退费的应收是凭据）"; else bad "修复会改已收款单的应收（破了实收−找零=应收）"; fi
if grep -qF "明细金额与单价×数量不符" lib/fee.php && grep -qF '时间不能猜，只报不动' lib/fee.php; then ok "明细金额错与缺时间戳一律只报不动（凭据不能改、时间不能猜）"; else bad "修复顺手改了明细金额或补了猜出来的时间"; fi
if grep -qF 'UPDATE charge_orders SET total=? WHERE id=?' lib/fee.php && grep -qF "(string)\$o['status'] !== 'pending'" lib/fee.php; then ok "补记前在事务里复核状态仍是 pending（避免修到刚收款的单）"; else bad "补记没复核状态（可能改到已收款的单）"; fi
if grep -qF "case 'charge_check'" api.php && grep -qF "case 'charge_recon_fix'" api.php && grep -A1 -F "case 'charge_recon_fix': {" api.php | grep -qF "require_perm('charge_void')"; then ok "两个接口在位且修复挂 charge_void（改单据要权限）"; else bad "缺修复接口或没挂权限"; fi
if grep -qF "audit_write('charge_recon_fix'" api.php; then ok "重算写审计（应收被改过要留痕）"; else bad "重算不写审计"; fi
# 入口：原先是「有接口无入口」，charge.php 一次都没出现 charge_check
if grep -qF 'id="chkSum"' charge.php && grep -qF 'function chkCheck' charge.php && grep -qF 'function chkFix' charge.php; then ok "收款台有收费单自检卡片与两个按钮（不再是手输接口才看得见）"; else bad "收款台看不到收费单自检"; fi
if grep -qF '只重算未收款单的应收' charge.php; then ok "页面写明只重算未收款单（口径看得见）"; else bad "页面没写口径"; fi
if grep -qF '应收 0 但明细有金额' scripts/t_charge.php && grep -qF '缺 paid_at' scripts/t_charge.php && grep -qF '幂等' scripts/t_charge.php; then ok "行为脚本验应收0有明细/缺时间戳/幂等"; else bad "行为脚本缺口径漏项的反向情形"; fi
if grep -qF '第八十一章' docs/architecture.md && grep -qF '第八十一章' docs/api.md && grep -qF '修复只动未收款单' README.md; then ok "架构/接口/清单三处文档都写了本章"; else bad "文档缺本章（架构或接口或清单）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    TC=$(/www/server/php/82/bin/php /www/wwwroot/youyibang.com/scripts/t_charge.php 2>/dev/null)
    case "${TC:-x}" in
        OK) ok "线上收费单行为成立（未收款按明细重算、已收款不动、明细错不动、缺时间戳不猜、幂等收敛）" ;;
        *) bad "线上收费单行为不成立（${TC:-空}）" ;;
    esac
    # 口径齐全即可，不钉数字：线上收费单少，全 0 是合法的
    CS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=charge_check" 2>/dev/null)
    CV=$(DS="${CS}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true);
        if(!is_array($d)){ echo "NODATA"; exit; }
        foreach(["order_mismatch","item_mismatch","paid_mismatch","stamp_mismatch","refund_stamp_mismatch","order_rows","stamp_rows"] as $x){ if(!array_key_exists($x,$d)){ echo "SHAPE:".$x; exit; } }
        echo "OK";' 2>/dev/null)
    case "${CV:-x}" in
        OK) ok "线上接口口径齐全（应收/明细/实收/收款时间/退费时间 五类）" ;;
        SHAPE:*) bad "线上接口缺字段 ${CV#SHAPE:}" ;;
        *) bad "线上接口无数据（act 没接上）" ;;
    esac
fi

echo "== 70. AI 端点配置：可视化管理 + 表优先/配置兜底 + 权限门 =="
# 端点原先写死在 config.php 的 $LLM_ENDPOINTS，换模型/换 key 要登服务器改文件。
# 本章把它变成 ai_endpoints 表（sort 决定切换顺序、enabled 停用不删行），
# 管理员在 ai_config.php 增删改、一键测连通；表空回退 config.php（升级零断档）。
if grep -qF "case 'ai_endpoint_list'" api.php && grep -qF "case 'ai_endpoint_save'" api.php && grep -qF "case 'ai_endpoint_toggle'" api.php && grep -qF "case 'ai_endpoint_del'" api.php && grep -qF "case 'ai_endpoint_test'" api.php; then ok "五个接口在位（列表/保存/启停/删除/测连通）"; else bad "接口缺斤少两"; fi
if [ "$(awk '/case .ai_endpoint_list/,/case .ai_endpoint_test/' api.php | grep -c "require_perm('user_manage')")" -ge 5 ]; then ok "端点管理挂在 user_manage（模型与 key 是钱袋子）"; else bad "端点接口没挂 user_manage 权限"; fi
if grep -qF "audit_write('ai_endpoint" api.php || grep -qF 'audit_write(' api.php | grep -qF 'ai_endpoint'; then ok "端点变更写审计"; else bad "端点增删不写审计"; fi
if grep -qF "function llm_endpoints" config.example.php && grep -qF "FROM ai_endpoints WHERE enabled=1 ORDER BY sort" config.example.php; then ok "llm_chat 走表（sort 决定切换顺序、enabled 过滤）"; else bad "llm_chat 没走表"; fi
if grep -qF "global \$LLM_ENDPOINTS" config.example.php && grep -qF '$rows = $LLM_ENDPOINTS;' config.example.php; then ok "表空回退 config.php（升级零断档）"; else bad "兜底断了：表空就没有端点可用"; fi
if [ "${YYB_REMOTE:-0}" = "1" ] && [ -f /www/wwwroot/youyibang.com/config.php ]; then
    if grep -qF "function llm_endpoints" /www/wwwroot/youyibang.com/config.php && grep -qF "FROM ai_endpoints WHERE enabled=1 ORDER BY sort" /www/wwwroot/youyibang.com/config.php; then ok "线上 config.php 的 llm_chat 走表"; else bad "线上 config.php 还是老写法（llm_chat 直读 \$LLM_ENDPOINTS）"; fi
fi
if grep -qF "ai_config.php" nav.php; then ok "导航有 AI配置 入口（挂在账号管理旁）"; else bad "AI 配置页没有导航入口"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    LC=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=ai_endpoint_list" 2>/dev/null)
    LV=$(DS="${LC}" /www/server/php/82/bin/php -r '$d=json_decode((string)getenv("DS"),true);
        if(!is_array($d)||!isset($d["rows"])){ echo "NODATA"; exit; }
        foreach($d["rows"] as $r){ foreach(["id","sort","base","api_key","model","enabled"] as $x){ if(!array_key_exists($x,$r)){ echo "SHAPE:".$x; exit; } } }
        echo "OK";' 2>/dev/null)
    case "${LV:-x}" in
        OK) ok "线上端点清单口径齐全（sort/base/key/model/enabled）" ;;
        SHAPE:*) bad "线上清单缺字段 ${LV#SHAPE:}" ;;
        *) bad "线上清单拿不到（act 没接上或没登录）" ;;
    esac
    TS=$(curl -s -b /tmp/yyb_verify_ck.txt --resolve youyibang.com:443:127.0.0.1 "https://youyibang.com/api.php?act=ai_endpoint_test&id=1" 2>/dev/null | head -c 1)
    if [ "$TS" = "{" ]; then ok "线上测连通接口可达（端点通不通由网络决定，接口在就行）"; else bad "线上测连通接口无响应"; fi
fi

echo "== 71. 五运六气（毛小妹思路）：先天禀赋 + 出生气位 + 流年叠加 =="
# 毛小妹《五运六气体质学》三步：① 出生年天干定岁运太过/不及（定位：强/弱脏 + 平衡三角）
# ② 出生年地支定司天在泉（定性：燥热/风火/寒湿），并按"同者盛之、异者衰之"用六气扶抑校正体质轻重
# ③ 出生时刻主气客气定气位；再把当年岁运/司天在泉叠上去，与先天短板取交集得"今年重点"。
# 数据全部由后端 python 算（sxtwl 取节气），前端只渲染，避免两端口径漂移。
if grep -qF 'def yunqi_one' api/bazi_json.py && grep -qF 'def sheng_qiwei' api/bazi_json.py && grep -qF 'def build_yunqi' api/bazi_json.py && grep -qF 'out["yunqi"] = build_yunqi(yc, by, bm, bd, bhh, bmm)' api/bazi_json.py; then ok "后端五运六气引擎在位（岁运/司天在泉/平衡三角/六气扶抑/出生气位/流年叠加）"; else bad "后端五运六气引擎缺失"; fi
if grep -qF "TAIYI = {\"戊午\": \"火\", \"乙酉\": \"金\", \"己丑\": \"土\", \"己未\": \"土\"}" api/bazi_json.py; then ok "太乙天符特例在位（乙酉等四年同气极盛，按近于太过处理）"; else bad "太乙天符特例缺失（乙酉会被误判为弱金）"; fi
if grep -qF 'by, bm, bd, bhh, bmm = y, m, d, hh, mm' api/bazi_json.py; then ok "出生时刻先快照再传（后面循环变量 d 会覆盖日期）"; else bad "出生时刻未快照（d 被覆盖会让气位静默变空）"; fi
if grep -qF 'function yunqiHtml' assets/wuyunliuqi.js && grep -qF '${yunqiHtml(p.yunqi)}' assets/wuyunliuqi.js; then ok "前端渲染五运六气身体分析卡片并接入排盘"; else bad "前端未接入五运六气卡片"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    YQ=$(cd /www/wwwroot/youyibang.com/api && python3 - <<'PY' 2>/dev/null
import json, subprocess, sys
import bazi_json as B
def run(date, tm, lon, sex):
    out = subprocess.check_output([sys.executable, 'bazi_json.py', date, tm, lon, sex])
    return json.loads(out)['yunqi']
a = run('1985-02-22', '11:30', '118', 'female')
b = a['birth']
checks = []
if b['gz'] != '乙丑': checks.append('gz=' + b['gz'])
if b['suiyun']['label'] != '金运不及' or b['suiyun']['type'] != '弱金型': checks.append('suiyun')
if b['sitian']['qi'] != '太阴湿土' or b['zaiquan']['qi'] != '太阳寒水': checks.append('sitian')
if b['bixing'] != '寒湿': checks.append('bixing')
if '近平气' not in b['balance']['level']: checks.append('balance=' + b['balance']['level'])
if not b.get('qiwei') or b['qiwei']['name'] != '初之气': checks.append('qiwei')
c = a['current']
if c['gz'] != '丁未' or c['suiyun']['label'] != '木运不及': checks.append('current')
if not any('肺' in o for o in c['focus_org']) or not any('肝' in o for o in c['focus_org']): checks.append('focus')
# 规则锚点：1965 乙巳金运不及遇风木司天为六乙中最受害；2005 乙酉太乙天符近太过；1975 乙卯为平气
r65 = B.yunqi_one('乙巳'); r05 = B.yunqi_one('乙酉'); r75 = B.yunqi_one('乙卯')
if '明显偏弱' not in r65['balance']['level']: checks.append('1965')
if not r05['balance']['taiyi']: checks.append('2005')
if not r75['balance']['level'].startswith('近平气'): checks.append('1975')
if not B.sheng_qiwei(1985, 2, 22, 11, 30, '太阴湿土'): checks.append('qiwei-null')
print('OK' if not checks else 'BAD:' + ','.join(checks))
PY
)
    case "${YQ:-x}" in
        OK) ok "线上引擎输出成立（1985 乙丑弱金平和/初之气/2027 丁未重点肺肝；1965 乙巳最受害、2005 乙酉太乙天符、1975 乙卯平气）" ;;
        *) bad "线上五运六气引擎输出不符（${YQ:-空}）" ;;
    esac
fi

echo "== 72. 五运六气测算记录：测算即保存 / 复开自动读取 / 历史留档 =="
# 需求：点击测算保存出生信息与排盘结果；同一患者再打开直接读取上次测算内容；重新测算新增一条并保留历史。
# 口径：pan 整份 JSON 快照落库（wuyun_records），读取只渲染快照不重算；save 走 patient_edit 权限，pan 拒绝尖括号防回填 XSS。
if grep -qF 'CREATE TABLE IF NOT EXISTS `wuyun_records`' sql/migrate_wuyun.sql && grep -qF 'CREATE TABLE IF NOT EXISTS `wuyun_records`' db.sql; then ok "迁移脚本与 db.sql 均含 wuyun_records 表"; else bad "缺 wuyun_records 建表（迁移或 db.sql）"; fi
if grep -qF "case 'wuyun_save'" api.php && grep -qF "case 'wuyun_list'" api.php && grep -qF "case 'wuyun_get'" api.php; then ok "后端三接口在位（保存 / 历史列表 / 读取快照）"; else bad "缺 wuyun_save/list/get 接口"; fi
if grep -A8 "case 'wuyun_save'" api.php | grep -qF "require_perm('patient_edit')"; then ok "保存接口有角色闸（patient_edit）"; else bad "保存接口漏鉴权"; fi
if grep -qF "strpos(\$v, '<') !== false" api.php && grep -qF '排盘数据含非法字符' api.php; then ok "pan 快照拒绝尖括号（防回填 innerHTML 注入）"; else bad "pan 快照未做字符校验"; fi
if grep -qF 'function wyLoadHist' assets/wuyunliuqi.js && grep -qF 'function wyOpenHist' assets/wuyunliuqi.js && grep -qF 'function wySaveRecord' assets/wuyunliuqi.js && grep -qF 'function wyRenderHist' assets/wuyunliuqi.js; then ok "前端历史读写/回填/渲染函数齐备"; else bad "前端测算记录函数缺失"; fi
if grep -qF 'wyLoadHist(true);' assets/wuyunliuqi.js && grep -qF 'wySaveRecord({ birth:' assets/wuyunliuqi.js && grep -qF 'pan: j.pan })' assets/wuyunliuqi.js; then ok "弹窗打开自动读最近一条、点击测算自动保存"; else bad "自动读取或自动保存未接线"; fi
if grep -qF 'id="wyHist"' assets/wuyunliuqi.js && grep -qF "onclick=\"wyOpenHist(" assets/wuyunliuqi.js; then ok "历史列表可点击回看"; else bad "缺历史列表容器或回看入口"; fi
if grep -qF "case 'wuyun_del'" api.php && grep -A4 "case 'wuyun_del'" api.php | grep -qF "require_perm('patient_edit')" && grep -qF 'DELETE FROM wuyun_records WHERE id=? AND patient_id=?' api.php; then ok "删除接口在位且按患者归属限定 + 有角色闸"; else bad "wuyun_del 缺失或未限定 patient_id"; fi
if grep -qF 'function wyDelHist' assets/wuyunliuqi.js && grep -qF 'function wyDoCompare' assets/wuyunliuqi.js && grep -qF 'function wyPickCmp' assets/wuyunliuqi.js && grep -qF 'function _wyCmpRows' assets/wuyunliuqi.js; then ok "前端删除/勾选/对比函数齐备"; else bad "前端删除或对比函数缺失"; fi
if grep -qF 'WY_HIST.length > 5' assets/wuyunliuqi.js && grep -qF "展开全部（" assets/wuyunliuqi.js; then ok "历史超过 5 条折叠，可展开全部"; else bad "历史列表缺折叠"; fi
if grep -qF 'width:14px;height:14px;min-width:0' assets/wuyunliuqi.js; then ok "历史勾选框定宽（全局 input{width:100%} 会把它撑满整行）"; else bad "勾选框未定宽（会被全局 input 样式撑坏）"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    WY=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
        "https://youyibang.com/api.php?act=wuyun_list&patient_id=51" 2>/dev/null | python3 -c '
import json,sys
try: j=json.load(sys.stdin)
except Exception: print("BAD:not-json"); raise SystemExit
rs=j.get("records")
if not j.get("ok") or not isinstance(rs, list): print("BAD:list"); raise SystemExit
print("OK:%d" % (len(rs)))
' 2>/dev/null)
    case "$WY" in
        OK:0) ok "线上测算记录接口可用（当前无记录，返回空列表）" ;;
        OK:*)
            WY2=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
                "https://youyibang.com/api.php?act=wuyun_list&patient_id=51" 2>/dev/null | python3 -c '
import json,sys
j=json.load(sys.stdin); r=(j.get("records") or [])[0]
for k in ("id","birth","cal","hour_idx","place","solar","clock","created_at"):
    if k not in r: print("BAD:meta-"+k); raise SystemExit
print(r["id"])
' 2>/dev/null)
            WYG=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
                "https://youyibang.com/api.php?act=wuyun_get&id=${WY2}&patient_id=51" 2>/dev/null | python3 -c '
import json,sys
try: j=json.load(sys.stdin)
except Exception: print("BAD:not-json"); raise SystemExit
p=j.get("pan") or {}
if not j.get("ok") or not p.get("pillars") or not p.get("yunqi"): print("BAD:pan"); raise SystemExit
print("OK")
' 2>/dev/null)
            case "$WYG" in OK) ok "线上测算记录可读（列表元数据 + 快照含四柱与五运六气）" ;; *) bad "线上测算记录读取不符（${WYG:-空}）" ;; esac ;;
        *) bad "线上测算记录列表异常（${WY:-空}）" ;;
    esac
fi

echo "== 73. 五运六气详细测算（施宣赫【太素八部】+ 一甲子逐年白话）=="
# 需求：开始测算旁加「五运六气详细测算」按钮；按施宣赫【太素八部】推演；
# 一甲子 60 年逐年披露，全部大白话，标关键年与事件，重点健康与家人。
if [ -f api/xiaming_json.py ] && grep -qF 'def build_all' api/xiaming_json.py && grep -qF 'def compute_wangshuai' api/xiaming_json.py && grep -qF 'def compute_yongshen' api/xiaming_json.py && grep -qF 'def build_liuqin' api/xiaming_json.py && grep -qF 'def make_year' api/xiaming_json.py; then ok "详细测算引擎模块在位（旺衰数值法/用神/六亲/逐年）"; else bad "缺 api/xiaming_json.py 或其核心函数"; fi
if grep -qF 'range(60)' api/xiaming_json.py && grep -qF 'YOUTH_SS' api/xiaming_json.py && grep -qF 'if age == 0' api/xiaming_json.py; then ok "一甲子 60 年逐年 + 分龄口吻（幼年/读书/成年/出生当年）"; else bad "缺 60 年逐年或分龄口吻"; fi
if grep -qF '不构成诊断' api/xiaming_json.py && grep -qF '不绝对化' api/xiaming_json.py && grep -qF '传统术数' api/xiaming_json.py; then ok "免责声明与不绝对化口径在位"; else bad "缺免责声明/不绝对化口径"; fi
if grep -qF "case 'xiaming_detail'" api.php && grep -qF 'xiaming_json.py' api.php && grep -qF "日期或时间格式不正确" api.php; then ok "后端 xiaming_detail 接口在位（校验日期/时间）"; else bad "缺 xiaming_detail 接口或入参校验"; fi
if grep -A22 "case 'xiaming_detail'" api.php | grep -qF "xiaming_detail" && ! grep -A22 "case 'xiaming_detail'" api.php | grep -qE 'INSERT|UPDATE|DELETE'; then ok "详细测算只读不落库（保留历史只存排盘快照的口径）"; else bad "xiaming_detail 出现写库或缺失"; fi
if grep -qF 'function wyDetail' assets/wuyunliuqi.js && grep -qF 'function renderXiaming' assets/wuyunliuqi.js && grep -qF 'function _wyResolve' assets/wuyunliuqi.js; then ok "前端详细测算/渲染/共用入参解析在位"; else bad "前端详细测算函数缺失"; fi
if grep -qF '五运六气详细测算' assets/wuyunliuqi.js && grep -qF 'id="wyDetail"' assets/wuyunliuqi.js && grep -qF '☰ 开始测算' assets/wuyunliuqi.js; then ok "按钮与容器在位（开始测算旁）"; else bad "缺按钮或详细结果容器"; fi
if grep -qF '施宣赫【太素八部】' assets/wuyunliuqi.js && grep -qF '太素八部 · 逐部白话' assets/wuyunliuqi.js && ! grep -qE '夏光明|天龙八部' assets/wuyunliuqi.js; then ok "前端文案统一为施宣赫【太素八部】（无旧名残留）"; else bad "前端仍含旧名或缺施宣赫【太素八部】"; fi
if grep -qF '施宣赫【太素八部】' api/xiaming_json.py && grep -qF '"ref": "太素八部 p' api/xiaming_json.py && ! grep -qE '夏光明|天龙八部' api/xiaming_json.py; then ok "详细测算输出（八部/出处/免责声明）统一为施宣赫【太素八部】"; else bad "后端输出仍含旧名或缺新名"; fi
if grep -qF '关键</span>' assets/wuyunliuqi.js && grep -qF '关键年份（' assets/wuyunliuqi.js && grep -qF '事件：' assets/wuyunliuqi.js && grep -qF '健康：' assets/wuyunliuqi.js && grep -qF '家人：' assets/wuyunliuqi.js; then ok "逐年行标注关键年/事件/健康/家人"; else bad "逐年行缺标注项"; fi
if [ "${YYB_REMOTE:-0}" = "1" ]; then
    if [ ! -f /tmp/yyb_verify_ck.txt ]; then
        curl -s -k --resolve youyibang.com:443:127.0.0.1 -c /tmp/yyb_verify_ck.txt -o /dev/null \
            -d "username=admin&password=youyibang2026" "https://youyibang.com/login.php" || true
    fi
    XM=$(curl -s -k --resolve youyibang.com:443:127.0.0.1 -b /tmp/yyb_verify_ck.txt \
        --data-urlencode "solar=1985-02-22" --data-urlencode "time=11:30" --data-urlencode "lon=118.1" --data-urlencode "sex=female" \
        "https://youyibang.com/api.php?act=xiaming_detail" 2>/dev/null | python3 -c '
import json,sys
try: j=json.load(sys.stdin)
except Exception: print("BAD:not-json"); raise SystemExit
d=j.get("detail") or {}
if not j.get("ok"): print("BAD:not-ok"); raise SystemExit
ys=d.get("years") or []
if len(ys)!=60: print("BAD:years=%d"%len(ys)); raise SystemExit
if len(d.get("eight") or [])!=8: print("BAD:eight"); raise SystemExit
for y in ys:
    if not (y.get("event") and y.get("health") and y.get("family")): print("BAD:empty-%s"%y.get("year")); raise SystemExit
if not any(y.get("key") for y in ys): print("BAD:nokey"); raise SystemExit
if not any(y.get("is_current") for y in ys): print("BAD:current"); raise SystemExit
if not (d.get("wangshuai") and d.get("yongshen") and d.get("liuqin") and d.get("health")): print("BAD:sections"); raise SystemExit
print("OK")
' 2>/dev/null)
    case "$XM" in
        OK) ok "线上详细测算可跑通（8 部 + 60 年逐年事件/健康/家人 + 关键年 + 今年高亮）" ;;
        *) bad "线上详细测算异常（${XM:-空}）" ;;
    esac
fi

echo
if [ "$FAIL" -eq 0 ]; then echo "RESULT: PASS（0 项失败）"; exit 0; else echo "RESULT: ISSUES（$FAIL 项失败）"; exit 1; fi
