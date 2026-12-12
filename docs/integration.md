# Add SlotProof to an existing application

## Install and migrate

Use PHP 8.3+, PDO with `pdo_pgsql`, and PostgreSQL 16+. From a project with a `composer.json`, register the Git repository and install its main branch.

```sh
composer config repositories.slotproof vcs https://github.com/sysantonio/slotproof.git
composer require sysantonio/slotproof:dev-main
```

Commit your application's `composer.lock` to pin the reviewed revision. Copy the SQL into your migration history so later upgrades cannot change an old migration. For an initial setup, with PostgreSQL connection variables pointing to the target database, run the following once.

```sh
psql -v ON_ERROR_STOP=1 --single-transaction -f vendor/sysantonio/slotproof/schema.sql
```

Alternatively, include the same SQL in a Laravel migration. Run **one** installation path per database. First copy the file to `database/sql/slotproof-v1.sql` and commit it. In a new migration, use the following method.

```php
public function up(): void
{
    $sql = file_get_contents(database_path('sql/slotproof-v1.sql'));
    if ($sql === false) {
        throw new RuntimeException('Missing SlotProof schema');
    }
    \Illuminate\Support\Facades\DB::connection('pgsql')->unprepared($sql);
}
```

The migration role needs permission to install `btree_gist` or an administrator must install it beforehand. The application role needs SELECT, INSERT and UPDATE on `slotproof_reservations`. Use the same trusted PostgreSQL search path for both roles. Dropping this table would discard reservations and idempotency history.

## Offer times, then confirm

This example uses the libpq environment variables `PGHOST`, `PGPORT`, `PGDATABASE`, `PGUSER` and `PGPASSWORD`. In a Laravel service, replace the PDO construction with `DB::connection('pgsql')->getPdo()`. Call `reserve()` outside any surrounding database transaction.

```php
use SlotProof\SlotProof;

require 'vendor/autoload.php';

$pdo = new PDO('pgsql:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$slots = new SlotProof($pdo);
$zone = new DateTimeZone('Europe/Madrid');
$opening = new DateTimeImmutable('2030-06-03 09:00', $zone);
$closing = new DateTimeImmutable('2030-06-03 13:00', $zone);

foreach ($slots->availability('shop-a', 'lift-2', $opening, $closing, 45, 15) as $slot) {
    echo $slot['start']->format(DATE_ATOM), ' to ', $slot['end']->format(DATE_ATOM), PHP_EOL;
}
```

This offers 45-minute visits starting every 15 minutes. The grid starts exactly at the opening instant. Results use the opening timezone and contain only complete visits. Durations and steps are elapsed minutes from 1 to 1,440. Omitting the step uses the duration. Split large searches into opening windows of at most 31 elapsed days and 2,048 candidate starts. A search is one read-only snapshot. A different client can book a result before confirmation.

## Confirm in an HTTP handler

Use nonblank UTF-8 identifiers of up to 128 characters. Authenticate first. Resolve the tenant from the session, authorize access to the resource and check the selected time against your own opening hours and service duration. Parse timestamps with explicit offsets. Pass an opaque client-generated idempotency key that stays the same across retries. If users may choose arbitrary keys, scope them to the authenticated caller within the tenant.

```php
use SlotProof\KeyConflict;
use SlotProof\SlotProof;

function confirm(
    SlotProof $slots,
    string $tenant,
    string $key,
    string $resource,
    DateTimeImmutable $start,
    DateTimeImmutable $end,
): array {
    try {
        $state = $slots->reserve($tenant, $key, $resource, $start, $end);
    } catch (KeyConflict) {
        return [409, ['error' => 'key_conflict']];
    } catch (InvalidArgumentException) {
        return [422, ['error' => 'invalid_reservation']];
    }

    return [$state === 'booked' ? 200 : 409, ['state' => $state]];
}
```

In Laravel, return `response()->json($body, $status)` after destructuring the result as `[$status, $body]`. A rejected request stays rejected. Use a new key for a new attempt and the original key if the response was lost. Database errors must propagate to the application's error handler.

Authorize ownership before calling `$slots->cancel($tenant, $key)`. A successful cancellation frees the interval. Retrying that same reservation returns `cancelled`. Keep customer details, opening hours, price data and notification delivery in your application.
