<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Список автоправил — оболочка React-острова `cash-auto-rules` (страница `list`): данные остров берёт из
 * `GET /api/cash/auto-rules`, страница отдаёт дерево статей для фильтра.
 */
#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categoryRepo,
    ) {
    }

    #[Route('/', name: 'cash_transaction_auto_rule_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        $company = $this->companyService->getActiveCompany();

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'list', 'title' => 'Автоправила ДДС', 'props' => [
            'categories' => array_map(
                static fn ($category): array => ['id' => (string) $category->getId(), 'name' => $category->getName(), 'level' => $category->getLevel(), 'parentId' => $category->getParent()?->getId()],
                $this->categoryRepo->findTreeByCompany($company),
            ),
        ]]);
    }
}
