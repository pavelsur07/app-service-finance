<?php

declare(strict_types=1);

namespace App\Payroll\Application;

use App\Cash\Facade\CashFacade;
use App\Company\Facade\CompanyFacade;
use App\Finance\Facade\FinanceFacade;
use App\Payroll\Domain\PayrollCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/** @phpstan-import-type Line from PayrollCalculator */
final readonly class PayrollAction
{
    public function __construct(private EntityManagerInterface $em, private PayrollQuery $query, private PayrollCalculator $calculator, private CompanyFacade $companies, private FinanceFacade $finance, private CashFacade $cash)
    {
    }

    /** @param array<string,mixed> $input */
    public function employee(string $companyId, array $input, int $version): void
    {
        $id = $input['id'] ?? null;
        $name = self::text($input['name'] ?? null);
        if (!is_string($id) || !Uuid::isValid($id) || '' === $name) {
            throw new \DomainException('Укажите сотрудника.');
        }
        $id = Uuid::fromString($id)->toString();
        $previous = 0 === $version ? [] : ($this->query->employees($companyId, $id)[$id] ?? []);
        $choices = $this->allocationChoices($companyId);
        $line = $this->line(['bonus' => '0', 'bonuses' => []] + $input, $choices, $id, $previous);
        $this->calculator->calculate([$line]);
        $profile = ['id' => $id, 'name' => $name, 'position' => self::text($input['position'] ?? ''), 'archived' => true === ($input['archived'] ?? false)] + $line;
        $db = $this->em->getConnection();
        $json = json_encode($profile, \JSON_THROW_ON_ERROR);
        $count = 0 === $version
            ? $db->executeStatement('INSERT INTO payroll_employee(company_id,employee_id,profile,version) VALUES (?,?,?,1) ON CONFLICT DO NOTHING', [$companyId, $id, $json])
            : $db->executeStatement('UPDATE payroll_employee SET profile=?,version=version+1 WHERE company_id=? AND employee_id=? AND version=?', [$json, $companyId, $id, $version]);
        if (0 === $count) {
            throw new \DomainException('Карточка уже изменена. Обновите страницу.');
        }
    }

    /** @param list<array<string,mixed>> $input */
    public function change(string $companyId, string $actor, string $month, int $version, string $intent, array $input = [], ?string $reviewed = null): ?string
    {
        if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month)) {
            throw new \DomainException('Выберите месяц.');
        }
        $date = (new \DateTimeImmutable($month.'-01'))->modify('last day of this month');
        $document = $this->em->wrapInTransaction(function () use ($companyId, $actor, $month, $version, $intent, $input, $date, $reviewed): ?string {
            $this->companies->lockFinancialMaintenance($companyId);
            $sheet = $this->query->sheet($companyId, $month);
            $doc = $sheet['document'];
            if ($sheet['version'] === $version + 1 && (('post' === $intent && null !== $doc) || ('cancel' === $intent && null === $doc))) {
                return $doc;
            }
            if ($sheet['version'] !== $version || (null !== $doc) !== ('cancel' === $intent)) {
                throw new \DomainException('Ведомость изменилась. Обновите страницу.');
            }
            $lock = $this->companies->getFinanceLockBefore($companyId);
            if (null !== $lock && $date < $lock) {
                throw new \DomainException('Месяц закрыт для изменений.');
            }
            if (null !== $doc) {
                $this->finance->cancelPayroll($companyId, $doc, $actor);
                $doc = null;
                $lines = $sheet['lines'];
                $summary = $sheet['summary'];
            } else {
                if (!in_array($intent, ['save', 'post'], true)) {
                    throw new \DomainException('Неизвестное действие.');
                }
                $lines = $this->lines($companyId, 'post' === $intent ? $sheet['lines'] : $input, $sheet['lines']);
                $summary = $this->calculator->calculate($lines);
                if ('post' === $intent) {
                    if ([] === $summary['operations']) {
                        throw new \DomainException('В ведомости нет начислений.');
                    }
                    if ($this->cash->salaryAllowsPlDocument($companyId)) {
                        throw new \DomainException('Для выплаты зарплаты отключите создание документов ОПиУ в статьях ДДС.');
                    }
                    $previous = $this->finance->salaryCashDocuments($companyId);
                    if ([] !== $previous) {
                        if (self::reviewKey($previous) !== $reviewed) {
                            throw new \DomainException('Проверьте документы зарплаты из ДДС и подтвердите отсутствие повторного расхода.');
                        }
                        $summary['reviewedDocuments'] = array_column($previous, 'id');
                    }
                    $doc = $this->finance->postPayroll($companyId, $date, $summary['operations']);
                }
            }
            $this->em->getConnection()->insert('payroll_revision', ['company_id' => $companyId, 'period' => $month, 'version' => $version + 1, 'actor_id' => $actor, 'document_id' => $doc, 'created_at' => gmdate('Y-m-d H:i:s'), 'snapshot' => json_encode(compact('lines', 'summary'), \JSON_THROW_ON_ERROR)]);

            return $doc;
        });
        if ('save' !== $intent) {
            $this->finance->invalidatePLRegisterCache($companyId);
        }

        return $document;
    }

    /**
     * @param list<array<string,mixed>> $input
     * @param list<array<string,mixed>> $previous
     *
     * @return list<Line>
     */
    private function lines(string $companyId, array $input, array $previous): array
    {
        $employees = $this->query->employees($companyId);
        $saved = array_column($previous, null, 'id');
        $choices = $this->allocationChoices($companyId);
        $lines = [];
        foreach ($input as $row) {
            $id = is_string($row['id'] ?? null) ? strtolower($row['id']) : null;
            if (!is_string($id) || !isset($employees[$id]) || isset($lines[$id]) || ($employees[$id]['archived'] && !isset($saved[$id]))) {
                throw new \DomainException('Проверьте состав ведомости и исключите повторы сотрудников.');
            }
            $profile = $saved[$id] ?? $employees[$id];
            $lines[$id] = ['id' => $id, 'name' => $profile['name'], 'position' => $profile['position']] + $this->line($row, $choices, $id, $saved[$id] ?? []);
        }

        return array_values($lines);
    }

    /**
     * @param array<string,mixed> $row
     * @param array<string,mixed> $previous
     * @param array<string,mixed> $choices
     *
     * @return Line
     */
    private function line(array $row, array $choices, string $id, array $previous): array
    {
        $category = self::text($row['category'] ?? null);
        $center = self::text($row['center'] ?? null);
        if (!isset($choices['categories'][$category]) || ('' !== $center && !isset($choices['centers'][$center]))) {
            throw new \DomainException('Выберите расходную статью и действующий ЦФО компании.');
        }
        $parts = [];
        foreach (['shares', 'bonuses'] as $field) {
            $values = $row[$field] ?? null;
            if (!is_array($values)) {
                throw new \DomainException('Проверьте распределение.');
            }
            $parts[$field] = [];
            foreach ($values as $project => $value) {
                if (false === ($choices['selectable'][$project] ?? null) && !isset($previous[$field][$project])) {
                    throw new InvalidPayrollProject($id, $field, (string) $project);
                }
                if (!is_string($project) || !isset($choices['projects'][$project]) || ('' !== $center && !isset($choices['pairs'][$center][$project]))) {
                    throw new \DomainException('Выберите проект компании, доступный для этого ЦФО.');
                }
                $parts[$field][$project] = self::text($value);
            }
        }

        return ['category' => $category, 'center' => $center, 'fixed' => self::text($row['fixed'] ?? null), 'bonus' => self::text($row['bonus'] ?? null), 'shares' => $parts['shares'], 'bonuses' => $parts['bonuses']];
    }

    /** @return array<string,mixed> */
    private function allocationChoices(string $companyId): array
    {
        $choices = $this->query->choices($companyId);
        $choices['selectable'] = array_column($choices['projectTree'], 'selectable', 'id');

        return $choices;
    }

    /** @param list<array{id:string,day:string,amount:string,currency:string}> $documents */
    public static function reviewKey(array $documents): string
    {
        return hash('sha256', json_encode($documents, \JSON_THROW_ON_ERROR));
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || mb_strlen($value) > 160 || str_contains($value, "\0")) {
            throw new \DomainException('Проверьте заполнение полей. Допустимо до 160 символов.');
        }

        return trim($value);
    }
}
