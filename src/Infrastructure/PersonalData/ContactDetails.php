<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Normalizer;
use RuntimeException;
use SensitiveParameter;

/**
 * What names somebody in a text written by the team (contacts#29): their addresses, telephones and
 * full names. Only what can hardly be anybody else's is looked for: a name of one word is a word like
 * any other. Whole words, whatever their capitals and accents, and telephones however they are spaced.
 */
final readonly class ContactDetails
{
    /** A shorter number is an extension, a year or an amount */
    private const int MIN_PHONE_DIGITS = 6;

    /** Without the country's prefix, which people write or leave out */
    private const int NATIONAL_PHONE_DIGITS = 9;

    /** With the longest way of writing the prefix, «0034» */
    private const int MAX_PHONE_DIGITS = 13;

    private const string PHONE_SPACING = '[ \t\x{A0}.\-()]{0,3}';

    /** @var list<string> */
    private array $patterns;

    /**
     * @param  list<string>  $emails
     * @param  list<string>  $names  as nameKey() gives them
     * @param  list<string>  $phones  as phoneKeys() gives them
     */
    public function __construct(
        #[SensitiveParameter] private array $emails,
        #[SensitiveParameter] private array $names,
        #[SensitiveParameter] private array $phones,
    ) {
        $patterns = [];

        foreach (array_unique($emails) as $email) {
            // An address inside a link is written with its «@» encoded
            $address = str_replace('@', '(?:@|%40)', preg_quote($email, '/'));
            $patterns[] = '/(?<![\p{L}\p{N}._%+-])'.$address.'(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])/iu';
        }

        foreach (array_unique($phones) as $phone) {
            $digits = implode(self::PHONE_SPACING, str_split($phone));
            $patterns[] = '/(?<!\d)(?:(?:\+|00)\d{1,3}'.self::PHONE_SPACING.'|34'.self::PHONE_SPACING.')?'.$digits.'(?!\d)/u';
        }

        foreach (array_unique($names) as $name) {
            $words = explode(' ', $name);

            if (count($words) > 1) {
                $patterns[] = '/(?<![\p{L}\p{N}])'.implode('\s+', array_map($this->anyAccent(...), $words)).'(?![\p{L}\p{N}\p{M}])/iu';
            }
        }

        $this->patterns = $patterns;
    }

    /**
     * @param  string|null  $email  an address known without any card
     * @param  iterable<PersonModel>  $people
     */
    public static function of(#[SensitiveParameter] ?string $email, iterable $people): self
    {
        $emails = $email === null ? [] : [$email];
        $names = [];
        $phones = [];

        foreach ($people as $person) {
            $email = self::emailKey($person->email);

            if ($email !== '') {
                $emails[] = $email;
            }

            $names[] = self::nameKey($person->name);
            $phones = [...$phones, ...self::phoneKeys($person->phone)];
        }

        return new self($emails, $names, $phones);
    }

    /** Those that the others do not have too: a namesake, the shop's telephone. An address is one person's */
    public function apartFrom(self $others): self
    {
        return new self(
            $this->emails,
            array_values(array_diff($this->names, $others->names)),
            array_values(array_diff($this->phones, $others->phones)),
        );
    }

    /** The text with the given words in place of whatever names the person */
    public function hideIn(#[SensitiveParameter] string $text, string $placeholder): string
    {
        foreach ($this->patterns as $pattern) {
            $hidden = preg_replace_callback($pattern, static fn (): string => $placeholder, $text);

            if ($hidden === null) {
                // Never taken for a text that names nobody. The text is not told
                throw new RuntimeException('A text of the contacts could not be searched for what names a person.');
            }

            $text = $hidden;
        }

        return $text;
    }

    /** Whether a stored telephone is one of theirs */
    public function hasPhone(?string $phone): bool
    {
        return array_intersect(self::phoneKeys($phone), $this->phones) !== [];
    }

    public static function emailKey(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /** A name to compare it with others: in lower case, without accents nor repeated spaces */
    public static function nameKey(string $name): string
    {
        $apart = Normalizer::normalize($name, Normalizer::FORM_D);
        $plain = (string) preg_replace('/\p{M}+/u', '', is_string($apart) ? $apart : $name);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $plain)));
    }

    /**
     * The numbers of a telephone field, which may hold more than one, whatever separates them
     * («612 345 678 / 910 000 000», «612345678 910000000»), each with its last digits only.
     *
     * @return list<string>
     */
    public static function phoneKeys(?string $phone): array
    {
        $keys = [];

        // A «+» starts another number
        foreach (preg_split('/[^\d \t\x{A0}.\-()+]+|(?=\+)/u', (string) $phone) ?: [] as $number) {
            preg_match_all('/\d+/', $number, $groups);
            $digits = implode('', $groups[0]);

            if (strlen($digits) < self::MIN_PHONE_DIGITS) {
                continue;
            }

            $keys[] = substr($digits, -self::NATIONAL_PHONE_DIGITS);

            if (strlen($digits) > self::MAX_PHONE_DIGITS) {
                $keys = [...$keys, ...self::numbersIn($groups[0])];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Several numbers with nothing but spaces between them: which digits make one cannot be told, so
     * every run of groups as long as a number counts.
     *
     * @param  list<string>  $groups
     * @return list<string>
     */
    private static function numbersIn(array $groups): array
    {
        $numbers = [];

        foreach (array_keys($groups) as $start) {
            $run = '';

            foreach (array_slice($groups, $start) as $group) {
                $run .= $group;

                if (strlen($run) >= self::NATIONAL_PHONE_DIGITS) {
                    $numbers[] = substr($run, -self::NATIONAL_PHONE_DIGITS);

                    // Written with nothing in between at all, one after the other, with a prefix or without
                    foreach ([$run, (string) preg_replace('/^(?:00)?34/', '', $run)] as $digits) {
                        foreach (str_split($digits, self::NATIONAL_PHONE_DIGITS) as $number) {
                            if (strlen($number) === self::NATIONAL_PHONE_DIGITS) {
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

    /** A pattern for a word, already without accents, whatever accents it is written with */
    private function anyAccent(string $word): string
    {
        /** @var array<string, string>|null $accented */
        static $accented = null;

        if ($accented === null) {
            $accented = [];

            foreach (range(0xC0, 0x24F) as $code) {
                $letter = mb_chr($code);
                $plain = self::nameKey($letter);

                if (preg_match('/^[a-z]$/', $plain) === 1) {
                    $accented[$plain] = ($accented[$plain] ?? '').$letter;
                }
            }
        }

        $pattern = '';

        foreach (mb_str_split($word) as $letter) {
            // As one letter, or with the mark apart
            $pattern .= (isset($accented[$letter]) ? '['.$letter.$accented[$letter].']' : preg_quote($letter, '/')).'\p{M}*+';
        }

        return $pattern;
    }
}
