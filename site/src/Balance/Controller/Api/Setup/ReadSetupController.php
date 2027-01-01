<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Setup;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Connection;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/setup', name: 'api_balance_setup', methods: ['GET'])]
final readonly class ReadSetupController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private LedgerQuery $query, private Connection $db)
    {
    }

    #[OA\Get(summary: 'Этапы начала учёта', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Этапы начала учёта')]
    public function __invoke(): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->access->actor($companyId, 'manage');

        $book = $this->query->book($companyId);
        $today = CashPostingSettings::today();
        $currencies = [];
        foreach (array_keys(Currencies::getNames('en')) as $code) {
            $currencies[$code] = Currencies::getName($code, 'ru');
        }
        asort($currencies, \SORT_STRING);
        $top = [];
        foreach (['RUB', 'USD', 'EUR', 'CNY', 'KZT', 'BYN'] as $code) {
            $top[$code] = $currencies[$code];
        }
        $currencies = $top + $currencies;
        $opening = $this->db->fetchAssociative("SELECT id,operation_date AS date FROM balance_operations WHERE company_id=? AND kind='opening' AND status='draft'", [$companyId]) ?: null;

        return new JsonResponse(compact('today', 'currencies', 'opening') + [
            'configured' => isset($book['currency'],$book['start_date']), 'currency' => $book['currency'] ?? 'RUB', 'startDate' => $book['start_date'] ?? $today,
            'id' => $book['id'] ?? null, 'initialized' => $book['initialized'] ?? false, 'cashEnabled' => $this->query->cashEnabled($companyId),
            'articles' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM balance_articles WHERE company_id=?', [$companyId]),
            'accounts' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM balance_accounts WHERE company_id=?', [$companyId]),
            'locked' => (bool) $this->db->fetchOne('SELECT 1 FROM balance_operations WHERE company_id=? LIMIT 1', [$companyId]),
        ]);
    }
}
