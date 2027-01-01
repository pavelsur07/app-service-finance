<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Facade\PLCategoryFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * Правила начислений и месяц их начала. Хранятся вместе с правилами ДДС: общая версия, владелец и аудит.
 *
 * @phpstan-import-type Settings from CashPostingSettings
 */
final readonly class AccrualSettings
{
    public function __construct(private Connection $db, private BalanceAccess $access, private CashPostingSettings $settings, private PLCategoryFacade $categories)
    {
    }

    /**
     * Пачка сохраняется целиком или не сохраняется; пустое значение убирает правило.
     *
     * @param array<string, string> $changes ключ `accrual:source:*` или `accrual:category:*` => счёт расчётов
     */
    public function save(string $companyId, string $actor, int $revision, array $changes): int
    {
        return $this->change($companyId, $actor, $revision, function (array $settings) use ($companyId, $changes): array {
            $accounts = $this->settings->choices($companyId)['counter'];
            $errors = [];
            foreach ($changes as $key => $account) {
                if (!$this->known($companyId, $key)) {
                    $errors[$key] = 'Статья ОПиУ недоступна.';
                } elseif ('' === $account) {
                    unset($settings['rules'][$key]);
                } elseif (!isset($accounts[$account])) {
                    $errors[$key] = 'Счёт расчётов недоступен.';
                } else {
                    $settings['rules'][$key] = $account;
                }
            }
            if ([] !== $errors) {
                throw new BalanceFieldsException($errors, reset($errors));
            }
            $this->db->executeStatement('UPDATE balance_accrual_sources SET due=CURRENT_TIMESTAMP WHERE company_id=? AND failure IS NOT NULL', [$companyId]);

            return $settings;
        });
    }

    /** @param string|null $month первый день месяца начала (Y-m-d); null — остановить, проведённое остаётся */
    public function start(string $companyId, string $actor, int $revision, ?string $month): int
    {
        return $this->change($companyId, $actor, $revision, function (array $settings, array $book) use ($companyId, $actor, $month): array {
            if (null !== $month) {
                if (1 !== preg_match('/^\d{4}-(0[1-9]|1[0-2])-01$/D', $month) || $month > CashPostingSettings::today()) {
                    throw new BalanceLedgerException('Выберите месяц начала начислений не позже текущего.');
                }
                if (!$book['initialized'] || 'RUB' !== $book['currency']) {
                    throw new BalanceLedgerException('Начисления доступны для книги в рублях с проведёнными начальными остатками.');
                }
                if ($actor !== $settings['owner']) {
                    throw new BalanceLedgerException('Сначала включите проведение ДДС от своего имени.');
                }
                if ($month < substr((string) $book['start_date'], 0, 7).'-01') {
                    throw new BalanceLedgerException('Начисления не могут начаться раньше учёта.');
                }
                // Остановка не сдвигает границу: с прежнего месяца возобновляют, даже если он уже закрыт.
                $resumed = substr($settings['accrualStart'] ?? '', 0, 7) === substr($month, 0, 7);
                if (!$resumed && $this->db->fetchOne('SELECT 1 FROM balance_periods WHERE company_id=? AND is_closed AND month>=?', [$companyId, $month])) {
                    throw new BalanceLedgerException('Месяц начала закрыт.');
                }
                $posted = $this->db->fetchOne('SELECT MIN(o.operation_date) FROM balance_accrual_sources s JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id WHERE s.company_id=?', [$companyId]);
                if ($posted && $posted < $month) {
                    throw new BalanceLedgerException('Начисления за более ранние месяцы уже проведены. Выберите прежний месяц начала.');
                }
                // Начальные остатки уже учитывают прибыль до даты начала учёта.
                $month = max($month, (string) $book['start_date']);
                $settings['accrualStart'] = $month;
            }
            $settings['accrualFrom'] = $month;

            return $settings;
        });
    }

    /** @param \Closure(Settings, array<string, mixed>): Settings $change */
    private function change(string $companyId, string $actor, int $revision, \Closure $change): int
    {
        return $this->db->transactional(function () use ($companyId, $actor, $revision, $change): int {
            $this->access->lockForMutation($companyId, $actor, 'manage');
            $book = $this->db->fetchAssociative('SELECT id,currency,start_date,initialized FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId]);
            $this->access->require($companyId, $actor, 'manage');
            if (!$book || !$book['start_date'] || !$book['currency']) {
                throw new BalanceLedgerException('Сначала настройте книгу.');
            }
            $before = $this->settings->read($companyId);
            if ($revision !== $before['revision']) {
                throw new BalanceLedgerException('Настройки изменились. Обновите страницу.', 409);
            }
            $after = $change($before, $book);
            ++$after['revision'];
            $this->db->update('balance_books', ['cash_settings' => json_encode($after, \JSON_THROW_ON_ERROR)], ['company_id' => $companyId]);
            $this->db->insert('balance_audit_events', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'book', 'object_id' => $book['id'],
                'author_id' => $actor, 'action' => 'cash_settings', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'changes' => json_encode([
                    'revision' => $after['revision'],
                    'before' => ['owner' => $before['owner'], 'accrualFrom' => $before['accrualFrom'] ?? null, 'rules' => array_diff_assoc($before['rules'], $after['rules'])],
                    'after' => ['owner' => $after['owner'], 'accrualFrom' => $after['accrualFrom'] ?? null, 'rules' => array_diff_assoc($after['rules'], $before['rules'])],
                ], \JSON_THROW_ON_ERROR),
            ]);

            return $after['revision'];
        });
    }

    private function known(string $companyId, string $key): bool
    {
        if (str_starts_with($key, 'accrual:source:')) {
            return PLDocumentSource::tryFrom(substr($key, 15))?->isMarketplace() ?? false;
        }
        $id = str_starts_with($key, 'accrual:category:') ? substr($key, 17) : '';

        return Uuid::isValid($id) && PLCategoryType::LEAF_INPUT === $this->categories->findByIdAndCompany($id, $companyId)?->type;
    }
}
