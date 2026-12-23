<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain\Exceptions;

use RuntimeException;

/**
 * Something changed, or is gone, since the form that wants to save was opened (contacts#29). Saving it
 * could bring back what somebody asked to have erased.
 */
final class ChangedMeanwhileException extends RuntimeException
{
    public static function since(string $id): self
    {
        return new self("The contacts record {$id} changed since its form was opened.");
    }
}
