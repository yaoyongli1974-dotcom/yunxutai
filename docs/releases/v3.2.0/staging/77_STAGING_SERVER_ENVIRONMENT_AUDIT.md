# 77 · Staging 部署前服务器环境只读审计（本地 / 远程分列）

- 任务编号：YXT-V320-STAGING-PHASE22-REAL-ACCEPTANCE
- 批次：第一批（只读审查和部署准备）
- 执行时间：2026-12-22（Asia/Shanghai / Asia/Hong_Kong）
- 执行工具：OpenCode（只读 shell / Git / SSH / 文件系统检查）
- 代码基线：`fdea499f4f7ffb353b11241cd7ea1c4813d18b43`（Phase 2.1.2 最终验收提交）
- 文档基线：`802b3a247c1b3101c9962e077819eb3166874774`（Phase 2.2 文档提交，当前 HEAD）
- 分支：`audit/v3.2.0-release-readiness`
- `origin/main`：`64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`
- 目标 Staging 服务器：`152.32.135.156`（root SSH，BatchMode 可用）

> 重要更正：本文件早期版本把 OpenCode 所在**本地机器**的 Debian 13 数据误写成“目标服务器环境”。负责人已明确指出目标服务器是 `152.32.135.156` 且系统为 Ubuntu。本版已删除该错误结论，改为本地与远程分列；所有“服务器”结论以真正的远程 SSH 只读探针为准。

---

## 1. 结论

```text
staging_readiness = BLOCKED
allow_continue_deployment = NO（等待负责人确认）
g1_cos_environment = BLOCKED
```

第一批只读审查已完成。**未安装/升级任何系统组件，未修改 Nginx/PHP-FPM/DB/防火墙，未部署代码，未创建或修改 COS 对象，未访问/修改生产数据库，未输出任何密钥。**

立即停止进入第二批部署的理由：

1. 目标服务器 `152.32.135.156` 是 **Ubuntu 24.04.4 LTS**（远程实测），不是本地 Debian 13；此前报告需以本版为准。
2. 该远程服务器是**正在运行的 1Panel/OpenResty 主机**，承载其他站点与容器（easyavr、x-ui、1Panel-mcp、MySQL 8.0、PHP-FPM 8.5/8.1、OpenResty 等）；无法确认可安全共存，必须确认隔离。
3. 现有 `yunxutai.cn.conf` vhost 的路径是**失效/错误**的：指向 `/www/sites/yunxutai.cn/...`，但实际目录在 `/opt/1panel/www/sites/yunxutai.cn/...`；`/www` 不存在。
4. 远程实际部署的 YunXuTai 代码是 **v2.9.0 / git HEAD `801d383d...` / main 分支**，不是本任务要求的 v3.2.0 验收代码基线 `fdea499`。
5. MySQL 无密码 root CLI 登录被拒（`ERROR 1045`）；库、账号、权限、隔离状态为 NOT_VERIFIED。
6. 未发现 COS_* 配置、独立测试 Bucket、测试前缀或最小权限凭据；`staging.yunxutai.cn` HTTPS 失败（TLS `unrecognized name`），无 staging 证书确认。
7. 生产/现有业务隔离、独立 DB、独立目录、HTTPS 证书、告警接收端、COS 资源均未获得负责人确认。

---

## 2. Git 基线核验（本地仓库，只读）

| 检查 | 结果 |
|---|---|
| `git status --short` | 仅 `?? docs/releases/v3.2.0/staging/`（本报告目录，预期） |
| `git branch --show-current` | `audit/v3.2.0-release-readiness` |
| `git rev-parse HEAD` | `802b3a247c1b3101c9962e077819eb3166874774` |
| `git rev-parse origin/audit/v3.2.0-release-readiness` | `802b3a247c1b3101c9962e077819eb3166874774`（一致） |
| `git rev-parse origin/main` | `64df267ef13a9b5cf26ca84f98d7c2f8ef22f019`（未变） |
| `git cat-file -e fdea499^{commit}` / `802b3a2^{commit}` | 均存在 |
| `git diff --check` | exit 0，无输出 |
| 代码 SHA 与文档 SHA 关系 | `fdea499` 为 `802b3a2` 的父链提交；业务代码仍为 `1415d6e` 引入的 Phase 2.1.2 状态 |

**部署对象必须是 `fdea499` 或当前文档 HEAD `802b3a2`（任务指定代码/文档基线），不得从 main 拉取、切换其他分支或 cherry-pick 未审查提交。**

---

## 3. 本地机器与远程服务器的区分（关键更正）

| 项 | 本地 OpenCode 机器（仅记录，非部署目标） | 远程目标服务器 `152.32.135.156`（审计对象） |
|---|---|---|
| OS | Debian GNU/Linux 13 (trixie) | **Ubuntu 24.04.4 LTS** |
| Kernel | 7.0.9+deb13-amd64 | 6.8.0-138-generic |
| CPU / 内存 | 16 核 / 15 GiB / 17 GiB swap | 2 核 / 3.8 GiB（2.1 GiB used）/ 1.0 GiB swap 全用尽 |
| 磁盘 | / 27G、/mnt/data 62G、/home 29G | root 19G / 16G used / 3.1G free（84%） |
| 服务 | 本地 mariadbd/php-fpm8.4/nginx:3002→3001/Redis/Docker/cron | 1Panel/OpenResty、Docker、cron；systemd nginx/php8.4-fpm/mariadb 等 inactive |
| 时区/时间 | Asia/Shanghai，NTP synced | Asia/Hong_Kong，NTP synced，uptime 约 30d23h |

结论：本地机器条件不得作为 Staging 部署依据；本任务后续所有部署决策只看远程 `152.32.135.156` 的真实状态。

---

## 4. 仓库部署架构审查（只读）

| 项 | 结果 |
|---|---|
| Web 配置模板 | `deploy/nginx.conf`（独立 vhost 示例：80→HTTPS 跳转、TLS、PHP-FPM、`client_max_body_size`） |
| PHP 配置模板 | `deploy/php.ini`（建议 upload_max_filesize=20M / post_max_size=24M） |
| 定时任务 | `deploy/cron-run.sh`、`deploy/crontab.example`、`deploy/systemd/*.service|.timer` |
| 容器化 | 仓库无 `Dockerfile` / `docker-compose.yml`；项目主线为原生 PHP + Nginx/PHP-FPM |
| 迁移/安装 | `bin/install.php`、`bin/migrate-v2.php`；Staging 需使用独立 DB，禁止不清目标地 `--fresh` |
| 部署文档 | `docs/deployment.md`、`docs/OPERATIONS.md` |
| 健康检查/预检 | `bin/doctor.php`、`bin/production-preflight.php`、`bin/cos-diagnose.php` |

结论：应复用现有 Nginx/PHP-FPM/CLI 部署方式；不得为 Staging 引入新容器编排或第二套对象存储体系。

---

## 5. 远程服务器 `152.32.135.156` 只读盘点

访问方式（已验证可用）：

```bash
timeout 8 ssh -o BatchMode=yes -o ConnectTimeout=6 -o StrictHostKeyChecking=accept-new root@152.32.135.156 '<read-only command>'
```

### 5.1 系统与资源

| 项 | 远程实测 |
|---|---|
| hostname | `10-7-88-210` |
| OS | Ubuntu 24.04.4 LTS |
| Kernel | 6.8.0-138-generic |
| CPU / 内存 | 2 CPUs；3.8 GiB RAM（2.1 GiB used / 1.8 GiB available）；1.0 GiB swap 已全部使用 |
| 磁盘 | root 19G total / 16G used / 3.1G free（84%） |
| 时区/时间 | Asia/Hong_Kong；NTP active， clock synced；uptime 约 30d23h |

### 5.2 运行服务、容器与端口

systemd：`nginx` / `php8.4-fpm` / `php-fpm` / `mariadb` / `mysql` **inactive**；`docker` 与 `cron` active。

Docker 容器（只读 `docker ps`）：`1panel-mcp`、`easyavr-zlm`（zlmediakit）、`PHP8-5-12`（1panel-php-fpm:8.5.12，127.0.0.1:9001→9000）、`x-ui`、`1Panel-mysql-5mhl`（mysql:8.0.46，127.0.0.1:3306）、`1Panel-openresty-GeCi`（openresty 1.31，80/443）、`PHP8_1`（php-fpm 8.1.34，127.0.0.1:9000）。

监听：80/443（OpenResty）、22（sshd）、23456（1panel-core）、docker-proxy 54321/8080/1935/10000/8443/554、127.0.0.1:3306/9000/9001、python 127.0.0.1:8000、mcp-1panel 18081、easyavr 18000。

判断：这是**正在运行的 1Panel 主机**，不是空闲服务器；任何新增 vhost/FPM pool/数据库/端口都必须确认不会影响现有业务。

---

## 6. 远程 vhost、应用与证书（只读）

- vhost：`/opt/1panel/www/conf.d/yunxutai.cn.conf` 存在。
  - HTTP 80 `server_name yunxutai.cn www.yunxutai.cn` → 301 HTTPS。
  - HTTPS 443 `ssl http2`，证书 `/www/sites/yunxutai.cn/ssl/fullchain.pem`、私钥 `/www/sites/yunxutai.cn/ssl/yunxutai.cn.key`；TLSv1.2/1.3；HSTS max-age=31536000。
  - root `/www/sites/yunxutai.cn/jidian/public`；`client_max_body_size 52m`；`fastcgi_pass 127.0.0.1:9001`；deny dotfiles/.env；ACME challenge。
- **路径失效**：`/www`、`/www/sites` 不存在；真实目录为 `/opt/1panel/www/sites/yunxutai.cn/jidian`。
- 远程部署代码（只读）：`/opt/1panel/www/sites/yunxutai.cn/jidian` 存在 `.git`、`.env`（0640 ubuntu:ubuntu）、`app/bootstrap.php`、`public/index.php`。
  - `git HEAD = 801d383d7b89b48fe8bb4242b58702f1299095b2`，分支 `main`。
  - `APP_VERSION = v2.9.0`，**不是 v3.2.0 验收基线**。
  - `.env` 键名扫描（不输出值）：有 `APP_ENV`、`APP_DEBUG`、`DB_DATABASE`、`APP_VERSION`；**无 COS_* 键**。
  - `git status`：untracked `public/.user.ini`、`storage/runtime/`、`storage/tmp/`。
- 备份：`/opt/1panel/www/sites/yunxutai.cn/` 下有 DB SQL `yunxutai-db-pre-v2.6.0-20261210-182803.sql`、`yunxutai-db-pre-v2.7.0-20261211-024112.sql`、`yunxutai-db-pre-v2.8.0-20261212-163936.sql`，应用 tar `jidian-pre-v2.8.0-20261212-163936.tar.gz`；另有 `/tmp/yxt-v270/jidian-v2.7.0`。
- 证书：`/root/.acme.sh/yunxutai.cn_ecc` 有 fullchain/key；未发现 staging 专用证书。其他证书目录：`ltgy.help`、`xb168.com_ecc`、`sxbarcode.com_ecc`。`/opt/1panel/www/staging` 目录存在但证书未确认。
- DNS（本地 getent）：`yunxutai.cn`、`www.yunxutai.cn`、`staging.yunxutai.cn` 均解析到 `152.32.135.156`。
- HTTP 探测：`yunxutai.cn` 跳转 HTTPS 后返回 405；`staging.yunxutai.cn` HTTP 200，HTTPS 失败（`tlsv1 unrecognized name`）。

结论：当前 vhost 与部署目录不一致，且线上代码版本过旧；不能把现有 yunxutai.cn 站点当成可用 Staging，也不能覆盖它。

---

## 7. 远程数据库、COS 与告警检查（只读）

- `docker exec 1Panel-mysql-5mhl mysql -uroot` 无密码登录失败：`ERROR 1045 access denied (using password: NO)`。`MYSQL_ROOT_PASSWORD` 键存在但**未读取值**。数据库名、账号权限、字符集、是否已有 Staging 库均为 **NOT_VERIFIED**。
- 未发现 `COS_*` / 腾讯云 SecretId/SecretKey 配置；无独立测试 Bucket、Region、Endpoint、测试前缀的书面确认；无最小权限 CAM 策略证据。
- 未发现真实告警接收端配置（webhook/邮箱）在本批中可验证；日志/告警端点为 NOT_VERIFIED。
- 因此 **G1（真实 COS 环境与权限门禁）= BLOCKED**，不得执行任何 COS 写/删操作。

---

## 8. 部署风险矩阵与建议方案（未执行）

| 风险 | 等级 | 证据 | 处置建议 |
|---|---|---|---|
| 远程主机承载其他业务（1Panel/easyavr/x-ui等） | **高** | 容器与端口清单 | 确认可共存；否则提供独立服务器 |
| vhost 与真实目录不一致 | **高** | 指向不存在的 `/www/sites/...` | 修正为独立 vhost，不覆盖现有配置 |
| 线上代码是 v2.9.0/main，不是验收基线 | **高** | HEAD 801d383，APP_VERSION v2.9.0 | 必须以指定 SHA `fdea499`/`802b3a2` 部署独立目录 |
| DB 凭据/库隔离未知 | **高** | MySQL ERROR 1045 | 提供独立 Staging DB/账号与权限范围 |
| 无独立 HTTPS/证书 | **高** | staging HTTPS `unrecognized name`，无 staging cert | 提供测试域名与证书方案 |
| COS 资源未确认 | **高** | 无 COS_* env | 提供独立 Bucket/前缀/最小权限 Secret 后再做 G1 |
| 远程资源紧张 | 中 | 2 CPU / 3.8G RAM / swap 用尽 / root 84% | 压测规模需下调或换更高配置机器 |
| 无真实告警接收端 | 中 | 未发现 | 提供受控 webhook/邮箱测试接收端 |

建议方案（待负责人确认）：使用独立目录（如 `/srv/yunxutai-staging/`，最终以负责人确认为准）+ 独立 vhost + 独立 FPM pool + 独立 DB/账号 + 0600 env + 独立日志/备份目录；从 `fdea499`/`802b3a2` 指定 SHA 部署；保留现有 yunxutai.cn/default 站点不动；回滚只撤销本任务新增文件与配置。

---

## 9. 阶段判定与等待负责人确认事项

```text
staging_readiness = BLOCKED
allow_continue_deployment = NO
g1_cos_environment = BLOCKED
```

请负责人确认以下事项后，才进入第二批（Staging 部署）：

1. 目标服务器 `152.32.135.156` 当前承载的 1Panel/easyavr/x-ui/MySQL/PHP-FPM 等服务是否为生产或其他业务？是否允许共存？可使用的独立目录、端口、FPM pool 是什么？
2. 是否同意不触碰现有 `/opt/1panel/www/sites/yunxutai.cn/jidian`（v2.9.0）与现有 vhost，另建独立 Staging 应用目录与 vhost？
3. 提供 Staging 独立域名解析与 TLS 证书方案（当前 `staging.yunxutai.cn` HTTPS 不可用）。
4. 提供独立 Staging DB 名称、账号、权限范围，并书面确认与生产隔离。
5. 提供腾讯云 COS 独立测试 Bucket、Region、Endpoint、测试前缀、最小权限 Secret 的受控注入方式。
6. 提供真实告警接收端（webhook/邮箱）测试配置。
7. 确认是否允许新增独立 Nginx vhost / FPM pool（不得覆盖现有 default 与 yunxutai.cn 站点）。

收到确认前不执行任何部署、数据库写入、COS 写入或服务器配置变更。

---

## 10. 本批副作用

无服务器配置修改、无数据库操作、无 COS 操作、无代码变更；仅新增/更正本文档 `docs/releases/v3.2.0/staging/77_STAGING_SERVER_ENVIRONMENT_AUDIT.md`。
