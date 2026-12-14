<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/finance/cash-transactions')]
final class CashAutoRuleApplyPageController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $auditContext,
        private readonly CashAutoRuleRunStore $runs,
        private readonly CashTransactionAutoRuleRepository $rules,
        private readonly MoneyAccountRepository $accounts,
    ) {
    }

    #[Route('/auto-rule-apply', name: 'cash_transaction_auto_rule_apply_page', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        $actorId = $this->auditContext->getActorUserId();
        $today = new \DateTimeImmutable('today');
        $from = $today->setDate((int) $today->format('Y'), 1, 1);
        $runId = $request->query->getString('run');
        $edit = false;
        if ('' === $runId && $request->query->has('edit')) {
            $runId = $request->query->getString('edit');
            $edit = true;
        }
        $run = '' !== $runId && Uuid::isValid($runId) ? $this->runs->find($companyId, $runId) : null;
        if ('' !== $runId && (null === $run || (null === $run['confirmed_at'] && $run['actor_id'] !== $actorId))) {
            throw $this->createNotFoundException();
        }

        $counts = null === $run ? [] : $this->runs->counts($companyId, $runId);

        return $this->render('transaction/auto_rule_apply.html.twig', [
            'from' => $from,
            'to' => $today,
            'accounts' => $this->accounts->findByFilters($company, null, null, null, null, ['name' => \SortDirection::Ascending]),
            'rules' => $this->rules->findActiveByCompany($company),
            'run_id' => $runId,
            'run' => $edit ? null : $run,
            'filter' => $run['filters'] ?? ['from' => $from->format('Y-m-d'), 'to' => $today->format('Y-m-d'), 'mode' => 'safe', 'accounts' => [], 'rules' => []],
            'can_preview' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'can_confirm' => null !== $run && $actorId === $run['actor_id'] && $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'items' => null === $run ? null : $this->runs->page($companyId, $runId, $request->query->getInt('page', 1)),
            'totals' => null === $run ? [] : $this->runs->totals($companyId, $runId),
            'counts' => $counts,
            'dispatch_failed' => ($run['dispatch_failed'] ?? false) && ($counts['pending'] ?? 0) > 0,
            'reasons' => null === $run ? [] : $this->runs->reasons($companyId, $runId),
            'totals_by_reason' => null === $run ? [] : $this->runs->totalsByReason($companyId, $runId),
            'recent_runs' => $this->runs->recent($companyId),
        ]);
    }
}
