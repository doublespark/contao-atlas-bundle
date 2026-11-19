<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

use Contao\Controller;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;

/**
 * v0.10. Contao's own version history for every row the API changes, so a person can see and restore the earlier state in the back end
 * (the "Versions" panel of the page or the content element).
 *
 * open() runs before the row is changed: Controller::loadDataContainer($table) through the framework adapter (Versions reads the table's DCA, and
 * skips tables whose DCA does not enable versioning), then new \Contao\Versions($table, $id) and initialize(), which stores the current state as the
 * first version when the row has none yet. close() runs after the save: create() records the new state. Any throw from either step becomes
 * VersionStepFailed, and the writer rolls the whole action back, so nothing is written without its version.
 *
 * The version number reported is read from tl_version (MAX(version) for that fromTable and pid) rather than taken from create(): create() returns
 * nothing on Contao 4.13 (inference from memory of the 4.13 source, which is not on this machine), and the table read works on 4.13 and 5.x alike
 * (tl_version has pid, fromTable and version on both, also from memory). 0 means Contao stored no version (versioning off for the table).
 *
 * INFERENCE, NOT CHECKED: Versions is constructed directly with new after framework->initialize() (an adapter cannot construct); setUsername() and
 * setUserId() exist on Contao 5.x (and, as remembered, late 4.x) and are called only when present, so the back end shows "Atlas API" rather than an
 * empty user for these versions. Not run against a live Contao.
 */
class ContaoVersions
{
    public const USERNAME = 'Atlas API';

    public function __construct(private readonly ContaoFramework $framework, private readonly Connection $db)
    {
    }

    /** Before the change: the version object, with the current state stored if the row had no version yet. */
    public function open(string $table, int $id): object
    {
        try {
            $this->framework->initialize();
            $this->framework->getAdapter(Controller::class)->loadDataContainer($table);
            $versions = $this->make($table, $id);
            if (method_exists($versions, 'setUsername')) {
                $versions->setUsername(self::USERNAME);
            }
            if (method_exists($versions, 'setUserId')) {
                $versions->setUserId(0);
            }
            $versions->initialize();

            return $versions;
        } catch (\Throwable $e) {
            throw new VersionStepFailed($table, $id, 'initialize', $e);
        }
    }

    /** After the save: records the new state and answers the row's latest version number. */
    public function close(object $versions, string $table, int $id): int
    {
        try {
            $versions->create();
        } catch (\Throwable $e) {
            throw new VersionStepFailed($table, $id, 'create', $e);
        }

        return $this->latest($table, $id);
    }

    /** The latest version number Contao holds for the row (0 when none). */
    public function latest(string $table, int $id): int
    {
        return (int) $this->db->fetchOne('SELECT MAX(version) FROM tl_version WHERE fromTable = ? AND pid = ?', [$table, $id]);
    }

    /** The one place a Versions object is built. */
    protected function make(string $table, int $id): object
    {
        return new \Contao\Versions($table, $id);
    }
}
