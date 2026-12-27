<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use SensitiveParameter;

/**
 * Groups of digits with nothing but spaces, dots, dashes and brackets between them: one number, or several
 * one after the other. Which groups are somebody's number is told by reading the whole run (contacts#48):
 * «910 000 000 612 345 678» can only be two numbers, but in «910 612 345 678» another one may begin first.
 */
final readonly class TelephoneRun
{
    private const string SPANISH = '(?:(?:00)?340?)?';

    /** Any other country: nobody knows how long its numbers are */
    private const string FOREIGN = '/^(?!34)[1-9]\d{7,14}$/';

    /** @var list<array{string, int}> the digits of each group, and where it starts */
    private array $groups;

    private bool $international;

    /**
     * @param  array<int|string, string>  $theirs  the last digits of each number => every digit
     */
    public function __construct(#[SensitiveParameter] private string $written, #[SensitiveParameter] private array $theirs)
    {
        preg_match_all('/\d+/', $written, $groups, PREG_OFFSET_CAPTURE);
        $this->groups = $groups[0];
        $this->international = preg_match('/^\D*\+/', $written) === 1;
    }

    /**
     * Where their numbers are for sure, first byte and length: read so in every way the run can be read.
     *
     * @return list<array{int, int}>
     */
    public function certain(): array
    {
        return array_map(fn (array $span): array => $this->placeOf(...$span), $this->read()[0]);
    }

    /** Whether something that looks like theirs may be a piece of others */
    public function isDoubtful(): bool
    {
        return $this->read()[1];
    }

    /** Whether nothing but the last of theirs is after it, for the extension written next */
    public function endsWithTheirs(): bool
    {
        $last = array_key_last($this->read()[0]);

        return $last !== null && $this->read()[0][$last][1] === count($this->groups);
    }

    /**
     * @return array{list<array{int, int}>, bool} first group and the one after the last of each, and whether any is doubtful
     */
    private function read(): array
    {
        $theirs = $this->spans($this->isTheirs(...));

        if ($theirs === []) {
            return [[], false];
        }

        // One that starts where theirs does and is only longer is theirs with something after it
        $starts = array_column($theirs, 0);
        $others = array_filter($this->spans($this->isForeign(...)), static fn (array $span): bool => ! in_array($span[0], $starts, true));
        $numbers = [...$theirs, ...$others, ...$this->spans($this->isNational(...))];

        $certain = $this->isWhole($numbers)
            ? array_filter($theirs, fn (array $span): bool => ! $this->isWhole(array_filter($numbers, static fn (array $number): bool => $number !== $span)))
            // Something else is there: nothing that looks like another number may take any of its digits, unless a
            // prefix says where theirs begins
            : array_filter($this->widest($theirs), fn (array $span): bool => ($span[0] === 0 && $this->beginsWithPrefix()) || array_filter(
                [...$others, ...$this->spans($this->isSpanish(...))],
                static fn (array $number): bool => $number[0] < $span[1] && $span[0] < $number[1] && (! ($number[0] >= $span[0]) || ! ($number[1] <= $span[1])),
            ) === []);
        $doubtful = array_filter($theirs, static fn (array $span): bool => array_filter(
            $certain,
            static fn (array $sure): bool => $sure[0] < $span[1] && $span[0] < $sure[1],
        ) === []);

        return [array_values($certain), $doubtful !== []];
    }

    /**
     * Whether the run can be read from one end to the other as these numbers, one after another.
     *
     * @param  array<int, array{int, int}>  $numbers
     */
    private function isWhole(array $numbers): bool
    {
        $reached = [0 => true];

        foreach (array_keys($this->groups) as $group) {
            if (isset($reached[$group])) {
                foreach ($numbers as [$from, $to]) {
                    if ($from === $group) {
                        $reached[$to] = true;
                    }
                }
            }
        }

        return isset($reached[count($this->groups)]);
    }

    private function beginsWithPrefix(): bool
    {
        return $this->international || str_starts_with($this->groups[0][0] ?? '', '00');
    }

    /**
     * With its prefix, when it is found with and without it.
     *
     * @param  list<array{int, int}>  $spans
     * @return list<array{int, int}>
     */
    private function widest(array $spans): array
    {
        return array_values(array_filter($spans, static fn (array $span): bool => array_filter(
            $spans,
            static fn (array $other): bool => $other !== $span && $other[0] <= $span[0] && $span[1] <= $other[1],
        ) === []));
    }

    /**
     * @param  callable(string, bool, string): bool  $isNumber  told whether there is a «+» before the digits, and the
     *                                                          first group
     * @return list<array{int, int}>
     */
    private function spans(callable $isNumber): array
    {
        $spans = [];

        foreach (array_keys($this->groups) as $from) {
            $digits = '';

            for ($to = $from; $to < count($this->groups) && strlen($digits) <= TelephoneNumbers::MAX_DIGITS + 2; $to++) {
                $digits .= $this->groups[$to][0];

                if ($isNumber($digits, $from === 0 && $this->international, $this->groups[$from][0])) {
                    $spans[] = [$from, $to + 1];
                }
            }
        }

        return $spans;
    }

    private function isTheirs(string $digits, bool $international): bool
    {
        foreach ($this->theirs as $number) {
            $national = substr($number, -TelephoneNumbers::NATIONAL_DIGITS);

            // With its country or not: «00» only goes before one that has it
            $full = (strlen($number) > TelephoneNumbers::NATIONAL_DIGITS ? '(?:00)?' : '').$number;

            if (preg_match('/^(?:'.$full.'|'.self::SPANISH.$national.'|'.($international ? '' : '00').'[1-9]\d{0,2}'.$national.')$/', $digits) === 1) {
                return true;
            }
        }

        return false;
    }

    /** As long as a number, whoever's it is */
    private function isNational(string $digits, bool $international): bool
    {
        // After a «+» there is always a country
        return preg_match('/^'.($international ? '340?' : self::SPANISH).'\d{9}$/', $digits) === 1;
    }

    /** One that exists in Spain, for when the lengths alone say nothing */
    private function isSpanish(string $digits, bool $international): bool
    {
        return preg_match('/^'.($international ? '340?' : self::SPANISH).'[5-9]\d{8}$/', $digits) === 1;
    }

    private function isForeign(string $digits, bool $international, string $firstGroup): bool
    {
        // Two noughts alone are nearly always a piece of «91 000 00 00»
        if (! $international && $firstGroup === '00') {
            return false;
        }

        $number = $international ? $digits : (string) preg_replace('/^00/', '', $digits, count: $prefixes);

        return ($international || $prefixes === 1) && preg_match(self::FOREIGN, $number) === 1;
    }

    /**
     * With the «+» and the brackets that go with it.
     *
     * @return array{int, int}
     */
    private function placeOf(int $from, int $to): array
    {
        $start = $this->groups[$from][1];
        $end = $this->groups[$to - 1][1] + strlen($this->groups[$to - 1][0]);

        if ($from === 0 && $this->international) {
            $start = (int) strpos($this->written, '+');
        }

        $inside = substr($this->written, $start, $end - $start);

        if (substr_count($inside, ')') > substr_count($inside, '(') && $start > 0 && $this->written[$start - 1] === '(') {
            $start--;
        } elseif (substr_count($inside, '(') > substr_count($inside, ')') && ($this->written[$end] ?? '') === ')') {
            $end++;
        }

        return [$start, $end - $start];
    }
}
