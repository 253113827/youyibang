#!/bin/bash
# 有医帮隧道守护（10.0.0.114 部署版 · 2026-11-30 首次安装）
# 变更记录：
#  1. 目标机迁移：诊所 Mac 10.0.0.118 长期离线，隧道改由 10.0.0.114 承担。
#  2. 隧道目标：127.0.0.1:19178（本机模型后端直连口，实测 /v1/models = 200，
#     模型列表与 ULA IPv6:1314 网关完全一致，故等价可用）。
#     说明：10.0.0.114 无法访问 [fc03:1136:3898:f4c9:e035:6362:6666:0]:1314
#     （实测 000，本机无该 ULA 路由），故本地回环直连为唯一可行目标。
#  3. 密钥：/home/nvidia/.ssh/id_ed25519_yyb（本机生成，公钥已加入服务器 root authorized_keys）。
#  4. 18781 死转发（→10.0.0.100:18780）已随旧隧道进程一并移除，本脚本不再申请该端口。
KEY=/home/nvidia/.ssh/id_ed25519_yyb
SRV=root@43.160.196.55
while true; do
  if ! ssh -i $KEY -o StrictHostKeyChecking=no -o BatchMode=yes $SRV 'true' 2>/dev/null; then
    echo "[$(date +%H:%M:%S)] server unreachable, retry in 30s"
    sleep 30; continue
  fi
  echo "[$(date +%H:%M:%S)] starting tunnel 18770 -> 127.0.0.1:19178"
  ssh -N -R 127.0.0.1:18770:127.0.0.1:19178 \
    -o StrictHostKeyChecking=no -o ServerAliveInterval=30 -o ServerAliveCountMax=3 \
    -o ExitOnForwardFailure=yes -o ConnectTimeout=15 -i $KEY $SRV
  echo "[$(date +%H:%M:%S)] tunnel exited, reconnect in 5s"
  sleep 5
done
