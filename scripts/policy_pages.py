#!/opt/homebrew/bin/python3
# -*- coding: utf-8 -*-
"""制度打印件的目录页码：回读打印件，把真页码写回页面。

为什么要有这一步：Chrome 至今不支持 CSS 的 target-counter()（写了不出数，实测确认），
浏览器里拿不到"这一章在第几页"。量算（按块高装箱）能出数，但它只是估算——内容一改，
误差就冒出来（实测同一份制度，量算给出 附=6/三=3，真打印是 附=7/三=4，差一页）。
正式件里页码差一页比没有页码更糟，所以改成回读：

  1) 第一遍：取排版页 HTML → Chrome 无头打印成 PDF → 用 pypdf 逐页抽文本，
     按"章标题出现在第几页"算出映射（跳过封面与目录页）；
  2) 把映射（连同 md 的 sha256）写进 docs/security-policy.pages.json 并传到服务器；
  3) 第二遍：页面此时已带页码 → 再打印一份终稿 → 再抽一次文本核对页码没变。

只有"与当前 md 同哈希"的映射才会被页面采用（policy_print.php 里判哈希），
md 一改映射立刻作废——宁可不出页码，也不出过期页码。

用法（本机跑，需要 Chrome 与 pypdf）：
    scripts/policy_pages.py            # 全流程：出映射 + 出终稿 PDF + 核对
    scripts/policy_pages.py --dry-run  # 只算映射，不传服务器、不写终稿

依赖：Chrome（/Applications/Google Chrome.app）、pypdf（/opt/homebrew/bin/python3 -m pip install pypdf）、
scp/ssh（密钥路径取 YYB_KEY，默认 ~/.ssh/id_ed25519_new）。
"""

import argparse
import hashlib
import io
import json
import os
import re
import subprocess
import sys
import tempfile
import unicodedata
import urllib.parse
import urllib.request
from http.cookiejar import CookieJar

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SITE = "https://youyibang.com"
HOST = "43.160.196.55"
WEBROOT = "/www/wwwroot/youyibang.com"
CHROME = "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
USER = os.environ.get("YYB_USER", "admin")
PASS = os.environ.get("YYB_PASS", "youyibang2026")
KEY = os.environ.get("YYB_KEY", os.path.expanduser("~/.ssh/id_ed25519_new"))


def sha256(b):
    return hashlib.sha256(b).hexdigest()


def norm(t):
    """归一化：PDF 抽出来的中文常是康熙部首/兼容字形（⻚/⻔/⼀），NFKC 后才是正字。"""
    t = unicodedata.normalize("NFKC", t)
    return re.sub(r"\s+", "", t)


def http():
    jar = CookieJar()
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))


def login(op):
    data = urllib.parse.urlencode({"username": USER, "password": PASS}).encode()
    with op.open(SITE + "/login.php", data, timeout=30) as r:
        body = r.read()
    if b"<form" in body and b"password" in body:
        sys.exit("登录失败：%s / %s（检查账号口令）" % (USER, PASS))


def fetch(op, path):
    with op.open(SITE + path, timeout=60) as r:
        return r.read()


def print_pdf(html_path, pdf_path):
    cmd = [CHROME, "--headless=new", "--disable-gpu", "--no-sandbox",
           "--user-data-dir=/tmp/yyb_chrome_profile", "--no-pdf-header-footer",
           "--virtual-time-budget=6000", "--print-to-pdf=" + pdf_path,
           "file://" + html_path]
    p = subprocess.run(cmd, capture_output=True, text=True)
    if not os.path.exists(pdf_path):
        sys.exit("Chrome 打印失败：\n" + (p.stderr or "")[-800:])
    return pdf_path


def page_map(pdf_path, titles):
    from pypdf import PdfReader
    pages = [norm(p.extract_text() or "") for p in PdfReader(pdf_path).pages]
    out, miss = {}, []
    for i, t in enumerate(titles):
        nt = norm(t)
        hits = [k + 1 for k, pg in enumerate(pages) if nt in pg]
        hits = [h for h in hits if h > 2]        # 跳过封面(1)与目录(2)里自己的目录行
        if not hits:
            miss.append(t)
            continue
        out["c%d" % i] = hits[0]
    return out, miss, len(pages)


def scp(local, remote):
    subprocess.run(["scp", "-q", "-i", KEY, local, "root@%s:%s" % (HOST, remote)], check=True)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--dry-run", action="store_true", help="只算映射，不传服务器、不写终稿")
    a = ap.parse_args()

    md_path = os.path.join(REPO, "docs/security-policy.md")
    md = io.open(md_path, encoding="utf-8").read()
    titles = [l[3:].strip() for l in md.splitlines() if l.startswith("## ")]
    if not titles:
        sys.exit("md 里没有二级标题（章），无从生成目录")

    op = http()
    login(op)

    # 服务器上的 md 必须与本地一致：页码是按"服务器那份 md 打印出来的件"读的，
    # 两份 md 不同就等于拿别人的件当自己的页码。
    srv = fetch(op, "/docs/security-policy.md")
    if sha256(srv) != sha256(md.encode("utf-8")):
        sys.exit("服务器上的 docs/security-policy.md 与本地不一致，先同步 md 再跑本脚本")

    tmp = tempfile.mkdtemp(prefix="yyb_pages_")
    h1 = os.path.join(tmp, "pass1.html")
    p1 = os.path.join(tmp, "pass1.pdf")
    io.open(h1, "wb").write(fetch(op, "/policy_print.php"))
    print_pdf(h1, p1)
    pmap, miss, n1 = page_map(p1, titles)
    if miss:
        sys.exit("这些章标题在打印件里没找到，页码不能猜：\n  " + "\n  ".join(miss))
    print("第一遍：%d 页，章起始页 %s" % (n1, pmap))

    out = {"md_sha256": sha256(md.encode("utf-8")), "generated_at": None,
           "pdf_pages": n1, "pages": pmap, "titles": titles}
    out["generated_at"] = subprocess.run(["date", "+%Y-%m-%d %H:%M:%S"], capture_output=True, text=True).stdout.strip()

    if a.dry_run:
        print(json.dumps(out, ensure_ascii=False, indent=2))
        return

    jpath = os.path.join(REPO, "docs/security-policy.pages.json")
    io.open(jpath, "w", encoding="utf-8").write(json.dumps(out, ensure_ascii=False, indent=2) + "\n")
    scp(jpath, WEBROOT + "/docs/security-policy.pages.json")

    # 第二遍：页面带上页码后再打一次终稿，然后回读核对——页码变了说明映射不可信，
    # 宁可报错也不把错的页码发出去。
    h2 = os.path.join(tmp, "pass2.html")
    p2 = os.path.join(tmp, "pass2.pdf")
    io.open(h2, "wb").write(fetch(op, "/policy_print.php"))
    html2 = io.open(h2, encoding="utf-8").read()
    if "目录页码：已按打印件回读核对" not in html2:
        sys.exit("页面没认出映射（哈希对不上？），第二遍打印会没有页码")
    print_pdf(h2, p2)
    pmap2, miss2, n2 = page_map(p2, titles)
    if pmap2 != pmap:
        sys.exit("第二遍页码变了：%s vs %s（映射不可信，未写入终稿）" % (pmap, pmap2))
    print("第二遍核对一致：%d 页，%s" % (n2, pmap2))

    pdf_out = os.path.join(REPO, "docs/security-policy.pdf")
    subprocess.run(["cp", p2, pdf_out], check=True)
    scp(pdf_out, WEBROOT + "/docs/security-policy.pdf")
    print("已写 docs/security-policy.pages.json 与 docs/security-policy.pdf（%d 页）" % n2)


if __name__ == "__main__":
    main()
