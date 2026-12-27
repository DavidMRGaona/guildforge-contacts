<?php

declare(strict_types=1);

namespace Modules\Contacts\Domain\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The people of an archived organization stay for another night, since one of them could not be erased
 * (contacts#57). Reported for whoever looks after the site to see it: it says which organization and what
 * kind of failure, never the failure itself, whose message may hold names, addresses or telephones.
 */
final class ArchivedPeopleNotErasedException extends RuntimeException
{
    /** @var array{organization_id: string, cause: string, code: string, at: string} */
    private readonly array $context;

    public function __construct(string $organizationId, Throwable $cause)
    {
        // Not as the previous one: the log would write its message
        parent::__construct('The people of an archived organization could not be erased.');

        $this->context = [
            'organization_id' => $organizationId,
            'cause' => $cause::class,
            'code' => (string) $cause->getCode(),
            'at' => "{$cause->getFile()}:{$cause->getLine()}",
        ];
    }

    /**
     * What the log says next to it.
     *
     * @return array{organization_id: string, cause: string, code: string, at: string}
     */
    public function context(): array
    {
        return $this->context;
    }
}
