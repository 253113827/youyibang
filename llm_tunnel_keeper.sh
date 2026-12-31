#!/bin/bash
# 有医帮隧道守护：SSH 反向隧道断线自动重连
# 隧道1：服务器 18771 → 内网 M5 网关 10.0.0.128:19170 (旧 LLM 网关，机器常关机)
# 隧道2：服务器 18781 → beiheng M5 MAX 10.0.0.100:18780 (R2T2 实时 ASR)
# 隧道3：服务器 18772 → 10.0.0.114:19170 (glm-5.3-flash，WorkBuddy 同款网关)
# 隧道4：服务器 18773 → 本机 8016 (Qwen4-35B，本机 MLX/Ollama)
KEY=/Users/sxh/.ssh/id_ed25519_wangcai
while true; do
  if ! ssh -i $KEY -o StrictHostKeyChecking=no -o BatchMode=yes root@43.160.196.55 'true' 2>/dev/null; then
    echo "[$(date +%H:%M:%S)] server unreachable, retry in 30s"
    sleep 30; continue
  fi
  echo "[$(date +%H:%M:%S)] starting tunnels"
  ssh -N -R 127.0.0.1:18771:10.0.0.128:19170 -R 127.0.0.1:18781:10.0.0.100:18780 \
    -R 127.0.0.1:18772:10.0.0.114:19170 -R 127.0.0.1:18773:127.0.0.1:8016 \
    -o StrictHostKeyChecking=no -o ServerAliveInterval=30 -o ServerAliveCountMax=3 \
    -o ExitOnForwardFailure=yes -o ConnectTimeout=15 -i $KEY root@43.160.196.55
  echo "[$(date +%H:%M:%S)] tunnels exited, reconnect in 5s"
  sleep 5
done
