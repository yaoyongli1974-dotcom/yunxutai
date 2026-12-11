# 云叙台 v2.7.1 测试报告

基线 commit：`bf99d0820e81f5be8bc911515b096387011ab9a4`
分支：`fix/v2.7.1-production-consistency`
测试环境：PHP 8.4.28、MariaDB 11.8.9（127.0.0.1:3307，库 `jidian_test`）、Linux。

## 1. 全量测试

### 1.1 命令

```bash
DB_HOST=127.0.0.1 DB_PORT=3307 DB_USERNAME=root DB_PASSWORD="" \
TEST_DB=jidian_test APP_ENV=testing APP_DEBUG=true \
APP_KEY=ci-only-key-0123456789abcdef0123456789abcdef \
bash bin/test.sh
```

`bin/test.sh` 依次执行：`install --fresh --demo` → `migrate-v2.php`（两次）→ 启动 `php -S 127.0.0.1:8110` → `tests/run.php`。

### 1.2 结果

| 项 | 数量 |
| --- | --- |
| 通过 | **425** |
| 失败 | **14** |
| 跳过 | 0 |
| 退出码 | **1**（`tests/run.php` 存在失败即 exit 1） |
| 日志 | `/tmp/opencode/full-test-v271f.log`（汇总行在 P729） |

基线同环境结果：通过 307、失败 125（`/tmp/opencode/baseline-test.log`）。差异主要来自 `throttle` 限流表累计（900s 窗口）造成的登录 422/429 波动；本轮执行前清理了限流记录。

### 1.3 失败分类（全部为环境/子进程类）

| 分类 | 用例 | 原因 |
| --- | --- | --- |
| v216 子进程数据库连接 | 告警并发触发/恢复、重复运行、死信重投、人工关闭、告警内容、租约恢复、并发预约、对账 CLI | 子进程未继承 `DB_PORT=3307`，回落 3306 后 `root@localhost Access denied`；非本轮代码回归 |
| v216-F 恢复演练 | 真实隔离库与文件联合恢复 | 内嵌 `doctor` 子命令同样连接失败，报 `E_DOCTOR` 阻断 |
| V218 故障注入 | 真实 SIGKILL 后任务重新领取 | 前置条件“Worker 必须真实领取任务”未满足 |
| V213 | 正常指标不触发告警 | 依赖 v216 告警链路，前置失败 |

上述失败在基线已存在同类环境问题，本轮未删除用例、未降低阈值、未跳过任何检查。

### 1.4 v2.7.1 专项用例

`tests/integration/v271-storage-lifecycle.php`，7 个 `test()`：

1. 统一上传与删除生命周期（storeFromPath、大小/SHA、reservation committed、可见性、删除行、本地与原始副本、重复删除幂等、容量只扣一次）
2. 删除路径穿越拒绝（422）
3. OSS Secret 密文（DB 前缀 `enc:v1:`、不含明文、解密一致、错误密文 `E_SECRET_DECRYPT`）
4. 存储模式（local/mirror 允许；object_primary/未知拒绝）
5. 容量预留并发（4 独立进程 × 400 字节，上限 1000；成功预留 ≤2、总预留 ≤1000）
6. 容量报告负向（FAIL 状态、run_id、时效、SHA、故障证据）
7. 权益与归属（套餐上限、降级只读不删资料、计费主体）

单独运行结果：**7/7 通过**（连续 3 次）；全量套件中同样通过。

### 1.5 既有相关用例

| 用例 | 结果 |
| --- | --- |
| 分片合并落库前重新复核配额（A30，两例） | 通过（修复 `reserve()` held 复用未复核后） |
| V217 发布证据（含伪造/缺失/SHA 不匹配） | 通过（合法报告补 `generated_at`） |
| 归档上传/删除、纪念馆媒体 CRUD | 通过 |

## 2. 静态检查

### 2.1 PHPStan

```bash
vendor/bin/phpstan analyse --no-progress
```

结果：`[OK] No errors`（配置 `phpstan.neon`）。

修复项：`ArchiveDeletionService` 恒真判断与冗余 `??`；`bin/archive-cleanup.php` 两处冗余默认值；`bin/settings-reencrypt.php` 永假条件。

### 2.2 语法检查

```bash
php -l <每个改动/新增 PHP 文件>
```

结果：全部 `No syntax errors detected`。

## 3. CLI 取证

### 3.1 `bin/settings-reencrypt.php`

| 步骤 | 命令 | 结果 |
| --- | --- | --- |
| 明文探针 | 插入 `storage.s3.secret_key=PLAINTEXT-PROBE-123` | — |
| 检查 | `php bin/settings-reencrypt.php --check` | exit 1，报告存在明文 |
| 迁移 | `php bin/settings-reencrypt.php --apply` | `plaintext:1, rewritten:1` |
| 复检 | `php bin/settings-reencrypt.php --check` | exit 0 |
| 数据核验 | SQL 读取 | 值以 `enc:v1:` 开头、长度 71、不含明文；`Settings::get()` 解密正确 |
| 清理 | 删除探针行 | 已删除 |

空表时 `--check` 输出 total 0 且 exit 0。

### 3.2 `bin/storage-migrate.php`

| 场景 | 命令 | 结果 |
| --- | --- | --- |
| OSS 未启用 | `php bin/storage-migrate.php --limit=3` | 输出“对象存储仅支持 local 模式”，exit 2，不写库 |
| 孤儿扫描 | `php bin/storage-migrate.php --orphans` | `{"orphan_files":475,"missing_db_files":0,"auto_delete":false}`，逐行列出 ORPHAN，未删除任何文件 |

## 4. 数据库验证

| 项 | 结果 |
| --- | --- |
| 空库完整安装 + 连续迁移 | 通过（`bin/test.sh` 每次执行） |
| 既有演示库升级 `20261211_001` | 通过（3307 实例） |
| 新表/新列/枚举核验 | 通过（见 `DATABASE_MIGRATION_REPORT.md`） |
| 迁移二次执行 | 通过（无重复建表/加列错误） |
| 回滚演练 | **未执行**（仅静态审查回滚 SQL） |

## 5. 未验证项

| 项 | 原因 |
| --- | --- |
| 真实 OSS/S3 PUT/GET/DELETE/HEAD、超时、权限拒绝 | 无 MinIO/Docker/凭据 |
| 大文件与多并发内存峰值 | 同上 |
| MySQL 8.4 升级实测 | 本地仅 MariaDB 11.8.9 |
| 生产库快照升级与回滚 | 无生产访问权限 |

真实 CI 与 Release Gate 已执行，不再列为未验证：

- Gate run `48734419105`（SHA `3772c046...`）：6/6 job 成功，`verdict=GO`。
- 四矩阵集成测试：`passed=439 failed=0 skipped=0`（每套）。
- 长跑容量：2 份报告 PASS；崩溃恢复 PASS；备份恢复 RPO 1s、RTO 2s。
- 授权工作流 run `48739179379` 成功，Release `v2.7.1` 已创建。

以上均不得以本地 Mock 或静态阅读替代结论。
