<?php

declare(strict_types=1);

namespace App\Cash\Controller\Accounts;

use App\Cash\Infrastructure\Http\CashApiCsrfListener;
use App\Company\Security\ModuleAccess;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Остатки и счета» — shell React-острова `account-balances`: период (`from`, `to`) остров держит в адресе,
 * данные берёт из /api/cash/account-balances.
 */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/finance/reports/account-balances-structured', name: 'report_account_balances_structured_index', methods: ['GET'])]
final class AccountBalancesPageController extends AbstractController
{
    public function __construct(
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(): Response
    {
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Moscow'));

        return $this->render('report/account_balances_structured.html.twig', ['props' => [
            'csrfToken' => $this->csrf->getToken(CashApiCsrfListener::TOKEN_ID)->getValue(),
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'defaultPeriod' => ['from' => $today->format('Y-m-01'), 'to' => $today->format('Y-m-d')],
        ]]);
    }
}
