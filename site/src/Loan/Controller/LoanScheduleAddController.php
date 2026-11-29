<?php

declare(strict_types=1);

namespace App\Loan\Controller;

use App\Company\Security\ModuleAccess;
use App\Loan\Application\AddLoanScheduleItemAction;
use App\Loan\Entity\Loan;
use App\Loan\Entity\LoanPaymentSchedule;
use App\Loan\Form\LoanPaymentScheduleType;
use App\Loan\Repository\LoanPaymentScheduleRepository;
use App\Loan\Repository\LoanRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class LoanScheduleAddController extends AbstractController
{
    #[Route('/loans/{id}/schedule/add', name: 'loan_schedule_add', methods: ['GET', 'POST'])]
    public function __invoke(
        string $id,
        LoanRepository $loanRepository,
        Request $request,
        ActiveCompanyService $activeCompanyService,
        LoanPaymentScheduleRepository $paymentScheduleRepository,
        AddLoanScheduleItemAction $addAction,
    ): Response {
        $company = $activeCompanyService->getActiveCompany();

        // Один экшен на GET и POST: read покрыт ModuleAccessSubscriber, write гейтим здесь.
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }

        $loan = $loanRepository->findOneForCompany($id, (string) $company->getId());
        if (!$loan instanceof Loan) {
            throw $this->createNotFoundException();
        }

        $schedule = new LoanPaymentSchedule($loan, new \DateTimeImmutable(), '0.00', '0.00', '0.00', '0.00');
        $form = $this->createForm(LoanPaymentScheduleType::class, $schedule);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            ($addAction)($loan, $schedule);

            return $this->redirectToRoute('loan_schedule', ['id' => $loan->getId()]);
        }

        return $this->render('loan/schedule.html.twig', [
            'loan' => $loan,
            'scheduleItems' => $paymentScheduleRepository->findByLoanOrderedByDueDate($loan),
            'form' => $form->createView(),
            'formTitle' => 'Новый платеж графика',
        ]);
    }
}
