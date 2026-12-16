<?php

namespace Spatie\Backup\Tests\TestSupport;

class ChunkedFileStreamWrapper
{
    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $handle;

    public static function wrap(callable $callback): mixed
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);

        try {
            return $callback();
        } finally {
            stream_wrapper_restore('file');
        }
    }

    private static function native(callable $callback): mixed
    {
        stream_wrapper_restore('file');

        try {
            return $callback();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }
    }

    public function stream_open(string $path, string $mode): bool
    {
        $this->handle = self::native(fn () => fopen($path, $mode)) ?: null;

        return $this->handle !== null;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, min($count, 8192));
    }

    public function stream_write(string $data): int|false
    {
        return fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_tell(): int|false
    {
        return ftell($this->handle);
    }

    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }

    public function stream_close(): void
    {
        fclose($this->handle);
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return self::native(fn () => @stat($path));
    }
}
