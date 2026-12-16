<?php

declare(strict_types=1);

namespace Tests\Support;

use SessionHandlerInterface;

/**
 * A session handler that counts every time it is asked for anything.
 */
final class CountingSessionHandler implements SessionHandlerInterface
{
    public int $calls = 0;

    public function close(): bool
    {
        $this->calls++;

        return true;
    }

    public function destroy(string $id): bool
    {
        $this->calls++;

        return true;
    }

    public function gc(int $max_lifetime): int
    {
        $this->calls++;

        return 0;
    }

    public function open(string $path, string $name): bool
    {
        $this->calls++;

        return true;
    }

    public function read(string $id): string
    {
        $this->calls++;

        return '';
    }

    public function write(string $id, string $data): bool
    {
        $this->calls++;

        return true;
    }
}
