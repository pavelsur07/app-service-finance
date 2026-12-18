<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Изменение автоправила — оболочка острова (страница `form`); чужое или несуществующее правило — 404.
 * `?exclusion` — исключение из поиска фразы; доступ к финансам на чтение проверяет модульный гейт Cash.
 */
#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $repo,
    ) {
    }

    #[Route('/{id}/edit', name: 'cash_transaction_auto_rule_edit', methods: ['GET'])]
    public function __invoke(string $id, Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        if (null === $this->repo->findOneByIdAndCompanyId($id, (string) $company->getId())) {
            throw $this->createNotFoundException();
        }
        $query = array_filter(['exclusion' => $request->query->getString('exclusion')], static fn (string $value): bool => '' !== $value);

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'form', 'title' => 'Изменить автоправило', 'props' => ['ruleId' => $id, 'query' => (object) $query]]);
    }
}
