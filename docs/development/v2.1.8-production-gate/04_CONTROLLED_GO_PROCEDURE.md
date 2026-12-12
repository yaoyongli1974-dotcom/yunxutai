# 受控 GO 取得流程（不伪造审批证据）

本轮迭代补齐了“具备生产放行条件”所需的最后机制，但**不会替审批人生成真实审批或演练证据**。
门禁仍只在真实、可验证证据齐备时输出 `GO`。任何 `NOT_VERIFIED` 都不会被改写为 `PASS`。

## 本轮新增机制

| 文件 | 作用 |
| --- | --- |
| `bin/production-evidence.php` | 受控签发工具：仅当 `PRODUCTION_EVIDENCE_HMAC_KEY` 存在（≥32 字符、非占位符）时对已批准字段生成 `evidence_hash` + HMAC-SHA256 签名；签发前用 `ProductionDrillEvidence::validate()` 全量校验；重复 `evidence_id` 拒绝；写入审计登记簿 `storage/logs/v218/production-evidence-registry.jsonl`。缺密钥/非法字段/重复证据均非零退出且不产生半截文件。 |
| `bin/production-preflight.php` | 受控只读预检工具：在目标环境运行 `ProductionPreflight::run()`，输出带 `EvidenceReport` 身份的报告；非 PASS 非零退出。可开启 `--provider-probe`（TCP 连通）、`--cron-check`、`--worker-pid-file`、`--alert-probe`。 |
| `bin/release-gate.php --preflight-report=` | 门禁读取受控预检报告，校验报告身份与发布 SHA；缺失/不一致 → FAIL。 |
| `.github/workflows/ci.yml` | 新增 `production_preflight_report_path` 输入；正式 GO 运行必须来自受保护环境并注入 `PRODUCTION_EVIDENCE_HMAC_KEY`。 |

## 取得 GO 的外部前置条件（必须由授权人员/受控环境提供）

1. **受控密钥**：在 GitHub 受保护 environment `production-gate` 上配置 secret `PRODUCTION_EVIDENCE_HMAC_KEY`，并确认仓库级**没有**同名 secret；`release_gate` job 只在非 PR 路径声明该 environment。普通 PR 不得可见。dispatch 时需经 environment 审批后 job 才能读到密钥；没有密钥时门禁只能 `NOT_VERIFIED`。
2. **真实变更审批**：已批准的变更单号（格式 `CR-<区域>-<日期>-<序号>`，如 `CR-PROD-20261130-001`）、审批时间、审批人；状态必须是 `approved`。
3. **真实演练窗口**：批准的 `window_start`/`window_end`，以及实际 `drill_started_at`/`drill_finished_at`，必须落在窗口内且不早于审批时间；`drill_result=success`。
4. **生产预检报告**：在目标生产环境以只读方式运行预检工具，取得绑定到发布 SHA 的 PASS 报告。
5. **发布运行**：使用 `workflow_dispatch(profile=full)` 在受保护环境中运行；四矩阵/容量/崩溃/备份证据必须与 GO 使用同一 SHA、Run ID、Attempt。

> 首次启用前需创建 environment `production-gate`（Settings → Environments），把 `PRODUCTION_EVIDENCE_HMAC_KEY` 上传到该 environment，再删除仓库级同名 secret。改名环境时同步修改 `.github/workflows/ci.yml` 中 `release_gate.environment`。

## 操作命令（由授权人员在受控环境执行，勿在普通 PR 执行）

```bash
# 1) 生成签名审批/演练证据（密钥从受控 secret 注入，不落日志）
PRODUCTION_EVIDENCE_HMAC_KEY="$SECRET" php bin/production-evidence.php \
  --out=storage/logs/v218/production-drill-evidence.json \
  --change-request=CR-PROD-YYYYMMDD-NNN \
  --approval-status=approved \
  --approved-at=2026-12-01T02:00:00+08:00 \
  --window-start=2026-12-01T03:00:00+08:00 \
  --window-end=2026-12-01T05:00:00+08:00 \
  --drill-started-at=2026-12-01T03:10:00+08:00 \
  --drill-finished-at=2026-12-01T03:42:00+08:00 \
  --drill-result=success --operator=<审批人> --environment=production \
  --commit-sha=<发布候选 SHA>

# 2) 目标环境只读预检（需真实 Worker PID/crontab/Provider 探针）
php bin/production-preflight.php --out=storage/logs/v218/production-preflight-report.json \
  --expected-sha=<发布候选 SHA> --app-env=production \
  --worker-pid-file=/run/yunxutai-worker.pid --cron-check --provider-probe --alert-probe

# 3) 门禁判定；只有 GO 时 release_authorized=true 且退出码为 0
php bin/release-gate.php --expect-version=v2.1.8 \
  --expected-sha=<发布候选 SHA> --expected-run-id=<Run ID> \
  --expected-run-attempt=<Attempt> --evidence-dir=storage/logs/v218/ci \
  --drill-evidence=storage/logs/v218/production-drill-evidence.json \
  --preflight-report=storage/logs/v218/production-preflight-report.json \
  --out=storage/logs/v218/release-gate.json --require-go
```

## 信任边界

- 本工具只证明“字段经过受控密钥签名”，不证明审批人身份真实性；审批人身份由受控环境的访问控制与审计登记簿保障。
- 登记簿是 append-only JSONL；应放置在受控、不可随意删除的存储中，否则重复证据检测会失效。
- 门禁不创建 Tag/Release、不部署、不修改生产数据；发布动作仍需人工按变更单执行。
- 本专项未获得真实审批输入，因此不签发正式证据、不声明 GO、不进入生产发布流程。
