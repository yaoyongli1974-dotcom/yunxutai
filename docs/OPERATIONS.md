# 云叙台 · 运维手册（OPERATIONS）

> 适用范围：v3.1.0 起。本文件是定时任务、部署基线与健康检查的**唯一权威清单**；
> 旧版本实施报告只做历史记录，不再维护。配套任务书：`docs/development/v3.1.0-unification/TASK_BOOK.md` §7。

---

## 1. 定时任务调度表

所有任务统一经由 `deploy/cron-run.sh` 包装执行（`sh deploy/cron-run.sh <job> -- php bin/xxx.php ...`），
包装脚本负责：`set -euo pipefail`、追加日志 `storage/logs/cron-<job>.log`、
成功时间戳 `storage/logs/cron-<job>.last`、失败时调用 `bin/alert-dispatcher.php` 告警。

| 任务名 | 频率 | 脚本 | 失败影响 | 告警通道 |
| --- | --- | --- | --- | --- |
| `ai-workflow-worker` | 常驻（cron 场景每分钟拉起，单次 `--max-runtime=55`） | `bin/ai-workflow-worker.php --limit=5 --max-runtime=86400` | AI 工作流积压，用户提交的生平/传记/短片长期停留 queued | cron-run 失败 → alert-dispatcher → `ALERT_CHANNEL` |
| `alert-dispatcher` | 每 5 分钟 | `bin/alert-dispatcher.php` | 监控指标不再采集、告警不再派发（静默故障） | 自身失败不递归告警，仅写 `cron-alert-dispatcher.log`；由 `bin/doctor.php` 超期告警兜底 |
| `monitor-snapshot` | 每 15 分钟 | `bin/monitor-snapshot.php` | 无运行快照，容量/队列趋势缺失，告警规则缺输入 | 同上 |
| `anniversary-remind` | 每日 08:00 | `bin/anniversary-remind.php` | 纪念日提醒当日不发，失去回访价值 | cron-run 失败 → alert-dispatcher |
| `backup` | 每日 03:00 | `bin/backup.php --keep=14` | 无备份/备份过期，灾难恢复能力倒退（最高风险） | cron-run 失败 → alert-dispatcher |
| `order-reconcile` | 每 10 分钟 | `bin/order-reconcile.php` | 账务差异不被发现（只读，不修改账务） | 存在 error 级差异退出码 1 → alert-dispatcher |
| `storage-reconcile` | 每小时 | `bin/storage-reconcile.php` | 对象存储与数据库引用漂移不被发现 | cron-run 失败 → alert-dispatcher |
| `archive-cleanup` | 每日 04:00 | `bin/archive-cleanup.php --once --limit=20 --max-attempts=3` | 档案清理队列积压，生成/导出残留 | cron-run 失败 → alert-dispatcher |
| `ai-workflow-reconcile` | 每日 04:00 | `bin/ai-workflow-reconcile.php` | 悬挂工作流（租约过期/卡在 processing）不被收敛 | cron-run 失败 → alert-dispatcher |

说明：

- `archive-cleanup` 与 `ai-workflow-reconcile` 同属 **每日维护**（systemd `yunxutai-maintenance`），
  各自独立记录日志与告警状态；前者失败不阻断后者，但整体单元退出码记为失败。
- 所有任务默认 `--no-alert` **不启用**，即失败必告警；只有 `alert-dispatcher` 自身失败时避免递归。

---

## 2. 部署方式

### 2.1 systemd timer（推荐，Linux + systemd）

单元文件位于 `deploy/systemd/`，共 8 个 `*.service` 与 7 个 `*.timer`：

| 单元 | 调度 |
| --- | --- |
| `yunxutai-ai-workflow-worker.service` | 长驻（`Type=oneshot` + `RemainAfterExit=yes`，无 timer） |
| `yunxutai-alert-dispatcher.{service,timer}` | `*:0/5` |
| `yunxutai-monitor-snapshot.{service,timer}` | `*:0/15` |
| `yunxutai-order-reconcile.{service,timer}` | `*:0/10` |
| `yunxutai-storage-reconcile.{service,timer}` | `hourly` |
| `yunxutai-backup.{service,timer}` | `*-*-* 03:00:00` |
| `yunxutai-maintenance.{service,timer}` | `*-*-* 04:00:00` |
| `yunxutai-anniversary-remind.{service,timer}` | `*-*-* 08:00:00` |

所有 timer 均设置 `Persistent=true`（错过后补跑）。

步骤：

```sh
# 1) 专用账号（若尚未创建）
sudo useradd --system --home /opt/1panel/www/sites/yunxutai.cn/jidian --shell /usr/sbin/nologin yunxutai

# 2) 替换 User/Group 与路径（默认占位为 yunxutai 与 /opt/1panel/www/sites/yunxutai.cn/jidian）
cd /opt/1panel/www/sites/yunxutai.cn/jidian
grep -rl 'User=yunxutai' deploy/systemd | xargs sed -i 's/^User=yunxutai$/User=<运行账号>/'
grep -rl 'Group=yunxutai' deploy/systemd | xargs sed -i 's/^Group=yunxutai$/Group=<运行组>/'

# 3) 安装单元
sudo cp deploy/systemd/*.service deploy/systemd/*.timer /etc/systemd/system/
sudo systemctl daemon-reload

# 4) 启用 timer（worker 为长驻服务，单独 enable --now）
sudo systemctl enable --now yunxutai-ai-workflow-worker.service
sudo systemctl enable --now \
  yunxutai-alert-dispatcher.timer yunxutai-monitor-snapshot.timer \
  yunxutai-anniversary-remind.timer yunxutai-backup.timer \
  yunxutai-order-reconcile.timer yunxutai-storage-reconcile.timer \
  yunxutai-maintenance.timer

# 5) 校验
systemd-analyze verify deploy/systemd/*.service deploy/systemd/*.timer
systemctl list-timers 'yunxutai-*'
```

手工触发（验证 OnCalendar 与脚本可用）：

```sh
sudo systemctl start yunxutai-monitor-snapshot.service
tail -n 20 storage/logs/cron-monitor-snapshot.log
cat storage/logs/cron-monitor-snapshot.last
```

### 2.2 cron（1Panel 计划任务 / 无 systemd 环境）

模板见 `deploy/crontab.example`：

```sh
sudo crontab -u <运行账号> -e   # 粘贴 deploy/crontab.example 中的 8 行
crontab -u <运行账号> -l        # 确认
```

注意事项：

- crontab **不继承**登录 shell，示例中显式设置了 `SHELL` / `PATH` / `TZ` / `ROOT`。
- 1Panel 中可把每行命令填入「计划任务 → Shell 脚本」，`ROOT` 用 1Panel 站点路径。
- 选择 cron 时**不要再启用** systemd timer，否则同一任务重复执行（虽幂等但会产生噪声日志）。

---

## 3. 健康检查

### 3.1 一键自检

```sh
php bin/doctor.php
```

关注项：

- `定时任务执行正常（N 个任务均在期内）`：所有 `storage/logs/cron-<job>.last` 均未超过 **2 倍周期**；
- `! 定时任务超期或无记录：...`：某任务从未运行或超期，请对照表格检查 timer/cron 是否启用、`User` 是否有权限写 `storage/logs`；
- `! APP_DEBUG 仍为 true` / `! APP_ENV 不是 production`：生产配置偏离基线；
- `! 未配置 BACKUP_ENCRYPTION_KEY`：备份将明文落地。

退出码：`0` 无阻断项，`1` 存在阻断项（定时任务超期只是警告，不阻断）。

### 3.2 日志与状态文件

```
storage/logs/cron-<job>.log    # 追加式：START / OK / FAIL / ALERT_FAIL
storage/logs/cron-<job>.last   # 最近一次成功时间（YYYY-mm-dd HH:MM:SS）
```

常见处理：

| 现象 | 排查 |
| --- | --- |
| 有 `.log` 但无 `.last` | 任务每次都失败：`grep FAIL storage/logs/cron-<job>.log` |
| `.last` 长期不更新 | timer 未启用 / cron 账号无权限 / 账号被 `nologin` 阻挡到无法读 `.env` |
| 日志中 `ALERT_FAIL` | alert-dispatcher 自身失败：检查 `ALERT_CHANNEL` 与数据库连通性 |

### 3.3 数据库与队列

```sh
php bin/alert-dispatcher.php --backlog          # 告警投递积压
php bin/order-reconcile.php                     # 账务差异（只读）
php bin/file-integrity-check.php                # 文件完整性
php bin/production-preflight.php --cron-check --cron-file=<crontab 快照>   # 发布前预检
```

---

## 4. 生产配置基线 checklist

上线前逐项确认（`bin/doctor.php` 会自动校验大部分）：

- [ ] `APP_ENV=production`
- [ ] `APP_DEBUG=false`（错误详情不外泄）
- [ ] `APP_KEY` 已设置且非默认值（≥32 字符）
- [ ] `APP_URL=https://...`
- [ ] `BACKUP_ENCRYPTION_KEY` 已设置（≥16 字符，不与备份同目录、不提交 Git；
      生成：`php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`）
- [ ] PHP：`upload_max_filesize=20M`、`post_max_size=24M`（与 20MB 照片上限一致，见 `deploy/php.ini`）
- [ ] Nginx：`client_max_body_size` 与 24M 对齐（见 `deploy/nginx.conf`）
- [ ] `SEARCH_FULLTEXT_ENABLED=true`（回滚为纯 LIKE 检索时设为 `false`）
- [ ] `ALERT_CHANNEL` / `ALERT_WEBHOOK_URL` / `ALERT_WEBHOOK_SECRET` 已配置（生产建议 webhook）
- [ ] `MAIL_DRIVER=smtp` 且 SMTP 凭据可用（生产 `log` 不会真正发信）
- [ ] 8 个定时任务已启用且 `bin/doctor.php` 报告「定时任务执行正常」
- [ ] 已至少完成一次 `bin/backup.php` 并在 `bin/restore-check.php` 校验通过
