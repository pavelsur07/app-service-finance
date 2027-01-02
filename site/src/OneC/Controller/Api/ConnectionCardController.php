<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Cash\Application\DTO\StatementLinkCandidate;
use App\Cash\Facade\CashFacade;
use App\Company\Security\ModuleAccess;
use App\OneC\Api\Response\OneCConnectionCardResponse;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Карточка подключения 1С. Ошибки — OneCCabinetExceptionListener. */
#[OA\Tag(name: 'OneC')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/onec/connections/{id}', name: 'api_onec_connection_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class ConnectionCardController extends AbstractController
{
    #[OA\Get(summary: 'Карточка подключения 1С: состояние, организации, банковские счета и пакеты', tags: ['OneC'])]
    #[OA\Response(response: 200, description: 'Карточка', content: new OA\JsonContent(ref: new Model(type: OneCConnectionCardResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы» или 1С отключён')]
    #[OA\Response(response: 404, description: 'Нет такого подключения у компании')]
    public function __invoke(string $id, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections, CashFacade $cash, ClockInterface $clock): JsonResponse
    {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        $connection = $connections->getForCompany($id, $company);
        $banks = $connections->bankAccounts($connection);
        $moneyAccounts = [] === $banks ? [] : $cash->listStatementLinkCandidates($company, null);
        $lastDates = $cash->lastOperationDatesFromOtherSources($company, 'onec', array_map(static fn (StatementLinkCandidate $item): string => $item->moneyAccountId, $moneyAccounts));
        $card = new OneCConnectionCardResponse($connection, $connections->organizations($connection), $banks, $moneyAccounts, $lastDates, $connections->packages($connection), $clock->now());

        return $this->json($card->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
