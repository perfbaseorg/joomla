<?php

namespace Perfbase\Plugin\System\Perfbase\Buffer;

/**
 * A failure of the buffer's own. Its message holds no trace and may be shown,
 * which a message from the database may not.
 */
class BufferException extends \RuntimeException
{
    public static function describe(\Throwable $e): string
    {
        return $e instanceof self ? $e->getMessage() : get_class($e);
    }
}
