<?php

declare(strict_types=1);

namespace App\OneC\Api\Response;

use OpenApi\Attributes as OA;

/** Новый токен подключения: показывается один раз, в базе только хэш. */
#[OA\Schema(
    schema: 'OneCTokenResponse',
    required: ['token', 'handshake_url'],
    properties: [
        new OA\Property(property: 'token', type: 'string'),
        new OA\Property(property: 'handshake_url', type: 'string'),
    ],
)]
final readonly class OneCTokenResponse
{
    public function __construct(#[\SensitiveParameter] private string $token, private string $handshakeUrl)
    {
    }

    /** @return array{token: string, handshake_url: string} */
    public function toArray(): array
    {
        return ['token' => $this->token, 'handshake_url' => $this->handshakeUrl];
    }
}
