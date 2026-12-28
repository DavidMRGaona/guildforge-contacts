<?php

declare(strict_types=1);

namespace Modules\Contacts\Console\Commands;

use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Contacts\Domain\Enums\OrganizationStatus;
use Modules\Contacts\Domain\Exceptions\ArchivedPeopleNotErasedException;
use Modules\Contacts\Infrastructure\Persistence\Eloquent\Models\OrganizationModel;
use Modules\Contacts\Infrastructure\PersonalData\ContactsEraser;
use Modules\Contacts\Infrastructure\Privacy\ArchivedPeopleRetention;
use Throwable;

/**
 * Erases the people of the organizations archived for longer than «Privacidad» says (contacts#37), as
 * when one of them asks for it. Those of each organization go together or not at all (contacts#57). The
 * organization, its agreements and its links stay.
 */
final class EraseArchivedPeopleCommand extends Command
{
    private const int BATCH = 100;

    protected $signature = 'contacts:erase-archived-people';

    protected $description = 'Erase the people of archived organizations once their retention period is over';

    public function handle(ArchivedPeopleRetention $retention, ContactsEraser $eraser): int
    {
        $this->startCounting();
        $erased = 0;
        $failed = 0;
        $toLookAt = [];

        try {
            // Before anything: an unreadable period is told even with nobody to erase
            $retention->period();

            $archived = OrganizationModel::query()
                ->where('status', OrganizationStatus::Archived->value)
                ->whereNotNull('last_movement_at')
                ->whereHas('people');

            foreach ($archived->lazyById(self::BATCH) as $organization) {
                if (! $retention->isOver($organization)) {
                    continue;
                }

                // One that fails keeps all its people for another night, and never stops the others
                try {
                    foreach ($eraser->eraseArchived($organization, $retention) as $changes) {
                        $erased++;
                        $toLookAt = [...$toLookAt, ...$changes->doubtfulTelephones, ...array_keys($changes->doubtfulTexts)];
                    }
                } catch (RetentionPolicyUnavailableException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    $failed++;
                    // In the page of errors, since the same may happen every night. Never the failure itself
                    report(new ArchivedPeopleNotErasedException($organization->id, $exception));
                }
            }
        } catch (RetentionPolicyUnavailableException) {
            $this->components->warn('The retention period cannot be read: nothing else is erased this time.');
            $failed++;
        }

        if ($erased > 0) {
            Log::info('Contacts: people of archived organizations erased', ['people' => $erased]);
        }

        $this->components->info("People of archived organizations erased: {$erased}.");

        if ($toLookAt !== []) {
            // Which ones, in the log
            $this->components->warn('Organizations whose telephones or notes somebody has to look at: '.count(array_unique($toLookAt)).'.');
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Those archived before their last movement was kept count from now: later than it was, never earlier. Without
     * touching anything else, not even when they were last changed.
     */
    private function startCounting(): void
    {
        OrganizationModel::query()
            ->where('status', OrganizationStatus::Archived->value)
            ->whereNull('last_movement_at')
            ->toBase()
            ->update(['last_movement_at' => now()]);
    }
}
