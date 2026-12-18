<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Качество версии автоправила — оболочка острова (страница `quality`); правило и версия чужие или вне истории — 404. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class CashAutoRuleQualityController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companies,
        private readonly CashTransactionAutoRuleRepository $rules,
    ) {
    }

    #[Route('/cash-transaction-auto-rules/{id}/quality/{revision}/{metric}', name: 'cash_transaction_auto_rule_quality', requirements: ['id' => '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}', 'revision' => '[1-9]\d*', 'metric' => 'assigned|corrected|conflicts|confirmed|unknown|matched'], methods: ['GET'])]
    public function __invoke(string $id, int $revision, CashAutoRuleQualityMetric $metric): Response
    {
        $rule = $this->rules->findOneByIdAndCompanyId($id, (string) $this->companies->getActiveCompany()->getId());
        if (null === $rule || $revision > $rule->getRevision()) {
            throw $this->createNotFoundException();
        }

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'quality', 'title' => $metric->label().' — '.$rule->getName(), 'props' => [
            'ruleId' => $id, 'revision' => $revision, 'metric' => $metric->value,
        ]]);
    }
}
