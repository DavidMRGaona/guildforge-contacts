<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Illuminate\Support\Str;

/**
 * Where somebody has to look once a person is erased, since the digits there may be theirs or anything else: the
 * names of the organizations and which of their texts (contacts#48, contacts#59). Never the digits nor the text.
 */
final readonly class PlacesToLookAt
{
    /** Those said by their name: with them all, an answer to a request would not fit */
    private const int NAMED = 3;

    private const int NAME_LENGTH = 30;

    /**
     * @param  list<string>  $telephones  organizations, by the telephones
     * @param  array<string, list<string>>  $texts  organization => which texts: `notes`, `people`, `agreements`, `history`
     */
    public function __construct(public array $telephones = [], public array $texts = []) {}

    /** «Tienda (notas, historial), Otra (acuerdos)» */
    public function describeTexts(): string
    {
        $places = [];

        foreach (array_slice($this->texts, 0, self::NAMED, true) as $organization => $texts) {
            $places[] = Str::limit((string) $organization, self::NAME_LENGTH).' ('.implode(', ', array_map(
                static fn (string $text): string => __("contacts::personal_data.people.places.{$text}"),
                $texts,
            )).')';
        }

        $more = count($this->texts) - count($places);

        return implode(', ', $places).($more > 0 ? ' '.trans_choice('contacts::personal_data.people.places.more', $more, ['count' => $more]) : '');
    }
}
