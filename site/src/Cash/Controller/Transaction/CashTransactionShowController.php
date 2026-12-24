<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Infrastructure\Query\CashRefundQuery;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionShowController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashRefundQuery $refunds,
        private readonly CashTransactionRepository $txRepo,
        private readonly CashTransferRepository $transferRepository,
        private readonly \App\Cash\Http\CashTransactionPage $page,
    ) {
    }

    #[Route('/{id}', name: 'cash_transaction_show', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $tx = $this->txRepo->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();
        $transfer = $this->transferRepository->findOneByTransactionAndCompanyId($tx, (string) $company->getId());

        $visible = null === $transfer && !$tx->isTransfer() && !$tx->isDeleted() && $this->isGranted(ModuleAccess::FINANCE_READ);
        $canLink = $visible && $this->isGranted(ModuleAccess::FINANCE_WRITE);
        $links = $visible ? $this->refunds->links((string) $company->getId(), $id) : [];

        $page = max(1, min($request->query->getInt('refundPage', 1), 2147483647));
        $candidates = $canLink && [] === $links && null !== $tx->getCounterparty()
            ? $this->refunds->candidates((string) $company->getId(), $id, page: $page) : [];

        return $this->render('transaction/show.html.twig', [
            'tx' => $tx,
            'transfer' => $transfer,
            'canCreatePnlDocument' => [] === $links && null === $transfer && $this->page->canCreatePnlDocument($tx),
            'pnlDocuments' => $this->page->getDocumentsForTransaction($tx),
            'showRefunds' => $visible,
            'canLink' => $canLink,
            'refundLinks' => $links,
            'candidates' => array_slice($candidates, 0, CashRefundQuery::PAGE_SIZE),
            'refundPage' => $page,
            'moreRefunds' => count($candidates) > CashRefundQuery::PAGE_SIZE,
        ]);
    }
}
