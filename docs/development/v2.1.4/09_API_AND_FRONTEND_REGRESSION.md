# v2.1.4 API 与前端一致性回归

## 复查范围

- API：`app/routes-api.php`、`app/Api/Controllers/FamilyV2Controller.php`（`createWorkflow` / `workflow` / `cancelWorkflow` / `reviewFact`）
- Web：`app/routes.php`、`app/Controllers/AiWorkshopController.php`、`app/Views/ai/index.php`、`app/Views/ai/show.php`
- 小程序：`miniprogram/pages/ai/workflow.js`、`workflow.wxml`

## 兼容性结论

- 工作流状态枚举仍为 `queued / processing / completed / failed / cancelled`；`awaiting_review` 只存在于步骤枚举，业务约定为“工作流 completed + review_draft 步骤 awaiting_review”，未新增工作流状态。
- Web/小程序均使用现有状态值，未改变请求或响应结构；新增字段仅用于消除信息泄露。
- Web 无 AJAX 轮询；小程序轮询间隔 2s、上限 30 次、终态停止、`onHide/onUnload` 清理，未改动。
- 已完成任务不展示执行中动画：小程序仅有提交按钮 loading（提交后清除），轮询在 `completed` 停止。

## 本轮修正

| 问题 | 修正 |
|---|---|
| API 步骤响应直接返回 `SELECT *`，泄露 `execution_id`、`step_error_code`、`input_ref/output_ref` 等内部字段 | `FamilyV2Controller::workflow()` 改为字段白名单：`id / step_no / name / status / step_attempt / error_message / started_at / finished_at / has_output` |
| 小程序依据 `output_ref` 判断有无输出 | 改为依据布尔 `has_output`，语义不变 |
| Web 列表与详情直接输出英文状态 | `AiWorkshopController` 提供 `STATUS_LABELS` 并传入视图，5 个状态均映射为中文 |
| 工作流级 `error_message` 未在小程序展示 | `workflow.js` 映射 `errorMessage`，`workflow.wxml` 在 `failureClass` 后展示 |
| `can_cancel` 仅由状态推断，普通成员看到他人任务可取消按钮但 API 拒绝 | `can_cancel` 同时校验 `owner/admin` 或 `created_by`，与 `AiWorkflowService::cancel()` 一致 |
| Web 手动执行失败时把原始异常文本 flash 给用户 | 改为通用提示；内部细节仅以异常类 + 消息哈希写入服务端错误日志 |

## 回归证据

- 完整套件包含原有 API/前端相关测试（如 `Round2 F：工作流详情按家族授权且输出最小化`、步骤详情、权限测试），均通过。
- 新增 `tests/integration/workflow-security-regression.php`：验证 API 详情不含 `execution_id` / `step_error_code`，普通成员取消他人任务 API 返回 404，伪造他人 workflow_id 取消返回 404。
- 证据：`storage/logs/v214/tests-final5.log`。

## 未暴露项复核

API 响应中未出现：Provider API Key、Worker 令牌、绝对路径、异常堆栈、`input_json`、`execution_id`。Web 视图仅渲染白名单字段；小程序请求失败展示 toast。
