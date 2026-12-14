<?php

declare(strict_types=1);

namespace SlotProof;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use Throwable;

// Also support loading the library directly without Composer.
require_once __DIR__ . '/KeyConflict.php';

final class SlotProof
{
    public function __construct(private readonly PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('PDO exception mode is required');
        }
    }

    /**
     * Return free half-open intervals in the start timezone, ordered by instant.
     * Results are advisory. Only reserve() can allocate a candidate.
     *
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable}>
     */
    public function availability(
        string $tenant,
        string $resource,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
        int $durationMinutes,
        ?int $stepMinutes = null,
    ): array {
        self::checkIds($tenant, $resource);
        $stepMinutes ??= $durationMinutes;
        if (min($durationMinutes, $stepMinutes) < 1 || max($durationMinutes, $stepMinutes) > 1440) {
            throw new InvalidArgumentException('Duration and step must be between 1 and 1440 minutes');
        }

        // Use elapsed minutes across daylight-saving transitions.
        $utc = new DateTimeZone('UTC');
        $origin = $start->setTimezone($utc);
        $limit = $end->setTimezone($utc);
        if ($origin >= $limit || $limit > $origin->modify('+31 days')) {
            throw new InvalidArgumentException('Expected a positive window of at most 31 days');
        }
        $firstEnd = $origin->modify("+$durationMinutes minutes");
        if ($firstEnd > $limit) {
            return [];
        }
        $maxOffset = 2048 * $stepMinutes;
        if ($firstEnd->modify("+$maxOffset minutes") <= $limit) {
            throw new InvalidArgumentException('Narrow the window to at most 2048 candidates');
        }

        // Fetch grid positions to avoid relying on the connection's date format.
        $query = $this->db->prepare(<<<'SQL'
            SELECT position_id - 1
            FROM generate_series(
                CAST(? AS timestamptz), CAST(? AS timestamptz),
                make_interval(mins => CAST(? AS integer))
            ) WITH ORDINALITY AS grid(slot_start, position_id)
            WHERE NOT EXISTS (
                SELECT 1 FROM slotproof_reservations
                WHERE tenant = ? AND resource = ? AND state = 'booked'
                  AND tstzrange(starts_at, ends_at, '[)') &&
                      tstzrange(slot_start, slot_start + make_interval(mins => CAST(? AS integer)), '[)')
            )
            ORDER BY position_id
            SQL);
        $query->execute([
            $origin->format('Y-m-d H:i:s.uP'),
            $limit->modify("-$durationMinutes minutes")->format('Y-m-d H:i:s.uP'),
            $stepMinutes, $tenant, $resource, $durationMinutes,
        ]);

        $zone = $start->getTimezone();
        $slots = [];
        while (($position = $query->fetchColumn()) !== false) {
            $offset = (int) $position * $stepMinutes;
            $slots[] = [
                'start' => $origin->modify("+$offset minutes")->setTimezone($zone),
                'end' => $firstEnd->modify("+$offset minutes")->setTimezone($zone),
            ];
        }
        return $slots;
    }

    /** @return 'booked'|'unavailable'|'cancelled' */
    public function reserve(
        string $tenant,
        string $key,
        string $resource,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
    ): string {
        self::checkIds($tenant, $key, $resource);
        if ($start >= $end) {
            throw new InvalidArgumentException('Expected a positive interval');
        }

        $utc = new DateTimeZone('UTC');
        $from = $start->setTimezone($utc)->format('Y-m-d H:i:s.uP');
        $until = $end->setTimezone($utc)->format('Y-m-d H:i:s.uP');

        if ($this->db->inTransaction()) {
            throw new LogicException('reserve() must own its transaction');
        }

        for ($attempt = 1; ; $attempt++) {
            $this->db->beginTransaction();
            try {
                $this->db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $state = $this->decide($tenant, $key, $resource, $from, $until);
                $this->db->commit();
                return $state;
            } catch (Throwable $error) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                // Concurrent GiST checks or lock waits can abort a transaction.
                // Replay only aborted transactions with bounded full-jitter backoff.
                if (
                    $attempt >= 5 || !($error instanceof PDOException)
                    || !in_array($error->getCode(), ['40P01', '40001', '55P03'], true)
                ) {
                    throw $error;
                }
                usleep(random_int(1000, min(50000, 2000 * (1 << ($attempt - 1)))));
            }
        }
    }

    private function decide(
        string $tenant,
        string $key,
        string $resource,
        string $from,
        string $until,
    ): string {
        // First own the idempotency key, without competing for the interval.
        $insert = $this->db->prepare(<<<'SQL'
            INSERT INTO slotproof_reservations
                (tenant, request_key, resource, starts_at, ends_at, state)
            VALUES (?, ?, ?, ?, ?, 'unavailable')
            ON CONFLICT (tenant, request_key) DO NOTHING
            RETURNING request_key
            SQL);
        $insert->execute([$tenant, $key, $resource, $from, $until]);

        if ($insert->fetchColumn() === false) {
            // A fresh statement sees the winning transaction at READ COMMITTED.
            $replay = $this->db->prepare(<<<'SQL'
                SELECT state FROM slotproof_reservations
                WHERE tenant = ? AND request_key = ?
                    AND resource = ? AND starts_at = ? AND ends_at = ?
                SQL);
            $replay->execute([$tenant, $key, $resource, $from, $until]);
            $state = $replay->fetchColumn();
            if ($state === false) {
                throw new KeyConflict('This key already identifies a different reservation');
            }
            return $state;
        }

        // Serialize allocation per (tenant, resource) with a bounded lock_timeout and 64-bit key
        // so concurrent GiST checks do not deadlock or wait indefinitely.
        // The EXCLUDE USING gist constraint still enforces zero-overlap at the database level.
        $this->db->exec("SET LOCAL lock_timeout = '2s'");
        $lock = $this->db->prepare("SELECT pg_advisory_xact_lock(hashtextextended('slotproof:' || length(?::text) || ':' || ?::text || ':' || ?::text, 0))");
        $lock->execute([$tenant, $tenant, $resource]);

        // Only the transition to booked participates in the exclusion constraint.
        $this->db->exec('SAVEPOINT allocate_slot');
        try {
            $allocate = $this->db->prepare(<<<'SQL'
                UPDATE slotproof_reservations SET state = 'booked'
                WHERE tenant = ? AND request_key = ?
                SQL);
            $allocate->execute([$tenant, $key]);
            return 'booked';
        } catch (PDOException $error) {
            if ($error->getCode() !== '23P01') {
                throw $error;
            }
            $this->db->exec('ROLLBACK TO SAVEPOINT allocate_slot');
            return 'unavailable';
        }
    }

    /** Cancellation is idempotent and never frees another request's slot. */
    public function cancel(string $tenant, string $key): bool
    {
        self::checkIds($tenant, $key);
        $cancel = $this->db->prepare(<<<'SQL'
            UPDATE slotproof_reservations SET state = 'cancelled'
            WHERE tenant = ? AND request_key = ? AND state IN ('booked', 'cancelled')
            SQL);
        $cancel->execute([$tenant, $key]);
        return $cancel->rowCount() === 1;
    }

    private static function checkIds(string ...$ids): void
    {
        foreach ($ids as $id) {
            if (trim($id) === '' || preg_match('/\A[^\x00]{1,128}\z/u', $id) !== 1) {
                throw new InvalidArgumentException('Expected a nonblank UTF-8 ID of at most 128 characters');
            }
        }
    }
}
