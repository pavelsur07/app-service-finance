<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transfer;

use App\Cash\Api\Response\CashTransferFormResponse;
use App\Cash\Application\DTO\CashTransferFormData;
use App\Cash\Application\Service\Accounts\AccountBalanceProvider;
use App\Cash\Http\CashTransferPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Варианты формы перевода. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transfers/form', name: 'api_cash_transfer_form', methods: ['GET'])]
final class CashTransferFormApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AccountBalanceProvider $balances,
        private readonly \Psr\Clock\ClockInterface $clock,
        private readonly CashTransferPage $page,
    ) {
    }

    #[OA\Get(summary: 'Счета формы перевода', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Счета и дата по умолчанию', content: new OA\JsonContent(ref: new Model(type: CashTransferFormResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        $data = new CashTransferFormData(Uuid::uuid7()->toString());
        $company = $this->companyService->getActiveCompany();
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'));
        $form = $this->page->form($company, $data);
        $accounts = $form->get('sourceAccount')->getConfig()->getOption('choices');
        $ids = array_map(static fn ($account): string => (string) $account->getId(), $accounts);
        $balances = $this->balances->getClosingBalancesUpToDate($company, $today, $ids);

        return $this->json((new CashTransferFormResponse($today, $accounts, $balances))->toArray());
    }
}
