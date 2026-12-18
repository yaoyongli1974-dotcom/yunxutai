# CI 证据摘要（run 50225567744 @cb96625, workflow_dispatch）

status=completed conclusion=failure sha=cb96625c9ae681c021498a0370078e36fd4662a7 url=https://github.com/yaoyongli1974-dotcom/yunxutai/actions/runs/50225567744

success	tests (8.4, mariadb:11, php84-mariadb11)
success	tests (8.5, mysql:8.4, php85-mysql84)
success	tests (8.5, mariadb:11, php85-mariadb11)
success	load-matrix (8.5, mariadb:11)
success	load-matrix (8.4, mysql:8.4)
success	tests (8.4, mysql:8.4, php84-mysql84)
failure	release_gate

## release_gate 判定
- 代码验证已通过（code/capacity/ci/restore PASS），发布授权未完成（非代码构建失败）：change_request=NOT_VERIFIED, production_window=NOT_VERIFIED, drill_evidence=NOT_VERIFIED, production_preflight=NOT_VERIFIED
X Process completed with exit code 2.
X 发布门禁未取得 GO：发布授权未完成或缺少发布确认，按严格 GO 门禁阻断（exit 2）
