<?php

declare(strict_types=1);

namespace App\Shared\Security\Spa;

use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

final class SpaJsonInput
{
    /** @return array<array-key, mixed> */
    public static function read(Request $request): array
    {
        if ('json' !== $request->getContentTypeFormat()) {
            throw new SpaHttpException(415, 'unsupported_media_type', 'Требуется JSON.');
        }

        try {
            return $request->toArray();
        } catch (JsonException) {
            throw new SpaHttpException(400, 'invalid_json', 'Некорректный JSON.');
        }
    }
}
