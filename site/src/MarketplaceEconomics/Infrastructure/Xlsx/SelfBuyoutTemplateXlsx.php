<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Xlsx;

use App\MarketplaceEconomics\Application\Action\SaveSelfBuyoutsAction;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutListing;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Шаблон файла отметок самовыкупа для загрузки во вкладку «Самовыкупы». Первый лист — то, что читает
 * {@see SelfBuyoutXlsxReader}: только заголовки, без строк-примеров (пример загрузился бы как отметка). Второй — активные
 * товары компании, откуда копируется артикул; третий — как заполнять.
 */
final readonly class SelfBuyoutTemplateXlsx
{
    public const HEADERS = ['Дата', 'Артикул', 'Штук', 'Цена продажи, ₽', 'Маркетплейс', 'Вознаграждение, ₽', 'Цель'];

    /** @param list<SelfBuyoutListing> $listings */
    public function response(array $listings): BinaryFileResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'me-sb-tpl-');
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $writer->getCurrentSheet()->setName('Самовыкупы');
            $writer->addRow(Row::fromValues(self::HEADERS));

            $writer->addNewSheetAndMakeItCurrent()->setName('Товары');
            $writer->addRow(Row::fromValues(['Маркетплейс', 'SKU маркетплейса', 'Артикул продавца', 'Название', 'Размер']));
            foreach ($listings as $listing) {
                // тексты маркетплейса — только строкой: «=…» в названии не должно стать формулой
                $writer->addRow(new Row(array_map(static fn (string $value): StringCell => new StringCell($value, null),
                    [SkuEconomicsFilter::CHANNELS[$listing->channel] ?? $listing->channel, $listing->sku, (string) $listing->supplierSku, (string) $listing->title, (string) $listing->size])));
            }

            $writer->addNewSheetAndMakeItCurrent()->setName('Как заполнить');
            foreach ([
                ['Колонка', 'Что указать'],
                ['Дата', 'Дата самовыкупа: ДД.ММ.ГГГГ или ячейка с датой; не в будущем.'],
                ['Артикул', 'SKU маркетплейса или артикул продавца — с листа «Товары».'],
                ['Штук', 'Сколько штук выкуплено в этот день, целое число от 1.'],
                ['Цена продажи, ₽', 'Необязательно: цена продавца за штуку, до скидки маркетплейса, — если в этот день были продажи по другой цене. Без неё берётся средняя цена дня.'],
                ['Маркетплейс', 'Необязательно: Ozon или WB — если один артикул есть на обоих.'],
                ['Вознаграждение, ₽', 'Необязательно: оплата сервису самовыкупов за все штуки строки, например 1500 или 1500,50.'],
                ['Цель', 'Необязательно: «Продвижение» или «Возврат товара» — выкуп, чтобы забрать свой товар с маркетплейса; его расходы не входят в продвижение и ДРР. Пусто: у новой отметки — продвижение, у существующей цель не меняется.'],
                ['', 'Себестоимость самовыкупа считается вернувшейся: отдельно указывать это не нужно.'],
                ['', sprintf('Одна строка — один товар за день, одна цена продажи и одна цель; повторная загрузка заменяет отметку. Не больше %d строк в файле.', SaveSelfBuyoutsAction::MAX_BATCH)],
            ] as $line) {
                $writer->addRow(Row::fromValues($line));
            }
        } finally {
            $writer->close();
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'self-buyouts-template.xlsx');
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->deleteFileAfterSend();

        return $response;
    }
}
