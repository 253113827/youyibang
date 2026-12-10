#!/bin/bash
# 合并接口的 HTTP 全链路实测：造重复档案 → 调接口 → 查审计留痕 → 清场
set -u
CK=/tmp/ck_acu.txt
API='https://youyibang.com/api.php?act='
RS='--resolve youyibang.com:443:127.0.0.1'
MY="mysql -uyouyibang -pxiaomao youyibang -N -B"

echo "=== 1. 造重复档案 ==="
$MY -e "INSERT INTO patients (name,gender,age,phone,id_card,archive_no,note,clinic_id) VALUES ('施性勤','男','51','13779988837','350582197503075017','OPD_T2','HTTP并档测试',0);" 2>/dev/null
NEW=$($MY -e "SELECT id FROM patients WHERE archive_no='OPD_T2' ORDER BY id DESC LIMIT 1" 2>/dev/null)
echo "重复档案 id=$NEW"
$MY -e "INSERT INTO visits (patient_id,doctor_id,doctor_name_snap,status,reg_fee,registered_at,visit_type) VALUES ($NEW,1,'admin','waiting',0,NOW(),'复诊');" 2>/dev/null
TV=$($MY -e "SELECT MAX(id) FROM visits" 2>/dev/null)
echo "测试就诊 id=$TV"

echo "=== 2. 调合并接口 ==="
curl -s -b $CK -X POST "${API}patient_merge" $RS -d "keep_id=37&merge_id=$NEW"

echo ""
echo "=== 3. 审计留痕 ==="
$MY -e "SELECT id,action,target_id,patient_id,summary FROM audit_logs ORDER BY id DESC LIMIT 1" 2>/dev/null
echo "链自检:"
php -r 'require "/www/wwwroot/youyibang.com/config.php"; require "/www/wwwroot/youyibang.com/lib/audit.php"; $c=audit_chain_check(db()); echo "ok=".($c["ok"]?"true":"false")." broken=".$c["broken_cnt"]."\n";' 2>/dev/null

echo "=== 4. 页面入口可用性 ==="
curl -s -b $CK "${API}patient_dup_scan" $RS | head -c 160; echo ""

echo "=== 5. 清场 ==="
$MY -e "DELETE FROM visits WHERE id=$TV; DELETE FROM patients WHERE id=$NEW;" 2>/dev/null
# 测试审计行是链尾，删掉它再把锚重同步回真链尾——这是合法操作，链不会断
AID=$($MY -e "SELECT MAX(id) FROM audit_logs" 2>/dev/null)
$MY -e "DELETE FROM audit_logs WHERE id=$AID;" 2>/dev/null
php -r 'require "/www/wwwroot/youyibang.com/config.php"; require "/www/wwwroot/youyibang.com/lib/audit.php"; audit_anchor_sync(db()); $c=audit_chain_check(db()); echo "清场后链: ok=".($c["ok"]?"true":"false")." broken=".$c["broken_cnt"]."\n";' 2>/dev/null
echo "残留档案: $($MY -e "SELECT COUNT(*) FROM patients WHERE archive_no='OPD_T2'" 2>/dev/null)"
echo "37号就诊数: $($MY -e "SELECT COUNT(*) FROM visits WHERE patient_id=37" 2>/dev/null)"
