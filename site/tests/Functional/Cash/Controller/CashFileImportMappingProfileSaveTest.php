<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Import\CashFileImportProfile;
use App\Cash\Repository\Import\CashFileImportProfileRepository;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class CashFileImportMappingProfileSaveTest extends WebTestCaseBase
{
    use CashImportApi;

    /**
     * Регрессия для бага из прод-профилей ИП Лазаревой «Базовый»/«Базовый - 1»:
     * пользователь корректно выбрал раздельные колонки Приход/Расход, но поле
     * «Сумма» на странице маппинга уже содержало значение (например, унаследованное
     * от ранее применённого профиля). Раньше сервер тихо отдавал приоритет amount,
     * обнуляя корректно выбранные inflow/outflow без единого предупреждения —
     * теперь раздельные колонки побеждают, а лишний amount отбрасывается.
     */
    public function testInflowOutflowWinOverLeftoverAmountValue(): void
    {
        $client = static::createClient();
        $em = $this->em();

        $owner = UserBuilder::aUser()->withEmail('cash-import-mapping-bug@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $em->persist($owner);
        $em->persist($company);
        $em->flush();

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $this->ok($client, 'POST', '/api/cash/import/profiles', ['name' => 'Базовый', 'mapping' => [
            'date' => 'Дата операции',
            // Пользователь это поле не трогал — в нём осталось значение от применённого профиля.
            'amount' => 'Дата операции',
            // Пользователь ЯВНО и корректно выбрал раздельные колонки:
            'inflow' => 'Приход',
            'outflow' => 'Расход',
            'counterparty' => 'Контрагент',
            'description' => 'Назначение платежа',
            'doc_number' => 'Номер документа',
        ]]);

        /** @var CashFileImportProfileRepository $repository */
        $repository = static::getContainer()->get(CashFileImportProfileRepository::class);
        $profiles = $repository->findByCompanyAndType($company, CashFileImportProfile::TYPE_CASH_TRANSACTION);

        self::assertCount(1, $profiles);
        $mapping = $profiles[0]->getMapping();

        self::assertNull($mapping['amount'] ?? null, 'Лишний amount должен быть отброшен.');
        self::assertSame('Приход', $mapping['inflow'] ?? null, 'Корректно выбранный inflow не должен обнуляться.');
        self::assertSame('Расход', $mapping['outflow'] ?? null, 'Корректно выбранный outflow не должен обнуляться.');
    }
}
