<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\PersonalData;

use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\PersonModel;
use SensitiveParameter;

/**
 * Remembers that an address was of several people once only one card is left with it (contacts#29).
 * Otherwise that one would be handed over, and erased, for whoever else writes from it.
 */
final class SharedAddresses
{
    /**
     * A card stops having an address: deleted, or with another one.
     *
     * @param  bool  $wasShared  whether it was marked itself
     * @param  array<int, mixed>  $leaving  ids of every card that leaves it at once
     */
    public static function leave(#[SensitiveParameter] ?string $email, #[SensitiveParameter] string $name, bool $wasShared, array $leaving): void
    {
        $address = ContactDetails::emailKey($email);

        if ($address === '') {
            return;
        }

        $left = PersonModel::query()->withAddress($address)->whereKeyNot($leaving)->orderBy('id')->get(['id', 'name']);
        $nameKey = ContactDetails::nameKey($name);

        if ($wasShared || $left->contains(static fn (PersonModel $person): bool => ContactDetails::nameKey($person->name) !== $nameKey)) {
            PersonModel::query()->whereKey($left->modelKeys())->update(['email_is_shared' => true]);
        }
    }
}
