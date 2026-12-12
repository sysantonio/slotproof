<?php

declare(strict_types=1);

namespace SlotProof;

use RuntimeException;

/** A tenant reused a request key with different reservation parameters. */
final class KeyConflict extends RuntimeException {}
