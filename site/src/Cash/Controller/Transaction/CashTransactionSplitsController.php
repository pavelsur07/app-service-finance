<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Разбивка операции по статьям — оболочка острова cash-operation-pages, запись — PUT /api/cash/transactions/{id}/splits. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionSplitsController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $txRepo,
        private readonly CashTransferRepository $transferRepository,
    ) {
    }

    #[Route('/{id}/splits', name: 'cash_transaction_splits', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $company = $this->companyService->getActiveCompany();
        $tx = $this->txRepo->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();
        $transfer = $this->transferRepository->findOneByTransactionAndCompanyId($tx, (string) $company->getId());
        if (null !== $transfer) {
            $this->addFlash('danger', 'Разбивку операции перевода нельзя изменить отдельно.');

            return $this->redirectToRoute('cash_transfer_show', ['id' => $transfer->getId()]);
        }

        return $this->render('cash/transaction/operation_island.html.twig', [
            'page' => 'splits',
            'title' => 'Разбивка операции по статьям',
            'crumb' => 'Разбивка',
            'props' => ['id' => $id],
        ]);
    }
}
