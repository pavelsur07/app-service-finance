<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\Document\DecideRefundPlAction;
use App\Cash\Application\Service\Document\RefundPlReview;
use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\Finance\Exception\DocumentForeignReferenceException;
use App\Shared\Service\ActiveCompanyService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashRefundPlController extends AbstractController
{
    #[Route('/finance/cash-transactions/{id}/refund-pl', name: 'cash_refund_pl', requirements: ['id' => Requirement::UUID], methods: ['GET', 'POST'])]
    public function __invoke(string $id, Request $request, ActiveCompanyService $companies, RefundPlReview $review, DecideRefundPlAction $decide, LoggerInterface $logger, #[CurrentUser] User $user): Response
    {
        if ($request->isMethod('POST')) {
            $this->denyAccessUnlessGranted(ModuleAccess::FINANCE_WRITE);
        }
        $companyId = (string) $companies->getActiveCompany()->getId();
        try {
            if ($request->isMethodSafe()) {
                return $this->render('transaction/refund_pl.html.twig', ['plan' => $review->plan($companyId, $id), 'canDecide' => $this->isGranted(ModuleAccess::FINANCE_WRITE)]);
            }
            $version = $request->request->getString('version');
            if (!$this->isCsrfTokenValid('refund_pl_'.$id.'_'.$version, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $choice = $request->request->getString('choice');
            $decide($companyId, $id, (string) $user->getId(), $choice, $version);
            $this->addFlash('success', 'reset' === $choice ? 'Решение отменено. Документы сохранены.' : 'Решение по ОПиУ учтено.');

            return $this->redirectToRoute('cash_refund_pl', ['id' => $id]);
        } catch (\DomainException $e) {
            $this->addFlash('warning', $e->getMessage());
        } catch (DocumentForeignReferenceException $e) {
            $logger->error('Refund document refused: foreign reference', ['companyId' => $companyId, 'cashTransactionId' => $id, 'reference' => $e->getReference(), 'referenceId' => $e->getReferenceId()]);
            $this->addFlash('danger', 'Проверьте принадлежность справочников операции к компании.');
        }

        return $this->redirectToRoute('cash_transaction_show', ['id' => $id]);
    }
}
