# 阶段 5：文件资产全生命周期治理（专项 E）

## 状态：代码与本地自动化验证已完成；生产验证仍待发布窗口

### 已实现
- 新增迁移 `20261130_004_file_asset_lifecycle.php`：
  - `file_assets`：`asset_id` 唯一、状态机、SHA-256、大小/MIME、隔离位置、version、`relative_path` 唯一。
  - `file_asset_approvals`：令牌只存 SHA-256 摘要；含文件、哈希、操作、审批人、执行人、原因、有效期、消费状态与版本。
  - `file_asset_events`：签发/消费/撤销/状态转换/失败/隔离/回滚的持久化审计。
- 新增 `app/Services/FileAssetLifecycle.php` 作为唯一状态机入口：
  - 状态：ACTIVE / ARCHIVED / DELETE_REQUESTED / PENDING_APPROVAL / QUARANTINED / RESTORE_REQUESTED / RESTORED；`DELETED` 明确不在转换表内。
  - 审批令牌一次性消费：`GET_LOCK` + `FOR UPDATE` + version CAS + 事务审计；支持撤销、过期、文件与哈希绑定、操作绑定。
  - v2.1.5 `approvals.json` 兼容：首次使用时登记为 `source=legacy` 的数据库消费记录，同样不可重复消费。
  - 隔离/回滚以资产数据库记录为准，执行期按资产 `GET_LOCK` 串行化；隔离前后、回滚前后均核验 SHA-256，目标存在时拒绝覆盖，隔离文件符号链接拒绝，失败时恢复可审计状态。
  - `--references` 只读引用核对：区分 referenced / ai_generated_review / archive_original_review / archive_history_review / orphan_candidate_review_required，明确 `deletion_performed=false`；`reference_count=0` 不作为删除依据。
- 新增 `bin/file-asset-lifecycle.php`：`--issue`（明文令牌只输出一次）、`--revoke`、`--status`、`--list`、`--events`、`--pending`、`--references`。
- 扩展 `bin/file-quarantine.php`：审批消费与资产状态变更纳入数据库事务；回滚失败可恢复到 QUARANTINED；保留 v2.1.5 文件审计输出。

### 自动化测试（真实执行）
`tests/integration/file-asset-lifecycle.php`，8 项全部通过：
1. 令牌仅落摘要，明文不入库。
2. 撤销后令牌拒绝隔离。
3. 哈希不匹配与过期令牌拒绝。
4. 审批消费 → 隔离 → 回滚 → 令牌一次性完整闭环，状态与审计一致。
5. 10 个真实子进程并发消费同一令牌，只有 1 个成功。
6. 状态转换受控，DELETED 与跳步被显式拒绝。
7. 引用核对只读且不删除孤儿候选文件。
8. v2.1.5 文件令牌兼容且同样一次性消费。

### 测试证据
- `bash bin/test.sh`：292/292 通过（`storage/logs/v216_phase_e_tests.log`）。
- PHPStan level 5：`[OK] No errors`；Secret Scan 通过；迁移在 `bin/test.sh` 内连续执行两次。

### 未验证 / 限制
- 未在 MySQL 8.4 上实测（本地仅 MariaDB 11.8.9）；生产数据量下的锁竞争与 DDL 耗时未评估。
- 未接入管理员 UI 展示审批/隔离/恢复记录（CLI 已可查询）；真实生产资产引用核对样本未采集。
- 本版本未引入任何自动永久删除、历史备份清理或用户纪念资料删除能力。

**判定：专项 E 的代码与本地自动化验收完成；发布仍受 F/G/H 与生产窗口验证阻断。**
