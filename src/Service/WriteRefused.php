<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

/**
 * v0.10. A page or content write the bundle refuses before (or instead of) saving: the HTTP status (400, 404, 422), the message, and the field
 * (alias) or the operation index it is about. Thrown inside the write transaction it rolls everything back.
 */
final class WriteRefused extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $field = null, public readonly ?int $index = null)
    {
        parent::__construct($message);
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        $body = ['error' => $this->getMessage()];
        if (null !== $this->field) {
            $body['field'] = $this->field;
        }
        if (null !== $this->index) {
            $body['index'] = $this->index;
        }

        return $body;
    }
}
