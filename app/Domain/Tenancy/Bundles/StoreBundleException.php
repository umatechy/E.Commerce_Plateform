<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Bundles;

use RuntimeException;

/** ADR-006 §3.4: a store bundle could not be made, read or imported. The message says why, plainly. */
final class StoreBundleException extends RuntimeException {}
