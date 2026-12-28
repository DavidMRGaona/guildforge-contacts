<?php

declare(strict_types=1);

namespace Modules\Contacts\Tests\Unit\Infrastructure;

use Modules\Contacts\Infrastructure\PersonalData\TelephoneNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * What always holds, however a telephone field is written (contacts#48): no number of somebody else loses a digit
 * without a word, and neither does the person's stay. Thousands of fields of every shape, the same ones each time.
 *
 * When one fails, its field goes to TelephoneNumbersTest, with what should be left of it.
 */
final class TelephoneFieldsAtRandomTest extends TestCase
{
    private const int FIELDS = 2000;

    /** What the column holds */
    private const int MAX_LENGTH = 40;

    /** What a number may end in that looks like the prefix of the next one. `X` is any digit */
    private const array ENDINGS = ['', '', '00X', '00X', '00X', '340', '034', '34', '00', '005', '0034', '000'];

    private const array GROUPS = [[3, 3, 3], [3, 2, 2, 2], [2, 3, 2, 2], [2, 3, 4], [3, 6], [9]];

    private const array PREFIXES = ['', '', '+34 ', '+34', '0034 ', '0034', '00 34 ', '34 ', '34'];

    /** A 4 stuck to «003» is a prefix for anybody */
    private const array SHORT = [' 4', ' 4', ' 0', '1', '2', '9', '12', '24', '34', '00', '010', '061', '112', '1004', '10-14', '910 000'];

    private const array SEPARATORS = [' ', ' ', '  ', ' - ', '-', '.', ' – ', ' — ', ' / ', '/', ', ', '; ', "\n", ' y ', ' o ', ''];

    /** The country and the number without it. Theirs are of these when the seed is of foreign cards (contacts#55) */
    private const array FOREIGN = [['376', '812345'], ['376', '345678'], ['354', '5812345'], ['45', '20122026'], ['47', '91812345'], ['352', '621123'],
        ['351', '912345678'], ['33', '612345678'], ['1', '2125550034'], ['44', '2079460958']];

    private Randomizer $random;

    private bool $foreign;

    /** Half of the fields have nothing but spaces: the most usual, and the hardest to read */
    private bool $onlySpaces;

    #[DataProvider('seeds')]
    public function test_no_digit_of_others_goes_nor_theirs_stays_without_a_word(int $seed, bool $foreign = false): void
    {
        $this->foreign = $foreign;
        $this->random = new Randomizer(new Mt19937($seed));
        $wrong = [];

        for ($tried = 0; $tried < self::FIELDS;) {
            [$card, $theirs, $others, $field] = $this->field();

            if (mb_strlen($field) > self::MAX_LENGTH) {
                continue;
            }

            $tried++;
            $numbers = TelephoneNumbers::in($card);

            if ($numbers->isDoubtfulIn($field)) {
                continue;
            }

            $left = $numbers->takeOutOf($field);
            $digits = (string) preg_replace('/\D+/', '', (string) $left);

            // The longest first: a short one may be inside
            usort($others, static fn (string $one, string $other): int => strlen($other) <=> strlen($one));

            foreach ($others as $other) {
                $at = strpos($digits, $other);

                if ($at === false) {
                    $wrong[] = "{$card}: «{$field}» loses digits of {$other}: «{$left}»";

                    continue 2;
                }

                $digits = substr_replace($digits, '|', $at, strlen($other));
            }

            if (str_contains($digits, $theirs)) {
                $wrong[] = "{$card}: «{$field}» keeps theirs: «{$left}»";
            }
        }

        $this->assertSame([], array_slice($wrong, 0, 10), count($wrong).' of '.self::FIELDS);
    }

    /** @return iterable<string, array{0: int, 1?: bool}> */
    public static function seeds(): iterable
    {
        foreach (range(1, 5) as $seed) {
            yield "seed {$seed}" => [$seed];
            yield "seed {$seed}, of other countries" => [$seed, true];
        }
    }

    /**
     * Theirs among one or two of others, with a short number anywhere or none.
     *
     * @return array{string, string, list<string>, string} their card, their number, those of others and the field
     */
    private function field(): array
    {
        $this->onlySpaces = $this->random->getInt(0, 1) === 1;
        $card = $theirs = $this->number();
        $others = [];
        $parts = [];

        if ($this->foreign) {
            [$country, $theirs] = $this->one(self::FOREIGN);
            $card = $this->one(["+{$country} ", "+{$country}", "00{$country} ", "(+{$country}) ", "+{$country} (0)", '0', '']).$theirs;
            $parts[] = $this->writtenAbroad($country, $theirs, nought: '0');
        } else {
            $parts[] = $this->written($theirs);
        }

        for ($count = $this->random->getInt(1, 2); $count > 0; $count--) {
            do {
                [$country, $other] = $this->foreign && $this->random->getInt(0, 2) === 0 ? $this->one(self::FOREIGN) : ['', $this->number()];
            } while ($other === $theirs);

            $others[] = $other;
            $parts[] = $country === '' ? $this->written($other) : $this->writtenAbroad($country, $other);
        }

        for ($count = $this->random->getInt(0, 2); $count > 0; $count--) {
            $parts[] = $this->one(self::SHORT);
        }

        $parts = $this->random->shuffleArray($parts);
        $field = array_shift($parts);

        foreach ($parts as $part) {
            $field .= ($this->onlySpaces ? ' ' : $this->one(self::SEPARATORS)).$part;
        }

        return [$card, $theirs, $others, $field];
    }

    private function number(): string
    {
        $ending = str_replace('X', (string) $this->random->getInt(0, 9), $this->one(self::ENDINGS));
        // Most have noughts somewhere, as those of an organization
        $number = $this->one(['6', '7', '8', '9']).$this->one([
            sprintf('%08d', $this->random->getInt(0, 99_999_999)),
            sprintf('%02d', $this->random->getInt(0, 99)).'000000',
            sprintf('%05d', $this->random->getInt(0, 99_999)).'000',
        ]);

        return substr($number, 0, 9 - strlen($ending)).$ending;
    }

    /** With its country, or without it as there */
    private function writtenAbroad(string $country, string $number, string $nought = ''): string
    {
        $groups = [$number];

        if (! $this->onlySpaces || $this->random->getInt(0, 1) === 1) {
            $first = strlen($number) % 3 === 0 ? 3 : 2;
            $groups = [substr($number, 0, $first), ...str_split(substr($number, $first), $first)];
        }

        return $this->one(["+{$country} ", "+{$country} (0)", $nought, "+{$country}", "00{$country} ", "00 {$country} ", "{$country} ", '', '', '']).implode(' ', $groups);
    }

    private function written(string $number): string
    {
        $groups = [];

        foreach ($this->one(self::GROUPS) as $length) {
            $groups[] = substr($number, strlen(implode('', $groups)), $length);
        }

        if ($this->onlySpaces) {
            return implode(' ', $groups);
        }

        return $this->one(self::PREFIXES).implode($this->one([' ', ' ', ' ', '-', '.']), $groups);
    }

    /**
     * @template TChoice
     *
     * @param  non-empty-list<TChoice>  $choices
     * @return TChoice
     */
    private function one(array $choices): mixed
    {
        return $choices[$this->random->getInt(0, count($choices) - 1)];
    }
}
