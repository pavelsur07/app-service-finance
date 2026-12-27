<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Company\Entity\Company;
use App\Finance\Application\DTO\PLRegisterRow;
use App\Finance\Engine\ValueFormatter;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Facts\PLSnapshotFacts;
use App\Finance\Form\PLCategoryFormType;
use App\Finance\Infrastructure\Query\PLCategoryUsageQuery;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportPeriod;
use App\Finance\Repository\PLDailyTotalRepository;
use Symfony\Component\Form\FormFactoryInterface;

final readonly class PLImpact
{
    public function __construct(
        private FormFactoryInterface $forms,
        private PLDailyTotalRepository $totals,
        private PLRegisterUpdater $register,
        private PlReportCalculator $calculator,
        private PLAudit $audit,
        private PLCategoryUsageQuery $usage,
        private PLCategoryTreeExporter $exporter,
        private ValueFormatter $formatter = new ValueFormatter(),
    ) {
    }

    /**
     * @param list<PLCategory> $tree
     * @param array<string,mixed> $fields
     *
     * @return array<string,mixed>
     */
    public function compare(Company $company, array $tree, ?PLCategory $current, array $fields, string $from, string $to): array
    {
        $period = self::period($from, $to);
        $copy = $this->apply($company, $tree, $current, $fields);
        $id = (string) $copy->draft->getId();
        $companyId = (string) $company->getId();
        $graph = $this->audit->inspect($copy->rows, false);
        foreach ($graph['issues'] as $issue) {
            if ('error' === $issue['severity']) {
                throw new \DomainException($graph['paths'][$issue['ids'][0]].' — '.$issue['message']);
            }
        }
        foreach ($this->audit->inspect($tree, false)['issues'] as $issue) {
            if ('error' === $issue['severity']) {
                throw new \DomainException('В исходном дереве есть ошибки расчёта. Сначала проверьте справочник.');
            }
        }
        $snapshot = $this->totals->findRowsForRange($companyId, $period->from, $period->to);
        usort($snapshot, static fn (PLRegisterRow $a, PLRegisterRow $b): int => $a->key() <=> $b->key());
        $changed = $snapshot;
        if (null !== $current && $current->getFlow() !== $copy->draft->getFlow()) {
            $changed = array_merge(array_filter($snapshot, static fn (PLRegisterRow $row): bool => $row->categoryId !== $id), $this->register->previewFlow($copy->draft, $period->from, $period->to));
        }
        $before = $this->calculator->withFacts(new PLSnapshotFacts($snapshot), true)->withTree($tree)->calculate($company, $period);
        $after = $this->calculator->withFacts(new PLSnapshotFacts($changed), true)->withTree($copy->rows)->calculate($company, $period);
        if ([] !== $before->warnings || [] !== $after->warnings) {
            throw new \DomainException('Неполные данные расчёта. '.($after->warnings[0] ?? $before->warnings[0]));
        }
        $old = array_column($before->rows, null, 'id');
        $rows = [];
        foreach ($after->rows as $row) {
            $previous = $old[$row->id] ?? null;
            if ($id !== $row->id && PLCategoryType::LEAF_INPUT->value === $row->type) {
                continue;
            }
            $delta = $row->rawValue - ($previous->rawValue ?? 0);
            if (!is_finite($delta)) {
                throw new \DomainException('Число вне диапазона расчёта.');
            }
            $rows[] = ['name' => $graph['paths'][$row->id], 'before' => $previous->formatted ?? '—', 'after' => $row->formatted,
                'delta' => null === $previous || $previous->format !== $row->format ? '—' : $this->formatter->difference($previous->rawValue, $row->rawValue, $row->format)];
        }
        $used = null === $current ? null : ($this->usage)($companyId, $id)[$id] ?? null;
        $depends = [];
        foreach ($graph['inputs'] as $target => $sources) {
            if (in_array($id, $sources, true)) {
                $depends[] = $graph['paths'][$target];
            }
        }

        return ['rows' => $rows, 'operations' => $used->documentOperations ?? 0, 'depends' => $depends, 'period' => $period->label,
            'changes' => $this->changes($current, $copy->draft),
            'revision' => hash('sha256', serialize([$companyId, $current?->getId(), $fields, $period->id, $this->exporter->fromEntities($tree), $snapshot, $before->rows, $rows, $depends, $used?->documentOperations]))];
    }

    public static function period(string $from, string $to): PlReportPeriod
    {
        foreach ([$from, $to] as $month) {
            if (!preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) {
                throw new \DomainException('Укажите месяцы начала и конца периода.');
            }
        }
        $start = new \DateTimeImmutable($from.'-01');
        $end = new \DateTimeImmutable($to.'-01');
        if ($end < $start || $end >= $start->modify('+12 months')) {
            throw new \DomainException('Выберите от одного до двенадцати месяцев.');
        }

        return PlReportPeriod::forRange($start, $end->modify('last day of this month'));
    }

    /**
     * @param list<PLCategory> $tree
     * @param array<string,mixed> $fields
     */
    private function apply(Company $company, array $tree, ?PLCategory $current, array $fields): PLDraftTree
    {
        foreach ($fields as $value) {
            if (!is_string($value) || strlen($value) > 4096) {
                throw new \DomainException('Проверьте поля карточки.');
            }
        }
        $copy = new PLDraftTree($company, $tree, $current, $fields['parent'] ?? '');
        unset($fields['parent']);
        $form = $this->forms->create(PLCategoryFormType::class, null, ['data_class' => null, 'expanded_choices' => true, 'csrf_protection' => false]);
        $form->remove('isVisible')->remove('parent');
        $form->submit($fields);
        $values = $form->getData();
        if (!$form->isValid() || !isset($values['name'],$values['flow'],$values['format'],$values['type'],$values['weightInParent'],$values['sortOrder']) || mb_strlen($values['name']) > 255 || abs($values['weightInParent']) >= 1000000) {
            throw new \DomainException('Проверьте название, код, тип, сортировку и вес статьи.');
        }
        $copy->draft->setName($values['name'])->setFlow($values['flow'])->setFormat($values['format'])->setCode($values['code'] ?? null)
            ->setType($values['type'])->setWeightInParent((string) $values['weightInParent'])->setFormula($values['formula'] ?? null)
            ->setSortOrder($values['sortOrder'])->setCalcOrder($values['calcOrder'] ?? null);

        if (isset($values['expenseType'])) {
            $copy->draft->setExpenseType($values['expenseType']);
        }

        return $copy;
    }

    /** @return list<string> */
    private function changes(?PLCategory $old, PLCategory $draft): array
    {
        if (null === $old) {
            return ['Новая строка «'.$draft->getName().'»'];
        }
        $changes = $old->getParent()?->getId() !== $draft->getParent()?->getId() ? ['Родитель'] : [];
        foreach (['Тип' => 'getType', 'Движение' => 'getFlow', 'Код' => 'getCode', 'Формула' => 'getFormula', 'Формат' => 'getFormat', 'Вес' => 'getWeightInParent', 'Порядок расчёта' => 'getCalcOrder', 'Название' => 'getName', 'Сортировка' => 'getSortOrder', 'Вид расхода' => 'getExpenseType'] as $label => $method) {
            $a = $old->$method();
            $b = $draft->$method();
            if ($a != $b) {
                $changes[] = $label;
            }
        }

        return $changes;
    }
}
