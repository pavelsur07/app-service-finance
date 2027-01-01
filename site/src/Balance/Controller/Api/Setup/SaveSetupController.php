<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Setup;

use App\Balance\Application\BalanceLedgerService;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/setup', name: 'api_balance_setup_save', methods: ['POST'])]
final readonly class SaveSetupController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private BalanceLedgerService $ledger)
    {
    }

    #[OA\Post(summary: 'Валюта и начало учёта', tags: ['Balance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(properties: [new OA\Property(property: 'currency', type: 'string'), new OA\Property(property: 'startDate', type: 'string', format: 'date')]))]
    #[OA\Response(response: 200, description: 'Валюта и начало учёта')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        $body = $request->getPayload();
        $date = $body->getString('startDate');
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($date > CashPostingSettings::today() || !$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new BalanceFieldsException(['startDate' => 'Укажите дату не позже сегодняшнего дня.']);
        }
        $this->ledger->configureBook($companyId, $body->getString('currency'), $date, $actor);

        return new JsonResponse(['saved' => true]);
    }
}
