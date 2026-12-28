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

    /** More of them after «ext.» are a number written there; an extension is never theirs (contacts#60) */
    private const string EXTENSION_DIGITS = '\d{1,8}(?!\d)';

    /**
     * Those whose numbers lose a nought when they are dialled from another one: not Italy and a few others, whose nought
     * is dialled from anywhere, nor Spain, which has none.
     */
    public const string COUNTRY_WITHOUT_NOUGHT = '(?!34|39|378|225|241|242)'.self::COUNTRY;

    /** The nought dialled only from inside the country, once it is taken for nothing: as long as «(0)» */
    private const string NO_TRUNK = "\x01\x01\x01";

    /** Spaces, dots, dashes and brackets, of any kind */
    private const string SPACING = self::GAPS.'()';

    private const string GAPS = ' \t\x{A0}\x{2009}\x{202F}.\-\x{2010}-\x{2015}';

    /** What is left next to a number once the other one is out: characters, never their bytes */
    private const string EDGES = " \t\u{A0}\u{2007}\u{2009}\u{202F}-\u{2010}\u{2011}\u{2012}\u{2013}\u{2014}\u{2015}·";

    private const string EXTENSION = '[ \t\x{A0}]*[,;]?[ \t\x{A0}]*\(?[ \t\x{A0}]*(?:ext(?:ensi[oó]n|n)?|int(?:erno)?|x|#)[ \t\x{A0}]*[.:]?[ \t\x{A0}]*';

    /** The countries, by the digits their numbers begin with: none is the beginning of another (E.164) */
    public const string COUNTRY = '(?>[17]|2[07]|3[0-469]|4[013-9]|5[1-8]|6[0-6]|8[1246]|9[0-58]|[2-9]\d{2})';

    /**
     * @param  array<int|string, bool>  $possible  digits that may be theirs, since nobody can tell how the card is read
     *                                             (contacts#60): never taken out, but told. Whether they are a whole
     *                                             number, to look for them in the texts too
     * @param  array<int|string, list<string>>  $forms  a key of any of the others => what somebody else's $known says when
     *                                                  that number is theirs too
     * @param  list<string>  $known  each number to compare it with those of others: its last digits, and «local» with
     *                               those dialled in its country. Those of a card without the country are said both ways,
     *                               since it may be any: the same ones in two countries are two numbers
     * @param  array<int|string, string>  $numbers  their last digits, to compare them => every digit
     * @param  array<string, array{string, string, bool}>  $extensions  a key => every digit, the extension, and whether only
     *                                                                  all of them together are the number
     * @param  array<int|string, string>  $short  by the key of the number: those of other countries, without it, that have fewer
     *                                            than nine digits then
     */
    private function __construct(private array $numbers, private array $extensions, private array $short = [], private array $possible = [], private array $forms = [], private array $known = []) {}

    public static function none(): self
    {
        return new self([], []);
    }

    public static function in(#[SensitiveParameter] ?string $field): self
    {
        $numbers = [];
        $extensions = [];
        $short = [];
        $possible = [];
        $forms = [];
        $known = [];
        $spacing = self::SPACING;

        $rest = (string) preg_replace_callback(
            "/(\\+?\\d(?:[{$spacing}]*\\d){5,})".self::EXTENSION.'('.self::EXTENSION_DIGITS.')\)?/iu',
            static function (array $match) use (&$extensions, &$forms, &$known): string {
                [$written, $nought, $whole] = self::dialledFromAbroad($match[1]);
                $digits = self::digitsOf($written);
                $extensions[substr($digits, -self::NATIONAL_DIGITS).'x'.$match[2]] = [$digits, $match[2], false];
                $local = self::shortWithoutCountry($written);

                // The longest first: in a text, the others are inside it
                foreach (array_filter([$whole, $nought, $local], is_string(...)) as $form) {
                    $extensions["{$form}x{$match[2]}"] = [$form, $match[2], $form === $whole];
                }

                self::compare($forms, $known, $written, $nought, $whole, "x{$match[2]}");

                return '/';
            },
            (string) $field,
        );

        // A «+» starts another number
        $written = preg_split("/[^\\d+{$spacing}]+|(?=\\+)/u", $rest) ?: [];

        foreach (array_merge(...array_map(self::apart(...), $written)) as $written) {
            [$written, $nought, $whole] = self::dialledFromAbroad($written);

            if ($nought !== null && $whole !== null) {
                $possible[$whole] = true;

                if (strlen($nought) > self::NATIONAL_DIGITS) {
                    $possible[$nought] = true;
                } elseif (strlen($nought) >= self::MIN_DIGITS) {
                    $numbers[$nought] = $nought;
                }
            }

            preg_match_all('/\d+/', $written, $groups);
            $digits = self::digitsOf($written);

            if (strlen($digits) < self::MIN_DIGITS) {
                continue;
            }

            $possible += self::maybeIn($written, $groups[0]);

            if (strlen($digits) <= (str_starts_with($written, '+') ? self::MAX_DIGITS : self::MAX_NATIONAL_DIGITS)) {
                $numbers[substr($digits, -self::NATIONAL_DIGITS)] = $digits;
                self::compare($forms, $known, $written, $nought, $whole);
                $local = self::shortWithoutCountry($written);

                if ($local !== null) {
                    $short[substr($digits, -self::NATIONAL_DIGITS)] = $local;
                }

                continue;
            }

            foreach (self::severalIn($groups[0]) as $number) {
                $numbers[$number] = $number;
                self::compare($forms, $known, $number, null, null);
            }
        }

        return new self($numbers, $extensions, $short, array_diff_key($possible, $numbers), $forms, $known);
    }

    /**
     * Writes down how to tell whether a number is somebody else's too, whichever way each card writes it.
     *
     * @param  array<int|string, list<string>>  $forms
     * @param  list<string>  $known
     * @param  string  $extension  after each one, when it is only theirs with it
     */
    private static function compare(array &$forms, array &$known, #[SensitiveParameter] string $written, #[SensitiveParameter] ?string $nought, #[SensitiveParameter] ?string $whole, string $extension = ''): void
    {
        $digits = self::digitsOf($written);
        $last = substr($digits, -self::NATIONAL_DIGITS);
        $local = self::shortWithoutCountry($written);
        $hasCountry = $local !== null || $nought !== null;
        $inside = array_unique(array_filter($hasCountry ? [$local, $nought] : [$digits, preg_replace('/^0/', '', $digits)], is_string(...)));
        $with = static fn (string $before, array $all): array => array_map(static fn (string $form): string => "{$before}{$form}{$extension}", array_values($all));

        $known = [...$known, $last.$extension, ...$with('local', $inside), ...($hasCountry ? [] : $with('', $inside))];

        // With its country, only one without it may be the same
        foreach (array_filter([$last, $whole], is_string(...)) as $key) {
            $forms[$key.$extension] = [...$forms[$key.$extension] ?? [], $last.$extension, ...$with('', $inside), ...($hasCountry ? [] : $with('local', $inside))];
        }

        foreach (array_filter([$local, $nought], is_string(...)) as $key) {
            $forms["local{$key}{$extension}"] = [...$forms["local{$key}{$extension}"] ?? [], $last.$extension, ...$with('', $inside), ...$with('local', $inside)];
        }
    }

    /**
     * «+46 (0)8 123 456», «+46 (08) 123 456» or «+46 08 123 456» without the nought, which is only dialled from inside
     * the country (contacts#60).
     *
     * @return array{string, string|null, string|null} then its digits as they are dialled inside, and all those written
     */
    private static function dialledFromAbroad(#[SensitiveParameter] string $written): array
    {
        if (preg_match('/^(\D*(?:\+|0\D*0)\D*'.self::COUNTRY_WITHOUT_NOUGHT.'\D*)0(\D*[1-9].*)$/su', $written, $parts) !== 1) {
            return [$written, null, null];
        }

        return [$parts[1].$parts[2], '0'.preg_replace('/\D+/', '', $parts[2]), self::digitsOf($written)];
    }

    /** What is dialled from another country of a number that a card says without its own: «8123456» of «08 123 456» */
    public static function afterItsNought(#[SensitiveParameter] string $digits): ?string
    {
        return preg_match('/^0([1-9]\d{5,})$/', $digits, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * A field without the «(0)» of numbers like «+46 (0)8 123 456».
     *
     * @param  string  $instead  as long as «(0)», for the places to stay
     */
    private function withoutTrunk(#[SensitiveParameter] string $written, string $instead): string
    {
        $spacing = self::SPACING;

        return preg_replace("/((?:\\+|(?<!\\d)0[{$spacing}]*0)[{$spacing}]*".self::COUNTRY."[{$spacing}]*)\\(0\\)/u", '$1'.$instead, $written)
            ?? throw UnsearchableTextException::make();
    }

    /**
     * Each of several written with a dash between them, as in «+376 812 345 - 850 111» (contacts#60): when the first
     * is whole and there are too many digits for only one.
     *
     * @return list<string>
     */
    private static function apart(#[SensitiveParameter] string $written): array
    {
        $parts = preg_split('/(?<=[\d)])[ \t\x{A0}]+[\-\x{2010}-\x{2015}][ \t\x{A0}]+(?=[\d(])/u', $written) ?: [$written];
        $first = self::digitsOf($parts[0]);
        $isWhole = self::shortWithoutCountry($parts[0]) !== null || preg_match('/^(?:34)?\d{9}$/', $first) === 1
            || (preg_match('/^\D*(?:\+|0\D*0)/', $parts[0]) === 1 && strlen($first) > self::NATIONAL_DIGITS);

        return $isWhole && array_all($parts, static fn (string $part): bool => strlen(self::digitsOf($part)) >= self::MIN_DIGITS) ? $parts : [$written];
    }

    /**
     * What may be theirs when there are too many digits for one number: two short ones with only a space between them.
     *
     * @param  list<string>  $groups
     * @return array<int|string, bool>
     */
    private static function maybeIn(#[SensitiveParameter] string $written, array $groups): array
    {
        $digits = self::digitsOf($written);
        $national = preg_match('/^\D*(?:\+|0\D*0)/', $written) === 1 && preg_match('/^'.self::COUNTRY.'(\d+)$/', $digits, $parts) === 1 ? $parts[1] : null;

        if (str_starts_with($digits, '34') || ($national === null ? strlen($digits) !== 2 * self::MIN_DIGITS : strlen($national) < 2 * self::MIN_DIGITS)) {
            return [];
        }

        $possible = [];

        foreach (array_keys($groups) as $start) {
            $run = '';

            foreach (array_slice($groups, $start) as $group) {
                $run .= $group;

                if (strlen($run) >= self::MIN_DIGITS && strlen($run) < self::NATIONAL_DIGITS) {
                    $possible[$run] = false;
                }
            }
        }

        return $possible;
    }

    /**
     * «812 345» of «+376 812 345», as it is written in its country (contacts#55). Only when the country is told apart:
     * the first digits of any other number would pass for one. From nine digits on, the last nine already find it.
     */
    private static function shortWithoutCountry(#[SensitiveParameter] string $written): ?string
    {
        if (preg_match('/^\D*(?:\+|0\D*0)/', $written) !== 1 || preg_match('/^'.self::COUNTRY.'(\d+)$/', self::digitsOf($written), $parts) !== 1) {
            return null;
        }

        return strlen($parts[1]) >= self::MIN_DIGITS && strlen($parts[1]) < self::NATIONAL_DIGITS ? $parts[1] : null;
    }

    public function with(self $more): self
    {
        $forms = $this->forms;

        foreach ($more->forms as $key => $each) {
            $forms[$key] = [...$forms[$key] ?? [], ...$each];
        }

        return new self(
            $this->numbers + $more->numbers,
            $this->extensions + $more->extensions,
            $this->short + $more->short,
            $this->possible + $more->possible,
            $forms,
            [...$this->known, ...$more->known],
        );
    }

    public function without(self $others): self
    {
        $known = array_flip($others->known);
        $isTheirs = fn (int|string $key): bool => array_intersect_key($known, array_flip($this->forms["local{$key}"] ?? $this->forms[$key] ?? [(string) $key])) === [];

        return new self(
            array_filter($this->numbers, $isTheirs, ARRAY_FILTER_USE_KEY),
            array_filter($this->extensions, $isTheirs, ARRAY_FILTER_USE_KEY),
            array_filter($this->short, $isTheirs),
            array_filter(array_diff_key($this->possible, $others->possible), $isTheirs, ARRAY_FILTER_USE_KEY),
            $this->forms,
            $this->known,
        );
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

        foreach ($this->extensions as [$digits, $extension, $isWhole]) {
            $patterns[] = '/'.($isWhole ? $this->exactPattern($digits) : $this->pattern($digits)).self::EXTENSION.$extension.'(?!\d)\)?/iu';
        }

        foreach ($this->numbers as $digits) {
            $patterns[] = '/'.$this->pattern($digits).'(?!\d)/u';
        }

        foreach (array_keys(array_filter($this->possible)) as $digits) {
            $patterns[] = '/'.$this->exactPattern((string) $digits).'(?!\d)/u';
        }

        return $patterns;
    }

    /** Only these numbers of a telephone field, as they are written there. Never one that may be a piece of others */
    public function foundIn(#[SensitiveParameter] string $field): string
    {
        $found = [];

        foreach ($this->placesIn($field) as [$start, $length]) {
            $found[] = trim(substr($field, $start, $length));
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
            $places = $this->placesIn($part);

            if (! $withDoubtful && $this->isDoubtfulPart($part, $places)) {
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
            if ($this->countDigits($without) >= self::MIN_DIGITS) {
                $left[] = mb_trim($without, self::EDGES);

                continue;
            }

            // A short one with only a space between them is not theirs either
            $left = [...$left, ...$this->shortOnesNextTo($part, $places)];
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
        return array_any($this->partsOf($field), fn (string $part): bool => $this->isDoubtfulPart($part, $this->placesIn($part)));
    }

    /**
     * Whether a text has the digits of one of these as they are dialled in a country that nobody says there. They may be
     * anything else, a day or an amount: patterns() leaves them, and somebody has to look (contacts#59).
     */
    public function mayBeWrittenIn(#[SensitiveParameter] string $text): bool
    {
        $between = '['.self::SPACING.']{0,3}';
        $unsure = array_keys(array_filter($this->possible, static fn (bool $isWhole): bool => ! $isWhole));

        foreach ([...array_values($this->short), ...array_map(strval(...), $unsure)] as $number) {
            $found = preg_match('/(?<!\d)0?'.$between.implode($between, str_split($number)).'(?!\d)/u', $text);

            if ($found === false) {
                throw UnsearchableTextException::make();
            }

            if ($found === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether their digits, one after another, are still there once what is told apart is out: a piece of other
     * numbers, or stuck to them.
     *
     * @param  list<array{int, int}>  $places
     */
    private function isDoubtfulPart(#[SensitiveParameter] string $part, array $places): bool
    {
        foreach ($places as [$start, $length]) {
            $part = substr_replace($part, str_repeat('|', $length), $start, $length);
        }

        $spacing = self::SPACING;
        $national = static fn (string $digits): string => substr($digits, -self::NATIONAL_DIGITS);

        $theirs = [...array_map($national, array_values($this->numbers)), ...array_values($this->short), ...array_map(strval(...), array_keys($this->possible)),
            // Without the nought that the card says
            ...array_filter(array_map(self::afterItsNought(...), array_values($this->numbers)), is_string(...))];

        $dialled = $this->withoutTrunk($part, '   ');

        foreach (preg_split("/[^\\d{$spacing}]+/u", $dialled) ?: [] as $stretch) {
            $digits = (string) preg_replace('/\D+/', '', $stretch);

            if (array_any($theirs, static fn (string $number): bool => str_contains($digits, $number))) {
                return true;
            }
        }

        preg_match_all("/(\\d[\\d{$spacing}]*?)".self::EXTENSION.'('.self::EXTENSION_DIGITS.')/iu', $part, $switchboards, PREG_SET_ORDER);

        return array_any($switchboards, fn (array $written): bool => array_any(
            $this->extensions,
            static fn (array $theirs): bool => ! $theirs[2] && $theirs[1] === $written[2]
                && array_any(
                    [$national($theirs[0]), self::afterItsNought($theirs[0])],
                    static fn (?string $number): bool => $number !== null && str_ends_with((string) preg_replace('/\D+/', '', $written[1]), $number),
                ),
        ));
    }

    /**
     * Short numbers with nothing but spaces between them and theirs. What else is written there is about theirs.
     *
     * @param  list<array{int, int}>  $places
     * @return list<string>
     */
    private function shortOnesNextTo(#[SensitiveParameter] string $part, array $places): array
    {
        $spacing = self::SPACING;

        foreach ($places as [$start, $length]) {
            $part = substr_replace($part, str_repeat(' ', $length), $start, $length);
        }

        preg_match_all("/[\\d+{$spacing}]+/u", $part, $stretches, PREG_OFFSET_CAPTURE);
        $found = [];

        foreach ($stretches[0] as [$stretch, $from]) {
            if ($this->countDigits($stretch) >= self::MIN_LEFT_DIGITS
                && array_any($places, static fn (array $place): bool => $place[0] >= $from && $place[0] < $from + strlen($stretch))) {
                $found[] = mb_trim((string) preg_replace('/\s+/u', ' ', $stretch), self::EDGES.'()');
            }
        }

        return $found;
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
     * Where these numbers are in a text, first byte and length, for sure (TelephoneRun). In order.
     *
     * @return list<array{int, int}>
     */
    private function placesIn(#[SensitiveParameter] string $text): array
    {
        $spacing = self::SPACING;
        $text = $this->withoutTrunk($text, self::NO_TRUNK);
        $between = "[{$spacing}]{0,3}(?:".self::NO_TRUNK."[{$spacing}]{0,3})?";

        if (preg_match_all("/\\(?\\+?\\(?\\d(?:{$between}\\d)*+\\)?/u", $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            throw UnsearchableTextException::make();
        }

        $found = [];
        $whole = array_map(strval(...), array_keys(array_filter($this->possible)));

        foreach ($matches[0] as [$written, $start]) {
            $end = $start + strlen($written);
            $run = new TelephoneRun($written, $this->numbers, $this->short, $whole);
            $places = $run->certain();

            if (preg_match('/\G'.self::EXTENSION.'('.self::EXTENSION_DIGITS.')\)?/iu', $text, $extension, 0, $end) === 1) {
                $switchboard = new TelephoneRun($written, array_column(array_filter(
                    $this->extensions,
                    static fn (array $theirs): bool => ! $theirs[2] && $theirs[1] === $extension[1],
                ), 0));

                if ($run->endsWithTheirs() || $switchboard->endsWithTheirs()) {
                    $last = $run->endsWithTheirs() ? array_pop($places) : array_last($switchboard->certain());
                    $places[] = [$last[0] ?? 0, $end + strlen($extension[0]) - $start - ($last[0] ?? 0)];
                }
            }

            foreach ($places as [$from, $length]) {
                if (! $this->isExtension($text, $start + $from, $length)) {
                    $found[] = [$start + $from, $length];
                }
            }
        }

        return $found;
    }

    /** Whether a few digits are the extension of a switchboard, like the 812345 of «910 000 000 ext. 812345» */
    private function isExtension(#[SensitiveParameter] string $text, int $start, int $length): bool
    {
        return $this->countDigits(substr($text, $start, $length)) < self::NATIONAL_DIGITS
            && preg_match('/(?<!\p{L})(?:'.self::EXTENSION.')$/iuD', substr($text, 0, $start)) === 1;
    }

    /**
     * A text without some of its pieces, and with only one of the gaps that each had around.
     *
     * @param  list<array{int, int}>  $places  first byte and length of each, in order
     */
    private function cut(#[SensitiveParameter] string $text, array $places): string
    {
        foreach (array_reverse($places) as [$start, $length]) {
            $before = substr($text, 0, $start);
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
            $text = $before.$gap.$after;
        }

        return $text;
    }

    private function countDigits(#[SensitiveParameter] string $text): int
    {
        return strlen((string) preg_replace('/\D+/', '', $text));
    }

    private static function digitsOf(string $written): string
    {
        return (string) preg_replace('/^00/', '', (string) preg_replace('/\D+/', '', $written));
    }

    /** All those digits, and never only the last ones */
    private function exactPattern(string $digits): string
    {
        return '(?<!\d)(?:\+|00)?'.implode('['.self::SPACING.']{0,3}', str_split($digits));
    }

    private function pattern(string $digits): string
    {
        $between = '['.self::SPACING.']{0,3}(?:\(0\)['.self::SPACING.']{0,3})?';
        $national = substr($digits, -self::NATIONAL_DIGITS);
        $spaced = static fn (string $number): string => implode($between, str_split($number));
        $abroad = self::afterItsNought($digits);

        return '(?<!\d)(?:'.($abroad === null ? '' : '(?:\+|00)'.self::COUNTRY_WITHOUT_NOUGHT.$between.$spaced($abroad).'|').(str_starts_with($digits, '0') ? '' : '(?:\+|00)?').$spaced($digits).'|(?:(?:\+|00)[1-9]\d{0,2}'.$between.'|34'.$between.')?'.$spaced($national).')';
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
