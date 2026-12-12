<?php

declare(strict_types=1);

namespace SlotProof;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class KeyConflict extends RuntimeException {}

final class SlotProof
{
    public function __construct(private readonly PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new InvalidArgumentException('PDO exception mode is required');
        }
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
                // Concurrent GiST checks can deadlock. Replay only aborted transactions.
                if (
                    $attempt >= 5 || !($error instanceof PDOException)
                    || !in_array($error->getCode(), ['40P01', '40001'], true)
                ) {
                    throw $error;
                }
                usleep(random_int(1000, 5000) * $attempt);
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
            if (trim($id) === '' || str_contains($id, "\0")) {
                throw new InvalidArgumentException('IDs must be nonblank and contain no null bytes');
            }
        }
    }
}
