<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка операции — оболочка острова cash-operation-pages, данные и запись — /api/cash/transactions/{id}. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $txRepo,
        private readonly CashTransactionService $service,
    ) {
    }

    #[Route('/{id}/edit', name: 'cash_transaction_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $company = $this->companyService->getActiveCompany();
        $tx = $this->txRepo->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();
        try {
            $this->service->assertStandaloneTransaction($tx);
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('cash_transaction_show', ['id' => $id]);
        }

        return $this->render('cash/transaction/operation_island.html.twig', [
            'page' => 'edit',
            'title' => 'Операция ДДС от '.$tx->getOccurredAt()->format('d.m.Y'),
            'crumb' => 'Редактирование',
            'props' => ['id' => $id],
        ]);
    }
}
