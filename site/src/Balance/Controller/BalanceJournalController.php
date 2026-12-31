<?php

declare(strict_types=1);

namespace App\Balance\Controller;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Infrastructure\Http\BalanceApiSubscriber;
use App\Balance\Infrastructure\Query\JournalQuery;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class BalanceJournalController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly LedgerQuery $query,
        private readonly JournalQuery $journal,
        private readonly CompanyFacade $companies,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route('/balance/journal', name: 'balance_journal', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = $this->activeCompany->getActiveCompany()->getId();
        if (null === $companyId) {
            throw $this->createAccessDeniedException();
        }
        $permissions = $this->access->permissions($companyId);
        $book = $this->query->book($companyId);
        $currency = (string) ($book['currency'] ?? 'RUB');

        return $this->render('balance/journal.html.twig', [
            'permissions' => $permissions,
            'book' => $book,
            'props' => [
                'csrfToken' => $this->csrf->getToken(BalanceApiSubscriber::TOKEN_ID)->getValue(),
                'today' => CashPostingSettings::today(),
                'currency' => $currency,
                'digits' => Currencies::getFractionDigits($currency),
                'permissions' => ['prepare' => $permissions['prepare'], 'post' => $permissions['post']],
                'accounts' => array_map(static fn (array $account): array => ['id' => (string) $account['id'], 'label' => (string) $account['name']], $this->query->accounts($companyId)),
                'authors' => $this->authors($companyId),
            ],
        ]);
    }

    /** @return list<array{id: string, label: string}> участники и бывшие участники, у которых есть документы */
    private function authors(string $companyId): array
    {
        $members = $this->companies->listMembers($companyId);
        $former = array_diff($this->journal->authors($companyId), array_column($members, 'id'));

        return [...$members, ...array_map(static fn (string $id): array => ['id' => $id, 'label' => 'Бывший участник'], array_values($former))];
    }
}
