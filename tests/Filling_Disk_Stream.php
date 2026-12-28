<?php

namespace AdaRemediationClient\Tests;

/**
 * A stream that takes a set number of bytes and then no more, like a disk that fills up.
 */
class Filling_Disk_Stream
{
    public static int $room = 0;

    /** @var resource|null Set by PHP; declared so it is not a dynamic property. */
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        $taken = min(strlen($data), self::$room);
        self::$room -= $taken;

        return $taken;
    }
}
