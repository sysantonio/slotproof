<?php

declare(strict_types=1);

use SlotProof\KeyConflict;
use SlotProof\SlotProof;

require __DIR__ . '/../examples/race.php';

function expect(mixed $expected, mixed $actual, string $case): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            "$case expected " . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
    echo "ok  $case\n";
}

$db = connectLocal();
$slots = new SlotProof($db);
$tenant = 'test-' . bin2hex(random_bytes(8));
$start = new DateTimeImmutable(START);
$end = new DateTimeImmutable(END);
$reserve = fn (string $key) => $slots->reserve($tenant, $key, 'room-2', $start, $end);

$keys = array_map(fn ($i) => "key-$i", range(1, 8));
$results = race($db, $tenant, $keys);
$counts = array_count_values($results);
expect(1, $counts['booked'] ?? 0, 'eight concurrent requests produce one winner');
expect(7, $counts['unavailable'] ?? 0, 'all other contenders record an unavailable slot');
$winner = $keys[array_search('booked', $results, true)];
$loser = $keys[array_search('unavailable', $results, true)];

expect('booked', $reserve($winner), 'replay returns the original allocation');
$offset = new DateTimeZone('+02:00');
expect(
    'booked',
    $slots->reserve($tenant, $winner, 'room-2', $start->setTimezone($offset), $end),
    'matching instants with different UTC offsets are equivalent',
);

try {
    $slots->reserve($tenant, $winner, 'room-3', $start, $end);
    throw new RuntimeException('Expected a payload conflict');
} catch (KeyConflict) {
    echo "ok  changed resource under the same key is rejected\n";
}

try {
    $slots->reserve($tenant, 'zero', 'room-2', $start, $start);
    throw new RuntimeException('Expected an invalid interval');
} catch (InvalidArgumentException) {
    echo "ok  zero length intervals are rejected\n";
}

expect(
    'unavailable',
    $slots->reserve($tenant, 'edge', 'room-2', $end->modify('-1 microsecond'), $end->modify('+1 hour')),
    'one microsecond of overlap conflicts',
);
expect(
    'booked',
    $slots->reserve($tenant, 'adjacent', 'room-2', $end, $end->modify('+1 hour')),
    'touching half-open intervals are allowed',
);
expect('booked', $slots->reserve($tenant, 'parallel', 'room-3', $start, $end), 'separate room');
expect('booked', $slots->reserve("$tenant-b", $winner, 'room-2', $start, $end), 'separate tenant');

// Bypass the library entirely. The database must still reject overlap.
try {
    $stmt = $db->prepare(<<<'SQL'
        INSERT INTO slotproof_reservations
            (tenant, request_key, resource, starts_at, ends_at, state)
        VALUES (?, 'direct', 'room-2', ?, ?, 'booked')
        SQL);
    $stmt->execute([$tenant, START, END]);
    throw new RuntimeException('Direct insert bypassed the database invariant');
} catch (PDOException $error) {
    expect('23P01', $error->getCode(), 'raw SQL cannot double-book the room');
}

expect(false, $slots->cancel($tenant, $loser), 'a rejected request cannot release a slot');
expect(true, $slots->cancel($tenant, $winner), 'cancellation succeeds');
expect(true, $slots->cancel($tenant, $winner), 'repeated cancellation succeeds');
expect('cancelled', $reserve($winner), 'cancelled key stays cancelled');
expect('unavailable', $reserve($loser), 'old rejection stays rejected after vacancy');
expect('booked', $reserve('replacement'), 'fresh key can acquire the vacancy');
expect('booked', $slots->reserve("$tenant-b", $winner, 'room-2', $start, $end), 'other tenant unchanged');

$same = array_fill(0, 8, 'same-key');
expect(array_fill(0, 8, 'booked'), race($db, "$tenant-c", $same), 'eight retries agree');
$count = $db->prepare('SELECT count(*) FROM slotproof_reservations WHERE tenant = ?');
$count->execute(["$tenant-c"]);
expect(1, (int) $count->fetchColumn(), 'eight retries persist one decision');

// Search a three-hour opening window around an existing one-hour booking.
$org = "$tenant-grid";
$open = $start->modify('-1 hour');
$close = $end->modify('+1 hour');
$search = fn (string $owner, string $room) => $slots->availability($owner, $room, $open, $close, 60, 30);
$times = fn (array $items) => array_map(fn ($item) => $item['start']->format('H:i'), $items);

$before = $search($org, 'lift');
expect(['09:00', '09:30', '10:00', '10:30', '11:00'], $times($before), 'step can be shorter than duration');
expect('booked', $slots->reserve($org, 'visit', 'lift', $start, $end), 'book one search result');
$free = $search($org, 'lift');
expect(['09:00', '11:00'], $times($free), 'both adjacent slots survive, partial overlaps disappear');
expect('12:00', $free[1]['end']->format('H:i'), 'last interval may end exactly at closing time');
expect(5, count($search("$org-b", 'lift')), 'search is scoped to a tenant');
expect(5, count($search($org, 'bay')), 'search is scoped to a resource');
expect(
    'unavailable',
    $slots->reserve($org, 'stale', 'lift', $before[2]['start'], $before[2]['end']),
    'a stale search result cannot bypass the database constraint',
);
$slots->cancel($org, 'visit');
expect(5, count($search($org, 'lift')), 'cancelling releases availability despite the rejected attempt');
expect([], $slots->availability($org, 'lift', $start, $end, 61), 'no partial slot beyond closing time');
expect(
    ['10:00'],
    $times($slots->availability($org, 'lift', $start, $end->modify('-1 microsecond'), 30)),
    'default step equals duration and closing precision is respected',
);

$madrid = new DateTimeZone('Europe/Madrid');
$dst = $slots->availability(
    $org, 'lift',
    new DateTimeImmutable('2024-03-31 01:30', $madrid),
    new DateTimeImmutable('2024-03-31T02:00:00Z'),
    30,
);
expect(['01:30', '03:00', '03:30'], $times($dst), 'elapsed slots skip the missing local hour');
expect('03:00+02:00', $dst[0]['end']->format('H:iP'), 'returned end carries the new UTC offset');

foreach ([
    'empty window' => [$start, 30, 30],
    'inverted window' => [$open, 30, 30],
    'window over 31 days' => [$start->modify('+32 days'), 60, 60],
    'excessive grid' => [$start->modify('+2049 minutes'), 1, 1],
    'zero duration' => [$end, 0, 30],
    'negative step' => [$end, 30, -1],
    'excessive duration' => [$end, 1441, 30],
    'excessive step' => [$end, 30, 1441],
] as $name => [$limit, $duration, $step]) {
    try {
        $slots->availability($org, 'lift', $start, $limit, $duration, $step);
        throw new RuntimeException("Expected validation failure for $name");
    } catch (InvalidArgumentException) {
        echo "ok  rejected $name\n";
    }
}

$autumn = $slots->availability(
    $org, 'lift',
    (new DateTimeImmutable('2024-10-27T00:00:00Z'))->setTimezone($madrid),
    new DateTimeImmutable('2024-10-27T02:00:00Z'),
    60,
);
expect(
    ['02:00+02:00', '02:00+01:00'],
    array_map(fn ($slot) => $slot['start']->format('H:iP'), $autumn),
    'the two occurrences of the repeated hour remain distinguishable',
);

try {
    $slots->availability($org, str_repeat('x', 129), $start, $end, 30);
    throw new RuntimeException('Expected an invalid resource');
} catch (InvalidArgumentException) {
    echo "ok  rejected oversized resource ID\n";
}
