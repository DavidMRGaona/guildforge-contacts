<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

/**
 * What has to be written for nothing to name a person (contacts#29), by table: id => column => value.
 */
final readonly class ContactsChanges
{
    /**
     * @param  array<string, array<string, string|null>>  $organizations
     * @param  array<string, array<string, string|null>>  $people  the cards of others
     * @param  array<string, array<string, string|null>>  $agreements
     * @param  array<string, array<string, string|null>>  $interactions
     * @param  list<string>  $doubtfulTelephones  ids of the organizations whose telephones keep digits like theirs,
     *                                            since they may be a piece of other numbers (contacts#48)
     * @param  array<string, list<string>>  $doubtfulTexts  id of the organization => which of its texts keep digits that
     *                                                      may be their telephone without its country (contacts#59)
     */
    public function __construct(
        public array $organizations,
        public array $people,
        public array $agreements,
        public array $interactions,
        public array $doubtfulTelephones = [],
        public array $doubtfulTexts = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->organizations === [] && $this->people === [] && $this->agreements === [] && $this->interactions === [];
    }

    /**
     * How many texts that are not about the person name them.
     *
     * @param  array<int, mixed>  $ownEntries  ids of the entries of the history with them
     */
    public function textsOfOthers(array $ownEntries): int
    {
        $texts = 0;

        foreach ([$this->organizations, $this->people, $this->agreements, array_diff_key($this->interactions, array_flip($ownEntries))] as $rows) {
            foreach ($rows as $changes) {
                $texts += count(array_diff(array_keys($changes), ['email', 'phone']));
            }
        }

        return $texts;
    }
}
