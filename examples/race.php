<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/SlotProof.php';

const START = '2030-06-01T10:00:00Z';
const END = '2030-06-01T11:00:00Z';

function connectLocal(): PDO
{
    $host = getenv('PGHOST') ?: '127.0.0.1';
    $port = getenv('PGPORT') ?: '5432';
    $db = getenv('PGDATABASE') ?: 'slotproof';
    if ($host !== '127.0.0.1' || !ctype_digit($port) || !preg_match('/^\w+$/D', $db)) {
        throw new RuntimeException('Use PGHOST=127.0.0.1, a numeric port and a simple database name');
    }

    // libpq honours PGHOSTADDR even if the DSN specifies a host.
    putenv('PGHOSTADDR=127.0.0.1');
    $pdo = new PDO(
        "pgsql:host=$host;port=$port;dbname=$db;connect_timeout=5",
        getenv('PGUSER') ?: 'postgres',
        getenv('PGPASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false],
    );
    $pdo->exec("SET statement_timeout = '30s'");
    return $pdo;
}

/**
 * The controller holds a table lock until PostgreSQL reports all contenders
 * blocked inside reserve(). Use a dedicated test database, never a shared one.
 *
 * @param list<string> $keys
 * @return list<string>
 */
function race(PDO $gate, string $tenant, array $keys): array
{
    $children = [];
    $outcomes = [];
    $gate->beginTransaction();

    try {
        $gate->exec('LOCK TABLE slotproof_reservations IN SHARE MODE');
        foreach ($keys as $key) {
            $child = proc_open(
                [PHP_BINARY, __DIR__ . '/worker.php', $tenant, $key],
                [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR],
                $pipes,
            );
            if ($child === false) {
                throw new RuntimeException('Could not start worker');
            }
            $children[] = [$child, $pipes[1]];
        }

        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $waiting = (int) $gate->query(<<<'SQL'
                SELECT count(DISTINCT pid) FROM pg_locks
                WHERE relation = 'slotproof_reservations'::regclass
                  AND mode = 'RowExclusiveLock' AND NOT granted
                  AND pg_backend_pid() = ANY(pg_blocking_pids(pid))
                SQL)->fetchColumn();

            if ($waiting === count($keys)) {
                break;
            }
            if (hrtime(true) >= $deadline) {
                throw new RuntimeException("Race barrier timed out with $waiting contenders");
            }
            usleep(10_000);
        } while (true);
        $gate->commit();

        $deadline = hrtime(true) + 45_000_000_000;
        foreach ($children as $i => [$child, $pipe]) {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException('Workers exceeded the deadline');
            }
            $read = [$pipe];
            $write = $except = null;
            if (stream_select($read, $write, $except, (int) ceil($remaining / 1e9)) !== 1) {
                throw new RuntimeException("Worker $i timed out");
            }
            $line = fgets($pipe);
            if ($line === false) {
                throw new RuntimeException("Worker $i exited without a result");
            }
            $outcomes[] = trim($line);
        }
        return $outcomes;
    } finally {
        if ($gate->inTransaction()) {
            $gate->rollBack();
        }
        foreach ($children as [$child, $pipe]) {
            fclose($pipe);
            if (count($outcomes) !== count($keys)) {
                proc_terminate($child);
            }
            proc_close($child);
        }
    }
}
