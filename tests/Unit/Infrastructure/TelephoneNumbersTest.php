<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Unit\Infrastructure;

use Modules\Contacts\Domain\Exceptions\UnsearchableTextException;
use Modules\Contacts\Infrastructure\PersonalData\TelephoneNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[DataProvider('fieldsWithTheirs')]
    public function test_only_their_digits_go_and_the_rest_stays_as_written(string $field, ?string $left, string $theirs = '612345678'): void
    {
        $numbers = TelephoneNumbers::in($theirs);

        $this->assertSame($left, $numbers->takeOutOf($field));
        $this->assertFalse($numbers->isDoubtfulIn($field));
    }

    /**
     * @return iterable<string, array{0: string, 1: string|null, 2?: string}>
     */
    public static function fieldsWithTheirs(): iterable
    {
        // Alone, however it is written
        foreach (['612345678', '612 345 678', '612 34 56 78', '61 234 56 78', '612-345-678', '612.345.678', '(612) 345 678', '(612 345 678)',
            '+34612345678', '+34 612 34 56 78', '(+34) 612 345 678', '+34 (612) 345 678', '+34 (0)612 345 678', '0034612345678', '0034 612 345 678',
            '00 34 612 345 678', '34612345678', '34 612 345 678', '34 612 34 56 78', '+33 612 345 678', '612345678 (Marta)', 'Marta: 612 345 678',
            '612 345 678 ext. 12', '612345678 12', 'Marta (de 9 a 14) 612345678'] as $written) {
            yield "alone: {$written}" => [$written, null];
        }

        // Next to another number, with nothing but a space
        yield 'the first example of the report' => ['910 000 000 612 345 678', '910 000 000'];
        yield 'theirs first' => ['612 345 678 910 000 000', '910 000 000'];
        yield 'theirs in the middle' => ['910 000 000 612 345 678 920 000 000', '910 000 000 920 000 000'];
        yield 'twice' => ['612 345 678 910 000 000 612345678', '910 000 000'];
        yield 'no spaces inside' => ['910000000 612345678', '910000000'];
        yield 'other groups' => ['910 00 00 00 612 34 56 78', '910 00 00 00'];
        yield 'groups of each kind' => ['91 000 00 00 612345678', '91 000 00 00'];
        yield 'one ending like a prefix' => ['910 000 034 612 345 678', '910 000 034'];
        yield 'one ending like a prefix in pairs' => ['910 00 00 34 612 345 678', '910 00 00 34'];
        yield 'both with a prefix' => ['+34 910 000 000 +34 612 345 678', '+34 910 000 000'];
        yield 'both with an old prefix' => ['0034 910 000 000 0034 612 345 678', '0034 910 000 000'];
        yield 'the prefix alone' => ['34 910 000 000 34 612 345 678', '34 910 000 000'];
        yield 'a prefix only in the other' => ['+34 910 000 000 612 345 678', '+34 910 000 000'];
        yield 'a prefix next to the first group' => ['+34910 00 00 00 61 234 5678', '+34910 00 00 00'];
        yield 'a foreign one before' => ['+44 20 7946 0958 612 345 678', '+44 20 7946 0958'];
        yield 'a foreign one after' => ['612 345 678 +44 20 7946 0958', '+44 20 7946 0958'];
        yield 'a dash between them' => ['910 000 000 - 612 345 678', '910 000 000'];
        yield 'dashes between three' => ['910 000 000 - 612 345 678 - 920 000 000', '910 000 000 - 920 000 000'];
        yield 'in brackets after another' => ['910 000 000 (612 345 678)', '910 000 000'];
        yield 'before one with brackets' => ['612 345 678 (91) 000 00 00', '(91) 000 00 00'];
        yield 'a short number of the organization' => ['1004 612 345 678', '1004'];
        yield 'a number of six digits after' => ['612345678 910 000', '910 000'];
        yield 'a number of six digits after a prefix' => ['+34 612 345 678 910 000', '910 000'];
        yield 'the spaces of the others stay' => ['91  000  0000 612345678', '91  000  0000'];

        // Other separators
        yield 'a slash' => ['910 000 000/612 345 678/699111222', '910 000 000 / 699111222'];
        yield 'a comma' => ['612345678, 910000000', '910000000'];
        yield 'a semicolon' => ['910000000; 612345678', '910000000'];
        yield 'a line' => ["910000000\n612 345 678", '910000000'];
        yield 'a word' => ['910000000 o 612345678', '910000000'];
        yield 'an extension of the other' => ['910 000 000 ext. 12 / 612 345 678', '910 000 000 ext. 12'];
        yield 'an extension before' => ['910 000 000 ext. 12 612 345 678', '910 000 000 ext. 12'];

        // Theirs is another kind of number
        yield 'theirs has an extension' => ['910 000 000 / 910000000 ext 12', '910 000 000', '910000000 ext. 12'];
        yield 'theirs has an extension, after another' => ['920 000 000 910 000 000 ext. 12', '920 000 000', '910000000 ext. 12'];
        yield 'theirs is foreign' => ['910 000 000 +1 (212) 555-0123', '910 000 000', '+1 212 555 0123'];
        yield 'theirs is foreign, with something after' => ['+1 212 555 0123 12', null, '+1 212 555 0123'];
        yield 'two of theirs' => ['612 345 678 910 000 000 600 111 222', '910 000 000', '612345678 / 600111222'];

        // None is theirs
        yield 'nothing of theirs' => ['910 000 000  /  920000000', '910 000 000  /  920000000'];
        yield 'longer than theirs' => ['612 345 6789', '612 345 6789'];
    }

    #[DataProvider('doubtfulFields')]
    public function test_a_field_that_can_be_read_otherwise_stays_whole_for_somebody_to_look_at(string $field, string $theirs = '612345678'): void
    {
        $numbers = TelephoneNumbers::in($theirs);

        $this->assertSame($field, $numbers->takeOutOf($field));
        $this->assertTrue($numbers->isDoubtfulIn($field));
        $this->assertSame('', $numbers->foundIn($field));
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function doubtfulFields(): iterable
    {
        yield 'the second example of the report' => ['910 612 345 678'];
        yield 'with a prefix' => ['+34 910 612 345 678'];
        yield 'with an old prefix' => ['0034 910 612 345 678'];
        yield 'a foreign one that would hold it' => ['+351 910 612 345 678'];
        yield 'across two of others' => ['910 612 345 678 000 111'];
        yield 'a foreign one that would hold it, with its noughts apart' => ['00 351 910 612 345 678'];
        yield 'across three groups of each' => ['910 000 612 345 678 111'];
        yield 'a number of six digits, in the same groups' => ['612 345 678 910 000'];
        yield 'inside a longer one' => ['612 345 678', '345678'];
        yield 'with an extension' => ['920 910 000 000 ext. 12', '910000000 ext. 12'];
        yield 'next to others that are apart' => ['920000000 / 910 612 345 678 / 699111222'];
    }
}
