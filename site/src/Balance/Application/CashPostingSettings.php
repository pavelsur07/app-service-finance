<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Domain\Policy\CashPostingLines;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Enum\BalanceDirection;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Facade\BalanceFacade;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CounterpartyFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * @phpstan-import-type BalanceSource from CashFacade
 *
 * @phpstan-type Settings array{owner:?string,rules:array<string,string>,revision:int,presetKeys?:list<string>,presetVersion?:int,undo?:list<string>}
 * @phpstan-type Choices array{money:array<string,BalancePostingAccount>,counter:array<string,BalancePostingAccount>}
 */
final readonly class CashPostingSettings
{
    public const MONEY_ARTICLES = ['CASH_BANK', 'CASH_REGISTER', 'CASH_PAYMENT_SYSTEMS'];

    public function __construct(private Connection $db, private BalanceAccess $access, private BalanceFacade $balance, private CashFacade $cash, private BalanceStructureService $structure, private CounterpartyFacade $parties)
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

    /** @param array<string,string> $changes */
    public function save(string $companyId, string $actor, int $revision, array $changes, ?bool $enable = null, ?string $sourceId = null, ?string $batch = null): void
    {
        $this->db->transactional(function () use ($companyId, $actor, $revision, $changes, $enable, $sourceId, $batch): void {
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
                $allowed = [];
                if (null !== $sourceId && Uuid::isValid($sourceId)) {
                    foreach ($this->cash->balanceSources($companyId, $book['start_date'], self::today(), $sourceId) as $source) {
                        foreach (self::keys($source) as $keys) {
                            foreach ($keys as $key) {
                                $allowed[$key] = 'counter';
                            }
                        }
                    }
                }
                if (null === $sourceId) {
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
                                    throw new BalanceLedgerException('Сначала настройте статью денежных средств.');
                                }
                                $value = $this->structure->saveAccount($companyId, $actor, $articleId, $account->name, 'DDS_'.$account->id, false);
                                $choices = $this->choices($companyId);
                            }
                        }
                    }
                    if (!isset($allowed[$key], $choices[$allowed[$key]][$value])) {
                        throw new BalanceLedgerException('Проверьте доступность статьи и счета в этой компании.');
                    }
                    if (str_starts_with($key, 'category:') && in_array($choices['counter'][$value]->code, ['ACC_AR_WB', 'ACC_AR_OZON'], true)) {
                        throw new BalanceLedgerException('Для выплаты площадки укажите контрагента или одну операцию.');
                    }
                    $settings['rules'][$key] = $value;
                }
                $money = array_filter($settings['rules'], static fn (string $key): bool => str_starts_with($key, 'money:'), \ARRAY_FILTER_USE_KEY);
                if (count($money) !== count(array_unique($money))) {
                    throw new BalanceLedgerException('Каждому денежному счету нужен отдельный счет баланса.');
                }
            }
            if (null !== $enable) {
                $settings['owner'] = $enable ? $actor : null;
            }
            ++$settings['revision'];
            if ([] !== $changes && null === $batch) {
                $this->db->executeStatement('UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP WHERE company_id=? AND failure IS NOT NULL', [$companyId]);
            }
            $this->db->update('balance_books', ['cash_settings' => json_encode($settings, \JSON_THROW_ON_ERROR)], ['company_id' => $companyId]);
            $this->db->insert('balance_audit_events', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'book', 'object_id' => $book['id'],
                'author_id' => $actor, 'action' => 'cash_settings', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'changes' => json_encode(['revision' => $settings['revision'], 'batch' => $batch, 'presetVersion' => $settings['presetVersion'] ?? null, 'before' => ['owner' => $before['owner'], 'rules' => array_intersect_key($before['rules'], $changes)], 'after' => ['owner' => $settings['owner'], 'rules' => array_intersect_key($settings['rules'], $changes)]], \JSON_THROW_ON_ERROR),
            ]);
        });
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
