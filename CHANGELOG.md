# 变更日志（CHANGELOG）

本项目遵循里程碑版本号。状态口径：Implemented ≠ Verified ≠ Released。
完整历史发布与证据见 GitHub Releases 与 `docs/development/<version>/`。

---

## v3.2.6 — 支付业务一致性、订单履约安全与回调完整性（候选）

状态：Implemented + Verified（本地隔离测试环境完整集成测试通过 620、失败 0；phpstan 0 错误；secret scan 未发现疑似凭据）。
本版本为**候选版本**：尚未创建正式 Tag/Release，未合并、未发布、未部署生产；真实微信商户联调与生产商业化收款授权仍未完成。

### Added
- 数据库迁移 `20261227_001_v326_payment_fulfillment.php`：为 `payment_transactions` 增加履约状态（`not_required/pending/processing/fulfilled/failed/recovery_required`）、错误码/错误原因、尝试次数、完成时间与查询索引；历史已支付但无履约证据的旧交易回填为 `recovery_required` + `LEGACY_UNVERIFIED`，不自动重放。
- 支付履约异常分类 `PaymentIntegrityException` 与履约运行失败包装 `PaymentFulfillmentFailure`。
- 后台「支付交易履约」查询页与受控重试入口（仅平台管理员，CSRF 校验，保留审计）；普通用户无权访问。
- v3.2.6 支付交易一致性、AI 订单履约、存储套餐幂等、微信回调安全及后台恢复测试（覆盖 PAY/AI/QUOTA/WX 矩阵与并发子进程）。

### Changed
- `PaymentGatewayService::markPaid()` 重构为「锁定交易 → 校验渠道/金额/币种/渠道交易号 → 锁定并核验业务订单 → 事务内履约 → 更新交易已支付与履约状态 → 审计」；支付成功与业务履约分离为独立状态。
- `markPaid()` 支持回调侧传入期望渠道/金额/币种，在事务锁内与数据库权威记录比对；已支付重复回调严格幂等，冲突渠道交易号拒绝。
- 新增 `PaymentGatewayService::retryFulfillment()`：仅对已支付但未履约交易执行幂等受控重试，绝不修改原始金额、币种、用户、渠道或支付状态。
- `StorageQuotaService` 统一有效额度计算（`getQuota()` / `reserve()` 对免费、付费、过期回退使用一致口径）。
- `BillingController`：AI 订单下单金额严格使用订单快照 `price_cents`（移除 `max(100, ...)`）；演示确认与微信回调改用锁内权威校验；履约待恢复时给出明确提示而非误报开通成功。
- `WechatPayService`：新增 `platform_serial` 必填配置校验；`createNativeOrder()` / `assertConfigured()` 统一校验 API 基地址；回调解密要求算法为 `AEAD_AES_256_GCM` 且 nonce/配置完整。
- `PaymentSettingsController` 同步 API 地址规则与 `platform_serial` 必填校验。

### Fixed
- 修复业务订单不存在、用户不一致、金额/币种不一致、订单取消/状态非法、AI 服务缺失或停用、`input_json` 损坏时交易仍被标记 PAID 却未履约的静默一致性问题。
- 修复履约运行失败时可能部分更新或无法追踪的问题：事务回滚后交易保留付款事实并标记 `recovery_required` + `FULFILLMENT_FAILED`，等待管理员受控重试。
- 修复同一支付回调并发/重复到达时重复创建 AI Job、重复顺延存储套餐有效期的问题（数据库行锁 + 条件更新 + 唯一/幂等约束 + 并发测试）。
- 修复微信回调金额仅比较 `total`、未严格校验币种/商户号/渠道交易号/非成功交易状态的问题。
- 修复付费套餐到期后 `getQuota()` 与 `reserve()` 额度口径可能不一致的问题。
- 修复 AI 订单支付金额被最低 100 分抬高、与订单快照不一致的风险。

### Security
- 微信支付 API 基地址生产环境只允许官方 `https://api.mch.weixin.qq.com`（443、无额外路径）；拒绝非 HTTPS、URL 用户信息段、查询串/片段、第三方主机与非 443 端口；非生产 HTTP 仅允许本地回环 Mock。
- 回调验签严格要求平台证书序列号匹配且 `platform_serial` 配置存在；拒绝非 `AEAD_AES_256_GCM` 算法、非法 nonce 与解密失败报文。
- 非法回调不修改交易状态、不触发履约；数据库失败返回可重试错误，不返回虚假成功；敏感密钥仍加密存储且不页面回显、不写入日志。
- 后台恢复入口仅管理员可用，强制 CSRF 校验并写审计；不提供自动资金退款/自动补偿。

### Known Limitations
- 微信支付仅完成协议适配与本地离线/模拟测试，**尚未与真实微信支付商户、真实证书轮换及真实回调网络环境联调**，不构成生产收款能力或商业化收款授权。
- 支付币种当前仅支持人民币 `CNY`；其他币种显式拒绝。
- 未实现自动退款与自动资金补偿；履约异常仅支持管理员核验后受控重试，历史旧交易需人工核对。
- 生产商业化默认关闭；本轮未启用生产支付开关、未修改生产价格/权益、未操作生产数据库。
- 腾讯云 COS Phase 2.2 真实环境验收仍为独立未完成任务，本轮 Fake COS 测试不等于真实 COS 验收。
- GitHub Release 不等于生产部署；CI/本地测试通过不等于真实商户联调通过。

---

## v3.1.0 — 人物主数据统一与运维加固

状态：Implemented + Verified（本地集成测试通过 563、失败 0；phpstan 0 错误；已打 tag `v3.1.0`）。
正式 Release 由受控 `release-authorization` 门禁在生产预检+审批后创建。

### 人物主数据统一（U1）
- 新增 `persons` 人物主表；`family_persons.person_id`、`memorials.person_id` 外键关联。
- `deceased` 冻结为只读镜像；新增兼容视图 `person_directory`，全部 `JOIN deceased` 查询改走该视图。
- 新增回填工具 `bin/migrate-persons.php`（幂等、可 dry-run、可 resume）；同名/近似人物落入
  `person_merge_candidates` 供人工复核，绝不自动合并。
- 人物写操作（纪念馆生平、纪念日农历）统一写入 `persons`。

### 全文检索（U2）
- `FamilySearchService` 五域检索接入 FULLTEXT（`MATCH ... AGAINST` BOOLEAN MODE）+ LIKE 双路兜底。
- 新增开关 `SEARCH_FULLTEXT_ENABLED`（默认 true）。
- 限制：本仓库 MariaDB 不支持 `WITH PARSER ngram`（仅 MySQL 提供），中文超短词仍依赖 LIKE。

### 定时任务与生产配置（U3）
- 新增 `deploy/systemd/*.service` + `*.timer`、`deploy/crontab.example`、`deploy/cron-run.sh`。
- 新增 `docs/OPERATIONS.md`（调度表、systemd/cron 部署、健康检查、生产配置清单）。
- `bin/doctor.php` 新增定时任务心跳新鲜度告警；`deploy/php.ini` 上传上限提升（20M/24M）。

### 支付收敛（U4）
- 仅保留演示支付；选择 wechat/alipay 显式返回 `409` 失败，不再静默回退。
- 删除无引用的微信支付 v3 / 支付宝死配置；README/账单页标注"演示支付，不产生真实资金流"。

### 安全修复
- `Policy::familyRole()` 现要求 `users.status='active'`，停用用户不再解析家族角色。
- 后台停用用户后同时清理 `Auth` 与 `Policy` 缓存。

---

## v2.9.0 — 数据融合与全生命周期维护
打通纪念馆 ↔ 家族 ↔ 人物 ↔ 档案双向关联；补齐档案（筛选/分页/批量/版本回滚/归档恢复）、
家族（归档/停用/恢复）、人物（软删除/恢复/转移）、支系（增改删）、时间线事件（编辑/归档恢复）、
展馆（信息/展品编辑、删除）的全生命周期维护；人物页聚合家族事件与纪念馆生平为统一时间线；
新增后台家族/档案/展馆/配额运营管理域，扩展审核队列至祭奠与记忆征集；小程序达成核心编辑对等。

## v2.8.0 — 存储可靠性专项
跨后端迁移持久状态机（SHA-256 回读校验、原始副本独立校验、归属提交影响行数校验、源删除安全门、
断点恢复、安全终止与人工核验）、健康探针完整读写校验与残留治理、draining 停止新写入、
容量口径拆分与只读对账、私有档案下载不经过 CDN、Provider 能力矩阵区分协议仿真与真实云验证，
后台提供最近迁移任务的重试/终止入口。

## v2.7.0 — 空间容量与对象存储
- 新增后台「空间容量设置」：纪念馆个人空间与家族档案库的基础免费容量、付费套餐容量可配置，保存即时生效。
- 新增后台「对象存储（OSS）」：支持 S3 兼容的 AWS S3、腾讯云 COS、Cloudflare R2、MinIO，上传可切换并连接测试
  （阿里云 OSS4 签名未实现，选择即拒绝；以上厂商仅协议级验证，均未取得真实云/生产验证）。
- 新增全站外观模板与首页版式：宣纸墨、青瓷、暮山、夜读四套主题，经典、影像、时间轴三种首页版式。

## v2.6.0 — 站点基础信息
后台「站点基础信息」：网站名称/副标题、Logo 上传/替换/移除、ICP 与公安备案、联系人与客服渠道、
运营主体与版权信息，统一写入 `platform_settings` 并全站生效，Logo 经 `/site/logo` 安全输出。

## v2.5.x — 闭环修复与发布门禁加固
- v2.5.0：30 项闭环修复（档案删除审批与字段保全、纪念馆影音文献画廊与留言隐私、家族时间轴/年记隐私过滤、
  AI Provider 响应体与语音转写链路、候选事实自动落库、家族问答降级、CLI Worker 配置加载、机构暂停状态、
  服务申请支付闭环、代管移交、日历订阅、站内通知、失败工作流重试、可选邮箱邀请、人物合并关联迁移、
  双人共审写路径、单负责人提升、分片上传配额复核、账号设置重渲染）。
- v2.5.1：恢复演练测试夹具修复。v2.5.2：发布门禁版本动态解析。v2.5.3：tag 门禁分支身份与证据绝对路径修复。

## 早期版本
v2.7.1、v2.4.0、v2.3.x、v2.2.0、v2.1.0–v2.1.9、v2.0.0（基于 `784bc2b`）、v2.0.0-rc1、v1.0.0：
见 GitHub Releases 与 `docs/development/` 对应目录。
