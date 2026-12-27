<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Modules\Contacts\Domain\Exceptions\UnsearchableTextException;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use Normalizer;
use SensitiveParameter;

/**
 * What names somebody in a text written by the team (contacts#29): their addresses, telephones and
 * full names. Only what can hardly be anybody else's is looked for: a name of one word is a word like
 * any other. Whole words, whatever their capitals and accents, and telephones however they are spaced.
 */
final readonly class ContactDetails
{
    /** Ways of writing the same mark, the first one to compare them */
    private const array MARKS = ["'’‘ʼ`´", '-‐‑–'];

    /** @var list<string> */
    private array $patterns;

    /**
     * @param  list<string>  $emails
     * @param  array<int|string, string>  $names  as nameKey() gives them (a number comes back as an int) => as they are written
     * @param  array<int|string, list<string>>  $longer  by nameKey(): the names of others that hold it
     */
    private function __construct(
        #[SensitiveParameter] private array $emails,
        #[SensitiveParameter] private array $names,
        #[SensitiveParameter] private TelephoneNumbers $phones,
        #[SensitiveParameter] array $longer = [],
    ) {
        $patterns = [];

        foreach ($emails as $email) {
            // An address inside a link is written with its «@» encoded
            $address = str_replace('@', '(?:@|%40)', preg_quote($email, '/'));
            $patterns[] = '/(?<![\p{L}\p{N}._%+-])'.$address.'(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}])/iu';
        }

        $patterns = [...$patterns, ...$phones->patterns()];

        // The longest first, so none is left half hidden by another
        uksort($names, static fn (int|string $a, int|string $b): int => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        foreach ($names as $key => $name) {
            if (str_contains((string) $key, ' ')) {
                $patterns[] = $this->namePattern($name, $longer[$key] ?? []);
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
        $phones = TelephoneNumbers::none();

        foreach ($people as $person) {
            $emails[] = self::emailKey($person->email);
            $names[self::nameKey($person->name)] = $person->name;
            $phones = $phones->with(TelephoneNumbers::in($person->phone));
        }

        return new self(array_values(array_unique(array_filter($emails))), $names, $phones);
    }

    /**
     * Those that the others do not have too: a namesake, the shop's telephone, a shared address. A name
     * inside a longer one of the others («Marta Ruiz», «Marta Ruiz Gómez») is not looked for there.
     */
    public function apartFrom(self $others): self
    {
        $longer = [];

        foreach (array_keys($this->names) as $name) {
            foreach ($others->names as $key => $written) {
                if ($key !== $name && str_contains(" {$key} ", " {$name} ")) {
                    $longer[$name][] = $written;
                }
            }
        }

        return new self(
            array_values(array_diff($this->emails, $others->emails)),
            array_diff_key($this->names, $others->names),
            $this->phones->without($others->phones),
            $longer,
        );
    }

    public function withoutAddresses(): self
    {
        return new self([], $this->names, $this->phones);
    }

    public function hasAddress(?string $email): bool
    {
        return in_array(self::emailKey($email), $this->emails, true);
    }

    /** The text with the given words in place of whatever names the person */
    public function hideIn(#[SensitiveParameter] string $text, string $placeholder): string
    {
        foreach ($this->patterns as $pattern) {
            $hidden = preg_replace_callback($pattern, static fn (): string => $placeholder, $text);

            if ($hidden === null) {
                throw UnsearchableTextException::make();
            }

            $text = $hidden;
        }

        return $text;
    }

    /** Only theirs of a telephone field */
    public function telephonesIn(#[SensitiveParameter] string $field): string
    {
        return $this->phones->foundIn($field);
    }

    /**
     * A telephone field without theirs.
     *
     * @param  bool  $withDoubtful  false to leave out too what may be theirs or a piece of others
     */
    public function takeOutOfTelephones(#[SensitiveParameter] string $field, bool $withDoubtful = true): ?string
    {
        return $this->phones->takeOutOf($field, $withDoubtful);
    }

    /** Whether a text may hold their telephone without its country, though nobody can tell (TelephoneNumbers::mayBeWrittenIn()) */
    public function mayBeWrittenIn(#[SensitiveParameter] string $text): bool
    {
        return $this->phones->mayBeWrittenIn($text);
    }

    /**
     * The telephones of several, to look for them together.
     *
     * @param  list<self>  $everybody
     */
    public static function telephonesOfAll(array $everybody): TelephoneNumbers
    {
        return array_reduce($everybody, static fn (TelephoneNumbers $all, self $details): TelephoneNumbers => $all->with($details->phones), TelephoneNumbers::none());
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

        foreach (self::MARKS as $marks) {
            $plain = (string) preg_replace('/['.preg_quote($marks, '/').']/u', mb_substr($marks, 0, 1), $plain);
        }

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $plain)));
    }

    /**
     * @param  list<string>  $longer  names it is not looked for in
     */
    private function namePattern(string $name, array $longer): string
    {
        $build = static function (callable $word) use ($name, $longer): string {
            $whole = static fn (string $written): string => '(?<![\p{L}\p{N}])'
                .implode('\s+', array_map($word, preg_split('/\s+/u', trim($written)) ?: []))
                .'(?![\p{L}\p{N}\p{M}])';
            $skipped = $longer === [] ? '' : '(?:'.implode('|', array_map($whole, $longer)).')(*SKIP)(*FAIL)|';

            return '/'.$skipped.$whole($name).'/iu';
        };
        $anyAccent = $build($this->anyAccent(...));

        // Every accent of a very long name does not fit in a pattern: then as it is written
        return @preg_match($anyAccent, '') === false
            ? $build(static fn (string $word): string => preg_quote($word, '/'))
            : $anyAccent;
    }

    /** A pattern for a word, whatever accents and marks it is written with */
    private function anyAccent(string $word): string
    {
        /** @var array<string, string>|null $accented */
        static $accented = null;

        if ($accented === null) {
            $accented = [];

            foreach ([...range(0xC0, 0x24F), ...range(0x1E00, 0x1EFF)] as $code) {
                $letter = mb_chr($code);
                $plain = self::nameKey($letter);

                if (mb_strtolower($letter) === $letter && preg_match('/^[a-z]$/', $plain) === 1) {
                    $accented[$plain] = ($accented[$plain] ?? '').$letter;
                }
            }
        }

        $composed = Normalizer::normalize($word, Normalizer::FORM_C);
        $pattern = '';

        foreach (mb_str_split(is_string($composed) ? $composed : $word) as $letter) {
            if (preg_match('/^\p{M}$/u', $letter) === 1) {
                // Taken by the letter before it
                continue;
            }

            $plain = self::nameKey($letter);
            $same = $letter.$plain.($accented[$plain] ?? '');

            foreach (self::MARKS as $marks) {
                $same .= ! str_contains($marks, $letter) ? '' : $marks;
            }

            // As one letter, or with the mark apart
            $pattern .= '['.preg_quote($same, '/').']\p{M}*+';
        }

        return $pattern;
    }
}
