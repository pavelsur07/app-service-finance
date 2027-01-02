<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Cash\Facade\DealCalendar;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Deals\Api\Request\AmendDealRequest;
use App\Deals\Api\Request\ScheduleRequest;
use App\Deals\Api\Request\TermsRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use App\Finance\Facade\PLCategoryFacade;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final readonly class DealPlanning
{
    public function __construct(private Connection $db, private CompanyFacade $companies, private FinancialResponsibilityCenterFacade $centers, private PLCategoryFacade $categories, private DealCalendar $calendar, private DealSales $sales, private AmendmentHistory $history, private DealTotalsCalculator $totals, private \Symfony\Component\Validator\Validator\ValidatorInterface $validator)
    {
    }

    /** @return array<string,mixed> */
    public function categoryChoices(string $companyId, bool $includeTypeNames = false): array
    {
        $tree = $this->categories->inputTree($companyId);
        $items = [];
        foreach ($tree as $node) {
            if ($node['selectable']) {
                $items[] = ['id' => $node['id'], 'name' => $node['name'], 'code' => $node['code'], 'flow' => $node['flow']];
            }
        }

        $types = $this->db->fetchAllAssociative('SELECT id,name,expense_category_id FROM deal_charge_types WHERE company_id=? AND expense_category_id IS NOT NULL ORDER BY name,id', [$companyId]);
        $result = ['categories' => $items, 'categoryTree' => $tree, 'expenseMappings' => array_column($types, 'expense_category_id', 'id')];
        if ($includeTypeNames) {
            $result['typeNames'] = array_column($types, 'name', 'id');
        }

        return $result;
    }

    /** @return array<string,mixed> */
    public function formChoices(string $companyId): array
    {
        return ['members' => $this->companies->listMembers($companyId), 'projects' => $this->companies->allocationProjects($companyId), 'pairs' => $this->centers->getActivePairs($companyId)];
    }

    /** @return array<string,mixed>|null */
    public function terms(string $companyId, string $dealId): ?array
    {
        return $this->db->fetchAssociative('SELECT * FROM deal_terms WHERE company_id=? AND deal_id=?', [$companyId, $dealId]) ?: null;
    }

    /** @return array<string,mixed> */
    public function choices(string $companyId, ?string $party): array
    {
        return $this->categoryChoices($companyId) + $this->formChoices($companyId) + ['cashCategories' => $this->calendar->categories($companyId), 'outflows' => null === $party ? [] : $this->calendar->outflows($companyId, $party), 'receipts' => null === $party ? [] : $this->receipts($companyId, $party), 'paymentTargets' => null === $party ? [] : $this->paymentTargets($companyId, $party)];
    }

    /** @return list<array<string,mixed>> */
    private function receipts(string $companyId, string $party): array
    {
        $partial = $this->db->fetchFirstColumn(<<<'SQL'
            SELECT p.cash_id FROM deal_payments p JOIN deals d ON d.id=p.deal_id AND d.company_id=p.company_id
            WHERE p.company_id=? AND d.counterparty_id=?
            GROUP BY p.cash_id HAVING bool_and(p.detached_at IS NOT NULL)
                OR sum(p.gross-p.reassigned-p.unallocated) FILTER (WHERE p.detached_at IS NULL)
                    <max(coalesce(p.source_gross,p.gross)) FILTER (WHERE p.detached_at IS NULL)
            SQL, [$companyId, $party]);
        $receipts = $this->calendar->payments($companyId, $party, $partial);
        $totals = $this->db->fetchAllKeyValue('SELECT cash_id,sum(gross-reassigned-unallocated) FROM deal_payments WHERE company_id=? AND cash_id IN (?) AND detached_at IS NULL GROUP BY cash_id', [$companyId, array_column($receipts, 'id')], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING]);
        $result = [];
        foreach ($receipts as $row) {
            $available = bcsub($row['amount'], $totals[$row['id']] ?? '0', 2);
            if (bccomp($available, '0', 2) > 0) {
                $result[] = $row + ['available' => $available];
            }
        }

        return $result;
    }

    /** @return list<array<string,mixed>> */
    private function paymentTargets(string $companyId, string $party): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT d.id,d.number,d.title,s.id AS sale_id,s.number AS sale_number,s.recognized_at,s.due
            FROM deals d LEFT JOIN LATERAL (
                SELECT a.id,a.number,a.recognized_at,a.gross+coalesce((SELECT sum(c.debt_delta) FROM deal_corrections c WHERE c.company_id=a.company_id AND c.sale_id=a.id),0)-coalesce(sum(o.gross),0) AS due
                FROM deal_sales a LEFT JOIN deal_offsets o ON o.company_id=a.company_id AND o.sale_id=a.id AND o.reversed_at IS NULL
                WHERE a.company_id=d.company_id AND a.deal_id=d.id AND a.cancelled_at IS NULL
                GROUP BY a.id HAVING a.gross+coalesce((SELECT sum(c.debt_delta) FROM deal_corrections c WHERE c.company_id=a.company_id AND c.sale_id=a.id),0)>coalesce(sum(o.gross),0)
            ) s ON true
            WHERE d.company_id=? AND d.counterparty_id=? AND d.status='confirmed' AND coalesce(d.currency,'RUB')='RUB'
            ORDER BY d.number,d.id,s.recognized_at,s.id
            SQL, [$companyId, $party]);
    }

    /** @return list<array<string,mixed>> */
    public function schedule(string $companyId, string $dealId): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT id,plan_id,planned_at,gross,category_id FROM deal_schedule WHERE company_id=? AND deal_id=? ORDER BY planned_at,id', [$companyId, $dealId]);
        $plans = $this->calendar->states($companyId, array_column($rows, 'plan_id'));
        foreach ($rows as &$row) {
            $row['calendar'] = $plans[$row['plan_id']] ?? null;
        }

        return $rows;
    }

    /** @return array<string,string|int|null> */
    private function termsData(TermsRequest $request): array
    {
        return ['contract_number' => $request->contractNumber, 'contract_date' => $request->contractDate, 'manager_id' => $request->managerId, 'project_id' => $request->projectId, 'center_id' => $request->centerId, 'planned_date' => $request->plannedDate, 'payment_terms' => $request->paymentTerms, 'comment' => $request->comment, 'version' => $request->version + 1];
    }

    public function sameTerms(string $companyId, string $dealId, ?TermsRequest $terms): bool
    {
        $stored = $this->terms($companyId, $dealId);
        if (null === $terms || null === $stored) {
            return null === $terms && null === $stored;
        }
        $data = $this->termsData($terms);

        return $data === array_replace($data, array_intersect_key($stored, $data));
    }

    public function amend(Deal $deal, string $actor, AmendDealRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $dealId = (string) $deal->getId();
        $this->sales->requireWrite($companyId, $actor);
        $previous = $this->terms($companyId, $dealId);
        $payload = (array) $request;
        if ($this->history->isReplay($companyId, $dealId, $payload, (int) ($previous['version'] ?? 0))) {
            return;
        }
        if (!$deal->isConfirmed()) {
            throw new InvalidDealState('Подтвердите сделку перед подписанием дополнительного соглашения.');
        }
        $lock = $this->companies->getFinanceLockBefore($companyId);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        if ($request->signedAt > $today->format('Y-m-d') || $request->signedAt < ($previous['contract_date'] ?? '') || $request->signedAt < ($lock?->format('Y-m-d') ?? '')) {
            throw new ValidationFailed('Проверьте дату подписи, дату договора и открытый период.');
        }
        $fields = ['plannedDate' => 'planned_date', 'paymentTerms' => 'payment_terms', 'managerId' => 'manager_id', 'projectId' => 'project_id', 'centerId' => 'center_id', 'comment' => 'comment'];
        if (array_diff_key($request->changes, $fields)) {
            throw new ValidationFailed('Недопустимое поле дополнительного соглашения.');
        }
        $values = [];
        $changed = false;
        foreach ($fields as $key => $column) {
            $old = $previous[$column] ?? null;
            $values[$key] = $old;
            if (array_key_exists($key, $request->changes)) {
                $value = trim($request->changes[$key] ?? '');
                $values[$key] = '' === $value ? null : $value;
            }
            $changed = $changed || $values[$key] !== $old;
        }
        $terms = new TermsRequest($request->version, $previous['contract_number'] ?? null, $previous['contract_date'] ?? null, ...$values);
        if (count($this->validator->validate($terms)) > 0) {
            throw new ValidationFailed('Проверьте даты, справочники и длину условий договора.');
        }
        if (!$changed && !$request->remainingAmounts) {
            throw new ValidationFailed('Укажите, какие условия изменились.');
        }
        $before = $this->snapshot($deal, $previous);
        $protected = $this->reprice($deal, $request);
        $this->save($deal, $actor, $terms);
        $after = $this->snapshot($deal, $this->terms($companyId, $dealId)) + ['protectedSales' => $protected];
        $deal->setUpdatedAt(new \DateTimeImmutable());
        $this->history->append($companyId, $dealId, $actor, $payload, $before, $after);
    }

    /**
     * @param array<string,mixed>|null $terms
     *
     * @return array<string,mixed>
     */
    private function snapshot(Deal $deal, ?array $terms): array
    {
        $items = [];
        $vat = '0.00';
        foreach ($deal->getItems() as $item) {
            $items[$item->getId()] = ['gross' => $item->getAmount(), 'vat' => $item->getVatAmount()];
            $vat = null === $vat || null === $item->getVatAmount() ? null : bcadd($vat, $item->getVatAmount(), 2);
        }

        return ['terms' => $terms, 'gross' => $deal->getTotalAmount(), 'plannedVat' => $vat, 'items' => $items];
    }

    /** @return list<string> */
    private function reprice(Deal $deal, AmendDealRequest $request): array
    {
        $amounts = $request->remainingAmounts;
        if (array_diff_key($request->expectedRemaining, $amounts) || array_diff_key($amounts, $request->expectedRemaining)) {
            throw new ValidationFailed('Укажите прежний и новый остатки по каждой изменяемой позиции.');
        }
        if (!$amounts) {
            return [];
        }
        if (!$deal->getAdjustments()->isEmpty() || 'RUB' !== ($deal->getCurrency() ?? 'RUB')) {
            throw new ValidationFailed('Изменение стоимости доступно для рублёвых сделок без старых корректировок.');
        }
        $used = [];
        $protected = [];
        $sales = $this->db->fetchAllAssociative('SELECT id,breakdown,greatest(recognized_at,signed_at,tax_date) AS day FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL', [$deal->getCompany()->getId(), $deal->getId()]);
        foreach ($sales as $sale) {
            if (null === $sale['breakdown']) {
                throw new ValidationFailed('По договору уже проведена полная реализация.');
            }
            $lines = json_decode($sale['breakdown'], true, 512, \JSON_THROW_ON_ERROR)['lines'];
            if ($parts = array_intersect_key($lines, $amounts)) {
                if ($sale['day'] > $request->signedAt) {
                    throw new ValidationFailed('Проверьте дату соглашения. По позиции уже есть более поздний акт.');
                }
                $protected[] = $sale['id'];
                foreach ($parts as $id => $part) {
                    foreach (['gross', 'vat'] as $field) {
                        $used[$id][$field] = bcadd($used[$id][$field] ?? '0', $part[$field], 2);
                    }
                }
            }
        }
        foreach ($deal->getItems() as $item) {
            $id = (string) $item->getId();
            if (!isset($amounts[$id])) {
                continue;
            }
            $done = $used[$id]['gross'] ?? '0';
            $left = bcsub($item->getAmount(), $done, 2);
            $new = $amounts[$id];
            if (null === $item->getVatAmount() || bccomp($left, '0', 2) <= 0 || bccomp($new, '0', 2) <= 0 || 0 === bccomp($new, $left, 2)) {
                throw new ValidationFailed('Проверьте НДС и новую стоимость невыполненной части позиции.');
            }
            if (0 !== bccomp($request->expectedRemaining[$id], $left, 2)) {
                throw new InvalidDealState('Остаток по позиции изменился. Обновите карточку.');
            }
            $vat = Money::fromString($new, 'RUB')->includedVat((int) $item->getVatRate());
            $item->setAmount(bcadd($done, $new, 2));
            $item->setPricing($item->getVatMode(), $item->getVatRate(), bcadd($used[$id]['vat'] ?? '0', $vat->toDecimalString(), 2), $item->getPlannedCost());
            unset($amounts[$id]);
        }
        if ($amounts) {
            throw new ValidationFailed('Позиция не найдена в договоре.');
        }
        $this->totals->recalc($deal);

        return $protected;
    }

    public function save(Deal $deal, string $actor, TermsRequest|ScheduleRequest $request): void
    {
        $companyId = (string) $deal->getCompany()->getId();
        $id = (string) $deal->getId();

        if ($request instanceof TermsRequest) {
            $where = ['company_id' => $companyId, 'deal_id' => $id];
            $previous = $this->db->fetchAssociative('SELECT * FROM deal_terms WHERE company_id=? AND deal_id=?', array_values($where));
            if (null !== $request->projectId && $request->projectId !== ($previous['project_id'] ?? null)) {
                $available = array_column($this->companies->allocationProjects($companyId), 'selectable', 'id');
                if (false === ($available[strtolower($request->projectId)] ?? null)) {
                    throw ValidationFailed::projectGroup();
                }
            }
            $managerChanged = !$deal->isConfirmed() || $request->managerId !== ($previous['manager_id'] ?? null);
            $pairChanged = !$deal->isConfirmed() || $request->projectId !== ($previous['project_id'] ?? null) || $request->centerId !== ($previous['center_id'] ?? null);
            if (($managerChanged && null !== $request->managerId && !in_array($request->managerId, array_column($this->companies->listMembers($companyId), 'id'), true))
                || ($pairChanged && null !== $request->projectId && null === $this->companies->findProjectDirectionByIdAndCompany($request->projectId, $companyId))
                || ($pairChanged && null !== $request->centerId && (null === $request->projectId || !$this->centers->isProjectAllowed($companyId, $request->projectId, $request->centerId)))) {
                throw new ValidationFailed('Проверьте менеджера, проект и ЦФО компании.');
            }
            $version = (int) ($previous['version'] ?? 0);
            $data = $this->termsData($request);
            if ($version !== $request->version) {
                if (false !== $previous && $data === array_replace($data, array_intersect_key($previous, $data))) {
                    return;
                }
                throw new InvalidDealState('Сделку изменили, обновите страницу');
            }
            if (0 === $version) {
                $this->db->insert('deal_terms', $where + $data);
            } else {
                $this->db->update('deal_terms', $data, $where);
            }

            return;
        }
        $this->sales->requireWrite($companyId, $actor);
        $party = $deal->getCounterparty()?->getId();
        if (!$deal->isConfirmed() || null === $party || 'RUB' !== ($deal->getCurrency() ?? 'RUB')) {
            throw new ValidationFailed('Нужна подтверждённая рублёвая сделка с покупателем.');
        }
        $key = Uuid::uuid5($id, strtolower($request->requestId))->toString();
        $old = $this->db->fetchAssociative('SELECT company_id,deal_id,gross,planned_at,category_id FROM deal_schedule WHERE id=? AND company_id=?', [$key, $companyId]);
        if (false !== $old) {
            if ($companyId !== $old['company_id'] || $id !== $old['deal_id'] || $request->plannedAt !== $old['planned_at'] || strtolower($request->categoryId) !== $old['category_id'] || 0 !== bccomp($request->gross, $old['gross'], 2)) {
                throw new ValidationFailed('Ключ строки уже использован.');
            }

            return;
        }
        $planId = Uuid::uuid7()->toString();
        $deal->setCurrency('RUB');
        try {
            $this->calendar->add($companyId, (string) $party, $planId, $request->categoryId, $request->plannedAt, $request->gross, $deal->getNumber());
        } catch (\DomainException $e) {
            throw new ValidationFailed($e->getMessage());
        }
        $this->db->insert('deal_schedule', ['id' => $key, 'company_id' => $companyId, 'deal_id' => $id, 'plan_id' => $planId, 'gross' => $request->gross, 'planned_at' => $request->plannedAt, 'category_id' => $request->categoryId, 'actor_id' => $actor]);
    }
}
