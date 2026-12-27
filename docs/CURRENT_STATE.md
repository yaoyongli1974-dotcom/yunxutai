# 云叙台 YunXuTai — 当前状态（CURRENT_STATE）

> 本文件描述**仓库真实代码状态**，是长期维护的"现状快照"，区别于 `PRODUCT_ROADMAP.md`（长期规划）
> 与 `docs/development/**`（逐版本实施与证据报告）。
> 状态口径：`Implemented`（代码已实现）≠ `Verified`（已通过测试/联调）≠ `Released`（已生产发布）。
> 最近更新：v3.2.6（候选，支付业务一致性、订单履约安全与回调完整性专项；未正式发布/未部署生产）。
> 口径提醒：GitHub Release ≠ 生产部署；代码/测试通过 ≠ 真实微信商户联调通过；Fake COS 测试 ≠ 真实 COS 验收通过；支付接口存在 ≠ 商业化收款已获准。

---

## 1. 技术栈与运行形态

| 项 | 现状 |
|---|---|
| 语言 | PHP 8.4+（原生模块化，无框架） |
| 数据库 | MySQL 8.4 / MariaDB 11，PDO |
| 前端 | 服务端渲染（PHP 模板）+ 原生 JavaScript |
| 客户端 | 微信小程序（`/api/v1` JSON 接口） |
| 依赖 | **运行时零 Composer 依赖**；`vendor/` 仅含 phpstan 开发依赖 |
| 入口 | `public/index.php` → `app/routes.php`（Web）/ `app/routes-api.php`（API） |
| 自动加载 | `app/bootstrap.php` 自定义 `spl_autoload_register` |
| 迁移 | `database/migrations/` 增量迁移（`schema_migrations` + checksum），基线 `database/schema.sql` |

## 2. 目录结构

```
app/Core/           # Router / Auth / ApiAuth / Policy / Audit / Storage / RateLimiter / Kv / Settings ...
app/Api/            # API 入口、Input、Presenter、Controllers（/api/v1）
app/Services/       # 52 个业务服务（Family / Genealogy / Archive / AiWorkflow / Timeline / Exhibition / Notification / Storage / Payment ...）
app/Services/Ai/    # AiClientFactory / OpenAiClient / ProcessingClient（OCR/ASR）
app/Controllers/    # Web 控制器（含 admin/ 运营管理域）
app/Views/          # 服务端模板
database/migrations/# 增量迁移
bin/                # CLI：install / migrate-v2 / migrate-persons / ai-workflow-worker / backup / doctor / release-gate ...
deploy/             # nginx.conf、php.ini、systemd/、crontab.example、cron-run.sh
miniprogram/        # 微信小程序（25 页面，684K，无分包）
tests/              # 集成测试（bin/test.sh 统一入口）
docs/               # 本目录
```

## 3. 数据模型：人物主数据统一（v3.1.0）

v3.1.0 起，人物数据收敛到统一主表，消除"纪念馆链 / 家族链"两套人物孤岛：

- **`persons`（主表）**：`full_name / gender / birth_date / death_date / birth_place / death_place / bio /
  农历字段 / verification_status / legacy_deceased_id / deleted_at`。
- **`family_persons.person_id`** → `persons.id`（`ON DELETE SET NULL`）。
- **`memorials.person_id`** → `persons.id`（`ON DELETE RESTRICT`）。
- **`deceased`**：冻结为**只读镜像**（保留 `person_id`），新写入全部走 `persons`。
- **`person_directory`（兼容视图）**：`persons LEFT JOIN deceased LEFT JOIN family_persons`，
  对外暴露统一字段（`person_id / full_name / dates / places / family_id / deceased_id / is_deceased ...`）。
- **`person_merge_candidates`**：同名/近似人物**不自动合并**，落入候选表供人工复核。
- 回填工具：`php bin/migrate-persons.php`（幂等，支持 `--dry-run / --batch / --resume`）。

**兼容做法**：全部 `JOIN deceased` 的业务查询已改为 `JOIN person_directory`；写 `deceased` 的
`Db::update` 已改到 `persons`。v3.2.0 起 `FamilyPersonService` 的全部写路径（create/update/delete/restore/transfer）
在事务内同步 `persons` 并通过 `person_id` 关联；删除仅在无其他活跃家族引用时软删 `persons`；合并保存快照并支持冲突检测撤销；
完整性检查见 `bin/check-person-integrity.php`。新功能继续使用 `persons` / `person_directory`，不再写 `deceased`。

## 4. 检索

- 统一检索 `app/Services/FamilySearchService.php`，覆盖 `persons / archives / events / oral / heirlooms` 五个域，
  全程套用现有隐私与 `Policy` 过滤。
- `persons / archives / events` 已建 FULLTEXT 索引，检索以 `MATCH ... AGAINST(... IN BOOLEAN MODE)` +
  `LIKE` 双路兜底；开关 `SEARCH_FULLTEXT_ENABLED`（默认 true）。
- **限制**：本仓库使用的 MariaDB **不支持 `WITH PARSER ngram`**（该解析器仅 MySQL 提供），
  因此中文按默认 InnoDB 分词 + 通配前缀匹配，超短词（<2 字）仍依赖 LIKE。生产若用 MySQL 8，
  可评估切换 ngram 以提升中文召回。

## 5. 支付与商业化（v3.2.6 候选更新）

- **默认仍为演示支付**（`PAYMENT_DRIVER=demo`）：仅用于流程验证，不产生真实资金流；生产默认 fail-closed，未启用生产商业化收款。
- 支付宝未接入（选择返回 `409`）；自定义 API 基地址在生产环境受限，仅允许官方 HTTPS 主机。
- v3.2.4 已实现微信支付 v3 Native 协议适配：商户 RSA-SHA256 请求签名、Native 下单载荷、回调平台证书验签、AES-256-GCM 解密、后台支付接口设置（密钥加密存储且不页面回显）。
- v3.2.6 候选补齐支付履约一致性：`payment_transactions` 增加独立履约状态与错误/尝试/完成时间；`markPaid()` 在事务锁内校验交易、业务订单、用户、金额、币种、商户号/渠道交易号与业务订单状态，再执行 AI Job / 存储套餐 / 服务申请履约；重复/并发回调幂等；履约运行失败回滚后保留付款事实并进入 `recovery_required`，后台提供仅管理员的查询与受控重试（CSRF + 审计）；历史已支付旧交易迁移标记 `LEGACY_UNVERIFIED` 待人工核验，不自动重放。
- **真实状态限制**：微信支付尚未与真实商户完成联调，未验证真实商户号/证书轮换/真实回调网络；支付仅支持 CNY；未实现真实退款/自动资金补偿；支付接口存在不等于商业化收款已获准。生产启用真实收款仍需独立验收与负责人授权。

## 6. 权限模型

- 纪念馆维度：访客 / 只读 / 协作者 / 馆主 / 平台管理员（`Policy`）。
- 家族维度：`owner / admin / genealogy_editor / archive_editor / member / guest`，能力覆盖
  family / person / relationship / archive / file / ai / timeline / exhibition / data-export。
- 默认拒绝、资源级校验、平台管理员无隐式家族权限、未授权资源统一 404。
- v3.1.0 修复：`Policy::familyRole()` 现要求 `users.status='active'`，**被停用用户不再解析到家族角色**；
  后台停用用户后同时清理 `Auth` 与 `Policy` 缓存。

## 7. 运维与定时任务（v3.1.0 新增）

- `deploy/systemd/*.service` + `*.timer` 与 `deploy/crontab.example` 覆盖：AI Worker、告警派发、
  监控快照、纪念日提醒、备份、订单对账、存储对账、维护任务。
- `deploy/cron-run.sh`：任务包装器，统一写 `storage/logs/cron-<job>.log` 与 `.last` 心跳，失败时触发告警。
- `php bin/doctor.php` 新增"定时任务心跳新鲜度"告警，任务长期未运行会被提示。
- 详见 `docs/OPERATIONS.md`。

## 8. 产品能力成熟度（按域评估）

> M0 概念 / M1 原型 / M2 基础实现 / M3 核心业务闭环 / M4 稳定运营迭代。
> 按 `PRODUCT_ROADMAP.md` 十域评估；页面/接口数量不代表成熟度。

| 能力域 | 成熟度 | 说明 |
|---|---|---|
| 个人数字记忆 | M2 | 人物主数据统一后已具备基础；独立"个人空间"聚合入口仍薄弱 |
| 数字纪念馆 | M3 | 创建/管理/协作/分享/归属家族/生命周期维护基本闭环 |
| 家族与谱系 | M3 | 成员/关系/支系/合并/族谱维护完整；大规模谱系图性能待验证 |
| 数字档案 | M3 | 上传/标签/版本/分页/批量/归档恢复/导入导出完整；真实云对象存储未验证 |
| AI 记忆工坊 | M3 | OCR/ASR/候选审核/传记草稿闭环；真实 Provider 稳定性与成本未生产验证 |
| 历史与时间轴 | M3 | 人物/家族事件、统一时间线、纪念日；跨人物聚合有限 |
| 数字展馆 | M2/M3 | 策展/展品/发布下线完整；策展体验与模板偏基础 |
| 社区与协作 | M2 | 邀请/评论/通知/征集具备；互动深度与治理待加强 |
| 会员与商业化 | M2 | 套餐/权益/配额/订单/演示支付闭环；微信支付 v3 协议适配与履约一致性已实现并本地测试，**真实商户联调与生产收款授权未完成** |
| 机构与平台运营 | M2 | 机构能力预留、后台运营域齐全；**非完整多租户** |

## 9. 已知限制与未验证项

1. **真实在线支付未完成商户联调**：微信支付 v3 协议适配与模拟回调测试已完成，但真实商户资金交易、证书轮换与真实回调网络未验证，生产商业化收款未获授权且默认关闭；当前仅支持 CNY，未实现自动退款/补偿。
2. **对象存储**：仅本地 S3 协议仿真，AWS/COS/R2/MinIO **均未取得真实云/生产验证**；
   阿里云 OSS4 签名未实现（选择即拒绝）；生产未启用跨后端迁移。
3. **全文检索中文分词**：MariaDB 无 ngram，超短词中文召回受限（见 §4）。
4. **测试结构**：以 DB 级集成/E2E 为主，`tests/run.php` 为单体（243KB+），缺单元测试隔离。
5. **机构能力**：作为平台管理员管理的预留能力，不构成完整多租户隔离。
6. **部署与发布**：release-gate 历史上多为 `CONDITIONAL_GO`，尚未完成一次真正生产放行与回归。
7. **历史遗留**：早期存在孤儿文件残留（如 v2.1.4 记录的 411 个），由 `storage-reconcile` 治理；
   `storage/uploads`、`storage/logs`、`storage/backups` 为运行时数据，未纳入版本库。

## 10. 测试与环境

- 全量集成测试：`bash bin/test.sh`（自动建测试库、执行迁移）。端口冲突时用
  `TEST_PORT=8130 FAKE_S3_PORT=8131 bash bin/test.sh`。
- 静态分析：`vendor/bin/phpstan analyse`（level 5，基线 `phpstan-baseline.neon`）。
- 迁移状态：`php bin/migrate-v2.php --status`；环境健康：`php bin/doctor.php`。
- v3.2.6 候选验证口径（本地隔离测试环境）：完整集成测试通过 620、失败 0；phpstan 0 错误；secret scan 未发现疑似凭据；`git diff --check` 干净。上述为本地/CI 代码验证，不代表真实微信商户联调通过，也不代表已发布或已部署生产。
