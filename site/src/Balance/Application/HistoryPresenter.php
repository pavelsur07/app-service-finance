<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Domain\Policy\LedgerAmount;
use Psr\Log\LoggerInterface;
use Symfony\Component\Intl\Currencies;

final readonly class HistoryPresenter
{
    private const ACTIONS = [
        'create' => 'Создание', 'update' => 'Изменение', 'archive' => 'Архивирование', 'restore' => 'Возврат из архива', 'delete' => 'Удаление',
        'sort' => 'Изменение порядка', 'configure' => 'Настройка учёта', 'create_draft' => 'Создание черновика', 'update_draft' => 'Изменение черновика', 'delete_draft' => 'Удаление черновика',
        'post' => 'Проведение', 'target_prepared' => 'Расчёт корректировки', 'closed' => 'Закрытие периода', 'reopened' => 'Открытие периода',
        'grant_changed' => 'Изменение прав', 'states_rebuilt' => 'Восстановление остатков', 'document_referenced' => 'Первое использование в документе',
        'seed' => 'Создание базовой структуры', 'system_seed' => 'Создание базовой структуры', 'chart_sync' => 'Добавление стандартных счетов',
        'cash_settings' => 'Изменены настройки проводок ДДС', 'cash_history' => 'Подключение истории ДДС', 'accrual_history' => 'Передача прошлых документов ОПиУ',
    ];
    private const FIELDS = [
        'name' => 'Название', 'code' => 'Код', 'type' => 'Сторона', 'kind' => 'Вид', 'parentId' => 'Родитель', 'parent_id' => 'Родитель', 'article_id' => 'Статья',
        'visible' => 'Показывать в балансе', 'is_visible' => 'Показывать в балансе', 'allow_negative' => 'Отрицательный остаток', 'sortOrder' => 'Порядок',
        'prepare' => 'Подготовка', 'post' => 'Проведение', 'manage_periods' => 'Закрытие месяцев', 'reopen_periods' => 'Открытие месяцев',
        'date' => 'Дата', 'operation_date' => 'Дата', 'reason' => 'Основание', 'currency' => 'Валюта', 'startDate' => 'Дата начала', 'target' => 'Правильный остаток', 'delta' => 'Разница',
        'accountId' => 'Счёт', 'documentId' => 'Документ', 'through' => 'По дату', 'accounts' => 'Счетов', 'drafts' => 'Черновиков', 'manual' => 'Документов ОПиУ вручную', 'month' => 'Месяц',
        'completed' => 'Месяц завершён', 'equal' => 'Баланс сходится', 'states' => 'Остатки совпадают', 'cash' => 'Проводки ДДС', 'accruals' => 'Начисления ОПиУ',
    ];

    public function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $previous
     * @param array<string,array<string,string>> $names
     *
     * @return array{action:string,changes:list<array{label:string,before:?string,after:string}>}
     */
    public function event(string $action, array $data, array $previous, array $names, string $currency): array
    {
        if (!isset(self::ACTIONS[$action])) {
            $this->logger->warning('Неизвестное действие в истории Баланса', ['action' => $action]);

            return ['action' => 'Изменение', 'changes' => []];
        }
        $before = $data['before'] ?? (in_array($action, ['update_draft', 'grant_changed', 'configure'], true) ? $previous : []);
        $after = match ($action) {
            'create','update','system_seed' => $data['after'] ?? [],
            'closed','reopened' => $data + ($data['checks'] ?? []),
            'delete_draft' => array_intersect_key($data, ['operation_date' => true, 'reason' => true]),
            'cash_settings','sort' => [],
            default => $data,
        };
        $changes = [];
        if ('sort' === $action) {
            $changes[] = ['label' => 'Порядок', 'before' => null, 'after' => 'up' === $data['direction'] ? 'Выше' : 'Ниже'];
        }
        foreach (self::FIELDS as $key => $label) {
            if (!array_key_exists($key, $after)) {
                continue;
            }
            $old = $this->value($key, $before[$key] ?? null, $names, $currency);
            $new = $this->value($key, $after[$key], $names, $currency);
            if ($old !== $new) {
                $changes[] = ['label' => 'closed' === $action && 'reason' === $key ? 'Комментарий' : $label, 'before' => $old, 'after' => $new ?? '—'];
            }
        }
        if (in_array($action, ['create_draft', 'update_draft'], true)) {
            $old = $this->lines($before['lines'] ?? [], $currency);
            $new = $this->lines($after['lines'] ?? [], $currency);
            foreach ($new + $old as $id => $line) {
                if (($old[$id] ?? null) !== ($new[$id] ?? null)) {
                    $changes[] = ['label' => $names['account'][$id] ?? 'Удалённый счёт', 'before' => $old[$id] ?? null, 'after' => $new[$id] ?? '—'];
                }
            }
        }

        return ['action' => self::ACTIONS[$action], 'changes' => $changes];
    }

    /** @param list<array{accountId:string,direction:string,amount:string}> $lines
     * @return array<string,string>
     */
    private function lines(array $lines, string $currency): array
    {
        $result = [];
        foreach ($lines as $line) {
            $id = $line['accountId'];
            $result[$id] = (isset($result[$id]) ? $result[$id].', ' : '').('increase' === $line['direction'] ? '+' : '−').$this->money($line['amount'], $currency);
        }

        return $result;
    }

    private function money(string $minor, string $currency): string
    {
        return str_replace('.', ',', LedgerAmount::decimal($minor, $currency)).' '.Currencies::getSymbol($currency, 'ru');
    }

    /** @param array<string,array<string,string>> $names */
    private function value(string $key, mixed $value, array $names, string $currency): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return match ($key) {
            'article_id','parentId','parent_id' => $names['article'][$value] ?? 'Удалённая статья',
            'accountId' => $names['account'][$value] ?? 'Удалённый счёт',
            'documentId' => $names['operation'][$value] ?? 'Удалённый документ',
            'type' => 'asset' === $value ? 'Актив' : 'Пассив',
            'kind' => 'group' === $value ? 'Группа' : 'Статья',
            'visible','is_visible','allow_negative','prepare','post','manage_periods','reopen_periods','completed','equal','states','cash','accruals' => $value ? 'Да' : 'Нет',
            'date','startDate','operation_date','through','month' => implode('.', array_reverse(explode('-', $value))),
            'target','delta' => $this->money((string) $value, $currency),
            default => (string) $value,
        };
    }
}
