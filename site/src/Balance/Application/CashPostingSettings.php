<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Domain\Policy\CashPostingLines;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Enum\BalanceDirection;
use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Facade\PLCategoryFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * @phpstan-import-type BalanceSource from CashFacade
 *
 * @phpstan-type Settings array{owner:?string,rules:array<string,string>,revision:int,presetKeys?:list<string>,presetVersion?:int,installed?:list<string>,undo?:list<string>,accrualFrom?:?string,accrualStart?:string}
 * @phpstan-type Choices array{money:array<string,BalancePostingAccount>,counter:array<string,BalancePostingAccount>}
 */
final readonly class CashPostingSettings
{
    public const MONEY_ARTICLES = ['CASH_BANK', 'CASH_REGISTER', 'CASH_PAYMENT_SYSTEMS'];
    /** Счета выплат площадок: на всю статью не назначаются. */
    public const MARKETPLACES = ['ACC_AR_WB', 'ACC_AR_OZON'];

    public function __construct(private Connection $db, private BalanceAccess $access, private BalanceFacade $balance, private CashFacade $cash, private BalanceStructureService $structure, private CounterpartyFacade $parties, private PLCategoryFacade $plCategories)
    {
    }

    /** @return Settings */
    public function read(string $companyId): array
    {
        $json = $this->db->fetchOne('SELECT cash_settings FROM balance_books WHERE company_id=?', [$companyId]);

        return $json ? json_decode($json, true, flags: \JSON_THROW_ON_ERROR) : ['owner' => null, 'rules' => [], 'revision' => 0];
    }

    /** @return Choices */
    public function choices(string $companyId): array
    {
        $codes = $this->db->fetchAllKeyValue('SELECT a.id,c.code FROM balance_accounts a JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id WHERE a.company_id=?', [$companyId]);
        $money = $counter = [];
        foreach ($this->balance->getPostingAccounts($companyId) as $account) {
            $code = $codes[$account->id] ?? '';
            if ($account->isAsset && in_array($code, self::MONEY_ARTICLES, true)) {
                $money[$account->id] = $account;
            } elseif (CashPostingRules::eligible($code, $account->isAsset)) {
                $counter[$account->id] = $account;
            }
        }

        return compact('money', 'counter');
    }

    /** @param BalanceSource $source
     * @return list<list<string>>
     */
    public static function keys(array $source): array
    {
        $keys = [];
        foreach ($source['parts'] as $part) {
            $keys[] = CashPostingRules::keys($source['id'], $source['inflow'], $part['categoryId'], $source['counterpartyId']);
        }

        return $keys;
    }

    /**
     * Строки операции без счёта расчётов: назначения нет или назначенный счёт недоступен.
     *
     * Перевод, чужая валюта, дата до входящего остатка и операция с ошибкой данных назначения не ждут.
     *
     * @param BalanceSource $source
     * @param array<string,string> $rules
     * @param Choices $choices
     *
     * @return array<int,string|null> номер строки => недоступное правило, null — правила нет
     */
    public static function unassigned(array $source, string $currency, array $rules, array $choices): array
    {
        $missing = [];
        if (self::needsCounter($source, $currency)) {
            foreach (self::keys($source) as $index => $keys) {
                $key = CashPostingRules::match($keys, $rules);
                if (null === $key || !isset($choices['counter'][$rules[$key]])) {
                    $missing[$index] = $key;
                }
            }
        }

        return $missing;
    }

    /**
     * Счета ДДС операции, не связанные со счётом баланса. Сторона вне валюты книги или до входящего остатка не считается.
     *
     * @param BalanceSource $source
     * @param array<string,string> $rules
     * @param Choices $choices
     *
     * @return list<string>
     */
    public static function unlinked(array $source, string $currency, array $rules, array $choices): array
    {
        $accounts = [];
        if (null === $source['issue']) {
            if ($source['currency'] === $currency && !($source['beforeOpening'] ?? false)) {
                $accounts[] = $source['accountId'];
            }
            if (null !== $source['targetId'] && ($source['targetCurrency'] ?? null) === $currency && !($source['targetBeforeOpening'] ?? false)) {
                $accounts[] = $source['targetId'];
            }
        }

        return array_values(array_filter($accounts, static fn (string $id): bool => !isset($choices['money'][$rules['money:'.$id] ?? ''])));
    }

    /** @param BalanceSource $source */
    public static function needsCounter(array $source, string $currency): bool
    {
        return null === $source['targetTransactionId'] && null === $source['issue'] && $source['currency'] === $currency && !($source['beforeOpening'] ?? false);
    }

    /**
     * Пачка сохраняется целиком или не сохраняется: отказ называет каждое неверное правило.
     *
     * @param array<string,string> $changes
     * @param string|list<string>|null $sources операции, для которых назначают счёт; у списка потерянный ключ — конфликт версий
     * @param list<string> $allowNegative счета, которым вместе с правилами разрешается отрицательный остаток
     *
     * @return int новая версия настроек
     */
    public function save(string $companyId, string $actor, int $revision, array $changes, ?bool $enable = null, string|array|null $sources = null, ?string $batch = null, array $allowNegative = []): int
    {
        return $this->db->transactional(function () use ($companyId, $actor, $revision, $changes, $enable, $sources, $batch, $allowNegative): int {
            $this->access->lockForMutation($companyId, $actor, 'manage');
            $book = $this->db->fetchAssociative('SELECT id,currency,start_date,initialized FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId]);
            $this->access->require($companyId, $actor, 'manage');
            if (!$book || !$book['start_date'] || !$book['currency'] || ($enable && !$book['initialized'])) {
                throw new BalanceLedgerException('Настройте книгу и перед включением проведите начальные остатки.');
            }
            $settings = $this->read($companyId);
            if ($revision !== $settings['revision']) {
                throw new BalanceLedgerException('Настройки изменились. Обновите страницу.', 409);
            }
            $before = $settings;
            if (null !== $batch && (null !== $settings['owner'] || null !== $enable)) {
                throw new BalanceLedgerException('Остановите автоматическое проведение перед применением шаблона.');
            }
            if ('undo' === $batch) {
                if (empty($settings['undo'])) {
                    throw new BalanceLedgerException('Нет настроек для отмены.');
                }
                $changes = array_fill_keys($settings['undo'], '');
            }
            unset($settings['undo']);
            if ('apply' === $batch) {
                if ([] === $changes || array_intersect_key($changes, $settings['rules']) || in_array('', $changes, true)) {
                    throw new BalanceLedgerException('Шаблон добавляет только новые назначения.');
                }
                $settings['undo'] = array_keys($changes);
                $settings['presetVersion'] = CashPreset::VERSION;
                $settings['presetKeys'] = array_merge($settings['presetKeys'] ?? [], array_keys($changes));
            } elseif (isset($settings['presetKeys'])) {
                $settings['presetKeys'] = array_values(array_diff($settings['presetKeys'], array_keys($changes)));
            }
            if ([] !== $changes) {
                $choices = $this->choices($companyId);
                $allowed = $errors = [];
                $sourceIds = array_values(array_filter((array) $sources, Uuid::isValid(...)));
                if ([] !== $sourceIds) {
                    foreach ($this->cash->balanceSourcesByIds($companyId, $book['start_date'], self::today(), $sourceIds) as $source) {
                        foreach (self::keys($source) as $keys) {
                            foreach ($keys as $key) {
                                $allowed[$key] = 'counter';
                            }
                        }
                    }
                }
                if (null === $sources) {
                    $categories = array_column($this->cash->postingCategories($companyId), null, 'id');
                    foreach ($changes as $key => $value) {
                        if (!preg_match('/^(?:category|party:([a-f0-9-]+)):(in|out):([a-f0-9-]+)$/D', $key, $parts) || !isset($categories[$parts[3]])) {
                            continue;
                        }
                        $direction = $categories[$parts[3]]['direction'];
                        if (null !== $direction && ('INFLOW' === $direction) !== ('in' === $parts[2])) {
                            continue;
                        }
                        if ('' !== $parts[1] && !isset($this->parties->getLabelsByIds($companyId, [$parts[1]], true, true)[$parts[1]])) {
                            continue;
                        }
                        $allowed[$key] = 'counter';
                    }
                }
                $accounts = null;
                if (null === $sources) {
                    $allowed += array_fill_keys($this->accrualKeys($companyId, array_keys($changes)), 'counter');
                }
                foreach ($changes as $key => $value) {
                    if ('' === $value) {
                        unset($settings['rules'][$key]);
                        continue;
                    }
                    if (str_starts_with($key, 'money:')) {
                        $accounts ??= array_column($this->cash->listMoneyAccounts($companyId, false, $book['currency']), null, 'id');
                        if (isset($accounts[substr($key, 6)])) {
                            $allowed[$key] = 'money';
                            if ('create' === $value && !isset($settings['rules'][$key])) {
                                $account = $accounts[substr($key, 6)];
                                $article = match ($account->type->value) {
                                    'bank' => 'CASH_BANK',
                                    'cash' => 'CASH_REGISTER',
                                    default => 'CASH_PAYMENT_SYSTEMS',
                                };
                                $articleId = $this->db->fetchOne("SELECT id FROM balance_articles WHERE company_id=? AND code=? AND type='asset' AND NOT is_archived", [$companyId, $article]);
                                if (!$articleId) {
                                    $errors[$key] = 'Сначала настройте статью денежных средств.';
                                    continue;
                                }
                                try {
                                    $value = $this->structure->saveAccount($companyId, $actor, $articleId, $account->name, 'DDS_'.$account->id, false);
                                } catch (BalanceLedgerException $e) {
                                    $errors[$key] = $e->getMessage();
                                    continue;
                                }
                                $choices = $this->choices($companyId);
                            }
                        }
                    }
                    if (!isset($allowed[$key]) && is_array($sources)) {
                        throw new BalanceLedgerException('Операции изменились. Проверьте назначение ещё раз.', 409);
                    }
                    if (!isset($allowed[$key], $choices[$allowed[$key]][$value])) {
                        $errors[$key] = 'Проверьте доступность статьи и счета в этой компании.';
                        continue;
                    }
                    if (str_starts_with($key, 'category:') && in_array($choices['counter'][$value]->code, self::MARKETPLACES, true)) {
                        $errors[$key] = 'Для выплаты площадки укажите контрагента или одну операцию.';
                        continue;
                    }
                    $settings['rules'][$key] = $value;
                }
                $money = array_filter($settings['rules'], static fn (string $key): bool => str_starts_with($key, 'money:'), \ARRAY_FILTER_USE_KEY);
                $repeated = array_filter(array_count_values($money), static fn (int $count): bool => $count > 1);
                foreach (array_intersect_key($money, $changes) as $key => $value) {
                    if (isset($repeated[$value])) {
                        $errors[$key] = 'Каждому денежному счету нужен отдельный счет баланса.';
                    }
                }
                if ([] !== $errors) {
                    throw new BalanceFieldsException($errors, reset($errors));
                }
                if ([] !== $repeated) {
                    throw new BalanceLedgerException('Каждому денежному счету нужен отдельный счет баланса.');
                }
            }
            foreach ($allowNegative as $accountId) {
                $this->structure->allowNegative($companyId, $actor, $accountId);
            }
            if (null !== $enable) {
                $settings['owner'] = $enable ? $actor : null;
            }
            ++$settings['revision'];
            if ([] !== $changes && null === $batch) {
                $this->db->executeStatement('UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP WHERE company_id=? AND failure IS NOT NULL', [$companyId]);
                $this->db->executeStatement('UPDATE balance_accrual_sources SET due=CURRENT_TIMESTAMP WHERE company_id=? AND failure IS NOT NULL', [$companyId]);
            }
            $this->db->update('balance_books', ['cash_settings' => json_encode($settings, \JSON_THROW_ON_ERROR)], ['company_id' => $companyId]);
            $this->db->insert('balance_audit_events', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'book', 'object_id' => $book['id'],
                'author_id' => $actor, 'action' => 'cash_settings', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'changes' => json_encode(['revision' => $settings['revision'], 'batch' => $batch, 'presetVersion' => $settings['presetVersion'] ?? null, 'before' => ['owner' => $before['owner'], 'rules' => array_intersect_key($before['rules'], $changes)], 'after' => ['owner' => $settings['owner'], 'rules' => array_intersect_key($settings['rules'], $changes)]], \JSON_THROW_ON_ERROR),
            ]);

            return $settings['revision'];
        });
    }

    /**
     * Ключи площадок и конечных статей ОПиУ этой компании.
     *
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private function accrualKeys(string $companyId, array $keys): array
    {
        $keys = array_values(array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'accrual:')));
        if ([] === $keys) {
            return [];
        }
        $known = [];
        foreach (PLDocumentSource::cases() as $source) {
            if ($source->isMarketplace()) {
                $known[] = 'accrual:source:'.$source->value;
            }
        }
        foreach ($this->plCategories->getTreeByCompanyId($companyId) as $category) {
            if (PLCategoryType::LEAF_INPUT === $category->type) {
                $known[] = 'accrual:category:'.$category->id;
            }
        }

        return array_values(array_intersect($keys, $known));
    }

    /** Проводка изменила остатки: отказы из-за минуса, обработанные раньше неё, повторяются. */
    public function retryNegative(string $companyId): void
    {
        foreach (['balance_cash_sources', 'balance_accrual_sources'] as $queue) {
            // Занятую строку правит другая транзакция: её отметит триггер, а ждать её под блокировкой книги нельзя.
            $this->db->executeStatement("UPDATE $queue SET due=CURRENT_TIMESTAMP WHERE company_id=? AND source_id IN (SELECT source_id FROM $queue WHERE company_id=? AND due IS NULL AND failure LIKE ? FOR UPDATE SKIP LOCKED)", [$companyId, $companyId, BalanceLedgerService::NEGATIVE_BALANCE.'%']);
        }
    }

    /** Право владельца отозвано: автоматическое проведение ДДС и начислений останавливается. */
    public function revoke(string $companyId, string $owner): void
    {
        $this->db->executeStatement(<<<'SQL'
            WITH stopped AS (
                UPDATE balance_books SET cash_settings=jsonb_set(cash_settings - 'owner','{revision}',to_jsonb((cash_settings->>'revision')::int+1)) || '{"owner":null}'::jsonb
                WHERE company_id=? AND cash_settings->>'owner'=?
                RETURNING id,company_id,cash_settings
            )
            INSERT INTO balance_audit_events(id,company_id,object_type,object_id,action,author_id,changes,created_at)
            SELECT gen_random_uuid(),company_id,'book',id,'cash_settings',NULL,
                jsonb_build_object('revision',cash_settings->'revision','previous_owner',?::text,'reason','access_revoked'),CURRENT_TIMESTAMP
            FROM stopped
            SQL, [$companyId, $owner, $owner]);
    }

    public static function today(): string
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
    }

    /**
     * @param BalanceSource $source
     * @param array<string,string> $rules
     * @param Choices $choices
     *
     * @return list<array{accountId:string,direction:string,amount:string}>
     */
    public static function preview(array $source, string $currency, array $rules, array $choices): array
    {
        if (($source['beforeOpening'] ?? false) || ($source['targetBeforeOpening'] ?? false)) {
            throw new BalanceLedgerException('Операция до даты начального остатка денежного счета.');
        }
        if (null !== $source['issue']) {
            throw new BalanceLedgerException($source['issue']);
        }
        if ($source['currency'] !== $currency) {
            throw new BalanceLedgerException('Валюта отличается от валюты баланса.');
        }
        $money = static fn (string $id): BalancePostingAccount => $choices['money'][$rules['money:'.$id] ?? ''] ?? throw new BalanceLedgerException('Нет связи с денежным счетом.');
        $account = $money($source['accountId']);
        $parts = [];
        if (null !== $source['targetId']) {
            $parts[] = ['account' => $money($source['targetId']), 'amount' => $source['amount']];
        } else {
            foreach (self::keys($source) as $i => $keys) {
                $id = CashPostingRules::resolve($keys, $rules);
                $parts[] = ['account' => $choices['counter'][$id] ?? throw new BalanceLedgerException('Счет расчетов недоступен.'), 'amount' => $source['parts'][$i]['amount']];
            }
        }

        return CashPostingLines::calculate($account, $source['inflow'] ? BalanceDirection::INCREASE : BalanceDirection::DECREASE, $source['amount'], $currency, $parts);
    }
}
