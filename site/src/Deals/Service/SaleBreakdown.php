<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Deals\Api\Request\PostSaleRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;

final readonly class SaleBreakdown
{
    public function __construct(private Connection $db, private CompanyFacade $companies, private FinancialResponsibilityCenterFacade $centers)
    {
    }

    /** @return array<string,mixed>|null */
    public function calculate(Deal $deal, PostSaleRequest $request): ?array
    {
        $args = [(string) $deal->getCompany()->getId(), (string) $deal->getId()];
        $historical = false;
        $terms = null;
        $amendment = $this->db->fetchAssociative('SELECT version,signed_at FROM deal_amendments WHERE company_id=? AND deal_id=? ORDER BY version DESC LIMIT 1', $args);
        if ($amendment) {
            if ($request->termsVersion !== (int) $amendment['version']) {
                throw new InvalidDealState('Подписано дополнительное соглашение. Обновите карточку и проверьте условия акта.');
            }
            if (min($request->recognizedAt, $request->signedAt, $request->taxDate) < $amendment['signed_at']) {
                $selected = ($request->quantities ?? []) + ($request->lineAmounts ?? []);
                $later = $this->db->fetchAllAssociative(<<<'SQL'
                    SELECT signed_at,request->'remainingAmounts' AS amounts,before_state->'terms' AS terms
                    FROM deal_amendments WHERE company_id=? AND deal_id=? AND signed_at>? ORDER BY version
                    SQL, [...$args, min($request->recognizedAt, $request->signedAt, $request->taxDate)]);
                foreach ($later as $entry) {
                    $prices = json_decode($entry['amounts'], true, 512, \JSON_THROW_ON_ERROR);
                    if ($prices && (!$selected || array_intersect_key($prices, $selected))) {
                        throw new ValidationFailed('Новая стоимость позиции не действовала на дату акта. Проверьте даты документа.');
                    }
                }
                foreach ($later as $entry) {
                    if ($entry['signed_at'] > $request->recognizedAt) {
                        $terms = json_decode($entry['terms'], true, 512, \JSON_THROW_ON_ERROR);
                        $historical = true;
                        break;
                    }
                }
            }
        }
        if (!$historical) {
            $terms = $this->db->fetchAssociative('SELECT project_id, center_id FROM deal_terms WHERE company_id=? AND deal_id=?', $args);
        }
        $this->checkProject($args[0], $request, $terms['project_id'] ?? null, $terms['center_id'] ?? null, $historical);
        $partial = null !== $request->quantities || null !== $request->lineAmounts;
        $posted = [];
        foreach ($this->db->fetchFirstColumn('SELECT breakdown FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL', $args) as $json) {
            if (!$partial || null === $json) {
                throw new InvalidDealState('Реализация уже проведена. Для частичной реализации укажите позиции.');
            }
            $posted[] = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        }
        if (!$partial) {
            if (null !== $request->costItems || null !== $request->costAmounts) {
                throw new ValidationFailed('Для распределения затрат укажите позиции акта.');
            }

            return null;
        }
        $lines = SaleLines::split($deal->getItems(), array_column($posted, 'lines'), $request->quantities ?? [], $request->lineAmounts ?? []);
        $left = ['all' => '0.00'];
        foreach ($deal->getItems() as $item) {
            $id = (string) $item->getId();
            $left[$id] = bcsub($item->getAmount(), $item->getVatAmount() ?? throw new ValidationFailed('Заполните условия НДС по договору.'), 2);
            foreach ($posted as $sale) {
                if (isset($sale['lines'][$id])) {
                    $previous = $sale['lines'][$id];
                    $left[$id] = bcsub($left[$id], bcsub($previous['gross'], $previous['vat'], 2), 2);
                }
            }
            $left['all'] = bcadd($left['all'], $left[$id], 2);
        }
        $plan = '0.00';
        $gross = '0.00';
        $net = ['all' => '0.00'];
        foreach ($lines as $id => $line) {
            $net[$id] = bcsub($line['gross'], $line['vat'], 2);
            $net['all'] = bcadd($net['all'], $net[$id], 2);
            $gross = bcadd($gross, $line['gross'], 2);
            $plan = null === $plan || null === $line['planned'] ? null : bcadd($plan, $line['planned'], 2);
        }
        $sources = $this->db->fetchAllKeyValue('SELECT id,amount FROM deal_cost_allocations WHERE company_id=? AND deal_id=? AND detached_at IS NULL', $args);
        $charges = [];
        foreach ($deal->getCharges() as $charge) {
            $charges[(string) $charge->getId()] = $charge;
        }
        if (array_intersect_key($charges, $sources)) {
            throw new ValidationFailed('Совпали идентификаторы ручного и распределённого расходов.');
        }
        $manual = $request->costAmounts ?? [];
        $items = $request->costItems ?? [];
        if (array_intersect_key($manual, $items) || array_diff_key($manual + $items, $charges + $sources)) {
            throw new ValidationFailed('Проверьте строки распределения расходов.');
        }
        $result = ['lines' => $lines, 'planned' => $plan, 'gross' => $gross, 'net' => $net['all'], 'charges' => [], 'sources' => [], 'cost' => '0.00', 'manual' => '0.00', 'input' => '0.00', 'deductible' => '0.00'];
        foreach ($charges + $sources as $id => $source) {
            $charge = $charges[$id] ?? null;
            $kind = null === $charge ? 'sources' : 'charges';
            $remaining = $charge?->cost() ?? $sources[$id];
            $input = $charge?->getInputVat() ?? '0.00';
            $deduction = $charge?->getDeductibleVat() ?? '0.00';
            $basis = $items[$id] ?? null;
            foreach ($posted as $sale) {
                $part = $sale[$kind][$id] ?? null;
                if (null === $part) {
                    continue;
                }
                $remaining = bcsub($remaining, $part['amount'], 2);
                $input = bcsub($input, $part['input'], 2);
                $deduction = bcsub($deduction, $part['deductible'], 2);
                if (null !== $basis && null === $part['item'] && bccomp($part['amount'], '0', 2) > 0) {
                    throw new ValidationFailed('Часть расхода уже признана как общий расход. Укажите сумму или оставьте автоматическое распределение.');
                }
                if (null !== $part['item']) {
                    if (null !== $basis && $basis !== $part['item']) {
                        throw new ValidationFailed('Расход уже закреплён за другой позицией.');
                    }
                    $basis = $part['item'];
                }
            }
            $key = $basis ?? 'all';
            if (!isset($left[$key]) || (null !== $basis && isset($manual[$id]))) {
                throw new ValidationFailed('Проверьте позицию расхода.');
            }
            $share = $net[$key] ?? '0.00';
            $amount = $manual[$id] ?? self::portion($remaining, $share, $left[$key]);
            if (bccomp($amount, $remaining, 2) > 0 || (0 === bccomp($share, $left[$key], 2) && 0 !== bccomp($amount, $remaining, 2))) {
                throw new ValidationFailed('Проверьте остаток расхода. В последний акт включите оставшуюся сумму.');
            }
            $amount = bcadd($amount, '0', 2);
            if (null !== $charge && bccomp($amount, '0', 2) > 0 && $charge->getRecognizedAt()->format('Y-m-d') > $request->recognizedAt) {
                if (0 === bccomp($share, $left[$key], 2)) {
                    throw new ValidationFailed('Дата расхода позже последнего акта. Проверьте даты признания расхода и реализации.');
                }
                throw new ValidationFailed('Дата расхода позже акта. Укажите ноль для этой строки или проверьте дату признания.');
            }
            $tax = self::portion($input, $amount, $remaining);
            $deductible = self::portion($deduction, $amount, $remaining);
            $result[$kind][$id] = ['amount' => $amount, 'input' => $tax, 'deductible' => $deductible, 'item' => $basis];
            $result['cost'] = bcadd($result['cost'], $amount, 2);
            if (null !== $charge) {
                $result['manual'] = bcadd($result['manual'], $amount, 2);
                $result['input'] = bcadd($result['input'], $tax, 2);
                $result['deductible'] = bcadd($result['deductible'], $deductible, 2);
            }
        }

        foreach (['charges', 'sources', 'lines'] as $name) {
            ksort($result[$name]);
        }
        $result['version'] = hash('sha256', json_encode($result, \JSON_THROW_ON_ERROR));

        return $result;
    }

    private function checkProject(string $companyId, PostSaleRequest $request, ?string $project, ?string $center, bool $historical): void
    {
        $available = null === $project && null === $request->projectId ? [] : array_column($this->companies->allocationProjects($companyId), 'selectable', 'id');
        $replacement = null !== $project && false === ($available[$project] ?? null);
        $selected = null === $request->projectId ? null : ($available[strtolower($request->projectId)] ?? null);
        if (false === $selected || ($replacement && true !== $selected)) {
            throw ValidationFailed::projectGroup();
        }
        if ($historical && !$replacement && ($request->projectId !== $project || $request->centerId !== $center)) {
            throw new ValidationFailed('Проверьте проект и ЦФО на дату признания.');
        }
        if ($replacement && null !== $request->centerId
            && (true !== $this->centers->findByIdAndCompany($request->centerId, $companyId)?->isActive()
                || !$this->centers->isProjectAllowed($companyId, (string) $request->projectId, $request->centerId))) {
            throw new ValidationFailed('Проверьте проект и ЦФО на дату признания.');
        }
    }

    private static function portion(string $total, string $part, string $base): string
    {
        if (0 === bccomp($part, '0', 2)) {
            return '0.00';
        }

        return Money::fromString($total, 'RUB')->multiplyByRatio($part, $base)->toDecimalString();
    }
}
