<?php

declare(strict_types=1);

use SlotProof\SlotProof;

require __DIR__ . '/examples/race.php';

$db = connectLocal();
$slots = new SlotProof($db);
$tenant = 'demo-' . bin2hex(random_bytes(8));
$from = new DateTimeImmutable(START);
$until = new DateTimeImmutable(END);
$keys = array_map(fn ($id) => "request-$id", range(1, 8));

echo "Room 2, 10:00–11:00 UTC. Waiting for eight concurrent writers…\n";
$results = race($db, $tenant, $keys);
$counts = array_count_values($results);
if (($counts['booked'] ?? 0) !== 1 || ($counts['unavailable'] ?? 0) !== 7) {
    throw new RuntimeException('Unexpected allocation results');
}
$winner = $keys[array_search('booked', $results, true)];
$loser = $keys[array_search('unavailable', $results, true)];
echo "1 booked ($winner), 7 unavailable\n";

$reserve = fn (string $org, string $key) => $slots->reserve($org, $key, 'room-2', $from, $until);
echo "Replay winner          ", $reserve($tenant, $winner), "\n";
echo "Same key, other tenant ", $reserve("$tenant-b", $winner), "\n";
$slots->cancel($tenant, $winner);
echo "Replay after cancel    ", $reserve($tenant, $winner), "\n";
echo "Replay previous loser  ", $reserve($tenant, $loser), "\n";
echo "New attempt, new key   ", $reserve($tenant, 'next'), "\n";
