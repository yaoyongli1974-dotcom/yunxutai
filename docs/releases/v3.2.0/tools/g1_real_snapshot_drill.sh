#!/bin/sh
# 云叙台 v3.2.0 · G1 真实 v3.1.0 生产脱敏快照隔离升级演练脚本（模板，默认不执行任何写操作）
#
# 适用环境：隔离演练机；禁止指向生产数据库。
# 授权要求：必须由负责人明确批准真实快照使用与隔离演练。
# 回滚条件：升级前备份（bin/backup.php 产物）可恢复；整库恢复策略（非逐条反向迁移）。
#
# 前置环境变量（全部必填；凭证不写入任何报告）：
#   SNAPSHOT_SQL=/path/to/v310_prod_sanitized.sql
#   SNAPSHOT_SHA256=<64位 sha256>
#   DRILL_DB=jidian_v320_prod_drill        # 必须包含 "drill"
#   DB_HOST=127.0.0.1 DB_PORT=3306 DB_USERNAME=... DB_PASSWORD=...
#   DRY_RUN=1                              # 1=仅校验环境与快照；0=执行隔离演练（需 CONFIRM=YES）
#   CONFIRM=YES                            # 仅在 DRY_RUN=0 时用于二次确认
#
# 用法：
#   SNAPSHOT_SQL=... SNAPSHOT_SHA256=... DRILL_DB=jidian_v320_prod_drill DRY_RUN=1 sh g1_real_snapshot_drill.sh
#   ... DRY_RUN=0 CONFIRM=YES sh g1_real_snapshot_drill.sh
#
# 说明：
# - 本脚本只操作 DRILL_DB 与独立恢复目录；不连接生产库、不触碰生产附件/验证目录。
# - 相关既有命令：bin/migrate-v2.php、bin/migrate-persons.php、bin/check-person-integrity.php、
#   bin/backup.php、bin/restore-check.php、bin/restore-drill.php、bin/doctor.php。

set -eu

ROOT=$(cd "$(dirname "$0")/../../../../" && pwd)
cd "$ROOT"

fail() { echo "ERROR: $*" >&2; exit 1; }

[ -n "${SNAPSHOT_SQL:-}" ] || fail "缺少 SNAPSHOT_SQL"
[ -f "$SNAPSHOT_SQL" ] || fail "快照文件不存在：$SNAPSHOT_SQL"
[ -n "${SNAPSHOT_SHA256:-}" ] || fail "缺少 SNAPSHOT_SHA256"
[ -n "${DRILL_DB:-}" ] || fail "缺少 DRILL_DB"
case "$DRILL_DB" in
  *drill*) : ;;
  *) fail "DRILL_DB 必须包含 drill（防止误操作非隔离库）：$DRILL_DB" ;;
esac
[ "$DRILL_DB" != "jidian" ] || fail "禁止使用开发库 jidian"
[ -n "${DB_HOST:-}" ] || fail "缺少 DB_HOST"
[ -n "${DB_USERNAME:-}" ] || fail "缺少 DB_USERNAME"

echo "== 1. 快照校验 =="
ACTUAL_SHA=$(sha256sum "$SNAPSHOT_SQL" | awk '{print $1}')
[ "$ACTUAL_SHA" = "$SNAPSHOT_SHA256" ] || fail "快照 SHA-256 不匹配：actual=$ACTUAL_SHA expected=$SNAPSHOT_SHA256"
BYTES=$(wc -c < "$SNAPSHOT_SQL" | tr -d ' ')
echo "snapshot_sha256=$ACTUAL_SHA bytes=$BYTES db=$DRILL_DB host=$DB_HOST"

if [ "${DRY_RUN:-1}" = "1" ]; then
  echo "DRY_RUN=1：未创建数据库、未导入、未执行迁移。"
  exit 0
fi
[ "${CONFIRM:-}" = "YES" ] || fail "DRY_RUN=0 需要 CONFIRM=YES"

command -v mysql >/dev/null 2>&1 || fail "缺少 mysql 客户端"
command -v php >/dev/null 2>&1 || fail "缺少 php"

echo "== 2. 创建隔离库并导入快照 =="
mysql -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" ${DB_PASSWORD:+-p"$DB_PASSWORD"} \
  -e "CREATE DATABASE IF NOT EXISTS \`$DRILL_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" ${DB_PASSWORD:+-p"$DB_PASSWORD"} \
  "$DRILL_DB" < "$SNAPSHOT_SQL"

echo "== 3. 升级前基线（表数量与关键计数；完整逐表基线由操作者另行存档）=="
mysql -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" ${DB_PASSWORD:+-p"$DB_PASSWORD"} -N \
  -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DRILL_DB'"
mysql -h "$DB_HOST" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" ${DB_PASSWORD:+-p"$DB_PASSWORD"} -N \
  -e "SELECT version,status FROM \`$DRILL_DB\`.schema_migrations ORDER BY version DESC LIMIT 3" || true

echo "== 4. 升级前备份（加密备份需 BACKUP_ENCRYPTION_KEY）=="
DB_DATABASE="$DRILL_DB" php bin/backup.php --keep=2

echo "== 5. 迁移状态与 doctor =="
DB_DATABASE="$DRILL_DB" php bin/migrate-v2.php --status
DB_DATABASE="$DRILL_DB" php bin/doctor.php || echo "doctor 返回非 0（请核对是否仅因生产配置/定时任务警告）"

echo "== 6. 执行增量迁移至 head =="
DB_DATABASE="$DRILL_DB" php bin/migrate-v2.php

echo "== 7. 重复执行幂等检查 =="
DB_DATABASE="$DRILL_DB" php bin/migrate-v2.php

echo "== 8. 人物主数据完整性检查 =="
DB_DATABASE="$DRILL_DB" php bin/check-person-integrity.php --json

echo "== 9. 如需回滚/恢复演练（隔离库名必须含 restore_drill）：=="
echo "BACKUP_ENCRYPTION_KEY=... php bin/restore-drill.php \\"
echo "  --backup=storage/backups/<stamp> --database=${DRILL_DB}_restore_drill \\"
echo "  --restore-dir=/tmp/yunxutai-restore-drill-g1"
echo "完成：真实快照升级与恢复结果需按 docs/releases/v3.2.0/28、29 报告模板逐项记录。"
