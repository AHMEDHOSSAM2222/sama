<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

final class DB
{
    private static ?PDO $pdo = null;
    private static float $used = 0.0;   // when the connection was last used
    /** @var array<string, true> named locks (GET_LOCK) this connection holds: taken again after a reconnect */
    private static array $locks = [];

    /**
     * Seconds without a query after which the connection is checked before it is used. MySQL closes connections that
     * stay idle too long (wait_timeout), e.g. while a fingerprint terminal takes minutes to send its punches.
     */
    public static int $idle = 20;

    public static function pdo(): PDO
    {
        if (self::$pdo !== null && microtime(true) - self::$used > self::$idle && !self::$pdo->inTransaction()) {
            try {
                @self::$pdo->query('SELECT 1');
            } catch (\PDOException $e) {
                if (!self::lost($e, true)) {
                    throw $e;
                }
                self::reconnect();
            }
        }
        if (self::$pdo === null) {
            self::$pdo = self::open();
            self::$pdo->exec("SET sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
        }
        self::$used = microtime(true);
        return self::$pdo;
    }

    /** A connection of its own (the backup reads and writes whole tables on one, beside the page's). */
    public static function open(): PDO
    {
        $c = App::config('db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['name']);
        return self::whenFree(static fn () => new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]));
    }

    /**
     * Opens a connection; while MySQL has as many as it allows (151 in XAMPP, reached when everyone signs in at once), waits
     * for one to be free instead of failing: each page needs its own for a moment only.
     */
    public static function whenFree(callable $open, float $seconds = 15.0): mixed
    {
        $until = microtime(true) + $seconds;
        while (true) {
            try {
                return $open();
            } catch (\PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? $e->getCode()) !== 1040 || microtime(true) >= $until) {
                    throw $e;
                }
                usleep(random_int(50_000, 200_000));
            }
        }
    }

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
        self::$locks = [];
        self::$used = microtime(true);
    }

    /**
     * The server closed the connection. $any: whatever was being sent (a check); otherwise only when the statement
     * surely did not run, so it can be sent again.
     */
    private static function lost(\PDOException $e, bool $any = false): bool
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        return in_array($code, [2006, 4031], true) || ($any && $code === 2013)
            || ($code === 0 && preg_match('/gone away|Lost connection|disconnected by the server/i', $e->getMessage()));
    }

    /** Opens a new connection and takes back the named locks the old one held (if nobody else took them meanwhile). */
    private static function reconnect(): void
    {
        $locks = array_keys(self::$locks);
        self::$pdo = null;
        self::$locks = [];
        self::$used = microtime(true);
        $pdo = self::pdo();
        foreach ($locks as $name) {
            $stmt = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $stmt->execute([$name]);
            if ((int) $stmt->fetchColumn() === 1) {
                self::$locks[$name] = true;
            }
        }
    }

    /** A named lock (GET_LOCK), waiting up to $wait seconds. It is taken back if the connection has to be opened again. */
    public static function lock(string $name, int $wait = 0): bool
    {
        if ((int) self::val('SELECT GET_LOCK(?, ?)', [$name, $wait]) !== 1) {
            return false;
        }
        self::$locks[$name] = true;
        return true;
    }

    public static function unlock(string $name): void
    {
        unset(self::$locks[$name]);
        self::val('SELECT RELEASE_LOCK(?)', [$name]);
    }

    /** @param array<int|string,mixed> $params */
    public static function run(string $sql, array $params = []): PDOStatement
    {
        try {
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute($params);
        } catch (\PDOException $e) {
            // The server closed the connection (idle too long, or restarted) before the statement reached it:
            // open a new one and send it again. Not inside a transaction: its earlier statements are gone with it.
            if (self::$pdo === null || self::$pdo->inTransaction() || !self::lost($e)) {
                throw $e;
            }
            self::reconnect();
            $stmt = self::pdo()->prepare($sql);
            $stmt->execute($params);
        }
        return $stmt;
    }

    /** @return list<array<string,mixed>> */
    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function val(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    /** @param array<string,mixed> $data */
    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO `%s` (%s) VALUES (%s)',
            $table,
            implode(',', array_map(static fn ($c) => "`$c`", $cols)),
            implode(',', array_fill(0, count($cols), '?'))
        );
        self::run($sql, array_values($data));
        return (int) self::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(string $table, array $data, string $where, array $params = []): int
    {
        $set = implode(',', array_map(static fn ($c) => "`$c` = ?", array_keys($data)));
        return self::run("UPDATE `$table` SET $set WHERE $where", [...array_values($data), ...$params])->rowCount();
    }

    /** Builds "?,?,?" for IN () lists. */
    public static function in(array $values): string
    {
        return implode(',', array_fill(0, max(1, count($values)), '?'));
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        try {
            $pdo->beginTransaction();
        } catch (\PDOException $e) {
            if (!self::lost($e)) {
                throw $e;
            }
            self::reconnect();
            $pdo = self::pdo();
            $pdo->beginTransaction();
        }
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            try {
                $pdo->rollBack();
            } catch (\PDOException $r) {
                if (!self::lost($r, true)) {
                    throw $r;
                }
                // The connection went with its transaction (nothing of it was saved): the next statement gets a new one.
                try {
                    self::reconnect();
                } catch (\Throwable) {
                    self::$pdo = null;
                }
            }
            throw $e;
        }
    }
}
