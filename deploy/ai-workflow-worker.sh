#!/usr/bin/env bash
# 云叙台 · AI 工作流 Worker 受控启动/停止脚本
#
# 目标：在没有 systemd 的容器（1Panel / Docker）里提供与 deploy/ai-workflow-worker.service
# 等价的常驻 worker，并在**与 bin/production-preflight.php 相同的 PID 命名空间**写入 PID 文件，
# 使预检的 queue_worker 检查可被真实自证。
#
# 用法（在 PHP 容器内执行，例如 1Panel 的 PHP8-5 容器）：
#   sh deploy/ai-workflow-worker.sh start
#   sh deploy/ai-workflow-worker.sh status
#   sh deploy/ai-workflow-worker.sh stop
#
# 环境变量：
#   WORKER_LIMIT        每轮领取任务数，默认 5
#   WORKER_MAX_RUNTIME  单进程最长运行秒数，默认 86400（cron 仍每分钟兜底拉起）
#   WORKER_PID_FILE     PID 文件路径，默认 storage/runtime/ai-workflow-worker.pid
#   WORKER_LOG          日志路径，默认 storage/logs/ai-workflow-worker-daemon.log

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

PID_FILE="${WORKER_PID_FILE:-storage/runtime/ai-workflow-worker.pid}"
LOG_FILE="${WORKER_LOG:-storage/logs/ai-workflow-worker-daemon.log}"
LIMIT="${WORKER_LIMIT:-5}"
MAX_RUNTIME="${WORKER_MAX_RUNTIME:-86400}"
WORKER_SCRIPT="bin/ai-workflow-worker.php"

mkdir -p "$(dirname "$PID_FILE")" "$(dirname "$LOG_FILE")"

alive() {
    local pid="$1"
    [ -n "$pid" ] && [ -d "/proc/$pid" ] || return 1
    # 防止 PID 复用：命令行必须确实是本 worker。
    local cmd
    cmd="$(tr '\0' ' ' < "/proc/$pid/cmdline" 2>/dev/null || true)"
    case "$cmd" in
        *"$WORKER_SCRIPT"*) return 0 ;;
        *) return 1 ;;
    esac
}

current_pid() {
    [ -f "$PID_FILE" ] || return 1
    tr -dc '0-9' < "$PID_FILE"
}

case "${1:-status}" in
    start)
        if pid="$(current_pid 2>/dev/null)" && alive "$pid"; then
            echo "worker 已在运行：PID $pid"
            exit 0
        fi
        nohup php "$WORKER_SCRIPT" --limit="$LIMIT" --max-runtime="$MAX_RUNTIME" \
            >> "$LOG_FILE" 2>&1 &
        pid=$!
        echo "$pid" > "$PID_FILE"
        sleep 2
        if alive "$pid"; then
            echo "worker 已启动：PID $pid（PID 文件 $PID_FILE）"
            exit 0
        fi
        echo "worker 启动失败，最近日志：" >&2
        tail -n 5 "$LOG_FILE" >&2 || true
        rm -f "$PID_FILE"
        exit 1
        ;;
    stop)
        if pid="$(current_pid 2>/dev/null)" && alive "$pid"; then
            kill "$pid" 2>/dev/null || true
            for _ in 1 2 3 4 5 6 7 8 9 10; do
                alive "$pid" || break
                sleep 1
            done
            if alive "$pid"; then
                echo "worker 未在 10 秒内退出：PID $pid" >&2
                exit 1
            fi
            echo "worker 已停止：PID $pid"
        else
            echo "worker 未在运行"
        fi
        rm -f "$PID_FILE"
        ;;
    status)
        if pid="$(current_pid 2>/dev/null)" && alive "$pid"; then
            echo "worker 运行中：PID $pid"
            exit 0
        fi
        echo "worker 未运行"
        exit 1
        ;;
    *)
        echo "用法：$0 {start|status|stop}" >&2
        exit 2
        ;;
esac
