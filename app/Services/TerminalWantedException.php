<?php
declare(strict_types=1);

namespace App\Services;

/** Somebody pressed a button that needs the terminal while live punches were received from it. Nothing went wrong. */
final class TerminalWantedException extends \Exception
{
}
