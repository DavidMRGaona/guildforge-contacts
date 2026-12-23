<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain\Exceptions;

use RuntimeException;

/**
 * A text could not be searched for what names a person (contacts#29). It is never taken for one that
 * names nobody, and it is not told.
 */
final class UnsearchableTextException extends RuntimeException
{
    public static function make(): self
    {
        return new self('A text of the contacts could not be searched for what names a person.');
    }
}
