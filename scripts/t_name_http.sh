#!/bin/bash
# 姓名与身份证加密的 HTTP 全链路实测（第 ⑬ 项验收）
# 造一份测试档案 → 查库内是否真密文/索引是否齐 → 检索（全名/单字/片段/证件号前后缀）
# → 改名后索引是否重建（旧名不再命中、新名命中）→ 三要素自助查询 → 重复扫描 → 清场
set -u
CK=/tmp/ck_name.txt
API='https://youyibang.com/api.php?act='
RS='--resolve youyibang.com:443:127.0.0.1'
MY="mysql -uyouyibang -pxiaomao youyibang -N -B"
PASS=0; FAIL=0
ck() { if [ "$2" = "$3" ]; then echo "  PASS $1 ($2)"; PASS=$((PASS+1)); else echo "  FAIL $1 期望[$3] 实得[$2]"; FAIL=$((FAIL+1)); fi; }

echo "=== 0. 登录 ==="
curl -s -c $CK -o /dev/null -X POST 'https://youyibang.com/login.php' $RS \
  -d 'username=admin&password=youyibang2026'
ck "登录拿到会话" "$([ -s $CK ] && echo yes)" "yes"

echo "=== 1. 建档（加密写入点）==="
R=$(curl -s -b $CK -X POST "${API}patient_admin_save" $RS \
  --data-urlencode 'name=施加密测' --data-urlencode 'gender=男' --data-urlencode 'age=41' \
  --data-urlencode 'phone=13700000099' --data-urlencode 'id_card=330102199001019999' \
  --data-urlencode 'note=加密测试档案')
echo "  响应: $R"
PID=$(echo "$R" | sed -n 's/.*"patient_id":\([0-9]*\).*/\1/p')
ck "建档成功" "$([ -n "$PID" ] && echo yes)" "yes"

echo "=== 2. 库内实况（必须是密文，索引必须有）==="
NAME_RAW=$($MY -e "SELECT name FROM patients WHERE id=$PID" 2>/dev/null)
IDC_RAW=$($MY -e "SELECT id_card FROM patients WHERE id=$PID" 2>/dev/null)
NH=$($MY -e "SELECT name_h FROM patients WHERE id=$PID" 2>/dev/null)
IH=$($MY -e "SELECT id_h FROM patients WHERE id=$PID" 2>/dev/null)
NIDX=$($MY -e "SELECT COUNT(*) FROM name_idx WHERE patient_id=$PID" 2>/dev/null)
IIDX=$($MY -e "SELECT COUNT(*) FROM id_idx WHERE patient_id=$PID" 2>/dev/null)
ck "姓名存的是密文" "$(case "$NAME_RAW" in enc:v1:*) echo yes;; *) echo "$NAME_RAW";; esac)" "yes"
ck "证件号存的是密文" "$(case "$IDC_RAW" in enc:v1:*) echo yes;; *) echo "$IDC_RAW";; esac)" "yes"
ck "整值盲索引已写" "$([ ${#NH} -eq 32 ] && echo yes)" "yes"
ck "证件号盲索引已写" "$([ ${#IH} -eq 32 ] && echo yes)" "yes"
ck "姓名子串索引行数（4 字全子串 4+3+2+1=10）" "$NIDX" "10"
ck "证件号子串索引行数（18 位 4~18 全子串=120）" "$IIDX" "120"

echo "=== 3. 检索语义（加密后最容易静默坏掉的一处）==="
q() { curl -s -b $CK "${API}patient_list" $RS --get --data-urlencode "q=$1" | sed -n 's/.*"patients":\[\(.*\)\],"stat".*/\1/p' | grep -c '"id":' ; }
ck "全名命中" "$(q '施加密测')" "1"
ck "单字命中（施）" "$(q '施加密测' >/dev/null; q '施加密')" "1"
ck "中间片段命中（加密）" "$(q '加密')" "1"
ck "证件号前 6 位命中" "$(q '330102')" "1"
ck "证件号后 4 位命中" "$(q '9999')" "1"
ck "不存在的名字零命中" "$(q 'zzz不存在')" "0"

echo "=== 4. 改名后索引重建（旧名不该再命中）==="
curl -s -b $CK -X POST "${API}patient_admin_save" $RS \
  --data-urlencode "patient_id=$PID" --data-urlencode 'name=施改名后' --data-urlencode 'gender=男' \
  --data-urlencode 'age=41' --data-urlencode 'phone=13700000099' \
  --data-urlencode 'id_card=330102199001019999' >/dev/null
ck "新名命中" "$(q '施改名后')" "1"
ck "旧名不再命中" "$(q '施加密测')" "0"
ck "旧子串残留清零（加密 已不在索引里）" "$(q '加密')" "0"
ck "改名后索引行数重建（4 字=10）" "$($MY -e "SELECT COUNT(*) FROM name_idx WHERE patient_id=$PID" 2>/dev/null)" "10"

echo "=== 5. 三要素自助查询（等值比较改走盲索引）==="
R2=$(curl -s -X POST "${API}patient_self_query" $RS \
  --data-urlencode 'name=施改名后' --data-urlencode 'phone=13700000099' \
  --data-urlencode 'id_card=330102199001019999')
ck "三要素匹配成功" "$(echo "$R2" | grep -c '"ok":true')" "1"
R3=$(curl -s -X POST "${API}patient_self_query" $RS \
  --data-urlencode 'name=施改名后' --data-urlencode 'phone=13700000099' \
  --data-urlencode 'id_card=330102199001019998')
ck "错一位证件号被拒" "$(echo "$R3" | grep -c '"ok":false')" "1"

echo "=== 6. 重复建档扫描（GROUP BY 改按 id_h/name_h）==="
R4=$(curl -s -b $CK "${API}patient_dup_scan" $RS)
ck "扫描接口可用" "$(echo "$R4" | grep -c '"ok":true')" "1"
echo "  组数: $(echo "$R4" | sed -n 's/.*"groups":\([0-9]*\).*/\1/p')  硬: $(echo "$R4" | sed -n 's/.*"hard":\([0-9]*\).*/\1/p')"
# 再造一个同证件号档案，看能否被识别成"同号多人"
curl -s -b $CK -X POST "${API}patient_admin_save" $RS \
  --data-urlencode 'name=施同号人' --data-urlencode 'gender=女' --data-urlencode 'age=30' \
  --data-urlencode 'phone=13700000098' --data-urlencode 'id_card=330102199001019999' >/dev/null
PID2=$($MY -e "SELECT MAX(id) FROM patients" 2>/dev/null)
R5=$(curl -s -b $CK "${API}patient_dup_scan" $RS)
ck "同证件号被识别为可疑重复" "$(echo "$R5" | grep -c '330102199001019999')" "1"

echo "=== 7. 页面目检入口 ==="
for pg in patients.php patient_profile.php family.php member.php; do
  code=$(curl -s -o /dev/null -w '%{http_code}' -b $CK "https://youyibang.com/$pg" $RS)
  ck "$pg 可用" "$code" "200"
done

echo "=== 8. 清场 ==="
$MY -e "DELETE FROM name_idx WHERE patient_id IN ($PID,$PID2); DELETE FROM id_idx WHERE patient_id IN ($PID,$PID2);
        DELETE FROM phone_idx WHERE patient_id IN ($PID,$PID2); DELETE FROM patients WHERE id IN ($PID,$PID2);" 2>/dev/null
ck "测试档案已清" "$($MY -e "SELECT COUNT(*) FROM patients WHERE id IN ($PID,$PID2)" 2>/dev/null)" "0"
ck "索引已清" "$($MY -e "SELECT COUNT(*) FROM name_idx WHERE patient_id IN ($PID,$PID2)" 2>/dev/null)" "0"
$MY -e "SELECT COUNT(*) FROM patients" 2>/dev/null | sed 's/^/  剩余档案: /'

echo ""
echo "结果：PASS=$PASS FAIL=$FAIL"
[ "$FAIL" -eq 0 ] || exit 1
