#!/bin/bash
# 一键修复诊所 Mac(10.0.0.118) 上的隧道守护 —— 有医帮 A 方案
# 用法：等 10.0.0.118 开机联网后，在本机执行：
#   bash ~/WorkBuddy/yyb_git/deploy/apply_clinic_mac_fix.sh
set -e
TGT=sxh@10.0.0.118
REPO=$(cd "$(dirname "$0")/.." && pwd)

echo "== 1. 连通性检查 =="
ssh -o BatchMode=yes -o ConnectTimeout=8 $TGT 'hostname' || { echo "118 不可达，等它醒来再跑"; exit 1; }

echo "== 2. 确认网关从 118 可达 =="
ssh -o BatchMode=yes $TGT 'curl -s -o /dev/null -w "10.0.0.114:1314 = %{http_code}\n" -m 6 http://10.0.0.114:1314/v1/models || true
curl -s -o /dev/null -w "ULA:1314 = %{http_code}\n" -m 6 "http://[fc03:1136:3898:f4c9:e035:6362:6666:0]:1314/v1/models" || true'

echo "== 3. 定位并备份旧守护脚本 =="
ssh -o BatchMode=yes $TGT 'for f in ~/WorkBuddy/*/llm_tunnel_keeper.sh; do
  [ -f "$f" ] || continue
  cp -p "$f" "$f.bak.20261127"
  echo "已备份: $f -> $f.bak.20261127"
  echo "$f" > /tmp/yyb_keeper_path
done'
KP=$(ssh -o BatchMode=yes $TGT 'cat /tmp/yyb_keeper_path 2>/dev/null')
[ -n "$KP" ] || { echo "没找到 llm_tunnel_keeper.sh，请人工确认路径"; exit 1; }

echo "== 4. 推送修复版脚本 =="
scp -q "$REPO/deploy/llm_tunnel_keeper.fixed.sh" "$TGT:$KP"

echo "== 5. 重启守护进程 =="
ssh -o BatchMode=yes $TGT '
  pkill -f llm_tunnel_keeper.sh 2>/dev/null || true
  pkill -f "ssh -N -R 127.0.0.1:18770" 2>/dev/null || true
  sleep 1
  nohup /bin/bash '"$KP"' >/tmp/yyb_tunnel.log 2>&1 &
  sleep 4
  ps aux | grep "[l]lm_tunnel_keeper" | head -2
  tail -3 /tmp/yyb_tunnel.log'

echo "== 6. 服务器侧验证 18770 =="
ssh -o BatchMode=yes -i ~/.ssh/id_ed25519_new root@43.160.196.55 '
  sleep 3
  curl -s -o /dev/null -w "服务器->18770 = %{http_code}\n" -m 10 http://127.0.0.1:18770/v1/models -H "Authorization: Bearer ollama"'

echo "完成。若上行为 200，则诊所侧隧道已接管；18771(本机) 作为双保险继续在线。"
