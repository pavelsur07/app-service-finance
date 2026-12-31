<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Infrastructure\Http\LedgerPeriod;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Прежнее «Сравнение»: сохранённые ссылки ведут на «Движения» с теми же остатками. */
#[IsGranted('ROLE_USER')]
final class BalanceCompareController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
    ) {
    }

    #[Route('/balance/compare', name: 'balance_compare', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $this->access->actor((string) $this->activeCompany->getActiveCompany()->getId());
        $query = $request->query;
        if (!$query->has('from') && !$query->has('to')) {
            return $this->redirectToRoute('balance_statement');
        }
        $default = LedgerPeriod::fromQuery(new InputBag());
        $period = LedgerPeriod::fromCompared($query->getString('from', $default->from), $query->getString('to', $default->to));

        return $this->redirectToRoute('balance_statement', ['from' => $period->from, 'to' => $period->to]);
    }
}
