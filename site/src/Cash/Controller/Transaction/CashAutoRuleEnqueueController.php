<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\AutoRule\EnqueueCashAutoRulesAction;
use App\Cash\Exception\CashAutoRuleRunException;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashAutoRuleEnqueueController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly EnqueueCashAutoRulesAction $enqueueRules,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/auto-rule-apply', name: 'cash_transaction_auto_rule_apply_enqueue', methods: ['POST'])]
    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(Request $request): RedirectResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $actorId = $this->auditContextProvider->getActorUserId();
        $runId = $request->request->getString('run');
        if (!Uuid::isValid($runId) || null === $actorId || !$this->isCsrfTokenValid('cash_auto_rule_run_'.$runId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $this->enqueueRules->confirm($companyId, $actorId, $runId, '1' === $request->request->getString('confirm_replace'));
            $this->addFlash('success', 'Запуск подтверждён.');
        } catch (CashAutoRuleRunException $error) {
            $this->addFlash('danger', $error->getMessage());
        } catch (TransportException) {
            $this->logger->warning('Cash auto rule run could not be sent', ['companyId' => $companyId, 'runId' => $runId]);
            $this->addFlash('danger', 'Не удалось отправить запуск в очередь. Повторите отправку.');
        }

        return $this->redirectToRoute('cash_transaction_auto_rule_apply_page', ['run' => $runId]);
    }
}
