# 项目

一台 2 核 2G 的阿里云 ECS，从零搭起来的个人实验站。没有用现成模板，监控、备份、告警都是自己写的脚本。

## 在跑什么

| 项目 | 说明 | 入口 |
|---|---|---|
| Zero Lab 首页 | OpenResty 静态站，含天气页、服务状态页 | [首页](http://47.115.150.227) ・ [状态](http://47.115.150.227/status.html) |
| 博客 | Typecho + MariaDB，主题 G，评论先审后发 | [本站](http://47.115.150.227:40300) |
| AI 助手 | LobeChat（Docker），给同学用的网页版 | 站内入口 |
| 访问统计 | GoAccess 每小时生成，IP 匿名化、排除爬虫 | `/stats.html` |

## 运维体系

**监控（两层）**

- 内部：`monitor.py` 每 5 分钟采集 CPU / 内存 / 磁盘 / 负载 / 容器 / 端口，生成状态页；异常组合变化发邮件，同类 6 小时最多一封
- 外部：UptimeRobot 从公网探测首页、博客、状态页，整机或网络挂掉也能告警

**备份（三层）**

- 每日：站点、LobeChat、Typecho、MariaDB 自动备份，网站保留 7 天
- 每月：整份快照归档到 `/root/backup-archive`，带 SHA256 校验，永久保留
- 本机：每月 1 号自动拉到电脑，校验文件数一致

外加每天 04:30 的备份新鲜度巡检：20 小时内没出包、包为空或解压失败都会发邮件。

**安全与稳定**

- SSH 仅密钥登录，fail2ban 防爆破
- 数据库端口不对公网开放
- 1GB swap 兜底，内存吃紧时不至于 OOM

## 技术栈

| 层 | 用的东西 |
|---|---|
| 云 | 阿里云 ECS、安全组、CDT 流量 |
| 面板 | 1Panel |
| Web | OpenResty |
| 容器 | Docker / Docker Compose |
| 脚本 | Python 3（标准库，无第三方依赖） |
| 博客 | Typecho + MariaDB |

## 代码

全部脚本与配置在 GitHub：[jack358069-sketch/my-server-lab](https://github.com/jack358069-sketch/my-server-lab)

订阅：[RSS](http://47.115.150.227:40300/index.php/feed/)
