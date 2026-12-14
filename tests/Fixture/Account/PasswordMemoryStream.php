<?php

declare(strict_types=1);

namespace App\Tests\Fixture\Account;

/**
 * Supplies readable bytes and file metadata entirely in memory
 */
final class PasswordMemoryStream
{
    public mixed $context;

    private int $offset = 0;

    /**
     * Reports a regular file only for the regular fixture path
     *
     * @return array{mode: int}
     */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => str_ends_with($path, '/regular') ? 0100000 : 0040000];
    }

    /**
     * Opens either fixture path so only the adapter's guard can reject the non-file
     */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /**
     * Returns up to the requested bytes from the fixture
     */
    public function stream_read(int $count): string
    {
        $bytes = substr(str_repeat('x', 4096), $this->offset, $count);
        $this->offset += strlen($bytes);

        return $bytes;
    }

    /**
     * Reports whether the fixture bytes have been consumed
     */
    public function stream_eof(): bool
    {
        return $this->offset >= 4096;
    }
}
