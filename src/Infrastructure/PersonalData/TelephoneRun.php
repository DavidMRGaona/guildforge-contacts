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

    /** One of North America without its country, when no Spanish number begins so: «212 555 0034» */
    private const string AMERICAN = '/^[2-4]\d{9}$/';

    /** Digits that are no whole number */
    private const int SHORT = 6;

    /** As 1004: with more, they may be the first digits of a number stuck to others */
    private const int SHORTEST = 4;

    /** @var list<array{string, int}> the digits of each group, and where it starts */
    private array $groups;

    private bool $international;

    /**
     * @param  array<int|string, string>  $theirs  the last digits of each number => every digit
     * @param  array<int|string, string>  $short  by the same key, without its country, those that have fewer than nine digits then
     * @param  list<string>  $whole  every digit of those that a card writes with their country and the nought that is not dialled then
     */
    public function __construct(#[SensitiveParameter] private string $written, #[SensitiveParameter] private array $theirs, #[SensitiveParameter] private array $short = [], #[SensitiveParameter] private array $whole = [])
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
        return array_map(fn (array $span): array => $this->placeOf(...$span), $this->read(0, count($this->groups)));
    }

    /** Whether nothing but the last of theirs is after it, for the extension written next */
    public function endsWithTheirs(): bool
    {
        return in_array(count($this->groups), array_column($this->read(0, count($this->groups)), 1), true);
    }

    /**
     * Once one is told apart, what is before ends there for sure and what is after begins there: each is read
     * again on its own, so nothing that was hidden by the rest stays (contacts#48).
     *
     * @return list<array{int, int}> first group and the one after the last of each, in order
     */
    private function read(int $from, int $to): array
    {
        $found = $this->readOnce($from, $to);

        if ($found === []) {
            return [];
        }

        $all = [];

        foreach ($found as $span) {
            $all = [...$all, ...$this->read($from, $span[0]), $span];
            $from = $span[1];
        }

        return [...$all, ...$this->read($from, $to)];
    }

    /**
     * @return list<array{int, int}>
     */
    private function readOnce(int $from, int $to): array
    {
        $theirs = $this->spans($from, $to, $this->isTheirs(...));

        if ($theirs === []) {
            return [];
        }

        // One that starts where theirs does and is only longer is theirs with something after it
        $starts = array_column($theirs, 0);
        $foreign = array_values(array_filter($this->spans($from, $to, $this->isForeign(...)), static fn (array $span): bool => ! in_array($span[0], $starts, true)));
        $numbers = [...$theirs, ...$foreign, ...$this->spans($from, $to, $this->isNational(...))];
        $likely = fn (array $span): bool => $span[0] === $from || $this->groups[$span[0]][0] !== '00';

        // Two noughts alone are nearly always a piece of «91 000 00 00»: a prefix only when nothing else fits. With
        // anything left over, only a number that exists in Spain counts as somebody else's
        $strict = [...$theirs, ...$foreign, ...$this->spans($from, $to, $this->isSpanish(...))];
        $readings = [
            [array_filter($numbers, $likely), [[$from, $to]]],
            [$strict, [[$from, $to]]],
            [array_filter($strict, fn (array $span): bool => $likely($span) && ! $this->takesEndOfAnother($from, $span)), $this->withoutAnEnd($from, $to)],
        ];

        foreach ($readings as [$reading, $stretches]) {
            $whole = array_filter($stretches, fn (array $stretch): bool => $this->isWhole($reading, ...$stretch));

            if ($whole !== []) {
                // With its prefix and without it is the same number: it ends in the same place
                $others = static fn (array $span): array => array_filter($reading, static fn (array $number): bool => $number[1] !== $span[1] || ! in_array($number, $theirs, true));
                $isRead = fn (array $numbers): bool => array_any($whole, fn (array $stretch): bool => $this->isWhole($numbers, ...$stretch));

                return $this->withPrefixesOfTheirOwn($from, $to, array_values(array_filter(
                    array_intersect_key($reading, $theirs),
                    static fn (array $span): bool => ! $isRead($others($span)) && $isRead([...$others($span), $span]),
                )));
            }
        }

        // Something else is there: nothing that looks like another number may take any of its digits, unless a prefix
        // says where theirs begins
        $others = array_slice($strict, count($theirs));

        return array_values(array_filter(
            $this->withPrefixesOfTheirOwn($from, $to, array_values(array_filter($theirs, $likely))),
            fn (array $span): bool => ($span[0] === $from && $this->beginsWithPrefix($from)) || ! array_any(
                $others,
                static fn (array $number): bool => $number[0] < $span[1] && $span[0] < $number[1] && ($number[0] < $span[0] || $number[1] > $span[1]),
            ),
        ));
    }

    /**
     * Each with its prefix, without those whose prefix may be somebody else's.
     *
     * @param  list<array{int, int}>  $spans
     * @return list<array{int, int}>
     */
    private function withPrefixesOfTheirOwn(int $from, int $to, array $spans): array
    {
        return array_values(array_filter($this->widest($spans), fn (array $span): bool => ! $this->takesEndOfAnother($from, $span) && ! $this->fitsInAnother($from, $to, $span)));
    }

    /**
     * A short one is the end or the beginning of many others: it is only theirs when nothing but whole numbers is
     * next to it. «91 812 345» may be one of Norway.
     *
     * @param  array{int, int}  $span
     */
    private function fitsInAnother(int $from, int $to, array $span): bool
    {
        [$start, $end] = $span;
        $digits = $this->digits($start, $end);

        // With a «+» or two noughts, its country says where it begins
        if (strlen($digits) - strlen($this->prefixOf($digits)) >= TelephoneNumbers::NATIONAL_DIGITS || ($start === $from && $this->beginsWithPrefix($start))) {
            return false;
        }

        $known = $this->spans($from, $to, $this->isKnown(...));
        $theirs = $this->spans($from, $to, $this->isTheirs(...));

        return array_any($known, static fn (array $number): bool => $number[0] !== $start && $number[0] < $end && $start < $number[1])
            || ! $this->isWhole([...$theirs, ...$this->spans($from, $start, $this->isSpanish(...))], $from, $start)
            || ! $this->isWhole([...$theirs, ...$known], $end, $to);
    }

    private function beginsWithPrefix(int $group): bool
    {
        return ($group === 0 && $this->international) || str_starts_with($this->groups[$group][0], '00');
    }

    /**
     * Whether what looks like the prefix of theirs, or its first digits, may be the end of the number before it:
     * «935 55 50 0034 612 345 678», «061 910 000 340 612 345 678». Nobody can tell whose those digits are then.
     *
     * @param  array{int, int}  $span
     */
    private function takesEndOfAnother(int $from, array $span): bool
    {
        [$start, $end] = $span;
        $before = $this->digits($from, $start);
        $prefix = $before === '' ? '' : $this->prefixOf($this->digits($start, $end));

        if ($prefix === '') {
            return false;
        }

        // When what is before are no whole numbers, one of them may begin in the middle of a group: they are stuck. And
        // nobody knows where one of another country ends
        $known = $this->spans($from, $start, $this->isSpanish(...));
        $isApart = array_any(range($from, $start), fn (int $first): bool => strlen($this->digits($from, $first)) <= self::SHORTEST && $this->isWhole($known, $first, $start));

        // The prefix of another country is not looked at twice: next to anything else, it may be the end of it
        if (! $isApart && preg_match('/^(?:00)?340?$/', $prefix) !== 1) {
            return true;
        }

        // All of it, its two noughts, or what is written apart: «748 793 003 4 612 345 678»
        $pieces = [$prefix, ...array_filter(
            ['00', ...array_map(fn (int $group): string => $this->digits($start, $group), range($start + 1, $end))],
            static fn (string $piece): bool => str_starts_with($prefix, $piece),
        )];

        foreach ($pieces as $piece) {
            if (! $isApart && preg_match('/[5-9]\d{8}$/', $before.$piece) === 1) {
                return true;
            }

            for ($first = $from; $first < $start; $first++) {
                $digits = $this->digits($first, $start).$piece;
                $international = $first === 0 && $this->international;

                if ($this->isKnown($digits, $international, $this->groups[$first][0])) {
                    return true;
                }

                if (preg_match(self::AMERICAN, $digits) === 1 && ! array_any($known, static fn (array $number): bool => $number[1] > $first)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function digits(int $from, int $to): string
    {
        return implode('', array_column(array_slice($this->groups, $from, $to - $from), 0));
    }

    /** What is before the number itself */
    private function prefixOf(string $digits): string
    {
        $prefixes = [];

        foreach ($this->theirs as $key => $number) {
            $national = $this->short[$key] ?? substr($number, -TelephoneNumbers::NATIONAL_DIGITS);

            if (str_ends_with($digits, $national)) {
                $prefixes[] = substr($digits, 0, -strlen($national));
            }
        }

        return $prefixes === [] ? '' : max($prefixes);
    }

    /**
     * The same groups but for a few digits at one end: an extension, or a short number of the organization.
     *
     * @return list<array{int, int}>
     */
    private function withoutAnEnd(int $from, int $to): array
    {
        $stretches = [];

        // A prefix says that a number begins there
        for ($group = $from, $digits = $this->beginsWithPrefix($from) ? self::SHORT : 0; $group < $to && ($digits += strlen($this->groups[$group][0])) <= self::SHORT; $group++) {
            $stretches[] = [$group + 1, $to];
        }

        for ($group = $to - 1, $digits = 0; $group >= $from && ($digits += strlen($this->groups[$group][0])) <= self::SHORT; $group--) {
            $stretches[] = [$from, $group];
        }

        return $stretches;
    }

    /**
     * Whether these groups can be read from one end to the other as these numbers, one after another.
     *
     * @param  array<int, array{int, int}>  $numbers
     */
    private function isWhole(array $numbers, int $from, int $to): bool
    {
        $reached = [$from => true];

        for ($group = $from; $group < $to; $group++) {
            if (isset($reached[$group])) {
                foreach ($numbers as [$first, $next]) {
                    if ($first === $group) {
                        $reached[$next] = true;
                    }
                }
            }
        }

        return isset($reached[$to]);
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
     * @param  callable(string, bool, string, bool): bool  $isNumber  told whether there is a «+» before the digits, their
     *                                                                first group, and whether the run starts there
     * @return list<array{int, int}>
     */
    private function spans(int $start, int $end, callable $isNumber): array
    {
        $spans = [];

        for ($from = $start; $from < $end; $from++) {
            $digits = '';

            for ($to = $from; $to < $end && strlen($digits) <= TelephoneNumbers::MAX_DIGITS + 2; $to++) {
                $digits .= $this->groups[$to][0];

                if ($isNumber($digits, $from === 0 && $this->international, $this->groups[$from][0], $from === 0)) {
                    $spans[] = [$from, $to + 1];
                }
            }
        }

        return $spans;
    }

    private function isTheirs(string $digits, bool $international, string $firstGroup, bool $isFirst): bool
    {
        if (! $international && in_array($digits, $this->short, true)) {
            return true;
        }

        $prefix = $international ? '' : '00';

        // As the card writes it
        if (($international || $isFirst) && array_any($this->whole, static fn (string $number): bool => $digits === $prefix.$number)) {
            return true;
        }

        foreach ($this->theirs as $key => $number) {
            $national = substr($number, -TelephoneNumbers::NATIONAL_DIGITS);
            $abroad = TelephoneNumbers::afterItsNought($number);

            // The card says it as it is dialled in its country, and here it is as from another
            if ($abroad !== null && ($international || $isFirst) && preg_match("/^{$prefix}".TelephoneNumbers::COUNTRY_WITHOUT_NOUGHT."{$abroad}$/", $digits) === 1) {
                return true;
            }

            // With a country that is known, no other: its last nine digits would take some of the country
            if (isset($this->short[$key])) {
                if (in_array($digits, [$number, "00{$number}"], true)) {
                    return true;
                }

                continue;
            }

            // Any country, only where the run starts: after another number, its last digits would pass for one. Before a
            // short one, a country that exists: «00 5 812 345» is another number
            $country = strlen($national) < TelephoneNumbers::NATIONAL_DIGITS ? TelephoneNumbers::COUNTRY : '[1-9]\d{0,2}';
            $country = match (true) {
                $international => $country,
                $isFirst => "00{$country}",
                default => '',
            };

            // The same as TelephoneNumbers::pattern(), which finds it in a text. Two noughts before one that begins with
            // another, or before a national number that does, are the end of somebody else's
            $noughts = str_starts_with($number, '0') ? '' : '(?:00)?';
            $spanish = str_starts_with($national, '0') ? '' : self::SPANISH;

            if (preg_match("/^(?:{$noughts}{$number}|{$spanish}{$national}|{$country}{$national})$/", $digits) === 1) {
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

    /** Somebody's for sure, by its first digits and its length */
    private function isKnown(string $digits, bool $international, string $firstGroup): bool
    {
        return $this->isSpanish($digits, $international) || $this->isForeign($digits, $international, $firstGroup);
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
