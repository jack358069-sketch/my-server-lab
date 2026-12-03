# 备份体系（2026-11-30 上线）

在小服务器上不买 OSS，用「本地 7 天 + 月度长期归档 + 每月拉电脑」三层替代异地备份。

## 三层结构

| 层 | 位置 | 保留 | 作用 |
|---|---|---|---|
| 1Panel 每日备份 | `/opt/1panel/backup` | 网站 7 天、应用各 1 份 | 快速回滚 |
| 月度归档 | `/root/backup-archive/<YYYY-MM>/` | 永久（约 36MB/月） | 绕过 7 天轮转，长期留存 |
| 本机副本 | `C:\Users\48381\Desktop\server-backups\<日期>\` | 永久 | 服务器/账号都没了也能恢复 |

配套两个自动化（服务器 `/etc/cron.d/zerolab-backup`）：

- 每月 1 号 04:10：`/root/backup_archive.sh` 把当前备份整份快照到 `/root/backup-archive/上月/`，并生成 `SHA256SUMS`
- 每天 04:30：`/root/backup_check.py` 巡检各目录最新包（20 小时内、非空、gzip 完整），每月 2 号起检查上月归档是否生成；异常发邮件（复用 `/root/.monitor_alert.env`，同类 6 小时最多一封，恢复补一封）
- 每月 1 号 09:00（本机）：Windows 计划任务 `zerolab-backup-pull` 拉取上月归档 + 最新每日备份，校验文件数

## 安装/重建

```bash
# 服务器
scp ops/backup/backup_archive.sh root@47.115.150.227:/root/backup_archive.sh
scp ops/backup/backup_check.py   root@47.115.150.227:/root/backup_check.py
scp ops/backup/cron-zerolab-backup root@47.115.150.227:/etc/cron.d/zerolab-backup
scp ops/backup/logrotate-zerolab-backup.conf root@47.115.150.227:/etc/logrotate.d/zerolab-backup
ssh root@47.115.150.227 'chmod 755 /root/backup_archive.sh; chmod 700 /root/backup_check.py'
```

```powershell
# 本机
copy ops\backup\pc-backup-pull.ps1 C:\Users\48381\server-backup-pull.ps1
schtasks /Create /TN "zerolab-backup-pull" /TR "powershell.exe -NoProfile -ExecutionPolicy Bypass -File \"C:\Users\48381\server-backup-pull.ps1\"" /SC MONTHLY /D 1 /ST 09:00 /F
```

## 手动操作

```bash
/root/backup_archive.sh                  # 立即做一次月度归档（按“昨天”的月份命名）
python3 /root/backup_check.py            # 巡检，异常才发信
python3 /root/backup_check.py --test     # 发测试邮件
```

```powershell
powershell -ExecutionPolicy Bypass -File C:\Users\48381\server-backup-pull.ps1   # 立即拉一次
```

## 恢复

1. 从本机副本解出文件：`tar -xzf website_*.tar.gz`，内层 `*.web.tar.gz` 是站点文件
2. 需要整站回滚时，用 1Panel 的备份恢复功能指向对应包；应用（MariaDB/Typecho/LobeChat）同理
3. 归档里的 `SHA256SUMS` 用于校验：`sha256sum -c SHA256SUMS`

## 注意

- 月度归档包含当时的「当前备份集」，不是整月每一天的包（1Panel 7 天轮转会滚掉更早的包）
- 备份包含配置与密码，本机副本勿上传网盘/仓库
- `.since` 记录归档机制上线月份（2026-11），巡检不会追责更早的月份
