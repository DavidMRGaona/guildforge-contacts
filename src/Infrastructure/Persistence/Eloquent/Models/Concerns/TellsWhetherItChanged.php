<?php

declare(strict_types=1);

namespace Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Tells whether somebody changed what a form shows since it was opened (contacts#29).
 *
 * @phpstan-require-extends Model
 */
trait TellsWhetherItChanged
{
    /**
     * The columns its form writes. What changes on its own (archiving, a reminder sent) is no reason to
     * refuse a form.
     *
     * @return list<string>
     */
    abstract public static function formColumns(): array;

    public function fingerprint(): string
    {
        // As the database gave it, whatever the casts. One just created does not know its empty columns
        $stored = [...array_fill_keys(static::formColumns(), null), ...Arr::only((array) $this->getRawOriginal(), static::formColumns())];
        ksort($stored);

        return hash('sha256', serialize($stored));
    }
}
