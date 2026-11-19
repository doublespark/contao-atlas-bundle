<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\EventListener;

use Doctrine\DBAL\Connection;
use Doublespark\ContaoAtlasBundle\Service\RedirectStore;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * v0.10. Answers the 301s the bundle stored in its own table (tl_atlas_redirect), on a site without terminal42/contao-url-rewrite. Registered on
 * kernel.request at priority 40, above Symfony's router listener (32), so an old address is redirected before routing looks for a page.
 *
 * Kept cheap because it runs on every request: only the main request, only GET and HEAD, never the API or the back end, then one check that the
 * table exists (once per request) and one indexed lookup on source_path. A rule with status_code 0 is switched off (RedirectStore's loop guard).
 * A rule for a host beats a rule for any host; among equals the newest wins. The query string is carried over.
 *
 * Note: a rule wins over a page, so a page created later at an old address is shadowed until its rule is switched off (status_code 0).
 * Not run in a real kernel here: tests/pages_write_sqlite.php drives __invoke with a stand-in event.
 */
class RedirectListener
{
    private ?int $checkedFor = null;
    private bool $tableExists = false;

    public function __construct(private readonly Connection $db)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!\in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return;
        }
        $path = rawurldecode($request->getPathInfo());
        if ('/' === $path || '/contao' === $path || str_starts_with($path, '/contao/') || str_starts_with($path, '/atlas-api/')) {
            return;
        }
        if (!$this->tableExists($request)) {
            return;
        }

        $row = $this->db->fetchAssociative(
            'SELECT target_path, status_code FROM '.RedirectStore::OWN_TABLE." WHERE source_path = ? AND status_code > 0 AND host IN ('', ?) ORDER BY host DESC, id DESC LIMIT 1",
            [$path, strtolower($request->getHost())],
        );
        if (false === $row || '' === (string) $row['target_path']) {
            return;
        }
        $target = (string) $row['target_path'];
        $query = $request->getQueryString();
        if (null !== $query && '' !== $query && !str_contains($target, '?')) {
            $target .= '?'.$query;
        }
        $status = (int) $row['status_code'];
        $event->setResponse(new RedirectResponse($target, \in_array($status, [301, 302, 303, 307, 308], true) ? $status : 301));
    }

    private function tableExists(object $request): bool
    {
        $key = spl_object_id($request);
        if ($this->checkedFor !== $key) {
            $this->checkedFor = $key;
            try {
                $this->tableExists = $this->db->createSchemaManager()->tablesExist([RedirectStore::OWN_TABLE]);
            } catch (\Throwable) {
                $this->tableExists = false;
            }
        }

        return $this->tableExists;
    }
}
