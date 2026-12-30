<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transfer;

use App\Cash\Http\CashTransferPage;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка перевода — оболочка острова cash-transfer-pages, запись — PUT /api/cash/transfers/{id}. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transfers')]
final class CashTransferEditController extends AbstractController
{
    public function __construct(
        private readonly CashTransferRepository $repository,
        private readonly ActiveCompanyService $companyService,
    ) {
    }

    #[Route('/{id}/edit', name: 'cash_transfer_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $transfer = $this->repository->findOneDetailedByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId()) ?? throw $this->createNotFoundException();
        if (null !== CashTransferPage::editBlockedReason($transfer)) {
            // Причину показывает страница перевода.
            return $this->redirectToRoute('cash_transfer_show', ['id' => $id]);
        }

        return $this->render('cash/transfer/page.html.twig', ['page' => 'edit', 'title' => 'Правка перевода между счетами', 'crumb' => 'Правка перевода', 'props' => ['id' => $id]]);
    }
}
