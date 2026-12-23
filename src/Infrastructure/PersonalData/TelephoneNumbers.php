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
    private const int NATIONAL_DIGITS = 9;

    /** With the longest way of writing the prefix, «0034» */
    private const int MAX_NATIONAL_DIGITS = 13;

    /** The longest there is, with its country (E.164) */
    private const int MAX_DIGITS = 15;

    /** Spaces, dots, dashes and brackets, of any kind */
    private const string SPACING = ' \t\x{A0}\x{2009}\x{202F}.\-\x{2010}-\x{2015}()';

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
     * How each one is found in a text, however it is spaced. Those with an extension first.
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

    /** Only these numbers of a telephone field, as they are written there */
    public function foundIn(#[SensitiveParameter] string $field): string
    {
        $found = [];

        foreach ($this->patterns() as $pattern) {
            $field = preg_replace_callback($pattern, static function (array $match) use (&$found): string {
                $found[] = trim($match[0]);

                return '/';
            }, $field) ?? throw UnsearchableTextException::make();
        }

        return implode(' / ', $found);
    }

    /** A telephone field without these numbers, and without what was written next to them */
    public function takeOutOf(#[SensitiveParameter] string $field): ?string
    {
        $left = [];
        $changed = false;
        $parts = preg_split('~\s*(?:[/;|\n]|,(?!\s*(?:ext|int|x|#))|\s[yo]\s)\s*~iu', $field);

        if ($parts === false) {
            throw UnsearchableTextException::make();
        }

        foreach ($parts as $part) {
            $without = preg_replace($this->patterns(), ' ', $part) ?? throw UnsearchableTextException::make();

            if ($without === $part) {
                $left[] = $part;

                continue;
            }

            $changed = true;

            // Several with nothing between them: the others stay
            if (strlen((string) preg_replace('/\D+/', '', $without)) >= self::MIN_DIGITS) {
                $left[] = trim((string) preg_replace('/\s+/u', ' ', $without), " \t-–·");
            }
        }

        if (! $changed) {
            return $field;
        }

        return $left === [] ? null : implode(' / ', $left);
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

        return '(?<!\d)(?:(?:\+|00)?'.$spaced($digits).'|(?:(?:\+|00)\d{1,3}'.$between.'|34'.$between.')?'.$spaced($national).')';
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
