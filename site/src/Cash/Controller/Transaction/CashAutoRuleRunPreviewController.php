<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\AutoRule\PreviewCashAutoRuleRunAction;
use App\Cash\Application\DTO\CashAutoRuleRunFilter;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewFilter;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CashAutoRuleRunPreviewController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $auditContext,
        private readonly PreviewCashAutoRuleRunAction $preview,
    ) {
    }

    #[Route('/finance/cash-transactions/auto-rule-apply/preview', name: 'cash_transaction_auto_rule_run_preview', methods: ['POST'])]
    public function __invoke(Request $request): RedirectResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->auditContext->getActorUserId();
        if (null === $actorId || !$this->isCsrfTokenValid('cash_auto_rule_run_preview', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $dates = CashTransactionAutoRulePreviewFilter::fromStrings($request->request->getString('from'), $request->request->getString('to'), '50');
            $mode = CashTransactionAutoRuleApplyMode::tryFrom($request->request->getString('mode'));
            if (null === $mode) {
                throw new \InvalidArgumentException('Выберите режим применения автоправил.');
            }

            $filter = new CashAutoRuleRunFilter(
                $dates->dateFrom, $dates->dateTo, $mode,
                $this->ids($request, 'accounts'),
                $this->ids($request, 'rules'),
            );
            $runId = ($this->preview)($company, $actorId, $filter);
        } catch (\InvalidArgumentException|\DomainException $error) {
            $this->addFlash('danger', $error->getMessage());

            return $this->redirectToRoute('cash_transaction_auto_rule_apply_page');
        }

        return $this->redirectToRoute('cash_transaction_auto_rule_apply_page', ['run' => $runId]);
    }

    /** @return list<string> */
    private function ids(Request $request, string $field): array
    {
        $ids = [];
        foreach ($request->request->all($field) as $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException('Проверьте выбранные счета и правила.');
            }
            $ids[] = $value;
        }

        return array_values(array_unique($ids));
    }
}
