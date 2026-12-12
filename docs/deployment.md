# 部署与运维

## 1. 运行环境

- PHP 8.4+（推荐 8.5），扩展：`pdo_mysql`、`mbstring`、`fileinfo`、`gd`、`openssl`、`json`、`session`。
- MySQL 8.0+ / 8.4 LTS 或 MariaDB 11+。
- Nginx + PHP-FPM（推荐）或 Apache + `mod_rewrite`。
- 可选：Redis（多实例会话/限流）、对象存储（媒体）、ffmpeg/ffprobe（AI 纪念短片）、OpenAI 或兼容 API（AI 文本/图像）。

## 2. 发布步骤

```bash
# 代码放到 /srv/jidian，Web 根目录指向 /srv/jidian/public
cd /srv/jidian
cp .env.example .env
# 编辑 .env：
#   APP_ENV=production
#   APP_DEBUG=false
#   APP_URL=https://memorial.example.com
#   APP_KEY=<64 位随机十六进制>
#   DB_*=<独立数据库账号>
php bin/install.php            # 首次建表与管理员
php bin/install.php --demo     # 仅演示/验收环境
```

已有数据库升级到「身份核验」版本（幂等，可重复执行）：

```bash
php bin/migrate.php
```

迁移默认把历史公开/不公开纪念馆回退私密，馆主补充材料并核验后才能重新公开；如已逐馆人工确认历史数据可信，可显式加 `--grandfather` 标记为已核验（仍建议抽查）。全新安装已包含新表与字段，无需执行迁移。

目录权限（以 `www-data` 为例）：

```bash
chown -R www-data:www-data storage
find storage -type d -exec chmod 750 {} \;
find storage -type f -exec chmod 640 {} \;
chmod 750 bin
```

`storage/` 必须位于 Web 根目录之外；只有 `public/` 对外暴露。`storage/verifications` 存放死亡证明/亲属关系材料，属于敏感个人信息：仅 Web 进程与授权运维可读，禁止进入对象存储公开桶或 CDN。

## 3. Nginx 样例

见 [deploy/nginx.conf](../deploy/nginx.conf)。关键点：

- `root .../public`，`try_files $uri /index.php?$query_string`。
- 拒绝 `.env`、`app/`、`config/`、`storage/`、`database/` 等路径。
- `client_max_body_size 52m`（视频上限 50MB + 表单开销）。
- 静态资源长缓存；HTML 不缓存或短缓存。
- HTTPS + HSTS；仅 TLS 1.2/1.3。

## 4. PHP 配置

见 [deploy/php.ini](../deploy/php.ini)。至少确认：

```ini
upload_max_filesize = 52M
post_max_size = 56M
max_file_uploads = 10
expose_php = Off
session.cookie_httponly = 1
session.cookie_secure = 1
session.cookie_samesite = Lax
session.use_strict_mode = 1
```

应用自身也会设置安全响应头与 session 参数；PHP-FPM 层再做一次兜底。

## 4.1 AI 工作室

```dotenv
AI_ENABLED=true
AI_PROVIDER=demo              # demo | openai
AI_BASE_URL=https://api.openai.com/v1
AI_API_KEY=
AI_TEXT_MODEL=gpt-4.1-mini
AI_IMAGE_MODEL=gpt-image-1
AI_TIMEOUT=120
AI_DAILY_LIMIT=10
AI_SYNC=false                 # 生产建议 false，交给 worker
AI_CHARGING=false             # 收费订单（收款确认制）默认关闭；也可在后台 AI 设置页切换
FFMPEG_BIN=/usr/bin/ffmpeg
```

- `demo` 不需要外部服务：照片用 GD 增强，文章/分镜用模板，短片用 ffmpeg 合成。
- 以上 `AI_*` 变量只是默认值；**上线后在后台「AI 大模型设置」（`/admin/ai-settings`）可直接修改**，写入 `platform_settings` 表并即时覆盖 env（Key 只存服务端，页面与审计日志不含明文）。凭证结构为双凭证：主组（provider/Key/地址/文本+图像模型）服务文本与图像，视频组独立一套（`ai.video.*`，可选，留空回退主组）；`ai.text.*`/`ai.image.*` 历史键已废弃，migrate 会幂等清理。
- `openai` 会将用户上传的照片/生平文本发送到配置的 API；上线前需在隐私政策披露第三方处理、数据出境与撤回方式，并禁止发送核验材料/身份证件。
- 异步队列：

```bash
# 每 1–5 分钟消费队列；失败任务保留错误原因，可在后台重试
php bin/ai-worker.php --limit=3
```

工作流 Worker（`bin/ai-workflow-worker.php`）是常驻进程，必须与 `bin/production-preflight.php`
跑在**同一个 PID 命名空间**，否则预检的 `queue_worker` 看不到进程会判 FAIL：

```bash
# 裸机 / systemd：使用 deploy/ai-workflow-worker.service（已配置 PIDFile）
systemctl enable --now ai-workflow-worker

# 容器（1Panel / Docker）：在 PHP 容器内执行受控启动脚本
docker exec PHP8-5-12 sh -lc 'cd /www/sites/yunxutai.cn/jidian && sh deploy/ai-workflow-worker.sh start'
docker exec PHP8-5-12 sh -lc 'cd /www/sites/yunxutai.cn/jidian && sh deploy/ai-workflow-worker.sh status'

# 预检（同样在容器内运行，PID 文件指向同一命名空间）
docker exec PHP8-5-12 sh -lc 'cd /www/sites/yunxutai.cn/jidian && \
  php bin/production-preflight.php --worker-pid-file=storage/runtime/ai-workflow-worker.pid \
  --cron-file=storage/runtime/crontab.snapshot --cron-check --provider-probe'
```

`--cron-file` 需放一份 `crontab -l` 只读快照，且其中同时包含 `migrate` 与 `worker` 条目，
否则 `cron` 检查判 FAIL。`--provider-probe` 只做 TCP 连通测试，不发送业务请求。

- 依赖 `ffmpeg`/`ffprobe`；`FFMPEG_BIN` 必须指向可执行文件。无 ffmpeg 时短片任务会失败并提示。
- AI 输出默认仅成员可见；文章为草稿。运营需在 `/admin/ai-services` 确认占位价与说明后再对外报价。
- 成本控制：`AI_DAILY_LIMIT` 限制每人每馆每日任务数；生产应增加预算告警、按服务限额与供应商用量对账。

## 4.2 邮件通知

通知统一走 `App\Core\Notify`，由 `MAIL_DRIVER` 选择驱动；任何投递失败都会被吞掉并写入 PHP error_log，不影响邀请、举报处理或数据请求本身成功。

| 驱动 | 行为 | 适用场景 |
| --- | --- | --- |
| `log` | 追加 RFC5322 样式纯文本到 `MAIL_LOG_PATH`（默认 `storage/logs/mail.log`），正文 base64 | 开发默认；生产兜底/排障 |
| `smtp` | 纯 PHP `fsockopen` 发信，支持 `ssl` 直连、`starttls`、AUTH LOGIN | 生产真实发信 |
| `none` | 停用，恒返回 false | 明确不发送 |

```dotenv
MAIL_DRIVER=smtp
MAIL_LOG_PATH=/srv/jidian/storage/logs/mail.log
MAIL_FROM_NAME="云叙台"
MAIL_FROM_ADDRESS=no-reply@memorial.example.com

MAIL_SMTP_HOST=smtp.example.com
MAIL_SMTP_PORT=587
MAIL_SMTP_USERNAME=
MAIL_SMTP_PASSWORD=
MAIL_SMTP_ENCRYPTION=starttls   # ssl | starttls | none
MAIL_SMTP_TIMEOUT=10
```

- SMTP 密码只放环境变量（或密钥管理服务），不要写进仓库常量或镜像层；`STARTTLS` 优先，465 端口使用 `ssl`。
- 生产建议：`MAIL_DRIVER=smtp` 且 `php bin/doctor.php` 无「只写日志/停用」警告；先用测试邮箱验证 SPF/DKIM/DMARC、退信与速率限制。
- 邮件正文边界：仅发送必要事务信息（邀请链接、处理编号/状态/结论摘要）。核验材料、死亡证明、身份证号、被举报内容正文等敏感信息**绝不进入邮件正文**；举报回执只报编号、受理类型与结论。
- 设计取舍：通知不落库，失败仅由 `log`/`smtp` 层自证（日志或 error_log）；`audit_logs` 已保留业务操作轨迹。需要可靠重试时应在后续接入队列，而不是阻塞用户请求。

## 5. 数据库

- 独立账号，仅授予目标库 `SELECT, INSERT, UPDATE, DELETE`；安装时临时需要 `CREATE`。
- 开启慢查询与 binlog（按云厂商能力）；生产禁用 `root` 空密码。
- 备份使用 `--single-transaction`，与上传目录一起归档。
- 字符集固定 `utf8mb4` / `utf8mb4_unicode_ci`。

## 6. 备份与恢复

```bash
# 每天 03:20 执行；默认保留 14 份
20 3 * * * cd /srv/jidian && php bin/backup.php >> storage/logs/backup.log 2>&1
```

产物：`storage/backups/YYYYmmdd-HHMMSS/database.sql.gz`、`uploads.tar.gz`、`verifications.tar.gz` 与 `manifest.json`。`manifest.json` 的 `files` 段记录每个实际生成产物的明文 `sha256`/`bytes`；设置 `BACKUP_ENCRYPTION_KEY`（至少 16 字符）后，明文产物会被 AES-256-CBC 加密为 `*.enc` 并立即删除，manifest 额外记录密文 `sha256`/`bytes`、IV 与密钥指纹；密钥本身不写入备份目录，也不写入 Git。

每次备份后（以及演练/恢复前）先做完整性核验：

```bash
# 加密备份：必须提供同一密钥；错误密钥/密文篡改都会失败
BACKUP_ENCRYPTION_KEY='...' php bin/restore-check.php storage/backups/YYYYmmdd-HHMMSS

# 未加密的历史备份
php bin/restore-check.php storage/backups/YYYYmmdd-HHMMSS
```

该命令按 manifest 逐项核对产物是否存在、`sha256` 与 `bytes` 是否一致，解压 `database.sql.gz` 统计 `CREATE TABLE` / `INSERT INTO`；仅当校验和全部一致且 `tables>0`、`inserts>0` 时退出 0，否则退出 1 并打印 `FAILED`、原因及 `sha256/bytes/tables/inserts`。传入单个 `.sql.gz`（旧版备份）时仍可用，但没有 manifest 校验和可比，只检查 gzip 可读、含建表语句与数据行。**restore-check 是备份完整性检查，不导入数据库，也不等于完整恢复成功的证明**——它无法验证权限、配置、附件可读性或导入本身是否成功。

`verifications.tar.gz` 含身份证件/死亡证明等敏感材料，必须使用独立密钥加密后异地保存，访问需审批与审计。恢复时先恢复数据库，再解包上传与核验材料；核验材料的目录权限应保持 750/640。

恢复演练（至少每季度，仅在隔离的非生产环境进行，严禁指向生产库）：

```bash
B=storage/backups/YYYYmmdd-HHMMSS

# 0. 完整性核验（先做，失败即停止）
php bin/restore-check.php "$B"

# 1. 新建隔离空库并导入（数据库账号、库名均使用演练环境）
mysql -u user -p -e 'CREATE DATABASE jidian_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
gunzip -c "$B/database.sql.gz" | mysql -u user -p jidian_restore

# 2. 解包上传目录与核验材料目录到演练环境
tar xzf "$B/uploads.tar.gz" -C storage
tar xzf "$B/verifications.tar.gz" -C storage

# 3. 对比行数：分别对源库与 jidian_restore 执行 SELECT COUNT(*) FROM <table>，
#    至少覆盖 users、memorials、messages、api_tokens、wx_identities 等关键表，结果须一致
# 4. 将演练环境指向 jidian_restore，运行 php bin/doctor.php，确认无警告
# 5. 校验业务：登录、纪念馆页、媒体鉴权、审核队列、核验材料下载
# 6. 演练结束删除演练库与解包出的文件，保留演练记录
```

备份应加密并异地保存；包含个人信息与逝者资料，访问需授权与审计。

### 演练记录

- 2026-10-29（本地开发库）：`php bin/backup.php` 产物含 database.sql.gz / uploads.tar.gz / verifications.tar.gz / manifest.json；dump 含全部扩展表（api_tokens、wx_identities、memorial_verifications、ai_*）与 totp 列。恢复演练：空库 `jidian_restore` 导入后 users/memorials/messages/api_tokens/wx_identities 行数与源库一致，校验后删除。生产态模拟（APP_ENV=production、APP_DEBUG=false、HTTPS URL）：`bin/doctor.php` 22 项全部通过；仅余「SMTP 未配置」「cookie_secure 未开启」两条，均有样例配置对应（`deploy/php.ini` 的 `session.cookie_secure=1`，SMTP 凭据属运营侧），非代码缺陷。

## 7. 日志与监控

- 应用错误：PHP-FPM `error_log`；应用审计：`audit_logs`。
- 监控：5xx 比例、登录失败突增、上传失败、队列积压（举报/数据请求）、磁盘使用率。
- 告警接收人需具备处置个人信息事件的能力。

## 8. 多实例与扩展

当前 MVP 默认单机：

- **限流计数**：默认存 MySQL `throttle` 表；配置 `REDIS_URL=redis://[:密码@]host:port/[db]` 后自动切换到 Redis（`app/Core/Kv`，纯 PHP RESP 客户端，不依赖 redis 扩展），多实例共享窗口。`php bin/doctor.php` 会在配置后自动检查连通性；Redis 不可用时限流功能降级（医师自检给出警告），应用整体不阻断。
- **会话**：已配置 `REDIS_URL` 时会话经 `RedisSessionHandler` 存入 Redis（键 `jingsi:session:<sid>`，TTL 跟随 `session.gc_maxlifetime`）；留空时仍是 PHP 文件会话。多实例部署必须共享同一 `REDIS_URL` 与同一 `APP_KEY`。
- 媒体存本地磁盘；多实例需共享存储或对象存储。替换 `App\Core\Storage` 并保持 `MediaController` 鉴权逻辑。
- 定时任务目前只有备份；数据留存清理、通知重试需接入队列/计划任务。

## 9. 上线检查表

- [ ] `APP_DEBUG=false`，错误不显示堆栈。
- [ ] `APP_KEY` 随机且未提交到版本库。
- [ ] HTTPS 全站，HTTP 跳转，HSTS；边缘补发的 CSP 与应用值一致且不重复（仅绕过 PHP 的静态响应），HTTPS 下会话 Cookie 带 `Secure`。
- [ ] CSP 路线图：应用层已下发 enforcing CSP，**不要在边缘再叠加 enforcing 头（避免重复/冲突）**；先在边缘启用 `Content-Security-Policy-Report-Only`（示例见 `deploy/nginx.conf`，占位上报端点须替换），回归 Web / 管理端 / 小程序 API / 上传 / 媒体 / AI 全链路确认无阻断并收集违规，再切换为 Enforce（详见 `docs/security.md`「CSP 路线图」）。
- [ ] Web 根目录仅 `public/`；`storage/` 不可 URL 直达。
- [ ] 数据库最小权限、强密码、仅内网访问。
- [ ] 上传限制与 MIME 校验生效（尝试上传 `.php` 应被拒绝）。
- [ ] 身份核验队列有人值守；新馆默认私密；未核验馆不出现在列表/sitemap。
- [ ] `storage/verifications` 不可 URL 直达，备份加密且访问受控。
- [ ] 管理员使用强密码；上线后立即修改安装密码。
- [ ] 隐私政策、服务条款、举报入口、数据权利入口可访问。
- [ ] 备份任务与恢复演练完成。
- [ ] 审核/举报/申领/数据请求有明确负责人和 SLA。
- [ ] 停止运营预案：公告期、数据导出、删除与第三方（对象存储/短信）清理。
