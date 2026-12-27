<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Query;

use App\Budget\Facade\BudgetFacade;
use App\Finance\Application\Service\PLAudit;
use App\Finance\Application\Service\PLImpact;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Finance\Infrastructure\Http\PLCategoryExitLinks;
use Doctrine\DBAL\Connection;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class PLActivityQuery
{
    public function __construct(private Connection $db, private BudgetFacade $budget, private PLAudit $audit, private PLCategoryUsageQuery $usage, private PLCategoryExitLinks $links, private UrlGeneratorInterface $urls)
    {
    }

    /**
     * @param list<PLCategory> $tree
     *
     * @return array<string,mixed>
     */
    public function __invoke(string $companyId, array $tree, string $from, string $to): array
    {
        $period = PLImpact::period($from, $to);
        $dates = [$period->from->format('Y-m-d'), $period->to->format('Y-m-d')];
        $stats = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT o.category_id, COUNT(*) AS operations,
                COUNT(DISTINCT COALESCE(o.project_direction_id,d.project_direction_id)) AS projects,
                COUNT(DISTINCT COALESCE(o.responsibility_center_id,d.responsibility_center_id)) AS centers
            FROM document_operations o JOIN documents d ON d.id=o.document_id
            WHERE d.company_id=? AND d.deleted_at IS NULL AND d.status='ACTIVE' AND d.date>=? AND d.date<CAST(? AS date)+1
            GROUP BY o.category_id
            SQL, [$companyId, ...$dates]);
        $amounts = $this->db->fetchAllKeyValue(<<<'SQL'
            SELECT pl_category_id, ABS(SUM(amount_income)-SUM(amount_expense))::text
            FROM pl_daily_totals WHERE company_id=? AND date BETWEEN ? AND ? AND pl_category_id IS NOT NULL GROUP BY pl_category_id
            SQL, [$companyId, ...$dates]);
        $planned = array_fill_keys($this->budget->plannedCategoryIds($companyId, $period->from, $period->to), true);
        $usage = ($this->usage)($companyId);
        $graph = $this->audit->inspect($tree, false);
        $counts = $parents = $groups = [];
        foreach ($graph['inputs'] as $target => $ids) {
            foreach ($ids as $id) {
                $parents[$id][] = $graph['paths'][$target];
            }
        }
        foreach ($tree as $row) {
            if (PLCategoryType::LEAF_INPUT !== $row->getType() || PLFlow::EXPENSE !== $row->getFlow()) {
                continue;
            }
            $group = (string) $row->getParent()?->getId();
            if (bccomp($amounts[$row->getId()] ?? '0', '0', 2) > 0) {
                $counts[$group] = ($counts[$group] ?? 0) + 1;
            }
            $groups[$group] = bcadd($groups[$group] ?? '0', $amounts[$row->getId()] ?? '0', 2);
        }
        $idle = $detail = [];
        foreach ($tree as $row) {
            if (PLCategoryType::LEAF_INPUT !== $row->getType()) {
                continue;
            }
            $id = (string) $row->getId();
            $base = ['ids' => [$id], 'severity' => 'info', 'source' => 'system'];
            if (!isset($stats[$id])) {
                $notes = ['Нет активных операций за период. Проверьте сезонность и дату начала использования.'];
                if (isset($planned[$id])) {
                    $notes[] = 'Есть план на период.';
                }
                if (isset($parents[$id])) {
                    $notes[] = 'Входит в расчёт — '.implode(', ', $parents[$id]).'.';
                }
                $summary = isset($usage[$id]) ? $this->links->visibleSummary($usage[$id]) : '';
                if ('' !== $summary) {
                    $notes[] = 'Связи за всё время — '.$summary.'.';
                }
                $idle[] = $base + ['kind' => 'unused', 'message' => implode(' ', $notes)];
                continue;
            }
            $group = (string) $row->getParent()?->getId();
            $sum = $groups[$group] ?? '0';
            $amount = $amounts[$id] ?? '0';
            $url = $this->urls->generate('document_operation_index', ['status' => 'ACTIVE', 'category' => $id, 'dateFrom' => $dates[0], 'dateTo' => $dates[1]]);
            if (bccomp($amount, '0', 2) <= 0) {
                $message = isset($amounts[$id]) ? 'Нулевой итог в регистре.' : 'Нет записи в регистре.';
                $idle[] = $base + ['kind' => 'zero', 'url' => $url, 'message' => $message.' Активных операций — '.$stats[$id]['operations'].'.'];
                continue;
            }
            $count = $counts[$group] ?? 0;
            if (PLFlow::EXPENSE !== $row->getFlow() || $count < 2 || bccomp(bcmul($amount, (string) $count, 2), $sum, 2) <= 0) {
                continue;
            }
            $share = bcdiv(bcmul($amount, '100', 2), $sum, 1);
            $stat = $stats[$id];
            $hint = $stat['projects'] > 1 || $stat['centers'] > 1 ? 'Сначала сравните проекты и ЦФО.' : 'Проверьте назначение операций и возможность разреза по проектам или ЦФО.';
            $detail[] = $base + ['kind' => 'detail', 'share' => $share, 'url' => $url,
                'message' => sprintf('%s%% от суммы абсолютных значений соседних расходных статей ввода. Выше среднего по статьям с ненулевым итогом. Операций — %d. %s', $share, $stat['operations'], $hint)];
        }
        usort($detail, static fn (array $a, array $b): int => $b['share'] <=> $a['share']);

        return ['paths' => $graph['paths'], 'issues' => array_merge($idle, $detail), 'period' => $period->label];
    }
}
