<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\Transaction\LinkCashRefundAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CashTransactionRefundController extends AbstractController
{
    #[Route('/finance/cash-transactions/{id}/refund/{original}/{mode}', name: 'cash_transaction_refund', requirements: ['id' => Requirement::UUID, 'original' => Requirement::UUID, 'mode' => 'link|unlink'], methods: ['POST'])]
    public function __invoke(Request $request, string $id, string $original, string $mode, ActiveCompanyService $companies, LinkCashRefundAction $action): Response
    {
        $company = $companies->getActiveCompany();
        $version = $request->request->getString('version');
        if (!$this->isCsrfTokenValid('refund_'.$mode.'_'.$id.'_'.$original.$version, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $link = 'link' === $mode;
        if ($action((string) $company->getId(), $original, $id, $link, $version)) {
            $this->addFlash('success', $link ? 'Возврат связан с оплатой. Документы ОПиУ не изменились.' : 'Связь с оплатой снята.');
        } else {
            $this->addFlash('warning', 'Проверьте реквизиты операций, остаток и закрытие периода. Связь не изменена.');
        }

        return $this->redirectToRoute('cash_transaction_show', ['id' => $id, '_fragment' => 'refunds']);
    }
}
