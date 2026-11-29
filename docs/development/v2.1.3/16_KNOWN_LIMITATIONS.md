# v2.1.3 已知限制

1. **远端 CI Run 已回填**：Run 46223786003（https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/46223786003）四矩阵 success；不再构成限制。
2. **8 Worker / 1000 条工作流压测 BLOCKED**：无独立压测环境；P50/P95/P99/CPU/内存数据未采集（不是 0）。责任：QA；期限：放行前排期。
3. **OpenAI Client 连接超时未显式独立配置**：当前使用 stream timeout（ai.timeout 默认 120s）与 ProcessingClient 的 10s connect timeout；未做客户端断开后的服务端行为证明。责任：后端；期限：下一迭代。
4. **历史孤儿文件 357 个（共享 uploads）**：均来自历史测试/性能夹具，未获审批不删除；干净验收库工作流问题为 0，但共享目录孤儿仍存在。责任：数据 owner；期限：人工审批后处理。
5. **历史工作流异常 4 条（workflow 8/14/27）**：v2.1.2 遗留测试数据，未修改；新代码不会新增此类异常。责任：QA；期限：验收环境替换夹具。
6. **支付/退款表在演练库中不存在**：业务抽查记为 NULL，不解释为通过；生产库需另行抽查。
7. **Doctor 环境警告**：APP_DEBUG/APP_ENV/upload 限制/未完成工作流/备份密钥未配置（演练 shell 未导出），生产部署前必须消除。
8. **恢复演练指标硬件相关**：RTO 1631ms 为本机实测，不代表生产 SLA；目标 RPO≤24h / RTO≤4h 需在真实环境验证。
