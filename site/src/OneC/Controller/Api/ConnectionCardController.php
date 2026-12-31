<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Cash\Facade\CashFacade;
use App\Company\Security\ModuleAccess;
use App\OneC\Api\Response\OneCConnectionCardResponse;
use App\OneC\Entity\OneCBankAccount;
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
    #[OA\Parameter(name: 'discrepancies_page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1))]
    #[OA\Response(response: 200, description: 'Карточка', content: new OA\JsonContent(ref: new Model(type: OneCConnectionCardResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы» или 1С отключён')]
    #[OA\Response(response: 404, description: 'Нет такого подключения у компании')]
    public function __invoke(string $id, \Symfony\Component\HttpFoundation\Request $request, ActiveCompanyService $activeCompany, OneCConnectionRepository $connections, CashFacade $cash, ClockInterface $clock, \App\OneC\Infrastructure\Query\ExchangeQuery $exchange): JsonResponse
    {
        $company = (string) $activeCompany->getActiveCompany()->getId();
        $connection = $connections->getForCompany($id, $company);
        $banks = $connections->bankAccounts($connection);
        $moneyAccounts = [];
        foreach (array_unique(array_map(static fn (OneCBankAccount $bank): string => $bank->currency, $banks)) as $currency) {
            array_push($moneyAccounts, ...$cash->listStatementLinkCandidates($company, $currency));
        }
        $page = max(1, min(21474836, $request->query->getInt('discrepancies_page', 1)));
        $issues = $connections->discrepancies($company, $id, $page);
        $keys = array_map(static fn (array $issue): string => $issue['base_id'].':'.$issue['guid'], $issues);
        $current = $cash->findStatementMovements($company, 'onec', $keys);
        foreach ($issues as $index => $issue) {
            $operation = $current[$keys[$index]] ?? [];
            unset($issues[$index]['base_id']);
            $issues[$index]['current_version'] = \App\OneC\Application\MovementDecision::version($operation);
            $issues[$index]['current_amount'] = $operation['amount'] ?? null;
            $issues[$index]['current_date'] = $operation['occurred_at'] ?? null;
            $issues[$index]['current_currency'] = $operation['currency'] ?? null;
            $issues[$index]['current_direction'] = $operation['direction'] ?? null;
            $issues[$index]['current_account'] = $operation['money_account_id'] ?? null;
        }
        $card = new OneCConnectionCardResponse($connection, $connections->organizations($connection), $banks, $moneyAccounts, $connections->packages($connection), $clock->now(), $issues, $this->isGranted(ModuleAccess::ADMIN_WRITE), $exchange->statuses($company, $id));

        return $this->json($card->toArray(), headers: ['Cache-Control' => 'private, no-store']);
    }
}
