<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\Import;

use App\Cash\Domain\Policy\CardPurchasePayeePolicy;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Company\Entity\Counterparty;
use App\Tests\Builders\Company\CounterpartyBuilder;
use Ramsey\Uuid\Uuid;

/**
 * Оплата картой: получателем в выписке стоит банк, но контрагентом операции он не становится.
 */
final class CardPurchasePayeeTest extends ClientBank1CImportServiceTestCase
{
    private const BANK_INN = '7728168971';
    private const MERCHANT_INN = '7810945525';
    private const CARD_PURPOSE = 'Расчеты через ТУ 3311797433117974\RU\Innopolis\TIMEWEB CLOUD по чеку 22.11.26,28N84S по карте 220015++++++5947. MCC7372';

    public function testCardPurchaseIsImportedWithoutBankCounterparty(): void
    {
        $summary = $this->service->import([$this->cardPurchaseRow()], $this->account, false, fn () => $this->em->flush());

        self::assertSame(1, $summary['created']);
        $transaction = $this->importedTransaction();
        self::assertNull($transaction->getCounterparty()?->getName());
        self::assertSame('TIMEWEB CLOUD', $transaction->getCardPayment()['merchant'] ?? null);
        self::assertSame('7372', $transaction->getCardPayment()['mcc'] ?? null);
        self::assertSame(0, $this->countCounterparties(self::BANK_INN));
        // Номер счёта получателя целиком не хранится — только балансовый счёт.
        self::assertSame(
            ['statementParty' => ['name' => 'АО "АЛЬФА-БАНК"', 'inn' => self::BANK_INN, 'accountClass' => '30232']],
            $transaction->getRawData(),
        );
    }

    /**
     * На проде банк уже есть в справочнике и в кэше импорта: оплате картой он всё равно не назначается.
     */
    public function testCardPurchaseStaysWithoutCounterpartyWhenBankAlreadyExists(): void
    {
        $fee = $this->cardPurchaseRow(['docNumber' => 'FEE-1', 'purpose' => 'Комиссия за обслуживание карты 220015++++++5947 за ноябрь']);
        $purchase = $this->cardPurchaseRow(['docNumber' => 'CARD-1']);

        $this->service->import([$fee, $purchase], $this->account, false, fn () => $this->em->flush());

        $byNumber = [];
        foreach ($this->transactionRepository->findBy(['company' => $this->company]) as $transaction) {
            self::assertInstanceOf(CashTransaction::class, $transaction);
            $byNumber[$transaction->getDocNumber()] = $transaction->getCounterparty()?->getInn();
        }
        ksort($byNumber);
        self::assertSame(['CARD-1' => null, 'FEE-1' => self::BANK_INN], $byNumber);
        self::assertSame(1, $this->countCounterparties(self::BANK_INN));
    }

    public function testSelfTransferStoresNoStatementParty(): void
    {
        $row = $this->cardPurchaseRow([
            'receiverName' => 'ИП Тест',
            'receiverInn' => '770000000001',
            'receiverAccount' => '40702810900000000002',
            'purpose' => 'Перевод средств между счетами компании',
            'direction' => 'self-transfer',
        ]);

        $this->service->import([$row], $this->account, false, fn () => $this->em->flush());

        self::assertSame([], $this->importedTransaction()->getRawData());
    }

    public function testStatementPartyWithoutAccountHasNoAccountClass(): void
    {
        $row = $this->cardPurchaseRow(['receiverAccount' => null, 'purpose' => 'Комиссия за ведение счёта']);

        $this->service->import([$row], $this->account, false, fn () => $this->em->flush());

        self::assertSame(
            ['name' => 'АО "АЛЬФА-БАНК"', 'inn' => self::BANK_INN, 'accountClass' => null],
            $this->importedTransaction()->getRawData()['statementParty'] ?? null,
        );
    }

    public function testCardRefundIsImportedWithoutBankCounterparty(): void
    {
        $row = $this->cardPurchaseRow([
            'payerName' => 'АО "ТБанк"',
            'payerInn' => '7710140679',
            'payerAccount' => '30232810100000000004',
            'receiverName' => 'ИП Тест',
            'receiverInn' => '770000000001',
            'receiverAccount' => '40702810900000000001',
            'dateDebit' => null,
            'dateCredit' => '2026-11-25',
            'purpose' => 'Возврат операции оплаты по карте номер 2200...5448 DNS 8142 Krasnodar RUS. Договор 5012345678',
            'direction' => 'inflow',
        ]);

        $this->service->import([$row], $this->account, false, fn () => $this->em->flush());

        self::assertNull($this->importedTransaction()->getCounterparty()?->getName());
        self::assertSame(0, $this->countCounterparties('7710140679'));
        self::assertSame('REFUND', $this->importedTransaction()->getCardPayment()['kind'] ?? null);
    }

    public function testBankFeeKeepsBankCounterparty(): void
    {
        $row = $this->cardPurchaseRow(['purpose' => 'Комиссия за обслуживание карты 220015++++++5947 за ноябрь']);

        $this->service->import([$row], $this->account, false, fn () => $this->em->flush());

        self::assertSame(self::BANK_INN, $this->importedTransaction()->getCounterparty()?->getInn());
        self::assertNull($this->importedTransaction()->getCardPayment());
    }

    public function testOverwriteKeepsManuallyAssignedMerchant(): void
    {
        $row = $this->cardPurchaseRow();
        $this->service->import([$row], $this->account, false, fn () => $this->em->flush());
        $merchant = $this->merchant();
        $transaction = $this->importedTransaction();
        $transaction->setCounterparty($merchant);
        $this->em->persist($merchant);
        $this->em->flush();

        $this->overwriteViaAction([$row]);
        $this->em->refresh($transaction);

        self::assertSame($merchant->getId(), $transaction->getCounterparty()?->getId());
        self::assertSame('TIMEWEB CLOUD', $transaction->getCardPayment()['merchant'] ?? null);
        self::assertSame(0, $this->countCounterparties(self::BANK_INN));
    }

    public function testSameCardEvidenceCausesNoDoctrineUpdateAfterReload(): void
    {
        $this->service->import([$this->cardPurchaseRow()], $this->account, false, fn () => $this->em->flush());
        $transaction = $this->importedTransaction();
        $this->em->refresh($transaction);
        $evidence = (new CardPurchasePayeePolicy())->extract(self::CARD_PURPOSE, $transaction->getDirection());
        self::assertNotNull($evidence);

        $transaction->setCardPayment($evidence);
        $unitOfWork = $this->em->getUnitOfWork();
        $unitOfWork->computeChangeSet($this->em->getClassMetadata(CashTransaction::class), $transaction);
        self::assertArrayNotHasKey('cardPayment', $unitOfWork->getEntityChangeSet($transaction));
    }

    public function testPreviewMarksCardPurchaseInsteadOfCreatingBank(): void
    {
        $document = [
            '_doc_type' => 'Платежное поручение',
            'Номер' => '368426',
            'Дата' => '25.11.2026',
            'Сумма' => '15150.00',
            'ПлательщикСчет' => '40702810900000000001',
            'Получатель' => 'АО "АЛЬФА-БАНК"',
            'ПолучательИНН' => self::BANK_INN,
            'ПолучательСчет' => '30232810000000000123',
            'ДатаСписано' => '25.11.2026',
            'НазначениеПлатежа' => self::CARD_PURPOSE,
        ];

        $preview = $this->service->buildPreview(
            [$document, ['Номер' => '368427', 'НазначениеПлатежа' => 'Комиссия за обслуживание карты'] + $document],
            '40702810900000000001',
        );

        self::assertSame('CARD_PAYMENT', $preview[0]['counterpartyStatus']);
        self::assertSame('WILL_CREATE', $preview[1]['counterpartyStatus']);
    }

    public function testAutoRuleFillsMerchantOnImportedCardPurchase(): void
    {
        $merchant = $this->merchant();
        $category = (new CashflowCategory(Uuid::uuid4()->toString(), $this->company))->setName('Услуги хостинга');
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $this->company,
            'TIMEWEB',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::OUTFLOW,
            $category,
            $merchant,
        );
        $rule->addCondition(new CashTransactionAutoRuleCondition(
            null,
            $rule,
            CashTransactionAutoRuleConditionField::DESCRIPTION,
            CashTransactionAutoRuleConditionOperator::CONTAINS,
            'TIMEWEB',
        ));
        foreach ([$merchant, $category, $rule] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->service->import([$this->cardPurchaseRow()], $this->account, false, fn () => $this->em->flush());
        $transaction = $this->importedTransaction();
        /** @var ApplyAutoRulesForTransactionHandler $handler */
        $handler = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        $handler(new ApplyAutoRulesForTransaction(
            (string) $transaction->getId(),
            (string) $this->company->getId(),
            new \DateTimeImmutable(),
        ));
        // Обработчик очищает EntityManager — операцию читаем заново.
        $transaction = $this->importedTransaction();

        self::assertSame($merchant->getId(), $transaction->getCounterparty()?->getId());
        self::assertSame($category->getId(), $transaction->getCashflowCategory()?->getId());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function cardPurchaseRow(array $overrides = []): array
    {
        return array_merge([
            'docType' => 'Платежное поручение',
            'docNumber' => '368426',
            'docDate' => '2026-11-25',
            'amount' => 15150,
            'payerName' => 'ИП Тест',
            'payerInn' => '770000000001',
            'payerAccount' => '40702810900000000001',
            'receiverName' => 'АО "АЛЬФА-БАНК"',
            'receiverInn' => self::BANK_INN,
            'receiverAccount' => '30232810000000000123',
            'dateDebit' => '2026-11-25',
            'dateCredit' => null,
            'purpose' => self::CARD_PURPOSE,
            'direction' => 'outflow',
        ], $overrides);
    }

    private function importedTransaction(): CashTransaction
    {
        $transaction = $this->transactionRepository->findOneBy(['company' => $this->company]);
        self::assertInstanceOf(CashTransaction::class, $transaction);

        return $transaction;
    }

    private function merchant(): Counterparty
    {
        return CounterpartyBuilder::aCounterparty()
            ->withId(Uuid::uuid4()->toString())
            ->withCompany($this->company)
            ->withName('ООО "ТАЙМВЭБ.КЛАУД"')
            ->withInn(self::MERCHANT_INN)
            ->build();
    }

    private function countCounterparties(string $inn): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM counterparty WHERE company_id = ? AND inn = ?',
            [$this->company->getId(), $inn],
        );
    }
}
