# When two clients reserve the same room

Each resource has capacity one within a tenant. A reservation occupies a half-open interval `[start, end)`. A meeting ending at 11:00 leaves room for one starting at 11:00. Both endpoints are instants stored as `timestamptz`, with microsecond precision.

## Two constraints answer different questions

The primary key `(tenant, request_key)` identifies a single command. A partial GiST exclusion constraint covers only booked rows. PostgreSQL rejects a pair of rows when tenant and resource are equal **and** their time ranges overlap. The [direct SQL test](../tests/run.php) bypasses the library to verify this invariant.

A read followed by an insert would let both clients observe a free interval. Instead, [reserve()](../src/SlotProof.php) performs the following in one transaction.

1. Insert a provisional `unavailable` row. This acquires the command key without claiming the interval. No other session can see this provisional state.
2. If another transaction owns the key, the insert waits for it. A fresh statement at READ COMMITTED reads the committed result. Different resource or timestamps raise `KeyConflict`.
3. For a new key, set a savepoint and transition the row to `booked`. An exclusion violation (`23P01`) rolls back only the transition. The rejected request keeps its key.
4. Commit before returning. A worker that loses its connection around commit can retry using the same key. Concurrent index checks can deadlock. The library retries aborted transactions up to five attempts for `40P01` and `40001`, with small randomized delays.

The supplied schema has one exclusion constraint. Adding a second one requires revisiting the SQLSTATE mapping.

## What replay means

| Current state | Same key and payload | Cancel | New competing key |
| --- | --- | --- | --- |
| booked | booked | true, releases this slot | unavailable |
| unavailable | unavailable | false | competes afresh |
| cancelled | cancelled | true, remains cancelled | competes afresh |

Cancellation updates by tenant and key. A late cancellation cannot release the replacement booking. A cancellation of an unknown or still uncommitted key can return false. Requests retain their keys indefinitely, including rejected and cancelled ones.

## Reproducing contention

The [race harness](../examples/race.php) takes a SHARE table lock on a dedicated test database. Each worker starts a separate PHP process and database connection. The controller queries PostgreSQL's lock manager until all eight writers are blocked on the table. It releases them together or fails after ten seconds. This verifies actual contention without depending on process startup timing. The table lock exists only in the test harness.

The demo and tests leave uniquely prefixed synthetic rows in the database. Use a disposable local database. The library expects a trusted caller to authenticate the tenant, authorize cancellation, handle calendar time zones and cap request volume. Tenant scoping protects the booking invariant. Access control belongs to the caller.
