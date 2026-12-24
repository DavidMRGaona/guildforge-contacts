<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\Concerns\TellsWhetherItChanged;
use Modules\Contacts\Infrastructure\PersonalData\ContactDetails;
use Modules\Contacts\Infrastructure\PersonalData\SharedAddresses;
use SensitiveParameter;

/**
 * A contact person, always inside an organization. Only what is needed to reach them is stored:
 * name, role, email, phone and a free note.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $role
 * @property string|null $email
 * @property bool $email_is_shared whether several people use the address
 * @property string|null $phone
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OrganizationModel $organization
 */
final class PersonModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;
    use TellsWhetherItChanged;

    protected $table = 'contacts_people';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'organization_id',
        'name',
        'role',
        'email',
        'email_is_shared',
        'phone',
        'notes',
    ];

    protected $attributes = [
        'email_is_shared' => false,
    ];

    protected static function booted(): void
    {
        self::created(static function (self $person): void {
            OrganizationModel::moved($person->organization_id, now());
            // Theirs may be there too
            OrganizationModel::query()->whereKey($person->organization_id)->where('details_settled', true)->toBase()->update(['details_settled' => false]);
        });

        self::updated(static function (self $person): void {
            $before = $person->getOriginal('email');

            if (ContactDetails::emailKey($before) !== ContactDetails::emailKey($person->email)) {
                SharedAddresses::leave($before, (string) $person->getOriginal('name'), (bool) $person->getOriginal('email_is_shared'), [$person->id]);
            }
        });

        self::deleted(static fn (self $person) => SharedAddresses::leave($person->email, $person->name, $person->email_is_shared, [$person->id]));
    }

    protected function casts(): array
    {
        return [
            'email_is_shared' => 'boolean',
        ];
    }

    /**
     * Those with an address, however it is written.
     *
     * @param  Builder<PersonModel>  $query
     * @param  string  $address  as ContactDetails::emailKey() gives it
     */
    public function scopeWithAddress(Builder $query, #[SensitiveParameter] string $address): void
    {
        $query->whereRaw('LOWER(TRIM(email)) = ?', [$address]);
    }

    public static function formColumns(): array
    {
        return ['name', 'role', 'email', 'email_is_shared', 'phone', 'notes'];
    }

    /**
     * @return BelongsTo<OrganizationModel, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(OrganizationModel::class, 'organization_id');
    }
}
