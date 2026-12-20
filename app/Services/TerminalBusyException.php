<?php
declare(strict_types=1);

namespace App\Services;

/** A different worker holds this terminal's database lock. No network error occurred. */
final class TerminalBusyException extends \RuntimeException
{
}
