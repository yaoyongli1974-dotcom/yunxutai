# 云端四矩阵与最终门禁证据（待本轮 CI 回填）

> 本文件在真实验证运行完成后写入具体 Run ID / Attempt / SHA / Job 链接与门禁报告；未取得证据前不得填写 PASS。

## 计划验证方式

- 分支：`fix/v2.1.8-production-gate-hardening`
- 触发：`workflow_dispatch`，`profile=full`
- 门禁：`bin/release-gate.php --expect-version=v2.1.8 --expected-run-id=$GITHUB_RUN_ID --expected-run-attempt=$GITHUB_RUN_ATTEMPT --expected-sha=$GITHUB_SHA`
- 普通运行无受控签名密钥与审批证据，`change_request`/`production_window`/`drill_evidence`/`production_preflight` 必须为 NOT_VERIFIED，最终判定应为 CONDITIONAL_GO，`production_ready=false`、`release_authorized=false`。

## 实测记录

待回填。
