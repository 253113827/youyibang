#!/usr/bin/env python3
"""把 yyb_llm_tunnel.sh 守护化：双 fork + setsid，进程被 launchd(pid 1) 收养，
不随发起它的终端/会话退出而死亡。用法: python3 yyb_daemon.py [--stop]"""
import os, sys, time, signal, subprocess

SCRIPT = "/Users/beiheng/bin/yyb_llm_tunnel.sh"
PIDFILE = "/tmp/yyb_llm_tunnel.pid"
LOG = "/tmp/yyb-llm-tunnel.log"


def running():
    try:
        pid = int(open(PIDFILE).read().strip())
        os.kill(pid, 0)
        return pid
    except Exception:
        return 0


def stop():
    pid = running()
    if not pid:
        print("not running")
        return
    try:
        os.killpg(os.getpgid(pid), signal.SIGTERM)
    except Exception:
        os.kill(pid, signal.SIGTERM)
    time.sleep(1)
    try:
        os.kill(pid, signal.SIGKILL)
    except Exception:
        pass
    os.path.exists(PIDFILE) and os.remove(PIDFILE)
    print("stopped", pid)


def start():
    pid = running()
    if pid:
        print("already running pid", pid)
        return
    # 第一次 fork
    if os.fork() > 0:
        os._exit(0)
    os.setsid()
    # 第二次 fork：彻底脱离终端与进程组
    if os.fork() > 0:
        os._exit(0)
    os.chdir("/")
    os.umask(0)
    log = open(LOG, "ab", 0)
    devnull = open(os.devnull, "rb", 0)
    os.dup2(devnull.fileno(), 0)
    os.dup2(log.fileno(), 1)
    os.dup2(log.fileno(), 2)
    open(PIDFILE, "w").write(str(os.getpid()))
    os.execv("/bin/bash", ["/bin/bash", SCRIPT])


if __name__ == "__main__":
    if "--stop" in sys.argv:
        stop()
    else:
        start()
