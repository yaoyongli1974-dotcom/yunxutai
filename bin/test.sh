#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

PORT="${TEST_PORT:-8110}"
BASE_URL="http://127.0.0.1:${PORT}"
DB_NAME="${TEST_DB:-jidian_test}"

if [[ ! "$DB_NAME" =~ ^jidian_test ]]; then
  echo "拒绝执行：TEST_DB 必须以 jidian_test 开头，防止误删非测试数据库（当前：$DB_NAME）" >&2
  exit 1
fi

export DB_DATABASE="$DB_NAME"
export APP_URL="$BASE_URL"
export APP_DEBUG=true
export ADMIN_PASSWORD="TestAdmin@123"
export APP_ENV=testing
export AI_ENABLED=true
export AI_PROVIDER=demo
export AI_SYNC=true
export FFMPEG_BIN=/usr/bin/ffmpeg
# 本地测试固定微信凭据，避免因开发者 .env 为空导致“已配置/未配置”用例漂移；CI 亦使用同名 dummy 值。
export WX_APPID=ci-test-appid
export WX_SECRET=ci-test-secret

echo "== 准备测试数据库 ${DB_NAME} =="
php bin/install.php --fresh --demo

echo "== 执行 2.0 增量迁移（含重复执行验证） =="
DB_DATABASE="$DB_NAME" php bin/migrate-v2.php > storage/logs/test-migrate.log
DB_DATABASE="$DB_NAME" php bin/migrate-v2.php > storage/logs/test-migrate-rerun.log


echo "== 启动测试服务器 ${BASE_URL} =="
php -S "127.0.0.1:${PORT}" -t public > storage/logs/test-server.log 2>&1 &
SERVER_PID=$!

# v2.8：测试专用 S3 兼容服务，用于验证真实对象读写、迁移状态机与对账。
FAKE_S3_PORT="${FAKE_S3_PORT:-8111}"
export FAKE_S3_ENDPOINT="http://127.0.0.1:${FAKE_S3_PORT}"
export FAKE_S3_DATA="${FAKE_S3_DATA:-$(mktemp -d "${TMPDIR:-/tmp}/yxt-fake-s3-XXXXXX")}"
php -S "127.0.0.1:${FAKE_S3_PORT}" tests/Support/fake-s3-router.php > storage/logs/test-fake-s3.log 2>&1 &
FAKE_S3_PID=$!
cleanup() {
    kill "$SERVER_PID" "$FAKE_S3_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
    wait "$FAKE_S3_PID" 2>/dev/null || true
}
trap cleanup EXIT

for _ in $(seq 1 30); do
    if curl -s -o /dev/null "$FAKE_S3_ENDPOINT/" 2>/dev/null; then
        break
    fi
    sleep 0.2
done

for _ in $(seq 1 30); do
    if curl -fsS -o /dev/null "$BASE_URL/" 2>/dev/null; then
        break
    fi
    sleep 0.2
done

if ! curl -fsS -o /dev/null "$BASE_URL/" 2>/dev/null; then
    echo "错误：测试服务器未能启动（$BASE_URL），终止测试以避免误报成功。" >&2
    exit 1
fi

BASE_URL="$BASE_URL" php tests/run.php
