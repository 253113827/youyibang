#!/bin/bash
# 有医帮 LLM 隧道：服务器 18771 → 局域网网关 :1314
# 网关仅提供私有 IPv6(ULA) 地址，云端无法直连，必须由本机拨号转发
KEY=/Users/beiheng/.ssh/id_ed25519_new
GW='[fc03:1136:3898:f4c9:e035:6362:6666:0]:1314'
while true; do
  /usr/bin/ssh -N -R "127.0.0.1:18771:${GW}" \
    -o ExitOnForwardFailure=yes -o ServerAliveInterval=30 -o ServerAliveCountMax=3 \
    -o StrictHostKeyChecking=no -o ConnectTimeout=15 -i "$KEY" root@43.160.196.55
  echo "[$(date '+%H:%M:%S')] tunnel exited, retry in 5s"
  sleep 5
done
