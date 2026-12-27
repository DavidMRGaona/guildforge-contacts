<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Modules\Contacts\Domain\Exceptions\UnsearchableTextException;
use SensitiveParameter;

/**
 * The numbers of a telephone field, written by hand and maybe more than one: «612 345 678 / 910 000 000»,
 * «+1 (212) 555-0123», «910000000 ext. 12» (contacts#29). A number with an extension is a switchboard's:
 * only with that extension is it anybody's.
 */
final readonly class TelephoneNumbers
{
    /** A shorter number is an extension, a year or an amount */
    private const int MIN_DIGITS = 6;

    /** Without the country's prefix, which people write or leave out */
    public const int NATIONAL_DIGITS = 9;

    /** With the longest way of writing the prefix, «0034» */
    private const int MAX_NATIONAL_DIGITS = 13;

    /** The longest there is, with its country (E.164) */
    public const int MAX_DIGITS = 15;

    /** Left alone next to theirs, a shorter one is a list's or a timetable's */
    private const int MIN_LEFT_DIGITS = 3;

    /** Spaces, dots, dashes and brackets, of any kind */
    private const string SPACING = self::GAPS.'()';

    private const string GAPS = ' \t\x{A0}\x{2009}\x{202F}.\-\x{2010}-\x{2015}';

    private const string EXTENSION = '[ \t\x{A0}]*[,;]?[ \t\x{A0}]*\(?[ \t\x{A0}]*(?:ext(?:ensi[oó]n|n)?|int(?:erno)?|x|#)[ \t\x{A0}]*[.:]?[ \t\x{A0}]*';

    /**
     * @param  array<int|string, string>  $numbers  their last digits, to compare them => every digit
     * @param  array<string, array{string, string}>  $extensions  a key => every digit and the extension
     */
    private function __construct(private array $numbers, private array $extensions) {}

    public static function none(): self
    {
        return new self([], []);
    }

    public static function in(#[SensitiveParameter] ?string $field): self
    {
        $numbers = [];
        $extensions = [];
        $spacing = self::SPACING;

        $rest = (string) preg_replace_callback(
            "/(\\+?\\d(?:[{$spacing}]*\\d){5,})".self::EXTENSION.'(\d{1,6})\)?/iu',
            static function (array $match) use (&$extensions): string {
                $digits = self::digitsOf($match[1]);
                $extensions[substr($digits, -self::NATIONAL_DIGITS).'x'.$match[2]] = [$digits, $match[2]];

                return '/';
            },
            (string) $field,
        );

        // A «+» starts another number
        foreach (preg_split("/[^\\d+{$spacing}]+|(?=\\+)/u", $rest) ?: [] as $written) {
            preg_match_all('/\d+/', $written, $groups);
            $digits = self::digitsOf($written);

            if (strlen($digits) < self::MIN_DIGITS) {
                continue;
            }

            if (strlen($digits) <= (str_starts_with($written, '+') ? self::MAX_DIGITS : self::MAX_NATIONAL_DIGITS)) {
                $numbers[substr($digits, -self::NATIONAL_DIGITS)] = $digits;

                continue;
            }

            foreach (self::severalIn($groups[0]) as $number) {
                $numbers[$number] = $number;
            }
        }

        return new self($numbers, $extensions);
    }

    public function with(self $more): self
    {
        return new self($this->numbers + $more->numbers, $this->extensions + $more->extensions);
    }

    public function without(self $others): self
    {
        return new self(array_diff_key($this->numbers, $others->numbers), array_diff_key($this->extensions, $others->extensions));
    }

    /**
     * How each one is found in a text, however it is spaced. Those with an extension first. Only for texts:
     * in a telephone field other numbers may be right next to it, and foundIn() and takeOutOf() tell them apart.
     *
     * @return list<string>
     */
    public function patterns(): array
    {
        $patterns = [];

        foreach ($this->extensions as [$digits, $extension]) {
            $patterns[] = '/'.$this->pattern($digits).self::EXTENSION.$extension.'(?!\d)\)?/iu';
        }

        foreach ($this->numbers as $digits) {
            $patterns[] = '/'.$this->pattern($digits).'(?!\d)/u';
        }

        return $patterns;
    }

    /** Only these numbers of a telephone field, as they are written there. Never one that may be a piece of others */
    public function foundIn(#[SensitiveParameter] string $field): string
    {
        $found = [];

        foreach ($this->runsOf($field) as [$places]) {
            foreach ($places as [$start, $length]) {
                $found[] = trim(substr($field, $start, $length));
            }
        }

        return implode(' / ', $found);
    }

    /**
     * A telephone field without these numbers, and without what was written next to them. The others stay as
     * they are written, and so does one of these that may be a piece of others: isDoubtfulIn() tells it.
     *
     * @param  bool  $withDoubtful  false when what is left is told to somebody
     */
    public function takeOutOf(#[SensitiveParameter] string $field, bool $withDoubtful = true): ?string
    {
        $left = [];
        $changed = false;

        foreach ($this->partsOf($field) as $part) {
            $places = [];
            $besides = [];
            $doubtful = false;

            foreach ($this->runsOf($part) as [$ofRun, $isDoubtful, $start, $length]) {
                $places = [...$places, ...$ofRun];
                $doubtful = $doubtful || $isDoubtful;

                if ($ofRun !== []) {
                    $besides[] = trim($this->cut(substr($part, 0, $start + $length), $ofRun, $start), " \t-–·()");
                }
            }

            if ($doubtful && ! $withDoubtful) {
                $changed = true;

                continue;
            }

            if ($places === []) {
                $left[] = $part;

                continue;
            }

            $changed = true;
            $without = $this->cut($part, $places);

            // Several with nothing between them: the others stay
            if (self::countDigits($without) >= self::MIN_DIGITS) {
                $left[] = trim($without, " \t-–·");

                continue;
            }

            // A short one with only a space between them is not theirs either
            $left = [...$left, ...array_filter($besides, static fn (string $number): bool => self::countDigits($number) >= self::MIN_LEFT_DIGITS)];
        }

        if (! $changed) {
            return $field;
        }

        return $left === [] ? null : implode(' / ', $left);
    }

    /**
     * Whether a telephone field has digits like one of these that may be a piece of other numbers, as in
     * «910 612 345 678» (contacts#48). Somebody has to look at it.
     */
    public function isDoubtfulIn(#[SensitiveParameter] string $field): bool
    {
        foreach ($this->partsOf($field) as $part) {
            foreach ($this->runsOf($part) as [, $isDoubtful]) {
                if ($isDoubtful) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function partsOf(#[SensitiveParameter] string $field): array
    {
        $parts = preg_split('~\s*(?:[/;|\n]|,(?!\s*(?:ext|int|x|#))|\s[yo]\s)\s*~iu', $field);

        return $parts === false ? throw UnsearchableTextException::make() : $parts;
    }

    /**
     * Every run of digits of a text with one of these numbers, or something like it.
     *
     * @return list<array{list<array{int, int}>, bool, int, int}> where these are (first byte and length),
     *                                                            whether any is doubtful, and where the run is
     */
    private function runsOf(#[SensitiveParameter] string $text): array
    {
        $spacing = self::SPACING;

        if (preg_match_all("/\\(?\\+?\\(?\\d(?:[{$spacing}]{0,3}\\d)*+\\)?/u", $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw UnsearchableTextException::make();
        }

        $runs = [];

        foreach ($matches[0] as [$written, $start]) {
            $end = $start + strlen($written);
            $run = new TelephoneRun($written, $this->numbers);
            $places = $run->certain();
            $isDoubtful = $run->isDoubtful();

            if (preg_match('/\G'.self::EXTENSION.'(\d{1,6})(?!\d)\)?/iu', $text, $extension, 0, $end) === 1) {
                $switchboard = new TelephoneRun($written, array_column(array_filter(
                    $this->extensions,
                    static fn (array $theirs): bool => $theirs[1] === $extension[1],
                ), 0));
                $isDoubtful = $isDoubtful || ($switchboard->isDoubtful() && ! $switchboard->endsWithTheirs());

                if ($switchboard->endsWithTheirs()) {
                    $places = [...array_slice($places, 0, $run->endsWithTheirs() ? -1 : null), ...array_slice($switchboard->certain(), -1)];
                }

                if ($run->endsWithTheirs() || $switchboard->endsWithTheirs()) {
                    $last = array_pop($places)[0] ?? 0;
                    $places[] = [$last, $end + strlen($extension[0]) - $start - $last];
                }
            }

            if ($places !== [] || $isDoubtful) {
                $runs[] = [
                    array_map(static fn (array $place): array => [$start + $place[0], $place[1]], $places),
                    $isDoubtful,
                    $start,
                    strlen($written),
                ];
            }
        }

        return $runs;
    }

    /**
     * A text without some of its pieces, and with only one of the gaps that each had around.
     *
     * @param  list<array{int, int}>  $places  first byte and length of each, in order
     * @param  int  $from  what is before is left out
     */
    private function cut(#[SensitiveParameter] string $text, array $places, int $from = 0): string
    {
        foreach (array_reverse($places) as [$start, $length]) {
            $before = substr($text, $from, $start - $from);
            $after = substr($text, $start + $length);

            if (str_ends_with($before, '(') && str_starts_with($after, ')')) {
                $before = substr($before, 0, -1);
                $after = substr($after, 1);
            }

            preg_match('/['.self::GAPS.']*$/uD', $before, $gapBefore);
            preg_match('/^['.self::GAPS.']*/u', $after, $gapAfter);
            $before = substr($before, 0, strlen($before) - strlen($gapBefore[0] ?? ''));
            $after = substr($after, strlen($gapAfter[0] ?? ''));
            $gap = in_array('', [$before, $after], true) ? '' : (($gapBefore[0] ?? '') ?: ($gapAfter[0] ?? '') ?: ' ');
            $text = substr($text, 0, $from).$before.$gap.$after;
        }

        return substr($text, $from);
    }

    private static function countDigits(#[SensitiveParameter] string $text): int
    {
        return strlen((string) preg_replace('/\D+/', '', $text));
    }

    private static function digitsOf(string $written): string
    {
        return (string) preg_replace('/^00/', '', (string) preg_replace('/\D+/', '', $written));
    }

    private function pattern(string $digits): string
    {
        $between = '['.self::SPACING.']{0,3}';
        $national = substr($digits, -self::NATIONAL_DIGITS);
        $spaced = static fn (string $number): string => implode($between, str_split($number));

        return '(?<!\d)(?:(?:\+|00)?'.$spaced($digits).'|(?:(?:\+|00)[1-9]\d{0,2}'.$between.'|34'.$between.')?'.$spaced($national).')';
    }

    /**
     * Several numbers with nothing but spaces between them: which digits make one cannot be told, so
     * every run of groups as long as a number counts.
     *
     * @param  list<string>  $groups
     * @return list<string>
     */
    private static function severalIn(array $groups): array
    {
        $numbers = [];

        foreach (array_keys($groups) as $start) {
            $run = '';

            foreach (array_slice($groups, $start) as $group) {
                $run .= $group;

                if (strlen($run) >= self::NATIONAL_DIGITS) {
                    $numbers[] = substr($run, -self::NATIONAL_DIGITS);

                    // Written with nothing in between at all, one after the other, with a prefix or without
                    foreach ([$run, (string) preg_replace('/^(?:00)?34/', '', $run)] as $digits) {
                        foreach (str_split($digits, self::NATIONAL_DIGITS) as $number) {
                            if (strlen($number) === self::NATIONAL_DIGITS) {
                                $numbers[] = $number;
                            }
                        }
                    }

                    break;
                }
            }
        }

        return $numbers;
    }
}
