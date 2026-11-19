<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

/** v0.10. Contao's version step (Versions::initialize or ::create) threw: the write is rolled back and the answer is a 500 naming the step. */
final class VersionStepFailed extends \RuntimeException
{
    public function __construct(public readonly string $table, public readonly int $id, public readonly string $step, \Throwable $previous)
    {
        parent::__construct("Contao's version step ($step) failed for $table.$id: ".$previous->getMessage(), 0, $previous);
    }
}
