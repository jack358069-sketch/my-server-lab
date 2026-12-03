#!/usr/bin/env python3
"""备份新鲜度巡检。

每天 04:30 由 cron 拉起：检查 1Panel 各备份目录的最新包是否在 20 小时内生成、
是否非空、gzip 是否完整；每月 2 号起再检查上月归档是否存在。
异常时复用 /root/.monitor_alert.env 的 SMTP 配置发信，同类异常 6 小时最多一封，
恢复正常时补一封恢复通知。

用法：
  python3 /root/backup_check.py          # 巡检（异常才发信）
  python3 /root/backup_check.py --test   # 只发一封测试邮件
"""

import json
import os
import smtplib
import ssl
import subprocess
import sys
import time
import traceback
from datetime import datetime, timedelta
from email.header import Header
from email.mime.text import MIMEText

ALERT_CONF = "/root/.monitor_alert.env"
STATE_FILE = "/root/.backup_check_state.json"
ARCHIVE_DIR = "/root/backup-archive"
SINCE_FILE = os.path.join(ARCHIVE_DIR, ".since")  # 归档机制上线的月份，之前的月份不检查
STALE_H = 20.0  # 备份任务最晚 03:20 出包，20 小时足够覆盖“当天没出包”
COOLDOWN_H = 6

TARGETS = [
    ("站点备份", "/opt/1panel/backup/website/47.115.150.227"),
    ("LobeChat 备份", "/opt/1panel/backup/app/lobe-chat/lobe-chat"),
    ("MariaDB 备份", "/opt/1panel/backup/app/mariadb/mariadb"),
    ("Typecho 备份", "/opt/1panel/backup/app/typecho/blog"),
]


def load_conf() -> dict:
    conf = {}
    try:
        with open(ALERT_CONF, encoding="utf-8") as f:
            for line in f:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                key, _, value = line.partition("=")
                conf[key.strip()] = value.strip().strip('"').strip("'")
    except OSError as exc:
        print(f"alert: 无法读取 {ALERT_CONF}: {exc}")
    return conf


def send_email(subject: str, body: str) -> bool:
    conf = load_conf()
    if not all(conf.get(k) for k in ("SMTP_HOST", "SMTP_USER", "SMTP_PASS", "ALERT_TO")):
        print(f"alert: 未配置 {ALERT_CONF}，跳过发信")
        return False
    msg = MIMEText(body, "plain", "utf-8")
    msg["Subject"] = Header(subject, "utf-8")
    msg["From"] = conf.get("ALERT_FROM") or conf["SMTP_USER"]
    msg["To"] = conf["ALERT_TO"]
    port = int(conf.get("SMTP_PORT", "465"))
    try:
        if port == 465:
            server = smtplib.SMTP_SSL(conf["SMTP_HOST"], port, timeout=15, context=ssl.create_default_context())
        else:
            server = smtplib.SMTP(conf["SMTP_HOST"], port, timeout=15)
            server.starttls(context=ssl.create_default_context())
        with server:
            server.login(conf["SMTP_USER"], conf["SMTP_PASS"])
            server.send_message(msg)
        print(f"alert: 已发送邮件 -> {conf['ALERT_TO']}")
        return True
    except Exception as exc:
        print(f"alert: 发送失败：{str(exc)[:120]}")
        print("trace: " + " | ".join(traceback.format_exc().strip().splitlines()[-3:]))
        return False


def load_state() -> dict:
    try:
        with open(STATE_FILE, encoding="utf-8") as f:
            return json.load(f)
    except (OSError, ValueError):
        return {}


def save_state(state: dict) -> None:
    tmp = STATE_FILE + ".tmp"
    try:
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump(state, f, ensure_ascii=False)
        os.replace(tmp, STATE_FILE)
    except OSError:
        pass


def gzip_ok(path: str) -> bool:
    try:
        r = subprocess.run(["gzip", "-t", path], capture_output=True, timeout=120)
        return r.returncode == 0
    except (OSError, subprocess.SubprocessError):
        return False


def check() -> list:
    warnings = []
    now = time.time()

    for name, path in TARGETS:
        if not os.path.isdir(path):
            warnings.append(f"{name}目录不存在：{path}")
            continue
        files = [
            os.path.join(path, f)
            for f in os.listdir(path)
            if f.endswith(".tar.gz") and os.path.isfile(os.path.join(path, f))
        ]
        if not files:
            warnings.append(f"{name}目录里没有 .tar.gz")
            continue
        newest = max(files, key=os.path.getmtime)
        age_h = (now - os.path.getmtime(newest)) / 3600.0
        if age_h > STALE_H:
            warnings.append(f"{name}已 {age_h:.1f} 小时未更新（最新 {os.path.basename(newest)}）")
        if os.path.getsize(newest) == 0:
            warnings.append(f"{name}最新包是 0 字节：{os.path.basename(newest)}")
        elif not gzip_ok(newest):
            warnings.append(f"{name}最新包 gzip 校验失败：{os.path.basename(newest)}")

    # 每月 2 号起，要求上月归档已生成（归档机制上线前的月份跳过）
    if datetime.now().day >= 2:
        prev_month = (datetime.now().replace(day=1) - timedelta(days=1)).strftime("%Y-%m")
        try:
            with open(SINCE_FILE, encoding="utf-8") as f:
                since = f.read().strip()
        except OSError:
            since = ""
        if since and prev_month >= since and not os.path.isdir(os.path.join(ARCHIVE_DIR, prev_month)):
            warnings.append(f"上月归档缺失：{ARCHIVE_DIR}/{prev_month}")

    return warnings


def main() -> int:
    if "--test" in sys.argv:
        ok = send_email(
            "[备份巡检] 测试邮件",
            f"这是一封来自 {os.uname().nodename} 的备份巡检测试邮件。\n时间：{datetime.now():%F %T}",
        )
        return 0 if ok else 1

    warnings = check()
    now = time.time()
    state = load_state()
    fp = "|".join(warnings)
    prev_fp = state.get("fp", "")

    print(f"[{datetime.now():%F %T}] check: {len(warnings)} 项异常")
    for w in warnings:
        print(f"- {w}")

    if warnings:
        if fp != prev_fp or now - float(state.get("sent_at", 0)) >= COOLDOWN_H * 3600:
            body = "\n".join(
                [f"主机：{os.uname().nodename}", f"时间：{datetime.now():%F %T}", "", "异常项："]
                + [f"- {w}" for w in warnings]
                + ["", "备份目录：/opt/1panel/backup", "状态页：http://47.115.150.227/status.html"]
            )
            if send_email(f"[备份巡检] {os.uname().nodename} {len(warnings)} 项异常", body):
                state["sent_at"] = now
        state["fp"] = fp
    elif prev_fp:
        if send_email(
            f"[备份巡检] {os.uname().nodename} 已恢复",
            "\n".join(
                [f"时间：{datetime.now():%F %T}", "", "上一次报告的异常已全部消失："]
                + [f"- {w}" for w in prev_fp.split("|")]
            ),
        ):
            state = {}

    save_state(state)
    return 0


if __name__ == "__main__":
    sys.exit(main())
