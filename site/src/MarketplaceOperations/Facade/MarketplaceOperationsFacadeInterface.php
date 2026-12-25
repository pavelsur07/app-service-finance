<?php

declare(strict_types=1);

namespace App\MarketplaceOperations\Facade;

use App\MarketplaceOperations\Application\DTO\CanonDaySum;
use App\MarketplaceOperations\Application\DTO\CanonPlSum;
use App\MarketplaceOperations\Application\DTO\CheapSale;
use App\MarketplaceOperations\Application\DTO\DayOperations;
use App\MarketplaceOperations\Application\DTO\DayWindow;
use App\MarketplaceOperations\Application\DTO\OperationRecord;

interface MarketplaceOperationsFacadeInterface
{
    /** `allocation_key` операции, разнесённой на SKU по выручке дня, пока нет отчёта источника. */
    public const ESTIMATE_ALLOCATION_KEY = 'revenue_share';

    /**
     * Заменяет операции дня кабинета целиком и отмечает день грязным для витрины.
     * Транзакцией владеет вызывающий (Action / Handler переводчика); без активной
     * транзакции — `\LogicException`. Повтор с тем же входом даёт тот же набор строк.
     *
     * @return int число записанных операций
     */
    public function replaceDay(DayOperations $day): int;

    /**
     * Дни, заменённые после последнего пересчёта витрины, старые первыми; `$markedBefore` — только
     * отмеченные раньше этого момента (гейт отставания).
     *
     * @companyScopeExempt витрина обходит все компании (cron)
     *
     * @return list<DayWindow>
     */
    public function dirtyDays(int $limit, ?\DateTimeImmutable $markedBefore = null): array;

    /**
     * Дни с операциями в окне дат (ночной пересчёт витрины).
     *
     * @companyScopeExempt витрина обходит все компании (cron)
     *
     * @return list<DayWindow>
     */
    public function days(\DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /**
     * Σ канона по (компания, кабинет, день) канала без справочных видов — сверка с переводчиком (гейт)
     * и экран качества данных (с `$companyId`). Только чтение.
     *
     * @companyScopeExempt без `$companyId` — системный гейт по всем компаниям
     *
     * @return list<CanonDaySum>
     */
    public function daySums(string $channel, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $companyId = null): array;

    /**
     * Σ операций канона, разнесённых на SKU оценкой (`ESTIMATE_ALLOCATION_KEY`), по кабинетам. Только чтение.
     *
     * @return array<string, int> connection_ref => копейки
     */
    public function estimatedSums(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /**
     * Σ канона компании по (канал, кабинет, день, вид, код источника) за период, все виды включая
     * справочные; `$channel` — только один канал. Начисления (≥ 0) и списания (< 0) одного ключа —
     * отдельными строками: по знаку СПП различаются продажа и возврат. Только чтение.
     *
     * @return list<CanonPlSum>
     */
    public function plSums(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): array;

    /**
     * Продажи и возвраты листингов компании в указанные дни и то, что вычитается из цены до оплаты покупателем (СПП,
     * соинвестирование). Только чтение.
     *
     * @param array<string, list<string>> $datesByListing listingId => даты (Y-m-d)
     *
     * @return array<string, array<string, list<OperationRecord>>> listingId => дата => операции
     */
    public function saleOperations(string $companyId, array $datesByListing): array;

    /**
     * Продажи листингов компании за период дешевле `$belowPercent` % обычной цены товара. Обычная — медиана цены продавца
     * по продажам периода и `$historyDays` дней до него; продаж меньше `$minSales` — судить не о чем. Только чтение.
     *
     * @return list<CheapSale> свежие первыми
     */
    public function cheapSales(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $historyDays, int $belowPercent, int $minSales): array;

    /**
     * Компании, у которых есть операции канона.
     *
     * @companyScopeExempt обход всех компаний контура (cron)
     *
     * @return list<string>
     */
    public function companyIds(): array;

    /**
     * Забрать день для пересчёта витрины: блокировка дня (та же, что у `replaceDay`), операции и
     * снятие отметки «грязный». Транзакцией владеет вызывающий: замена дня переводчиком ждёт его
     * commit и снова отметит день; откат вызывающего вернёт отметку. Без транзакции — `\LogicException`.
     *
     * @return list<OperationRecord>
     */
    public function takeDay(DayWindow $day): array;
}
