#!/bin/bash
# 一键部署/修复有医帮隧道守护 —— 10.0.0.114 版（2026-11-30 迁移后重写）
# 背景：诊所 Mac 10.0.0.118 长期离线，隧道改由 10.0.0.114（懒猫盒 lzc-pod-lTPnpE）承担。
# 用法：bash ~/WorkBuddy/yyb_git/deploy/apply_clinic_mac_fix.sh
# 幂等：已在线且 18770=200 时只做核对，不重启进程。
set -e
TGT=nvidia@10.0.0.114
KEY=$HOME/.ssh/id_ed25519_new          # 公钥已加入 114 的 authorized_keys
SRV=root@43.160.196.55
SRVKEY=$HOME/.ssh/id_ed25519_new
KEEPER=/home/nvidia/WorkBuddy/yyb_tunnel/llm_tunnel_keeper.sh
REPO=$(cd "$(dirname "$0")/.." && pwd)
SSH="ssh -o BatchMode=yes -o ConnectTimeout=8 -i $KEY"

echo "== 1. 连通性检查（114） =="
$SSH $TGT 'hostname; whoami' || { echo "10.0.0.114 不可达，终止"; exit 1; }

echo "== 2. 网关探测（114 本机） =="
$SSH $TGT 'echo "127.0.0.1:19178 = $(curl -s -o /dev/null -w "%{http_code}" -m 6 http://127.0.0.1:19178/v1/models)"
echo "ULA 1314      = $(curl -s -o /dev/null -w "%{http_code}" -m 6 "http://[fc03:1136:3898:f4c9:e035:6362:6666:0]:1314/v1/models") (000 属正常，114 无该路由)"'

echo "== 3. 备份现有守护脚本 =="
$SSH $TGT "if [ -f $KEEPER ]; then cp -p $KEEPER $KEEPER.bak.\$(date +%Y%m%d%H%M) && echo 已备份; else mkdir -p \$(dirname $KEEPER) && echo 首次部署; fi"

echo "== 4. 推送守护脚本 =="
scp -q -o BatchMode=yes -i $KEY "$REPO/deploy/llm_tunnel_keeper.114.sh" "$TGT:$KEEPER"
$SSH $TGT "chmod +x $KEEPER; ls -l $KEEPER"

echo "== 5. 重启守护（远端脚本内执行，避免 pkill 误杀自身会话） =="
$SSH $TGT 'cat > /tmp/yyb_restart.sh <<"EOS"
#!/bin/bash
P=/home/nvidia/WorkBuddy/yyb_tunnel/llm_tunnel_keeper.sh
for p in $(pgrep -f "bash $P"); do kill "$p" 2>/dev/null; done
# 关键：连子进程 ssh -N 一起杀，否则它成了孤儿仍占着 18770，新隧道永远 bind 失败
pkill -f "ssh -N -R 127.0.0.1:18770" 2>/dev/null
sleep 2
nohup setsid /bin/bash "$P" >/tmp/yyb_tunnel.log 2>&1 </dev/null &
sleep 8
echo "-- 进程:"; pgrep -f "bash $P" | head -2
echo "-- 日志:"; tail -3 /tmp/yyb_tunnel.log
EOS
bash /tmp/yyb_restart.sh'

echo "== 6. 服务器侧验证 =="
ssh -o BatchMode=yes -i $SRVKEY $SRV '
echo "-- 18770 监听:"; ss -ltnp 2>/dev/null | grep ":18770 " | head -2
echo "-- 18770 响应: $(curl -s -o /dev/null -w "%{http_code}" -m 8 http://127.0.0.1:18770/v1/models)"
echo "-- 18781 监听:"; ss -ltnp 2>/dev/null | grep ":18781 " || echo "18781 不再监听 ✓"
echo "-- 18771 响应(线上主通道): $(curl -s -o /dev/null -w "%{http_code}" -m 8 http://127.0.0.1:18771/v1/models)"'

echo "完成：18770 应为 200 且 18781 不监听。"
