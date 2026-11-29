<?php

declare(strict_types=1);

namespace App\Shared\Security\Spa;

use Symfony\Component\HttpFoundation\JsonResponse;

final class SpaProblem
{
    /** @param array<string, string> $fields */
    public static function response(int $status, string $code, string $message, array $fields = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ([] !== $fields) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status, ['Cache-Control' => 'no-store']);
    }
}
