<?php

declare(strict_types=1);

use SlotProof\SlotProof;

require __DIR__ . '/race.php';

$slots = new SlotProof(connectLocal());
echo $slots->reserve(
    $argv[1],
    $argv[2],
    'room-2',
    new DateTimeImmutable(START),
    new DateTimeImmutable(END),
), PHP_EOL;
