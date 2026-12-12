# SlotProof

**Find free times, book a resource and handle retries without double-booking.** SlotProof is a PHP library for applications that schedule rooms, workshop bays or individual appointments. PostgreSQL enforces the no-overlap rule even when different services write to the same database.

## Add it to a PHP application

Requires PHP 8.3+, PDO with `pdo_pgsql` and PostgreSQL 16+ with `btree_gist`. Install directly from this repository and commit your Composer lock file.

```sh
composer config repositories.slotproof vcs https://github.com/sysantonio/slotproof.git
composer require sysantonio/slotproof:dev-main
```

Apply the [schema](schema.sql) once. The [integration guide](docs/integration.md) includes a Laravel migration, an HTTP handler and the distinction between a retry and a new request.

```php
use SlotProof\SlotProof;

require 'vendor/autoload.php';

$slots = new SlotProof($pdo);
$zone = new DateTimeZone('Europe/Madrid');
$open = new DateTimeImmutable('2030-06-03 09:00', $zone);
$close = new DateTimeImmutable('2030-06-03 13:00', $zone);

// A 45-minute service can start every 15 minutes.
$times = $slots->availability('shop-a', 'lift-2', $open, $close, 45, 15);

if ($times) {
    $visit = $times[0];
    $state = $slots->reserve('shop-a', 'request-42', 'lift-2', $visit['start'], $visit['end']);
}
```

Availability is a snapshot. Only a `booked` result confirms a slot. Reuse the same key if the response is lost. A new choice needs a new key. To release the interval, call `$slots->cancel('shop-a', 'request-42')`.

## Verify concurrent writes

Eight PHP processes compete for one room using separate PostgreSQL connections. Run the integration suite with Docker Compose v2.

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

## Boundaries

The model assumes capacity one per resource. Authentication, tenant authorization, calendar rules and retention of request keys are application decisions. Searches support up to 31 elapsed days and 2,048 candidate times. Use the race harness only with a disposable test database.

[Integration tests](tests/run.php) · [Demo](demo.php) · [CI results](https://github.com/sysantonio/slotproof/actions)
