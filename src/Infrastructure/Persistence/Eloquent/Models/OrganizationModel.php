<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Domain\Enums\OrganizationType;
use Modules\Contacts\Infrastructure\Mail\AgreementMailSubject;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\Concerns\TellsWhetherItChanged;
use Modules\Contacts\Infrastructure\PersonalData\SharedAddresses;

/**
 * An outside organization the association deals with. Deleting it deletes everything that hangs
 * from it through the database's cascade (people now; history, agreements and links as they arrive).
 *
 * @property string $id
 * @property string $name
 * @property OrganizationType $type
 * @property OrganizationStatus $status
 * @property string|null $website
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string|null $notes
 * @property Carbon|null $last_movement_at of an archived one: when it was archived, or the last note or person since; empty when it was archived before this was kept
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property bool $details_settled only read: earlier versions erased its people one by one, and wrote here that what of its email and phone was theirs was already out. One left half way then still says so (contacts#57)
 * @property-read Collection<int, PersonModel> $people
 * @property-read Collection<int, InteractionModel> $interactions
 * @property-read Collection<int, AgreementModel> $agreements
 * @property-read Collection<int, LinkModel> $links
 */
final class OrganizationModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;
    use TellsWhetherItChanged;

    protected $table = 'contacts_organizations';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'name',
        'type',
        'status',
        'website',
        'email',
        'phone',
        'address',
        'notes',
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected static function booted(): void
    {
        // Whoever archives it, and however: its people are kept for some time counted from here. In use
        // again, it stops
        self::saving(static function (self $organization): void {
            if ($organization->isDirty('status')) {
                $organization->last_movement_at = $organization->status === OrganizationStatus::Archived ? now() : null;
                $organization->details_settled = false;
            }
        });

        // The database takes its agreements along without their model events: they are read before
        // it goes, so their notices go too
        self::deleting(static function (self $organization): void {
            $organization->setRelation('agreements', $organization->agreements()->get());

            // Its people go the same way, and somebody elsewhere may be left with an address of theirs
            $people = $organization->people()->orderBy('id')->get();
            $people->each(static fn (PersonModel $person) => SharedAddresses::leave($person->email, $person->name, $person->email_is_shared, $people->modelKeys()));
        });

        self::deleted(static function (self $organization): void {
            AgreementMailSubject::forgetOnceDeleted(...$organization->agreements->modelKeys());
        });
    }

    protected function casts(): array
    {
        return [
            'type' => OrganizationType::class,
            'status' => OrganizationStatus::class,
            'last_movement_at' => 'datetime',
            'details_settled' => 'boolean',
        ];
    }

    /**
     * Something happened with an archived organization: its people are kept counting from then. It never goes
     * back, so taking away what happened does not bring their erasure forward (contacts#37). One archived
     * nobody knows when waits for the night that starts to count it.
     */
    public static function moved(string $id, DateTimeInterface $moment): void
    {
        self::query()
            ->whereKey($id)
            ->where('status', OrganizationStatus::Archived->value)
            ->where('last_movement_at', '<', $moment)
            ->toBase()
            ->update(['last_movement_at' => $moment]);
    }

    public static function formColumns(): array
    {
        return ['name', 'type', 'website', 'email', 'phone', 'address', 'notes'];
    }

    /**
     * @return HasMany<PersonModel, $this>
     */
    public function people(): HasMany
    {
        return $this->hasMany(PersonModel::class, 'organization_id');
    }

    /**
     * @return HasMany<InteractionModel, $this>
     */
    public function interactions(): HasMany
    {
        return $this->hasMany(InteractionModel::class, 'organization_id');
    }

    /**
     * @return HasMany<AgreementModel, $this>
     */
    public function agreements(): HasMany
    {
        return $this->hasMany(AgreementModel::class, 'organization_id');
    }

    /**
     * Records linked to the organization itself. Those linked to one of its agreements hang from
     * the agreement (AgreementModel::links()); deleting the organization deletes both.
     *
     * @return HasMany<LinkModel, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(LinkModel::class, 'organization_id')->whereNull('agreement_id');
    }

    /**
     * @param  Builder<OrganizationModel>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', OrganizationStatus::Active->value);
    }
}
