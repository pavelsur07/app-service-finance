<?php

declare(strict_types=1);

namespace App\OneC\Controller;

use App\Company\Security\PublicAccess;
use App\OneC\Exception\OneCApiException;
use App\OneC\Infrastructure\Query\ImportQuery;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

#[PublicAccess]
final class ImportsController
{
    #[Route('/api/onec/v1/imports', name: 'onec_imports', methods: ['GET'])]
    #[Route('/api/onec/v1/imports/{id}', name: 'onec_import', requirements: ['id' => '(?i:'.Requirement::UID_RFC9562.')'], methods: ['GET'])]
    #[Route('/api/onec/v1/imports/{id}/errors', name: 'onec_import_errors', requirements: ['id' => '(?i:'.Requirement::UID_RFC9562.')'], methods: ['GET'])]
    public function __invoke(Request $request, ImportQuery $imports, ?string $id = null): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            if (!preg_match('/^Bearer ([a-f0-9]{64})$/iD', $request->headers->get('Authorization', ''), $matches)) {
                throw new OneCApiException(401, 'invalid_token', 'Нужен токен подключения.');
            }
            $page = $request->query->all()['page'] ?? '1';
            if (!\is_string($page) || !preg_match('/^[1-9][0-9]{0,7}$/D', $page)) {
                throw new OneCApiException(422, 'invalid_page', 'Страница должна быть положительным числом до 8 цифр.');
            }

            return new JsonResponse($imports->read($matches[1], $id, 'onec_import_errors' === $request->attributes->get('_route'), (int) $page), 200, $headers);
        } catch (OneCApiException $e) {
            if (429 === $e->status) {
                $headers['Retry-After'] = '60';
            }

            return new JsonResponse(['error' => $e->error, 'message' => $e->getMessage()], $e->status, $headers);
        }
    }
}
