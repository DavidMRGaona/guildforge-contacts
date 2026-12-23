<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Unit\Infrastructure;

use Modules\Contacts\Domain\Exceptions\UnsearchableTextException;
use Modules\Contacts\Infrastructure\PersonalData\TelephoneNumbers;
use PHPUnit\Framework\TestCase;

/**
 * A field that cannot be searched is never taken for one without the number (contacts#29).
 */
final class TelephoneNumbersTest extends TestCase
{
    private const string UNREADABLE = "612 345 678 \xFF";

    public function test_a_field_that_cannot_be_searched_is_not_taken_for_one_without_theirs(): void
    {
        $this->expectException(UnsearchableTextException::class);

        TelephoneNumbers::in('612345678')->foundIn(self::UNREADABLE);
    }

    public function test_nor_is_it_left_as_it_was(): void
    {
        $this->expectException(UnsearchableTextException::class);

        TelephoneNumbers::in('612345678')->takeOutOf(self::UNREADABLE);
    }
}
