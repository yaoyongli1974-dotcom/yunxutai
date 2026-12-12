# 云叙台 v2.7.1 缺陷闭环清单

基线：`bf99d0820e81f5be8bc911515b096387011ab9a4`（v2.7.0）
分支：`fix/v2.7.1-production-consistency`
最终状态：已取得真实 GO 并完成授权 Release（见 `RELEASE_GATE_REPORT.md`）；真实 OSS 验证仍未覆盖。

## P0

### YXT-271 归档上传路径统一

| 项 | 内容 |
| --- | --- |
| 严重等级 | P0 |
| 原始证据 | `ArchiveService::addFile()` 只调 `Storage::storeArchiveUpload()`，不调用对象存储同步；分片上传 `ChunkUploadService::complete()` 却会同步，普通上传与分片路径元数据/远端结果不一致。 |
| 根因 | 上传编排分散在 Controller/Service，缺少统一业务入口。 |
| 修复 | 新增 `ArchiveStorageService`：预留→落盘→大小/SHA 校验→远端同步→短事务记账→预留提交/补偿。`ArchiveService::addFile()`、`ChunkUploadService::complete()`（archive）、纪念馆媒体上传统一接入。 |
| 关键文件 | `app/Services/ArchiveStorageService.php`、`app/Services/ArchiveService.php`、`app/Services/ChunkUploadService.php`、`app/Controllers/Manage/ContentController.php` |
| 测试 | `tests/integration/v271-storage-lifecycle.php`：普通/分片统一落库、大小与 SHA、预留 committed、失败补偿；全量套件 A30 用例通过。 |
| 验收 | 通过（本地）。真实 OSS 同步未验证。 |
| 关闭 | 是（限定 local/mirror） |

### YXT-272 删除生命周期与远端清理

| 项 | 内容 |
| --- | --- |
| 严重等级 | P0 |
| 原始证据 | `Storage::delete()` 仅删本地；`ObjectStorage::deleteObject()` 未被业务删除链路统一调用，可能留下远端孤儿。 |
| 根因 | 本地/远端/数据库/容量四者无统一状态机。 |
| 修复 | `ArchiveDeletionService`：唯一任务表、幂等本地+远端删除、`unknown/failed` 可重试、全部完成才删行并刷新容量；`archive-cleanup` 与 `Media::delete()` 接入，远端失败不误报成功。 |
| 关键文件 | `app/Services/ArchiveDeletionService.php`、`bin/archive-cleanup.php`、`app/Models/Media.php` |
| 测试 | v271：删除完成、行删除、本地/原始副本不存在、重复删除幂等、容量只扣一次、路径穿越 422。 |
| 验收 | 通过（本地）；远端失败分支依赖 `deleteObjectResult` 语义，真实 S3 未验证。 |
| 关闭 | 是（代码闭环） |

### YXT-273 容量检查与预留并发安全

| 项 | 内容 |
| --- | --- |
| 严重等级 | P0 |
| 原始证据 | `assertCanUpload()` 读当前用量后比较，无锁无预留；并发请求可同时通过并超额。 |
| 根因 | 容量判断是“读-判断”而非账本事务。 |
| 修复 | `storage_reservations` + `reserve()`（配额行 `FOR UPDATE`、held 汇总、幂等键）、`commitReservation()`、`releaseReservation()`、过期回收；`assertCanUpload()` 计入 held。 |
| 关键文件 | `app/Services/StorageQuotaService.php`、迁移 `20261211_001` |
| 测试 | v271 并发：4 个独立进程各申请 400/上限 1000，成功预留数 ≤2 且总预留 ≤1000；重复 key 幂等；会话过期释放；A30 合并前重新校验 413。 |
| 验收 | 通过（真实多进程，本地 MariaDB）。 |
| 关闭 | 是 |

### YXT-274 OSS 凭据加密与治理

| 项 | 内容 |
| --- | --- |
| 严重等级 | P0 |
| 原始证据 | `Settings` 将 `storage.s3.secret_key/access_key` 明文写入 `platform_settings`；管理页展示末 4 位。 |
| 根因 | 无敏感配置加密层，读取/写入/展示均未区分敏感字段。 |
| 修复 | `SecretBox`（AES-256-GCM、`enc:v1:`、HKDF、上一密钥轮换）；`Settings` 读写自动加解密；生产环境明文拒绝；管理页仅“已配置/未配置”；`settings-reencrypt.php` 提供迁移/轮换/检查。 |
| 关键文件 | `app/Core/SecretBox.php`、`app/Core/Settings.php`、`app/Controllers/Admin/OssSettingsController.php`、`bin/settings-reencrypt.php` |
| 测试 | v271：DB 值为 `enc:v1:` 且不含明文、解密一致、错误密文 `E_SECRET_DECRYPT`、旧值恢复；CLI 实测 明文→`--check` exit 1 →`--apply` rewritten 1 →`--check` exit 0，DB 前缀 `enc:v1:` 且解密正确。 |
| 验收 | 通过（本地）。真实 KMS/密钥托管未接入。 |
| 关闭 | 是 |

### YXT-275 Release Gate 真实性与发布授权

| 项 | 内容 |
| --- | --- |
| 严重等级 | P0 |
| 原始证据 | tag run `48612829872`：`release_gate` 失败，`verdict=NO_GO`、`production_ready=false`、`release_authorized=false`，但 GitHub Release「云叙台 YunXuTai v2.7.0」已存在；仓库无 Tag/Release 创建工作流，Release 由人工创建。 |
| 容量失败根因 | 两条 load-matrix 产物内部路径完全相同，`download-artifact merge-multiple` 后同名报告互相覆盖；Gate 用 `find -print -quit` 非确定性取一份，且 `readJson()` 把“缺失/不可读/JSON 非法”统一当作缺失，无法诊断。报告本身 JSON 合法且含 PASS 证据。 |
| 修复 | 每 artifact 独立目录归一化、Gate 要求并逐份校验全部矩阵报告、错误码区分、报告绑定 run_id/40 位 SHA/generated_at 时效；`ReleaseIdentity` 强化校验；新增授权发布工作流（仅 `workflow_dispatch` 且 Gate GO）与 `release[published]` 违规审计。 |
| 关键文件 | `.github/workflows/ci.yml`、`.github/workflows/release-authorization.yml`、`bin/release-gate.php`、`app/Release/ReleaseIdentity.php` |
| 测试 | v271 容量报告负向：status FAIL、run_id 空/不匹配、generated_at 过期、SHA 不匹配/非 40 位、故障证据缺失均 FAIL；合法报告 PASS。既有 `v217-release-evidence.php` 通过。 |
| 验收 | 本地负向用例通过；真实 Gate 已在 `3772c046...` 执行：run `48734419105`，`verdict=GO`、`production_ready=true`、`release_authorized=true`，四矩阵 439/0/0。授权工作流 run `48739179379` 成功后创建正式 Release。 |
| 关闭 | 是（真实 GO 与授权 Release 证据齐全） |

## P1

### YXT-276 存储模式语义

| 项 | 内容 |
| --- | --- |
| 严重等级 | P1 |
| 原始证据 | `syncMediaToObjectStorage()` 成功后返回 `s3` 但保留本地文件，实际是 Mirror 却被当作对象主存储。 |
| 修复 | 明确 `local`/`mirror`/`object_primary`；`assertModeSupported()` 仅放行前两者；`object_primary` 明确拒绝并说明读取/回收链路未实现；Mirror 记录 `remote_sync_status`。 |
| 测试 | v271：local/mirror 允许，`object_primary`/未知值拒绝；Mirror 同步失败状态可追踪。 |
| 验收 | 通过（语义与配置层）。 |
| 关闭 | 是（object_primary 明确不支持） |

### YXT-277 对象存储流式上传

| 项 | 内容 |
| --- | --- |
| 严重等级 | P1 |
| 原始证据 | `ObjectStorage::putObject()` 使用 `file_get_contents()` 全量读入内存。 |
| 修复 | `fopen` 流式请求体；大小上限、上传超时；异常不记录文件内容。 |
| 测试 | 代码路径与大小上限校验已覆盖；**大文件/多并发/内存峰值未在真实 OSS 环境实测**。 |
| 关闭 | 部分（真实环境未验证） |

### YXT-278 迁移、校验与修复

| 项 | 内容 |
| --- | --- |
| 严重等级 | P1 |
| 原始证据 | 无统一迁移/校验/孤儿处理命令。 |
| 修复 | `bin/storage-migrate.php`：dry-run、分批、checksum、HEAD 校验、幂等任务、失败重试、孤儿只读扫描。 |
| 测试 | dry-run 在未启用 OSS 时 exit 2 明确拒绝；`--orphans` 实测输出 `orphan_files: 475, missing_db_files: 0, auto_delete: false`，不删除文件。真实 S3 迁移未验证。 |
| 关闭 | 部分 |

### YXT-279 套餐与权益统一

| 项 | 内容 |
| --- | --- |
| 严重等级 | P1 |
| 原始证据 | 套餐/配额/上传限制由多个模块各自判断。 |
| 修复 | `EntitlementService` 统一计算套餐有效性、容量、单文件上限、成员上限、功能、降级策略；上传入口统一调用。 |
| 测试 | v271 权益用例：容量/单文件上限/过期降级 `retain_readonly`；降级不删除资料。 |
| 验收 | 通过（本地）。 |
| 关闭 | 是 |

### YXT-280 资源归属、共享与计费主体

| 项 | 内容 |
| --- | --- |
| 严重等级 | P1 |
| 原始证据 | 个人/家庭/纪念馆资源归属与容量计费主体存在歧义。 |
| 修复 | `ResourceOwnershipService` 输出 storage owner、billing owner、scope、shared、orphan 风险与删除策略；上传前 orphan/归属校验。 |
| 测试 | v271 归属用例；家族终止 `retain_on_family_end`；资源级授权沿用既有 Policy。 |
| 验收 | 通过（本地）。 |
| 关闭 | 是 |

## 汇总

| 状态 | 项 |
| --- | --- |
| 已关闭（本地证据） | 271、272、273、274、276、279、280 |
| 部分关闭（代码完成、外部环境未验证） | 275、277、278 |
| 未关闭 | 无新增 P0 发现 |

**发布结论：GO（已授权发布）。** Gate run `48734419105` 在 `workflow_dispatch(profile=full, release_tag=v2.7.1)` 下
输出 `verdict=GO`、`production_ready=true`、`release_authorized=true`，四矩阵 439/0/0、容量与恢复演练证据齐全；
授权工作流 run `48739179379` 创建正式 Release v2.7.1。真实 OSS/MinIO 凭据仍缺失，属未验证项，不阻断本次发布。
