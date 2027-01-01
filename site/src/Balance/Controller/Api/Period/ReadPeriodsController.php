<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Period;

use App\Balance\Application\CashPostingSettings;
use App\Balance\Application\PeriodChecks;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Company\Facade\CompanyFacade;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/periods', name: 'api_balance_periods', methods: ['GET'])]
#[Route('/api/balance/periods/check', name: 'api_balance_periods_check', defaults: ['check' => true], methods: ['GET'])]
final readonly class ReadPeriodsController
{
    public function __construct(private ActiveCompanyService $activeCompany, private BalanceAccess $access, private LedgerQuery $query, private PeriodChecks $checks, private CompanyFacade $companies)
    {
    }

    #[OA\Get(summary: 'Месяцы учёта или проверка ближайшего завершённого месяца', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Состояние периодов или проверки закрытия')]
    public function __invoke(bool $check = false): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $permissions = $this->access->permissions($companyId);

        return $this->query->snapshot(function () use ($companyId, $permissions, $check): JsonResponse {
            $book = $this->query->book($companyId);
            if (!$book || !$book['initialized']) {
                return new JsonResponse(['initialized' => false, 'permissions' => $permissions]);
            }
            $last = $this->checks->lastClosed($companyId);
            $next = $this->checks->eligible($book['start_date'], $last);
            if ($check) {
                if (null === $next) {
                    return new JsonResponse(['month' => null]);
                }
                $result = $this->checks->inspect($companyId, $next, $next, $permissions['manage']);

                return new JsonResponse($result + ['asset' => $this->query->balance($companyId, $result['through'])['asset']]);
            }
            $rows = array_column($this->query->periods($companyId), null, 'month');
            $emails = $this->companies->userEmails(array_column($rows, 'changed_by'));
            $months = [];
            $first = substr($book['start_date'], 0, 7).'-01';
            for ($date = LedgerQuery::date(CashPostingSettings::today())->modify('first day of this month'); $date->format('Y-m-d') >= $first; $date = $date->modify('-1 month')) {
                $month = $date->format('Y-m-d');
                $row = $rows[$month] ?? [];
                $months[] = ['month' => $month, 'id' => $row['id'] ?? null, 'closed' => $row['is_closed'] ?? false, 'reason' => $row['reason'] ?? '', 'author' => $emails[$row['changed_by'] ?? ''] ?? null, 'time' => $row['changed_at'] ?? null];
            }
            $currency = (string) $book['currency'];

            return new JsonResponse(compact('permissions', 'next', 'last', 'months', 'currency') + ['initialized' => true, 'digits' => Currencies::getFractionDigits($currency), 'symbol' => Currencies::getSymbol($currency, 'ru')]);
        });
    }
}
