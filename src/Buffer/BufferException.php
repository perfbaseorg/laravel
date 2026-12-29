<?php

namespace Perfbase\Laravel\Buffer;

use RuntimeException;

/**
 * A failure that this package describes itself. Its message holds no trace and
 * no secret, so it may be shown and logged as it is.
 */
class BufferException extends RuntimeException
{
}
