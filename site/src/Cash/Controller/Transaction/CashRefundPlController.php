<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Решение по возврату в ОПиУ — оболочка острова cash-operation-pages, данные — /api/cash/transactions/{id}/refund-pl. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/finance/cash-transactions')]
final class CashRefundPlController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $txRepo,
    ) {
    }

    #[Route('/{id}/refund-pl', name: 'cash_refund_pl', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $company = $this->companyService->getActiveCompany();
        if (null === $this->txRepo->findOneByIdAndCompanyId($id, (string) $company->getId())) {
            throw $this->createNotFoundException();
        }

        return $this->render('cash/transaction/operation_island.html.twig', [
            'page' => 'refund-pl',
            'title' => 'Возврат в ОПиУ',
            'crumb' => 'Возврат в ОПиУ',
            'props' => ['id' => $id],
        ]);
    }
}
