# 未完成项、NOT_VERIFIED 与剩余风险

## 明确 NOT_VERIFIED（不得解释为 PASS）

1. **正式生产审批**：仓库内没有外部审批系统接口；本轮只提供可审计的 HMAC 签名证据格式与验证器。没有受控密钥时必须 NOT_VERIFIED，禁止把人工输入的变更单号/时间字符串当作审批成功。
2. **生产演练窗口**：普通 CI 没有已批准的生产演练窗口与签名证据，`change_request`/`production_window`/`drill_evidence` 保持 NOT_VERIFIED。
3. **生产预检**：CI 不具备生产服务器只读上下文（Worker PID 文件、crontab、Provider 连通探针、HTTPS 终止、管理员账号），`production_preflight` 为 NOT_VERIFIED；仅在受控环境设置 `PRODUCTION_PREFLIGHT=1` 后执行。
4. **磁盘空间不足与系统重启后恢复**：容器/CI 无法安全真实触发，未伪造 PASS。
5. **GO 判定**：缺少正式审批与演练证据，本轮无法取得完整 GO；云端门禁预期为 CONDITIONAL_GO，不具备生产放行条件。

## 剩余风险

- 既有 `V216：触发与恢复竞争时恢复不得覆盖未完成的触发事件` 与 `20 进程同时触发同一告警` 为偶发竞态，本轮未改动；回归重跑通过，建议后续单独治理。
- 审批证据登记簿为只读 JSONL；生产使用需由受控环境提供并保护其完整性，否则重复 ID 检测失效。
- HMAC 密钥通过 `PRODUCTION_EVIDENCE_HMAC_KEY` 注入，必须保存在 CI 受保护 secret 中；普通 PR 不应可见。

## 结论

本轮目标为使生产放行证据真实、可验证、不可绕过；即便 CI 四矩阵全绿，也不代表生产 GO。CONDITIONAL_GO 不得进入生产发布流程。
