<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Balance\Facade\BalanceFacade;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\User;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Просмотр операции — оболочка острова cash-operation-pages, данные — /api/cash/transactions/{id}. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionShowController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly BalanceFacade $balance,
        private readonly CashTransferRepository $transfers,
        private readonly CashTransactionRepository $txRepo,
    ) {
    }

    #[Route('/{id}', name: 'cash_transaction_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $company = $this->companyService->getActiveCompany();
        $tx = $this->txRepo->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();

        $user = $this->getUser();
        $companyId = (string) $company->getId();
        $source = $tx->isTransfer() ? $this->transfers->findOneByTransactionAndCompanyId($tx, $companyId)?->getId() ?? $id : $id;

        return $this->render('cash/transaction/operation_island.html.twig', [
            'page' => 'show',
            'balanceStatus' => $user instanceof User ? $this->balance->cashStatus($companyId, $source, (string) $user->getId()) : null,
            'balanceSource' => $source,
            'title' => 'Операция ДДС от '.$tx->getOccurredAt()->format('d.m.Y'),
            'crumb' => 'Просмотр',
            'props' => ['id' => $id],
        ]);
    }
}
