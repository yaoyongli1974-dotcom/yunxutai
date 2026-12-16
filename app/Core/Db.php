<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;
    private static int $queryCount = 0;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                config('db.host'),
                config('db.port'),
                config('db.database'),
                config('db.charset', 'utf8mb4')
            );
            self::$pdo = new PDO($dsn, (string) config('db.username'), (string) config('db.password'), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
            // 应用用 date() 写入 DATETIME（app.timezone），SQL 侧用 NOW()/CURRENT_TIMESTAMP 比较。
            // 统一会话时区，避免 CI 容器 UTC 与 PHP +08 造成截止时间判断相差数小时。
            $offset = date('P');
            if (preg_match('/^[+-]\d{2}:\d{2}$/', $offset) === 1) {
                self::$pdo->exec('SET time_zone = ' . self::$pdo->quote($offset));
            }
        }
        return self::$pdo;
    }

    public static function query(string $sql, array $params = []): \PDOStatement
    {
        self::$queryCount++;
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function resetQueryCount(): void
    {
        self::$queryCount = 0;
    }

    public static function queryCount(): int
    {
        return self::$queryCount;
    }

    public static function fetch(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $value = self::query($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public static function insert(string $table, array $data): int
    {
        $columns = explode(', ', self::columns(array_keys($data)));
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', $columns),
            implode(', ', array_fill(0, count($columns), '?'))
        );
        self::query($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    public static function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        if ($data === []) {
            return 0;
        }
        $columns = explode(', ', self::columns(array_keys($data)));
        $sets = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', $columns));
        $stmt = self::query(
            sprintf('UPDATE %s SET %s WHERE %s', $table, $sets, $where),
            [...array_values($data), ...$whereParams]
        );
        return $stmt->rowCount();
    }

    public static function transaction(callable $callback): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $callback();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** 列名白名单：阻止 mass assignment 演变为 SQL 注入 / 越权改字段。 */
    private static function columns(array $columns): string
    {
        foreach ($columns as $column) {
            if (!is_string($column) || preg_match('/^[a-z_][a-z0-9_]*$/', $column) !== 1) {
                throw new \InvalidArgumentException('非法的数据库列名');
            }
        }
        return implode(', ', $columns);
    }
}
