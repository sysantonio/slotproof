# SlotProof

**Eight PHP processes try to book the same room for the same hour. Exactly one should succeed.** What happens when the winning client loses its response, retries the request or cancels later?

SlotProof is a small reservation engine for PHP 8.3 and PostgreSQL 16. It lets you reproduce each case with live database connections, including a direct SQL write that bypasses the application.

## Run the race

Run these commands with Docker Compose v2.

```sh
git clone https://github.com/sysantonio/slotproof.git
cd slotproof
docker compose up --build --exit-code-from check
docker compose down
```

The database runs in memory-backed storage. The containers share a network namespace with no published ports. Each run starts with an empty database.

| Experiment | Expected outcome |
| --- | --- |
| Eight distinct requests for the same interval | One booking and seven rejections |
| Eight simultaneous retries with the same key | Eight matching answers, one stored decision |
| Adjacent bookings at 11:00 | Both succeed |
| Move the second start back one microsecond | Overlap rejected |
| Cancel, then replay the original request | Still cancelled |
| Repeat the original losing request after cancellation | Still unavailable. A fresh attempt needs a new key. |

The [test harness](examples/race.php) checks PostgreSQL's lock table to verify that all eight workers are waiting before releasing them together. The library itself never takes that table lock.

## Where the guarantee lives

A primary key answers “Have I handled this request before?” A separate [exclusion constraint](schema.sql) answers “Can this interval be booked?”

```sql
EXCLUDE USING gist (
    tenant WITH =,
    resource WITH =,
    tstzrange(starts_at, ends_at, '[)') WITH &&
) WHERE (state = 'booked')
```

The [PHP transaction](src/SlotProof.php) claims an idempotency key first. A savepoint lets it preserve a rejected decision when two bookings overlap. The [design notes](docs/design.md) explain deadlock retries and the semantics of cancellation.

## Use from PHP

Apply `schema.sql` once in a dedicated PostgreSQL database with permission to install `btree_gist`. Supply a PDO connection with exception mode enabled.

```php
use SlotProof\SlotProof;

require 'src/SlotProof.php';

$slots = new SlotProof($pdo);
$from = new DateTimeImmutable('2030-06-01T10:00:00Z');
$to = $from->modify('+1 hour');

$slots->reserve('shop-a', 'req-1', 'lift-2', $from, $to); // booked
$slots->reserve('shop-a', 'req-2', 'lift-2', $from, $to); // unavailable
$slots->cancel('shop-a', 'req-1');
$slots->reserve('shop-a', 'req-1', 'lift-2', $from, $to); // cancelled
```

The model assumes capacity one per resource. Authentication, tenant authorization, calendar rules and retention of request keys are application decisions. Use the race harness only with a disposable test database.

[Integration tests](tests/run.php) · [Demo](demo.php) · [CI results](https://github.com/sysantonio/slotproof/actions)
