# v2.1.7 版本与源码身份（01）

执行时间：2026-11-30（Asia/Shanghai）
执行环境：本机 CLI，PHP 8.4.28（cli），MariaDB 11.8.9，git 仓库 `/mnt/data/project/jidian`
基线提交：`128e0138d20136631e3a8b87a209df79cf0f972e`（远程 main 拉取后与 HEAD 完全一致，无基线后新增提交）。
改造提交：`784ebe15d291220996b27fb8bf0ed3d316b00104`（本轮全部代码与测试变更在该提交中；以下证据均绑定该 SHA）。中间提交 `266ec57d4e2ba9395a0e7129e19b590cac3733b5` 包含首版改造，随后修复了容量统计按轮隔离与故障注入在途取证问题。
实际命令与退出码见 `06_RELEASE_GATE_AUDIT.md` 与 `00_V217_MASTER_ACCEPTANCE_REPORT.md`。

## 1. 修改内容

| 文件 | 修改前 | 修改后 | 原因 |
|---|---|---|---|
| `app/bootstrap.php` | `const APP_VERSION = 'v2.1.5'` | `const APP_VERSION = 'v2.1.7'` | 应用内置版本统一 |
| `config/config.php` | `'version' => getenv('APP_VERSION') ?: 'v2.1.5'` | 默认 `v2.1.7`，并注明运行时覆盖由门禁强校验 | 配置默认版本统一，禁止静默冲突 |
| `.env.example` | `APP_VERSION=v2.1.5` | `APP_VERSION=v2.1.7` | 环境模板统一 |
| `tests/run.php` | 页脚测试硬编码 `v2.1.5` | 跟随 `config('app.version')` | 防止版本升级后测试误报 |
| `bin/release-gate.php` | `--expect-version` 可选，来源相互一致即 PASS | 必填且必须与三个来源、运行时覆盖完全一致 | 专项 A2 |
| `app/Release/ReleaseIdentity.php` | 无 | 新增可测试的版本/Git 身份校验内核 | 专项 A3/E |

统一规则：目标版本、应用常量、配置默认、`.env.example` 均为 `v2.1.7`；部署环境显式设置 `APP_VERSION` 时由发布门禁核对，冲突即 FAIL，不在应用层静默覆盖。

## 2. 真实校验结果

集成测试项（实际执行，非推测）：

- `V217-A：三个版本来源均为 v2.1.7 且显式目标一致时 PASS` —— 通过。
- `V217-A：目标版本错误、缺失、空串、非法格式必须 FAIL` —— 通过（覆盖 v2.1.5、空串、`2.1.7`、`v2.1.7-beta`、路径注入形态）。
- `V217-A：运行时 APP_VERSION 覆盖冲突必须 FAIL` —— 通过（`putenv('APP_VERSION=v2.1.5')` 后门禁校验失败，清除后恢复 PASS）。
- `V217-A：无法读取 Git SHA 时 source_identity 必须失败` —— 通过（真实仓库返回 40 位 SHA，非 Git 目录返回 null）。
- `V217-C` 系列见 `04_CI_FOUR_MATRIX_EVIDENCE.md`。

门禁实测（命令：`DB_DATABASE=jidian_test php bin/release-gate.php --out=/tmp/opencode/gate-noversion.json`）：
未传 `--expect-version` 时 `version_identity = FAIL`、`verdict = NO_GO`，退出码 1。

传入 `--expect-version=v2.1.7` 后 `version_identity = PASS`；`source_identity = PASS`（完整 40 位 SHA、分支 `main`）；`clean_worktree` 在提交前为 FAIL（存在本轮未提交修改，属预期行为，正式放行必须在干净工作区重跑）。

## 3. Git 身份字段

发布门禁 JSON 顶层实际记录：

```json
{
  "target_version": "v2.1.7",
  "app_version": "v2.1.7",
  "git_commit": "128e0138d20136631e3a8b87a209df79cf0f972e",
  "git_branch": "main",
  "worktree_clean": false
}
```

`worktree_clean=false` 如实反映本轮改造尚未提交；不伪造为 true。

## 4. 未验证 / 局限

- 真实 GitHub Actions checkout SHA 与四矩阵证据绑定：本环境无 GitHub Runner 凭据，未执行；CI workflow 已加入 `--expected-sha` 与四份证据同 Run/SHA 校验，需在正式 CI Run 中验证。
- 生产环境显式 `APP_VERSION` 覆盖：未在生产执行；仅通过隔离测试验证冲突会被门禁拒绝。
