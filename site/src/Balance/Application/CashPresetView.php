<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Response\BalanceCashIssue;
use App\Balance\Api\Response\BalanceCashPresetEffect;
use App\Balance\Api\Response\BalanceCashPresetNegative;
use App\Balance\Api\Response\BalanceCashPresetOpening;
use App\Balance\Api\Response\BalanceCashPresetPreview;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;

/** Предпросмотр шаблона для экрана: расчёт — `CashPresetAction`, здесь только показ. */
final readonly class CashPresetView
{
    public function __construct(private LedgerQuery $query, private CashPostingSettings $settings, private CashPresetAction $presets)
    {
    }

    /** @param array<string,string> $changes */
    public function preview(string $companyId, int $revision, array $changes): BalanceCashPresetPreview
    {
        return $this->query->snapshot(function () use ($companyId, $revision, $changes): BalanceCashPresetPreview {
            if ($revision !== $this->settings->read($companyId)['revision']) {
                throw new BalanceLedgerException('Настройки изменились. Обновите предложения.', 409);
            }
            $preview = $this->presets->preview($companyId, $changes);
            $currency = (string) ($this->query->book($companyId)['currency'] ?? '');
            $minor = static fn (string $amount): string => LedgerAmount::signedMinor($amount, $currency);

            $denied = [];
            foreach ($preview['denied'] as $id => $name) {
                $denied[] = new BalanceCashPresetNegative($id, $name);
            }

            return new BalanceCashPresetPreview(
                $preview['digest'],
                $preview['ready'],
                $preview['transfers'],
                $preview['missing'],
                $preview['posted'],
                $preview['outside'],
                $minor($preview['inflow']),
                $minor($preview['outflow']),
                array_values(array_map(static fn (array $row): BalanceCashPresetOpening => new BalanceCashPresetOpening($row['name'], $minor($row['cash']), null === $row['book'] ? null : $minor($row['book'])), $preview['openings'])),
                array_values(array_map(static fn (array $row): BalanceCashPresetEffect => new BalanceCashPresetEffect($row['label'], $minor($row['before']), $minor($row['delta']), $minor($row['after']), $row['negative']), $preview['effects'])),
                BalanceCashIssue::listOf($preview['issues']),
                $denied,
            );
        });
    }
}
