<?php

declare(strict_types=1);

namespace App\Loan\Controller;

use App\Loan\Entity\Loan;
use App\Loan\Repository\LoanPaymentScheduleRepository;
use App\Loan\Repository\LoanRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class LoanScheduleController extends AbstractController
{
    #[Route('/loans/{id}/schedule', name: 'loan_schedule', methods: ['GET'])]
    public function __invoke(
        string $id,
        LoanRepository $loanRepository,
        ActiveCompanyService $activeCompanyService,
        LoanPaymentScheduleRepository $paymentScheduleRepository,
    ): Response {
        $company = $activeCompanyService->getActiveCompany();
        $loan = $loanRepository->findOneForCompany($id, (string) $company->getId());
        if (!$loan instanceof Loan) {
            throw $this->createNotFoundException();
        }

        return $this->render('loan/schedule.html.twig', [
            'loan' => $loan,
            'scheduleItems' => $paymentScheduleRepository->findByLoanOrderedByDueDate($loan),
        ]);
    }
}
