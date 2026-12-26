<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\OneC\Api\Response\OneCStatementListResponse;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Последние выгрузки выписок подключения и сверка остатков. Ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/onec/connections/{id}/statements', name: 'api_onec_statement_list', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class StatementListController extends AbstractController
{
    #[OA\Get(summary: 'Выписки подключения 1С и сверка остатков с ДДС', tags: ['OneC'])]
    #[OA\Response(response: 200, description: 'Последние выгрузки', content: new OA\JsonContent(ref: new Model(type: OneCStatementListResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы» или 1С отключён')]
    #[OA\Response(response: 404, description: 'Нет такого подключения у компании')]
    public function __invoke(string $id, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections): JsonResponse
    {
        $connection = $connections->getForCompany($id, (string) $activeCompany->getActiveCompany()->getId());
        $statements = new OneCStatementListResponse($connections->packages($connection, 'bank_statements'), $connections->bankAccounts($connection));

        return $this->json($statements->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
