#!/bin/bash
# 有医帮隧道守护（修复版 2026-11-27）
# 变更记录：
#  1. 隧道1 目标 10.0.0.128:19170 → 10.0.0.114:1314
#     （10.0.0.128 已下线；模型网关现跑在 10.0.0.114，仅提供
#       ULA IPv6 [fc03:1136:3898:f4c9:e035:6362:6666:0]:1314，
#       局域网 IPv4 10.0.0.114:1314 同样可用，SSH 转发走 IPv4 最稳）
#  2. 删除隧道2（18781 → 10.0.0.100:18780）：目标机已离线，
#     保留只会留下一个永远 RST 的死端口，且排障时误导判断。
#  3. 模型 id：glm-5.3-flash 仅为别名，真实 id 为
#     DeepSeek-V4.1-Flash-1017-TensorFold-Zig（config.php 已改，此处仅注释）。
KEY=/Users/sxh/.ssh/id_ed25519_wangcai
while true; do
  if ! ssh -i $KEY -o StrictHostKeyChecking=no -o BatchMode=yes root@43.160.196.55 'true' 2>/dev/null; then
    echo "[$(date +%H:%M:%S)] server unreachable, retry in 30s"
    sleep 30; continue
  fi
  echo "[$(date +%H:%M:%S)] starting tunnel 18770 -> 10.0.0.114:1314"
  ssh -N -R 127.0.0.1:18770:10.0.0.114:1314 \
    -o StrictHostKeyChecking=no -o ServerAliveInterval=30 -o ServerAliveCountMax=3 \
    -o ExitOnForwardFailure=yes -o ConnectTimeout=15 -i $KEY root@43.160.196.55
  echo "[$(date +%H:%M:%S)] tunnel exited, reconnect in 5s"
  sleep 5
done
