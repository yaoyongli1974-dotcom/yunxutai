# v2.1.4 安全回归报告

## 1. 新增针对性测试

`tests/integration/workflow-security-regression.php`（已注册于 `tests/run.php`，真实数据库 + 真实 API）：

1. 普通成员不能取消他人任务：服务层抛 404，API 返回 404，数据库状态保持非 cancelled。
2. 伪造 workflow_id：用他人工作流 ID 调用 `applyStepTransition()` 修改自己步骤被拒，步骤状态与历史均不变；API 取消他人工作流 ID 返回 404。
3. API 详情不再包含 `execution_id` / `step_error_code` 等内部字段。

## 2. 既有安全覆盖（复核，未删改）

| 场景 | 证据 |
|---|---|
| 家庭成员权限隔离 / 跨家族工作流读取 | `tests/run.php` Round2 F（owner 可见、outsider 不可见；API 详情 200/404） |
| 事实审核仅家族管理员 | `阶段 E：事实审核只允许家族管理员，跨家族输入被拒绝` |
| 非家庭成员访问档案/会话/转录 | `P5：跨家族用户…`、`公开家族…下载仍需家族成员权限`、签名媒体篡改/重放测试 |
| 撤销授权后停止执行 | `B-R03：撤回授权后 AI 任务不再执行，失败任务不复活` |
| 旧 Worker 回写 | `C2：取消工作流后旧 fencing token 无法写回结果`、故障注入测试、V214 竞争矩阵 100 次 |
| 伪造 execution_id / 终态 | `V214：旧 execution_id 不能占用新 Worker 领取的步骤`、`伪造终态步骤不得被跳过执行`、`P1：未执行步骤不能被伪造成已完成` |
| 重放 / 幂等 | 邀请令牌错邮箱/撤销/重放、重复 cancel 幂等、重复幂等键只生成一条工作流 |
| 敏感数据日志 | `D：审计元信息脱敏`、告警事件脱敏、Provider 密钥与隐私正文脱敏测试 |
| Provider 密钥泄露 | `tests/integration/provider-timeout-matrix.php`：异常文本与 Mock 请求日志均不含密钥 |

## 3. 本轮安全相关修正

- API 步骤字段白名单（去除 fencing token 与内部错误码）。
- `can_cancel` 与服务端取消权限规则一致，避免误导性 UI。
- Web 手动执行失败改为通用提示，异常细节只以类 + 消息哈希写入服务端错误日志。
- 小程序展示工作流级错误信息，避免用户只能看到笼统失败类型。

## 4. 原有测试保护

`git diff --numstat -- tests` 仅新增行（run.php 增加 require），无删除或断言降级；`git diff --diff-filter=D` 为空。所有测试最终均验证数据库持久化状态或真实 HTTP 响应。

## 5. 已知残余风险

- `revokeSessionConsent()` 批量取消 processing 工作流时未递增 `lock_version`，当前依赖 `owns()` 要求 `status='processing'` 阻止旧 Worker 回写；组合场景（撤销授权 + 合法 fencing token 回写）尚无专门测试，见 `19_KNOWN_LIMITATIONS.md`。
- 本机无法验证 MySQL 8.4 / PHP 8.5；由 CI 矩阵覆盖。
