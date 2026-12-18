#!/bin/sh
# 云叙台定时任务统一包装脚本（v3.1 U3-1）
#
# 用法：
#   bash deploy/cron-run.sh <jobname> [--no-alert] -- <命令> [参数...]
# 示例：
#   sh deploy/cron-run.sh ai-workflow-worker -- /usr/bin/php bin/ai-workflow-worker.php --limit=5
#
# 约定：
# - 必须与仓库根目录相同，脚本会自动定位仓库根（deploy/ 的上一级）。
# - 每次运行追加到 storage/logs/cron-<jobname>.log；成功时把时间戳写入 storage/logs/cron-<jobname>.last。
# - 子命令退出码非 0 时，追加失败行并调用 php bin/alert-dispatcher.php 触发告警
#   （alert-dispatcher 自身失败或 --no-alert 时不递归告警，仅记录）。
# - 包装脚本最终退出码 = 子命令退出码，便于 systemd / cron 判定失败。
#
# 注意：PHP 可执行文件可用 CRON_RUN_PHP 覆盖（默认 PATH 中 php，其次 /usr/bin/php）。

# systemd/cron 可能以 /bin/sh(dash) 调用；pipefail 仅 bash 支持，改为显式管道检查。
set -eu

# systemd 直接执行 /bin/sh 时 $0 为脚本路径；find 兜底覆盖被相对路径调用的情况。
SCRIPT=$(cd "$(dirname "$0")" && pwd)/$(basename "$0")
SELF_DIR=$(cd "$(dirname "$SCRIPT")" && pwd)
ROOT=$(cd "${SELF_DIR}/.." && pwd)
cd "$ROOT"

LOG_DIR="$ROOT/storage/logs"
mkdir -p "$LOG_DIR"

usage() {
    echo "用法：bash deploy/cron-run.sh <jobname> [--no-alert] -- <命令> [参数...]" >&2
    exit 2
}

[ "$#" -ge 1 ] || usage
JOB=$1
shift

ALERT_ON=1
if [ "${1:-}" = "--no-alert" ]; then
    ALERT_ON=0
    shift
fi
[ "${1:-}" = "--" ] || usage
shift
[ "$#" -ge 1 ] || usage

case "$JOB" in
    ''|*[!a-z0-9_-]*)
        echo "非法任务名：$JOB（只允许小写字母、数字、-、_）" >&2
        exit 2
        ;;
esac

LOG_FILE="$LOG_DIR/cron-${JOB}.log"
LAST_FILE="$LOG_DIR/cron-${JOB}.last"

# 选择 PHP：优先 CRON_RUN_PHP，其次 PATH 中的 php，最后 /usr/bin/php。
if [ -n "${CRON_RUN_PHP:-}" ]; then
    PHP_BIN="$CRON_RUN_PHP"
elif command -v php >/dev/null 2>&1; then
    PHP_BIN=php
else
    PHP_BIN=/usr/bin/php
fi

ts() {
    date '+%Y-%m-%d %H:%M:%S'
}

STAMP=$(ts)
echo "[$STAMP] START job=${JOB}" >>"$LOG_FILE"

set +e
"$@" >>"$LOG_FILE" 2>&1
CODE=$?
set -e

END=$(ts)
if [ "$CODE" -eq 0 ]; then
    printf '%s\n' "$END" >"$LAST_FILE"
    echo "[$END] OK job=${JOB}" >>"$LOG_FILE"
else
    echo "[$END] FAIL job=${JOB} exit=${CODE}" >>"$LOG_FILE"
    if [ "$ALERT_ON" -eq 1 ] && [ "$JOB" != "alert-dispatcher" ]; then
        # 告警本身失败不得掩盖原始失败：单独记录，不改写退出码。
        if ! "$PHP_BIN" "$ROOT/bin/alert-dispatcher.php" >>"$LOG_FILE" 2>&1; then
            echo "[$(ts)] ALERT_FAIL job=${JOB}（alert-dispatcher 返回非 0，已忽略）" >>"$LOG_FILE"
        fi
    fi
fi

exit "$CODE"
