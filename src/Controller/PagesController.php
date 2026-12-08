<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Controller;

use Doublespark\ContaoAtlasBundle\Service\PageContentEditor;
use Doublespark\ContaoAtlasBundle\Service\PageFaqEditor;
use Doublespark\ContaoAtlasBundle\Service\PageMetaWriter;
use Doublespark\ContaoAtlasBundle\Service\VersionStepFailed;
use Doublespark\ContaoAtlasBundle\Service\WriteRefused;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * v0.4. GET /atlas-api/pages?url=<page address or path> returns {id, alias, pageTitle, description} for the page with that alias (409 when several site
 * roots share it, 404 when none). POST or PUT /atlas-api/pages/{id} sets pageTitle and description (either or both) and answers with the new values and
 * the previous ones; POST is accepted because some servers' nginx refuses PUT (Urban Square, 405). Bearer token on both, 401 without it.
 *
 * v0.10. The page answer carries `url`. The update also takes `alias` (PageMetaWriter: descendants, redirects, versions). GET and POST|PUT
 * /atlas-api/pages/{id}/content read and change the page's content elements (PageContentEditor).
 *
 * v0.11. GET and POST|PUT /atlas-api/pages/{id}/faqs read and change the page's FAQs in the shape Atlas names (PageFaqEditor).
 */
class PagesController
{
    use BearerAuth;

    private const MAX_LENGTH = 255;

    public function __construct(private readonly PageMetaWriter $writer, private readonly string $tokenHash, private readonly ?PageContentEditor $content = null, private readonly ?PageFaqEditor $faqs = null)
    {
    }

    public function show(Request $request): Response
    {
        if (null !== $denied = $this->authenticate($request)) {
            return $denied;
        }

        try {
            $url = trim((string) $request->query->get('url', ''));
            if ('' === $url) {
                return $this->error('url is required.', 400);
            }
            $pages = $this->writer->findByUrl($url);
            if ([] === $pages) {
                return $this->error('No page on this site has that address.', 404);
            }
            if (\count($pages) > 1) {
                return $this->error('More than one page has that address (ids '.implode(', ', array_column($pages, 'id')).'), so none was chosen.', 409);
            }

            return new JsonResponse($pages[0], 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function update(Request $request, int $id): Response
    {
        if (null !== $denied = $this->authenticate($request)) {
            return $denied;
        }

        try {
            if (null === $this->writer->find($id)) {
                return $this->error('Not found.', 404);
            }
            $data = json_decode($request->getContent(), true);
            if (!\is_array($data) || array_is_list($data)) {
                return $this->error('Body must be a JSON object.', 400);
            }
            $fields = array_intersect_key($data, array_flip(['pageTitle', 'description', 'alias']));
            if ([] === $fields) {
                return $this->error('Send pageTitle, description, alias or any of them together.', 400);
            }
            foreach ($fields as $name => $value) {
                if (!\is_string($value)) {
                    return $this->error("$name must be a string.", 400);
                }
                if ('alias' !== $name && mb_strlen($value) > self::MAX_LENGTH) {
                    return $this->error("$name must be a string of ".self::MAX_LENGTH.' characters or fewer.', 400);
                }
            }

            return new JsonResponse($this->writer->save($id, $fields), 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** v0.10. GET /atlas-api/pages/{id}/content: the page's articles and their elements, in Contao's order. */
    public function content(Request $request, int $id): Response
    {
        if (null !== $denied = $this->authenticate($request)) {
            return $denied;
        }

        try {
            if (null === $this->content || null === $this->writer->find($id)) {
                return $this->error('Not found.', 404);
            }

            return new JsonResponse($this->content->read($id), 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** v0.10. POST|PUT /atlas-api/pages/{id}/content: {operations:[...]}, all checked first, then applied in order in one transaction. */
    public function contentWrite(Request $request, int $id): Response
    {
        if (null !== $denied = $this->authenticate($request)) {
            return $denied;
        }

        try {
            if (null === $this->content || null === $this->writer->find($id)) {
                return $this->error('Not found.', 404);
            }
            $data = json_decode($request->getContent(), true);
            if (!\is_array($data) || array_is_list($data)) {
                return $this->error('Body must be a JSON object.', 400);
            }

            return new JsonResponse($this->content->apply($id, $data), 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** v0.11. GET /atlas-api/pages/{id}/faqs?shape=...: the page's FAQs and what would stop a write. The shape's settings are query parameters. */
    public function faqs(Request $request, int $id): Response
    {
        if (null !== $denied = $this->authenticate($request)) {
            return $denied;
        }

        try {
            if (null === $this->faqs || null === $this->writer->find($id)) {
                return $this->error('Not found.', 404);
            }

            return new JsonResponse($this->faqs->read($id, $request->query->all()), 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** v0.11. POST|PUT /atlas-api/pages/{id}/faqs: {config, operations:[create, publish, reorder]}, all checked first, then applied in one transaction. */
    public function faqsWrite(Request $request, int $id): Response
    {
        if (null !== $denied = $this->authenticate($request)) {
            return $denied;
        }

        try {
            if (null === $this->faqs || null === $this->writer->find($id)) {
                return $this->error('Not found.', 404);
            }
            $data = json_decode($request->getContent(), true);
            if (!\is_array($data) || array_is_list($data)) {
                return $this->error('Body must be a JSON object.', 400);
            }

            return new JsonResponse($this->faqs->apply($id, $data), 200);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /**
     * A refusal is its own status (400, 404, 422) with the field or index it is about; a failed version step is a 500 naming the step; anything else
     * is a 500 carrying the exception class and message, never a trace (the caller holds the valid token).
     */
    private function failure(\Throwable $e): JsonResponse
    {
        if ($e instanceof WriteRefused) {
            return new JsonResponse($e->body(), $e->status);
        }
        if ($e instanceof VersionStepFailed) {
            return new JsonResponse(['error' => 'Contao\'s version step failed, so nothing was saved.', 'step' => 'versions', 'version_step' => $e->step,
                'table' => $e->table, 'id' => $e->id, 'message' => mb_substr((string) $e->getPrevious()?->getMessage(), 0, 1000)], 500);
        }

        return new JsonResponse(['error' => 'The page could not be read or saved.', 'exception' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 1000)], 500);
    }
}
