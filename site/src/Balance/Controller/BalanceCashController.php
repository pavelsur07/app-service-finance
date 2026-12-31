<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Infrastructure\Http\BalanceApiSubscriber;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Страница «Проводки ДДС»: данные и запись — `/api/balance/cash…`. */
#[IsGranted('ROLE_USER')]
final class BalanceCashController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $active,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly BalanceFacade $balance,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/balance/cash', name: 'balance_cash', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = $this->active->getActiveCompany()->getId() ?? throw $this->createAccessDeniedException();
        $this->access->actor($companyId, 'manage');
        $source = $request->query->getString('source');
        if ('' !== $source && !Uuid::isValid($source)) {
            throw $this->createNotFoundException();
        }
        $this->balance->ensureStandardChart($companyId);
        $book = $this->query->book($companyId);
        if (!$book || !$book['start_date'] || !$book['currency']) {
            $this->addFlash('warning', 'Сначала выберите дату начала учета и валюту.');

            return $this->redirectToRoute('balance_setup');
        }
        $currency = (string) $book['currency'];

        return $this->render('balance/cash.html.twig', [
            'permissions' => $this->access->permissions($companyId),
            'book' => $book,
            'props' => [
                'csrfToken' => $this->csrf->getToken(BalanceApiSubscriber::TOKEN_ID)->getValue(),
                'today' => CashPostingSettings::today(),
                'startDate' => (string) $book['start_date'],
                'currency' => $currency,
                'digits' => Currencies::getFractionDigits($currency),
                'initialized' => (bool) $book['initialized'],
            ],
        ]);
    }
}
