<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown when a disabled account may not be restored (message is safe to show to an admin).
 */
final class AccountRestoreRefused extends RuntimeException {}
