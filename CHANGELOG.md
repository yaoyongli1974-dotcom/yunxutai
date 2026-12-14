# 变更日志（CHANGELOG）

本项目遵循里程碑版本号。状态口径：Implemented ≠ Verified ≠ Released。
完整历史发布与证据见 GitHub Releases 与 `docs/development/<version>/`。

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
