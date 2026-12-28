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

        // Theirs twice, or with something after that would hide the second one
        yield 'twice, with an extension of their own' => ['+34 612 345 678 612 345 678 12', null];
        yield 'twice, with a timetable' => ['+34 612 345 678 612 34 56 78 - 10-14', '10-14'];
        yield 'twice, with a short number of the organization' => ['0034 612 345 678 612 345 678 1004', '1004'];
        yield 'twice, with another between them' => ['+34 612345678 24 612345678', null];
        yield 'a digit and theirs with an old prefix' => ['7 0034 612 345 678', null];
        yield 'theirs with the prefix alone and an extension' => ['34 61 234 56 78 12', null];
        yield 'a short number and theirs with a prefix' => ['1004 +34 612345678', '1004'];
        yield 'theirs with a prefix and a short number' => ['+34 612345678 1004', '1004'];

        // A country whose numbers are short: with it they are no longer than a Spanish one without it
        foreach (['00376 812 345', '00376812345', '00 376 812 345', '+376 812 345', '376 812 345'] as $written) {
            yield "Andorran, as {$written}" => [$written, null, '00376 812 345'];
            yield "Andorran with a «+», as {$written}" => [$written, null, '+376 812 345'];
            yield "Andorran after another, as {$written}" => ["91 000 00 00 {$written}", '91 000 00 00', '+376 812 345'];
        }
        // In the field without the country that the card says (contacts#55)
        foreach (['+376 812 345', '00376 812 345', '00 376 812345', '(+376) 812 345', '+376812345'] as $card) {
            foreach (['812 345', '812345', '81 23 45', '(812 345)', 'Marta: 812 345', 'Fax 812 345'] as $written) {
                yield "short, as {$written}, of {$card}" => [$written, null, $card];
            }

            yield "short after another, of {$card}" => ['910 000 000 812 345', '910 000 000', $card];
            yield "short before another, of {$card}" => ['812 345 +34 910 000 000', '+34 910 000 000', $card];
            yield "short between others, of {$card}" => ['910 000 000 / 812 345 / 920 000 000', '910 000 000 / 920 000 000', $card];
            yield "short and whole, of {$card}" => ['812 345 / +376 812 345', null, $card];
        }
        yield 'short, of seven digits' => ['910 000 000 / 581 2345', '910 000 000', '+354 581 2345'];
        yield 'short, of eight digits' => ['20 12 20 26', null, '+45 20 12 20 26'];
        yield 'short, with its extension' => ['812 345 ext. 12', null, '+376 812 345 ext. 12'];
        yield 'from Luxembourg' => ['910000000 / 00352 621123', '910000000', '+352 621123'];
        // The nought that is dialled only from inside the country, as in Sweden or Germany (contacts#60)
        foreach (['+46 (0)8 123 456', '+46(0)8 123456', '0046 (0) 8 123 456', '(+46) (0)8-123 456', '+46 8 123 456'] as $card) {
            foreach (['+46 8 123 456', '+46 (0)8 123 456', '+46(0)8-123456', '0046 8123456', '8 123 456'] as $written) {
                yield "Swedish, as {$written}, of {$card}" => [$written, null, $card];
            }

            yield "Swedish after another, of {$card}" => ['910 000 000 / +46 (0)8 123 456', '910 000 000', $card];
        }
        foreach (['+46 (0)8 123 456', '+46 (08) 123 456', '+46 08 123 456'] as $card) {
            foreach (['08 123 456', '08-123456', '+46 08 123 456', '+46 8 123 456', '8 123 456'] as $written) {
                yield "with its nought, as {$written}, of {$card}" => [$written, null, $card];
            }
        }
        // The card says it as it is dialled there, and the field with the country (review of contacts#60)
        foreach (['08123456', '08 123 456', '08-123 456'] as $card) {
            foreach (['+46 (0)8 123 456', '0046 (0)8 123 456', '(+46) (0)8 123456', '+46 08 123 456', '+46 8 123 456', '0046 8 123 456', '08 123 456'] as $written) {
                yield "of a card without its country, {$card}: {$written}" => [$written, null, $card];
            }
        }
        foreach (['+49 (0)30 123456', '0049 (0) 30 123456', '+49 30 123456', '+49 030 123456', '030 123456'] as $written) {
            yield "of a card as long as a Spanish one, without its country: {$written}" => ["910 000 000 / {$written}", '910 000 000', '030 123456'];
        }
        yield 'of a card without its country, with an extension' => ['+46 (0)8 123 456 ext. 12', null, '08123456 ext. 12'];
        foreach (['+44 020 7946 0958', '0044 020 7946 0958', '+44 (020) 7946 0958', '+44 (0)20 7946 0958'] as $written) {
            yield "written as in the card, or with the nought apart: {$written}" => [$written, null, '+44 020 7946 0958'];
        }
        yield 'Italian, whose nought is dialled' => ['+39 06 123456', null, '+39 06 123 456'];
        foreach (['+46 8 123 456', '+46 (0)8 123 456', '+46 08 123 456', '08 123 456', '8 123 456'] as $written) {
            yield "with an extension, as {$written}" => ["{$written} ext. 12", null, '+46 (0)8 123 456 ext. 12'];
        }
        yield 'German' => ['+49 30 123456', null, '+49 (0)30 123456'];
        yield 'German, only there with the nought' => ['910 000 000 / +49 (0)30 123456', '910 000 000', '+49 30 123456'];
        yield 'British, as long as a Spanish one' => ['+44 (0)20 7946 0958', null, '+44 20 7946 0958'];
        yield 'with a nought and short' => ['812 345', null, '+376 (0)812 345'];
        // Two in the same card
        foreach (['-', '–', '—'] as $dash) {
            yield "two short ones with «{$dash}»" => ['812 345 / 850 111', null, "+376 812 345 {$dash} 850 111"];
            yield "a Spanish one and a short one with «{$dash}»" => ['612 345 678 / 850 111 / 910 000 000', '910 000 000', "612 345 678 {$dash} 850 111"];
            yield "two Danish ones with «{$dash}»" => ['21 33 44 55', null, "+45 20 12 20 26 {$dash} 21 33 44 55"];
        }
        yield 'two Spanish ones with a dash' => ['910 000 000 / 612 345 678 / 920 000 000', '920 000 000', '910 000 000 - 612 345 678'];
        yield 'the noughts of the one before, with something after' => ['91 000 00 00 612 345 678 12', '91 000 00 00 12'];

        // The dashes around are cut whole, not byte by byte
        foreach (['—', '–', '―', '‑'] as $dash) {
            yield "a short number after «{$dash}»" => ["612 345 678 {$dash} 1004", '1004'];
            yield "a short number before «{$dash}»" => ["1004 {$dash} 612 345 678", '1004'];
            yield "another after «{$dash}»" => ["612 345 678 {$dash} 910 000 000", '910 000 000'];
        }
        yield 'a word that ends like the bytes of a dash' => ['910 000 000 612 345 678 RECEPCIÓ', '910 000 000 RECEPCIÓ'];

        // The digits before theirs look like a prefix, but can only be of the other
        yield 'one ending like a long prefix' => ['910 000 340 612 345 678', '910 000 340'];
        yield 'one ending like a long prefix, with a short number' => ['12 910 000 340 612 345 678', '12 910 000 340'];

        // Theirs is another kind of number
        yield 'theirs has an extension' => ['910 000 000 / 910000000 ext 12', '910 000 000', '910000000 ext. 12'];
        yield 'theirs has an extension, after another' => ['920 000 000 910 000 000 ext. 12', '920 000 000', '910000000 ext. 12'];
        yield 'theirs is foreign' => ['910 000 000 +1 (212) 555-0123', '910 000 000', '+1 212 555 0123'];
        yield 'theirs is foreign, with something after' => ['+1 212 555 0123 12', null, '+1 212 555 0123'];
        yield 'two of theirs' => ['612 345 678 910 000 000 600 111 222', '910 000 000', '612345678 / 600111222'];

        // None is theirs
        yield 'the noughts of another before theirs' => ['820 918 000 - 20 12 20 26', '820 918 000', '+45 (0)20122026'];
        yield 'a Spanish one that ends like a card without its country' => ['612 123 456 / 910 812 345', '612 123 456 / 910 812 345', '08123456'];
        yield 'an extension of theirs is not a number, nor the other way round' => ['910 000 000 ext. 5812346', '910 000 000 ext. 5812346', '+354 581 2345'];
        yield 'a whole number after «int.»' => ['910 000 000 int. 612345678', '910 000 000 int'];
        yield 'as short, but another number' => ['812 346', '812 346', '+376 812 345'];
        yield 'nothing of theirs' => ['910 000 000  /  920000000', '910 000 000  /  920000000'];
    }

    #[DataProvider('doubtfulFields')]
    public function test_a_field_that_can_be_read_otherwise_stays_whole_for_somebody_to_look_at(string $field, string $theirs = '612345678'): void
    {
        $numbers = TelephoneNumbers::in($theirs);

        $this->assertSame($field, $numbers->takeOutOf($field));
        $this->assertTrue($numbers->isDoubtfulIn($field));
        $this->assertSame('', $numbers->foundIn($field));
    }

    /** What is told apart goes all the same, and what is left is said */
    public function test_a_field_with_theirs_both_ways_loses_the_one_that_is_told_apart(): void
    {
        $numbers = TelephoneNumbers::in('612345678');
        $field = '612 345 678 / 910 612 345 678';

        $this->assertSame('910 612 345 678', $numbers->takeOutOf($field));
        $this->assertTrue($numbers->isDoubtfulIn($field));
        $this->assertSame('612 345 678', $numbers->foundIn($field));
        $this->assertNull($numbers->takeOutOf($field, withDoubtful: false));
    }

    /** In a text there is nobody else next to it: however the nought is written, or not at all (contacts#60) */
    #[DataProvider('textsWithTheNought')]
    public function test_a_text_loses_it_with_the_nought_and_without_it(string $card, string $written): void
    {
        $text = "Llamar al {$written}.";

        foreach (TelephoneNumbers::in($card)->patterns() as $pattern) {
            $text = (string) preg_replace($pattern, '[x]', $text);
        }

        $this->assertSame('Llamar al [x].', $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function textsWithTheNought(): iterable
    {
        foreach (['+46 (0)8 123 456' => ['+46 (0)8 123 456', '+46 8 123 456', '+46 08 123 456', '0046 8 123456', '08 123 456'],
            '+46 (0)8 123 456 ext. 12' => ['+46 (0)8 123 456 ext. 12', '+46 8 123 456 ext. 12', '+46 08 123 456 ext. 12', '08 123 456, int. 12'],
            '+44 (0)20 7946 0958 ext. 12' => ['+44 (0)20 7946 0958 ext. 12', '+44 020 7946 0958 ext. 12', '020 7946 0958 ext. 12'],
            '+33 (0)6 12 34 56 78' => ['+33 (0)6 12 34 56 78', '+33 6 12 34 56 78', '06 12 34 56 78', '+33 06 12 34 56 78'],
            '+46 8 123 456' => ['+46 (0)8 123 456', '+46 8 123 456'],
            '08 123 456' => ['+46 (0)8 123 456', '+46 8 123 456', '0046 8123456', '+46 08 123 456', '08 123 456'],
            '030 123456' => ['+49 (0)30 123456', '+49 30 123456', '030 123456'],
            '+44 (0)20 7946 0958' => ['+44 (0)20 7946 0958', '+44 20 7946 0958', '+44 020 7946 0958', '4402079460958', '020 7946 0958']] as $card => $texts) {
            foreach ($texts as $written) {
                yield "{$written}, of {$card}" => [$card, $written];
            }
        }
    }

    /** One of them wrote it with its country and the other did not */
    #[DataProvider('sharedShortNumbers')]
    public function test_a_short_number_that_two_have_is_of_neither(string $one, string $other): void
    {
        foreach ([[$one, $other], [$other, $one]] as [$theirs, $others]) {
            $numbers = TelephoneNumbers::in($theirs)->without(TelephoneNumbers::in($others));

            foreach (['812 345', '+376 812 345', '376 812 345'] as $field) {
                $this->assertSame($field, $numbers->takeOutOf($field));
            }
        }
    }

    /** The same digits in two countries are two numbers, and without the country nobody knows whose */
    public function test_the_same_digits_in_another_country_are_somebody_else_s(): void
    {
        foreach (['', ' ext. 12'] as $extension) {
            foreach ([['+376 812 345', '+377 812 345', '812 345'], ['+46 (0)8 123 456', '+47 (0)8 123 456', '08 123 456']] as [$theirs, $others, $local]) {
                $numbers = TelephoneNumbers::in($theirs.$extension)->without(TelephoneNumbers::in($others.$extension));

                $this->assertNull($numbers->takeOutOf($theirs.$extension));
                $this->assertSame($others.$extension, $numbers->takeOutOf($others.$extension));
                $this->assertSame($local.$extension, $numbers->takeOutOf($local.$extension));
            }
        }
    }

    /** Two cards of the same person, or one that says it twice, in either order */
    public function test_a_number_somebody_writes_in_two_ways_is_compared_by_both(): void
    {
        foreach ([['46 8 123 456', '+46 8 123 456'], ['+46 8 123 456', '46 8 123 456']] as [$first, $second]) {
            foreach ([TelephoneNumbers::in($first)->with(TelephoneNumbers::in($second)), TelephoneNumbers::in("{$first} / {$second}")] as $theirs) {
                $this->assertSame([], $theirs->without(TelephoneNumbers::in('8 123 456'))->patterns());
                $this->assertSame([], TelephoneNumbers::in('8 123 456')->without($theirs)->patterns());
            }
        }
    }

    /** Another card may say it among others, with nothing that tells them apart */
    public function test_a_number_another_card_says_among_others_is_theirs_too(): void
    {
        $theirs = TelephoneNumbers::in('612 345 678');

        foreach (['910 000 000 612 345 678', '612345678910000000', '+34 612 345 678 910 000 000', '910 000 000 - 612 345 678', '910000000 / 0034612345678'] as $others) {
            $this->assertSame([], $theirs->without(TelephoneNumbers::in($others))->patterns(), $others);
            $this->assertNotContains($theirs->patterns()[0], TelephoneNumbers::in($others)->without($theirs)->patterns(), $others);
        }
    }

    /** With its extension too, the digits of a card are no Spanish number */
    public function test_a_spanish_switchboard_is_not_one_of_another_country_with_its_nought(): void
    {
        $text = 'Llamar al 608 123 456 ext. 12';
        $numbers = TelephoneNumbers::in('+46 (0)8 123 456 ext. 12');

        foreach ($numbers->patterns() as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $text);
        }

        $this->assertSame('608 123 456 ext. 12', $numbers->takeOutOf('608 123 456 ext. 12'));
    }

    /** However each card writes its nought, and with an extension too */
    #[DataProvider('sharedNumbersWithNought')]
    public function test_a_number_with_a_nought_that_two_have_is_of_neither(string $one, string $other, string $extension): void
    {
        foreach ([[$one, $other], [$other, $one]] as [$theirs, $others]) {
            $numbers = TelephoneNumbers::in($theirs.$extension)->without(TelephoneNumbers::in($others.$extension));

            foreach (['08 123 456', '8 123 456', '+46 (0)8 123 456', '+46 08 123 456', '+46 8 123 456'] as $field) {
                $this->assertSame($field.$extension, $numbers->takeOutOf($field.$extension));
                $this->assertFalse($numbers->isDoubtfulIn($field.$extension));
            }

            $this->assertSame([], $numbers->patterns());
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function sharedNumbersWithNought(): iterable
    {
        foreach (['', ' ext. 12'] as $extension) {
            foreach ([['+46 (0)8 123 456', '+46 8 123 456'], ['+46 (0)8 123 456', '0046 08 123 456'], ['+46 (0)8 123 456', '08 123 456'], ['+46 8 123 456', '08 123 456']] as [$one, $other]) {
                yield "{$one} and {$other}{$extension}" => [$one, $other, $extension];
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function sharedShortNumbers(): iterable
    {
        yield 'with its country and without it' => ['+376 812 345', '812 345'];
        yield 'both with it' => ['+376 812 345', '00376 812345'];
        yield 'with an unmarked one' => ['+376 812 345', '376 812 345'];
        yield 'neither with it' => ['812345', '812 345'];
        yield 'one with a nought' => ['+376 (0)812 345', '+376 812 345'];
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
        yield 'the end of another that looks like a long prefix' => ['061 910 000 340 612 345 678'];
        yield 'the end of another that looks like a country' => ['061 910 000 005 34 612 345 678'];
        yield 'the end of another that looks like the prefix alone' => ['34 850 09 47 34 612 345 678'];
        yield 'the noughts of another that look like an old prefix' => ['935 55 50 0034 612 345 678'];
        yield 'the end of another, after a short number' => ['12 91 700 00 34 612 345 678'];
        yield 'the end of another stuck to the prefix' => ['0034 611 89 75 34726859856', '726859856'];
        yield 'the noughts of another that is stuck' => ['12926 66 60 0034 92 141 22 59', '921412259'];
        yield 'the end of a foreign one that looks like the prefix' => ['+44 20 7946 0958 34 612 345 678'];
        foreach (['910 123 009 12 612 345 678', '910 123 001 2 612 345 678', '910 123 009 - 12 - 612 345 678', '620 000 0052-612 345 678', '748 793 003 4 612345678'] as $written) {
            yield "the end of another and a short number that look like a country: {$written}" => [$written];
        }
        yield 'the noughts of another, with a digit stuck to theirs' => ['92 999 90 007376 589 455', '00376589455'];
        yield 'theirs twice, one with the prefix of the other' => ['34 69 900 00 34 699 000 034', '699000034'];
        // A short one fits in many: only next to whole numbers it is told apart (contacts#55)
        foreach (['+376 812 345', '812 345'] as $card) {
            foreach (['910 812 345', '910812345', '91 812 345', '1004 812 345', '812 345 12', '812 345 678', '+377 812 345', '00377 812 345', '910 000 000 ext. 812345',
                '910 000 000 ext. 812 345', '910000000x812345', 'ext. 812345', '910 000 000 / extensión 812345'] as $written) {
                if ($card !== '812 345' || ! str_contains($written, '377')) {
                    yield "may be of a short one, {$card}: {$written}" => [$written, $card];
                }
            }
        }
        // An extension is never theirs, however long it is (contacts#60)
        foreach (['+354 581 2345' => '5812345', '+45 20 12 20 26' => '20122026'] as $card => $extension) {
            foreach (["910 000 000 ext. {$extension}", "910000000x{$extension}", "ext. {$extension}", "910 000 000 / extensión {$extension}"] as $written) {
                yield "as an extension, {$card}: {$written}" => [$written, $card];
            }
        }
        yield 'a Spanish one that the nought made theirs' => ['608 123 456', '+46 (0)8 123 456'];
        // Of a card without its country, next to digits that may go with it: never without a word
        foreach (['910 000 000 0046 8 123 456', '910 000 000 0046 (0)8 123 456', '+468123456789', '+46 (0)8123456789'] as $written) {
            yield "may go with others, of a card without its country: {$written}" => [$written, '08123456'];
        }
        yield 'a Spanish one with the digits of a card without its country' => ['698 123 456', '08123456'];
        // Italy dials the nought from anywhere
        yield 'an Italian one without the nought' => ['+39 8 123 456', '08123456'];
        foreach (['8 123 456', '910 000 000 / 8123456'] as $written) {
            yield "without the nought nor the country, of a card that says it: {$written}" => [$written, '08123456'];
        }
        foreach (['910 0046 (0)8 123 456 ext. 12', '910 0046 8 123 456 ext. 12'] as $written) {
            yield "may go with others, with an extension: {$written}" => [$written, '08123456 ext. 12'];
        }
        yield 'as it is dialled from inside, of a card without the nought' => ['08 123 456', '+46 8 123 456'];
        // Two in the card with nothing that says where one ends
        yield 'two with only a space, the first' => ['812 345', '+376 812 345 850 111'];
        yield 'two with only a space, the second' => ['910 000 000 / 850 111', '+376 812 345 850 111'];
        yield 'two without their country' => ['850 111', '812 345 - 850 111'];
        yield 'the end of a foreign one without its country' => ['212 555 0034 612 345 678'];
        yield 'the end of a foreign one without its country, after another' => ['910 000 000 212 555 0034 612 345 678'];
        yield 'inside a longer one' => ['612 345 678', '345678'];
        yield 'with an extension' => ['920 910 000 000 ext. 12', '910000000 ext. 12'];
        yield 'longer than theirs' => ['612 345 6789'];
        yield 'stuck to the one before' => ['910000000612345678'];
        yield 'stuck to the one after' => ['612345678910000000'];
        yield 'stuck to itself' => ['612345678612345678'];
        yield 'stuck to itself, of a foreign country' => ['+376812345376812345', '+376 812 345'];
        yield 'half stuck to the one after' => ['612 345 678910000000'];
        yield 'with wide gaps' => ['612    345    678'];
        yield 'stuck, with an extension' => ['920000000910000000 ext. 12', '910000000 ext. 12'];
        yield 'next to others that are apart' => ['920000000 / 910 612 345 678 / 699111222'];
    }
}
