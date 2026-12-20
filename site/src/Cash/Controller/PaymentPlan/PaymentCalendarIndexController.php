<?php

declare(strict_types=1);

namespace App\Cash\Controller\PaymentPlan;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Infrastructure\Http\CashApiCsrfListener;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/finance/payment-calendar')]
final class PaymentCalendarIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly \App\Cash\Http\PaymentCalendarPage $page,
    ) {
    }

    #[Route('', name: 'payment_calendar_index', methods: ['GET'])]
    public function __invoke(Request $request, CashflowCategoryRepository $categories): Response
    {
        $company = $this->activeCompanyService->getActiveCompany();

        if ('list' === $request->query->get('view') || array_intersect(['from', 'to', 'account_id', 'category_id', 'status', 'counterparty_id'], $request->query->keys())) {
            return $this->page->renderCalendar($request, $company, []);
        }
        $write = $this->isGranted(ModuleAccess::FINANCE_WRITE);

        return $this->render('payment_calendar/timeline.html.twig', [
            'canWrite' => $write,
            'tokenId' => CashApiCsrfListener::TOKEN_ID,
            'today' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'categories' => $write ? array_map(static fn ($category): array => [
                'id' => (string) $category->getId(), 'name' => $category->getName(),
                'flow' => CashflowCategoryTreeBuilder::flow($category), 'level' => $category->getLevel(),
                'parentId' => $category->getParent()?->getId(),
            ], $categories->findTreeByCompany($company)) : [],
        ]);
    }
}
