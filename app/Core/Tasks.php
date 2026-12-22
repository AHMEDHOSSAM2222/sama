<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Lets one program talk to several terminals at once: each has its own task (a Fiber), and while one waits for its
 * terminal (ZkClient::await()) the others go on. A terminal that is slow, has a big memory or is switched off holds up
 * nobody else.
 */
final class Tasks
{
    /** @var array<int|string, array{0:\Fiber, 1:resource|null, 2:float, 3:bool}> task, socket it waits for, until when, to write */
    private array $tasks = [];

    public function start(int|string $key, \Closure $fn): void
    {
        $this->tasks[$key] = [new \Fiber($fn), null, 0.0, false];
    }

    public function has(int|string $key): bool
    {
        return isset($this->tasks[$key]);
    }

    /** Ends a task where it waits. */
    public function stop(int|string $key): void
    {
        unset($this->tasks[$key]);
    }

    /** Runs the tasks that can go on, waiting at most $seconds for one. What goes wrong in a task is thrown here, and the task has ended. */
    public function step(float $seconds): void
    {
        $until = microtime(true) + $seconds;
        $read = $write = [];
        foreach ($this->tasks as $key => [, $sock, $end, $toWrite]) {
            $until = min($until, $end);
            if ($sock !== null && $toWrite) {
                $write[$key] = $sock;
            } elseif ($sock !== null) {
                $read[$key] = $sock;
            }
        }
        $left = max(0.0, $until - microtime(true));
        $ready = [];
        if ($read || $write) {
            $ready = self::select($read, $write, $left);
        } else {
            usleep((int) ($left * 1e6));
        }
        foreach ($this->tasks as $key => [$fiber, , $end]) {
            $hit = isset($ready[$key]);
            if (!$hit && microtime(true) < $end) {
                continue;
            }
            unset($this->tasks[$key]);
            $next = $fiber->isStarted() ? $fiber->resume($hit) : $fiber->start();
            if (!$fiber->isTerminated()) {
                $this->tasks[$key] = [$fiber, ...$next];
            }
        }
    }

    /** @return array<int|string, true> the keys of the sockets that are ready */
    private static function select(array $read, array $write, float $seconds): array
    {
        $failed = $write;   // Windows reports a connection that failed here, not as ready to write
        $n = @stream_select($read, $write, $failed, (int) $seconds, (int) (($seconds - (int) $seconds) * 1e6));
        if ($n === false) {
            usleep(20_000);
            return [];
        }
        return $n > 0 ? array_fill_keys([...array_keys($read), ...array_keys($write), ...array_keys($failed)], true) : [];
    }
}
