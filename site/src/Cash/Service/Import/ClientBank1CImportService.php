<?php

declare(strict_types=1);

namespace App\Cash\Service\Import;

use App\Cash\Application\Service\CashTransactionResponsibilityCenterResolver;
use App\Cash\Domain\Policy\CardPurchasePayeePolicy;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Import\ImportLog;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\CashImportAccountBusyException;
use App\Cash\Infrastructure\Lock\CashImportAccountLock;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Service\Accounts\AccountBalanceService;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\ProjectDirection;
use App\Company\Enum\CounterpartyType;
use App\Company\Facade\CounterpartyFacade;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class ClientBank1CImportService
{
    /** @var array<string, Counterparty> in-memory кэш контрагентов на время одного импорта (ключ: companyId:inn) */
    private array $cpCache = [];

    public function __construct(
        private readonly \App\Cash\Application\Service\CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly ActiveCompanyService $activeCompanyService,
        private readonly CounterpartyNameNormalizer $counterpartyNameNormalizer,
        private readonly CounterpartyFacade $counterpartyFacade,
        private readonly CashTransactionRepository $cashTransactionRepository,
        private readonly ImportLogger $importLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountBalanceService $accountBalanceService,
        private readonly CashTransactionResponsibilityCenterResolver $responsibilityCenterResolver,
        private readonly CashImportAccountLock $accountLock,
        private readonly CardPurchasePayeePolicy $cardPurchasePayeePolicy,
        #[Autowire(service: 'monolog.logger.import.bank1c')]
        private ?LoggerInterface $logger = null,
    ) {
        $this->logger ??= new NullLogger();
    }

    /**
     * Нормализация кодировки входного файла (UTF-8/UTF-16/CP1251) и чистка «странных» символов.
     */
    public function normalizeEncoding(string $rawContent): string
    {
        // Если уже валидный UTF-8 — снимем BOM и почистим
        if (mb_check_encoding($rawContent, 'UTF-8')) {
            return $this->normalizeWeirdSpaces($this->stripUtf8Bom($rawContent));
        }

        // Явные BOM'ы UTF-16
        if (str_starts_with($rawContent, "\xFF\xFE") || str_starts_with($rawContent, "\xFE\xFF")) {
            $enc = str_starts_with($rawContent, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            $converted = @iconv($enc, 'UTF-8//TRANSLIT//IGNORE', $rawContent);
            $content = false !== $converted ? $converted : @mb_convert_encoding($rawContent, 'UTF-8', $enc);

            return $this->normalizeWeirdSpaces($content);
        }

        // Детект частых кодировок
        $enc = mb_detect_encoding($rawContent, ['UTF-8', 'UTF-16LE', 'UTF-16BE', 'Windows-1251', 'CP1251'], true);

        if ('UTF-16LE' === $enc || 'UTF-16BE' === $enc) {
            $converted = @iconv($enc, 'UTF-8//TRANSLIT//IGNORE', $rawContent);
            $content = false !== $converted ? $converted : @mb_convert_encoding($rawContent, 'UTF-8', $enc);

            return $this->normalizeWeirdSpaces($content);
        }

        // По умолчанию считаем CP1251
        $from = $enc ?: 'CP1251';
        $converted = @iconv($from, 'UTF-8//TRANSLIT//IGNORE', $rawContent);
        $content = false !== $converted ? $converted : @mb_convert_encoding($rawContent, 'UTF-8', $from);

        return $this->normalizeWeirdSpaces(false !== $content ? $content : $rawContent);
    }

    private function stripUtf8Bom(string $s): string
    {
        return str_starts_with($s, "\xEF\xBB\xBF") ? substr($s, 3) : $s;
    }

    /**
     * Чистим NBSP/узкие пробелы/нулевой ширины/мягкие переносы/маркер направления/REPLACEMENT CHAR.
     * Единообразим пробелы вокруг "•" и переносы строк.
     */
    public function normalizeWeirdSpaces(string $s): string
    {
        // Заменяем на обычный пробел
        $s = str_replace([
            "\xC2\xA0",         // NBSP
            "\xE2\x80\xAF",     // NARROW NBSP
            "\xE2\x80\x89",     // THIN SPACE
            "\xE2\x80\x88",     // PUNCTUATION SPACE
            "\xE2\x80\x87",     // FIGURE SPACE
            "\xE2\x80\x8A",     // HAIR SPACE
        ], ' ', $s);

        // Удаляем невидимые и служебные
        $s = str_replace([
            "\xE2\x80\x8B",     // ZWSP
            "\xE2\x80\x8C",     // ZWNJ
            "\xE2\x80\x8D",     // ZWJ
            "\xE2\x80\x8E",     // LRM
            "\xE2\x80\x8F",     // RLM
            "\xC2\xAD",         // SOFT HYPHEN
            "\xEF\xBF\xBD",     // REPLACEMENT CHARACTER (�)
        ], '', $s);

        // Неразрывный дефис → обычный
        $s = str_replace("\xE2\x80\x91", '-', $s);

        // Пробелы вокруг "•" убираем
        $s = preg_replace('/\s*•\s*/u', '•', $s) ?? $s;

        // Единообразные переводы строк
        $s = str_replace(["\r\n", "\r"], "\n", $s);

        // Умеренно схлопываем длинные последовательности пробелов/табов
        $s = preg_replace('/[ \t]{3,}/u', '  ', $s) ?? $s;

        return $s;
    }

    // --- parseHeaderAndDocuments (без изменений) ---
    public function parseHeaderAndDocuments(string $content): array
    {
        $header = [];
        $documents = [];
        $currentDocument = null;

        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }
            if ('КонецДокумента' === $line) {
                if (null !== $currentDocument) {
                    $documents[] = $currentDocument;
                    $currentDocument = null;
                }
                continue;
            }
            $parts = explode('=', $line, 2);
            if (2 !== count($parts)) {
                continue;
            }
            [$key, $value] = $parts;
            $key = trim($key);
            $value = trim($value);
            if ('' === $key) {
                continue;
            }
            if ('СекцияДокумент' === $key) {
                if (null !== $currentDocument) {
                    $documents[] = $currentDocument;
                }
                $currentDocument = ['_doc_type' => $value];
                continue;
            }
            if (null === $currentDocument) {
                $header[$key] = $value;
                continue;
            }
            $currentDocument[$key] = $value;
        }
        if (null !== $currentDocument) {
            $documents[] = $currentDocument;
        }

        return ['header' => $header, 'documents' => $documents];
    }

    // --- buildPreview (без изменений) ---
    public function buildPreview(array $documents, string $statementAccount): array
    {
        $company = $this->activeCompanyService->getActiveCompany();
        $normalizedStatementAccount = $this->normalizeAccount($statementAccount);

        $uniqueInns = [];
        foreach ($documents as $document) {
            if (!is_array($document)) {
                continue;
            }
            $payerInn = $this->normalizeInn($this->getStringValue($document['ПлательщикИНН'] ?? null));
            if (null !== $payerInn) {
                $uniqueInns[$payerInn] = true;
            }
            $receiverInn = $this->normalizeInn($this->getStringValue($document['ПолучательИНН'] ?? null));
            if (null !== $receiverInn) {
                $uniqueInns[$receiverInn] = true;
            }
        }

        $existingInns = [];
        if ([] !== $uniqueInns) {
            foreach ($this->counterpartyFacade->findExistingInns((string) $company->getId(), array_map('strval', array_keys($uniqueInns))) as $existingInn) {
                $inn = $this->normalizeInn($existingInn);
                if (null !== $inn) {
                    $existingInns[$inn] = true;
                }
            }
        }

        $previewRows = [];
        foreach ($documents as $document) {
            if (!is_array($document)) {
                continue;
            }

            $docType = $this->getStringValue($document['_doc_type'] ?? null);
            $docNumber = $this->getStringValue($document['Номер'] ?? null);
            $docDate = $this->getStringValue($document['Дата'] ?? null);
            $amount = $this->parseAmount($document['Сумма'] ?? null);

            $payerName = $this->getStringValue($document['Плательщик'] ?? $document['Плательщик1'] ?? null);
            $payerInn = $this->getStringValue($document['ПлательщикИНН'] ?? null);
            $payerAccount = $this->getStringValue($document['ПлательщикСчет'] ?? $document['ПлательщикРасчСчет'] ?? null);

            $receiverName = $this->getStringValue($document['Получатель'] ?? $document['Получатель1'] ?? null);
            $receiverInn = $this->getStringValue($document['ПолучательИНН'] ?? null);
            $receiverAccount = $this->getStringValue($document['ПолучательСчет'] ?? $document['ПолучательРасчСчет'] ?? null);

            $dateDebit = $this->getStringValue($document['ДатаСписано'] ?? null);
            $dateCredit = $this->getStringValue($document['ДатаПоступило'] ?? null);
            $purpose = $this->getStringValue($document['НазначениеПлатежа'] ?? null);

            $payerAccountNormalized = $this->normalizeAccount($payerAccount);
            $receiverAccountNormalized = $this->normalizeAccount($receiverAccount);

            $direction = $this->determineDirection(
                $normalizedStatementAccount,
                $payerAccountNormalized,
                $receiverAccountNormalized,
                $dateDebit,
                $dateCredit,
            );

            $counterpartyInn = match ($direction) {
                'outflow' => $this->normalizeInn($receiverInn),
                'inflow' => $this->normalizeInn($payerInn),
                'self-transfer' => null,
                default => $this->normalizeInn($receiverInn) ?? $this->normalizeInn($payerInn),
            };

            $counterpartyName = match ($direction) {
                'outflow' => $receiverName,
                'inflow' => $payerName,
                'self-transfer' => null,
                default => $receiverName ?? $payerName,
            };

            $counterpartyStatus = 'WILL_CREATE';
            if ($this->cardPurchasePayeePolicy->isBankStandIn($purpose, $counterpartyName)) {
                $counterpartyStatus = 'CARD_PAYMENT';
            } elseif (null !== $counterpartyInn && isset($existingInns[$counterpartyInn])) {
                $counterpartyStatus = 'FOUND';
            }

            $previewRows[] = [
                'docType' => $docType,
                'docNumber' => $docNumber,
                'docDate' => $docDate,
                'amount' => $amount,
                'payerName' => $payerName,
                'payerInn' => $payerInn,
                'payerAccount' => $payerAccount,
                'receiverName' => $receiverName,
                'receiverInn' => $receiverInn,
                'receiverAccount' => $receiverAccount,
                'dateDebit' => $dateDebit,
                'dateCredit' => $dateCredit,
                'purpose' => $purpose,
                'direction' => $direction,
                'counterpartyStatus' => $counterpartyStatus,
            ];
        }

        return $previewRows;
    }

    // --- import (с добавлением очистки кэша в начале) ---
    /**
     * Строки flush-ятся callback-ом точки входа. Production Action владеет общей
     * транзакцией пакета и блокировкой счёта до commit/rollback; сервис не коммитит.
     *
     * @param \Closure(): void $commit
     *
     * @throws CashImportAccountBusyException в счёт уже идёт другой импорт выписки
     */
    public function import(array $preview, MoneyAccount $account, bool $overwrite, \Closure $commit, array $context = []): array
    {
        $company = $this->activeCompanyService->getActiveCompany();
        if ($account->getCompany()->getId() !== $company->getId()) {
            throw new \DomainException('Счёт импорта принадлежит другой компании.');
        }
        FiatCurrency::fromCode($account->getCurrency());

        if ((bool) ($context['preview'] ?? false)) {
            return $this->importRows($preview, $company, $account, $overwrite, $commit, $context);
        }

        // Импорт в счёт сериализован с файловым и банковским: поиск дубля по externalId и вставка
        // не атомарны, а уникальный индекс импорта 1С не защищает (import_source пуст).
        $companyId = (string) $company->getId();
        $accountId = (string) $account->getId();
        $callerOwnsLock = (bool) ($context['account_lock_owned_by_caller'] ?? false);
        if (!$callerOwnsLock && $this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Transactional import caller must retain the account lock through commit.');
        }
        if (!$callerOwnsLock && !$this->accountLock->tryAcquire($companyId, $accountId)) {
            $this->logger?->warning('Bank1C import rejected: another import of the account is running', [
                'company' => $companyId,
                'account' => $accountId,
            ]);

            throw new CashImportAccountBusyException('В этот счёт уже идёт импорт выписки. Повторите через минуту.');
        }

        try {
            $this->entityManager->refresh($account);
            if (!$account->isActive()) {
                throw new \DomainException('Счёт закрыт.');
            }
            if ($overwrite) {
                $context['settlement_prelocked_ids'] = array_fill_keys($this->cashTransactionRepository->lockSettlementSourcesForAccount($companyId, $accountId, $this->overwriteExternalIds($preview, $account)), true);
            }

            return $this->importRows($preview, $company, $account, $overwrite, $commit, $context);
        } finally {
            try {
                if (!$callerOwnsLock) {
                    $this->accountLock->release($companyId, $accountId);
                }
            } catch (\Throwable $exception) {
                // Соединение потеряно — PostgreSQL снял сессионную блокировку сам.
                $this->logger?->warning('Bank1C import: account lock release failed', [
                    'company' => $companyId,
                    'exceptionClass' => $exception::class,
                ]);
            }
        }
    }

    /**
     * @param array<int, mixed> $preview
     * @param \Closure(): void $commit
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function importRows(array $preview, Company $company, MoneyAccount $account, bool $overwrite, \Closure $commit, array $context): array
    {
        // Очистим кэш контрагентов перед стартом импорта
        $this->cpCache = [];

        $baseLogContext = [
            'user' => $context['user'] ?? null,
            'company' => [
                'id' => $company->getId(),
                'name' => $company->getName(),
            ],
            'file' => $context['file'] ?? null,
            'statement_account' => $context['statement_account'] ?? null,
            'account' => [
                'id' => $account->getId(),
                'name' => $account->getName(),
                'number' => $account->getAccountNumber(),
                'currency' => $account->getCurrency(),
            ],
            'date_start' => $context['date_start'] ?? null,
            'date_end' => $context['date_end'] ?? null,
            'overwrite' => $overwrite,
        ];

        /** @var array<string, bool> $prelockedIds */
        $prelockedIds = $context['settlement_prelocked_ids'] ?? [];
        $isPreview = (bool) ($context['preview'] ?? false);
        $importLog = $context['import_log'] ?? null;
        if (!$importLog instanceof ImportLog) {
            $importLog = null;
        }

        $baseLogContext['preview'] = (int) $isPreview;
        $this->logger->info('Bank1C import started', $baseLogContext);

        $created = 0;
        $duplicates = 0;
        $errors = 0;
        $createdMinDate = null;
        $createdMaxDate = null;

        /** @var array<string, int> $occurrences сколько раз базовый externalId уже встретился в этом файле */
        $occurrences = [];

        $companyId = $company->getId();
        $accountId = $account->getId();
        $responsibilityPair = $this->responsibilityCenterResolver->resolveForCreate($companyId, null, null);
        $systemProject = $this->entityManager->getReference(
            ProjectDirection::class,
            $responsibilityPair->projectDirectionId
        );

        foreach ($preview as $rowNo => $row) {
            $currentRow = $rowNo + 1;
            $counterparty = null;

            if (!is_array($row)) {
                ++$errors;
                if (null !== $importLog) {
                    $this->importLogger->incError($importLog);
                }
                $this->logger->warning('[1C Import] row.error', [
                    'company' => $companyId,
                    'rowNo' => $currentRow,
                    'error' => 'row_not_array',
                ]);
                continue;
            }

            $rawData = $this->extractRawData($row);
            $docType = $this->getStringValue($row['docType'] ?? null);
            $docNumber = $this->getStringValue($row['docNumber'] ?? null);
            $purpose = $this->getStringValue($row['purpose'] ?? null);

            $direction = $this->resolveDirection($row);
            if (null === $direction) {
                ++$errors;
                if (null !== $importLog) {
                    $this->importLogger->incError($importLog);
                }
                $this->logger->warning('[1C Import] row.error', [
                    'company' => $companyId,
                    'rowNo' => $currentRow,
                    'error' => 'direction_not_resolved',
                ]);
                continue;
            }

            $statementParty = $this->statementParty($row, $direction);
            if (null !== $statementParty && [] !== array_filter($statementParty)) {
                $rawData['statementParty'] = $statementParty;
            }

            $occurredAt = $this->resolveOccurredAt($row, $direction);
            if (null === $occurredAt) {
                ++$errors;
                if (null !== $importLog) {
                    $this->importLogger->incError($importLog);
                }
                $this->logger->warning('[1C Import] row.error', [
                    'company' => $companyId,
                    'rowNo' => $currentRow,
                    'error' => 'occurred_at_not_resolved',
                ]);
                continue;
            }

            $amount = $this->resolveAmount($row, $direction);
            if (null === $amount) {
                ++$errors;
                if (null !== $importLog) {
                    $this->importLogger->incError($importLog);
                }
                $this->logger->warning('[1C Import] row.error', [
                    'company' => $companyId,
                    'rowNo' => $currentRow,
                    'error' => 'amount_not_numeric',
                ]);
                continue;
            }

            $baseExternalId = $this->generateExternalId($row, $account);
            $occurrences[$baseExternalId] = ($occurrences[$baseExternalId] ?? -1) + 1;
            $externalId = $this->applyOccurrence($baseExternalId, $occurrences[$baseExternalId], $docType);
            $isTransfer = $this->shouldMarkAsTransfer($row, $account);

            $transaction = $this->cashTransactionRepository->findActiveByCompanyAccountExternalId(
                $company,
                $account,
                $externalId,
            );

            $occurredAtUtc = $occurredAt->setTimezone(new \DateTimeZone('UTC'));
            $amountMinor = (int) str_replace('.', '', $amount);
            $dedupeHash = $this->makeDedupeHash(
                $companyId,
                $accountId,
                $occurredAtUtc,
                $amountMinor,
                $purpose ?? ''
            );

            $shouldFlush = false;
            $isNewTransaction = false;

            if (null === $transaction) {
                $transaction = new CashTransaction(
                    Uuid::uuid4()->toString(),
                    $company,
                    $account,
                    $direction,
                    $amount,
                    $account->getCurrency(),
                    $occurredAt,
                );
                $prelockedIds[(string) $transaction->getId()] = true;
                $transaction->setExternalId($externalId);
                if (null !== $importLog && !$isPreview) {
                    $transaction->attachImport($importLog->getId());
                }
                $transaction->setDedupeHash($dedupeHash);
                $transaction->setProjectDirection($systemProject);
                $transaction->setResponsibilityCenterId($responsibilityPair->responsibilityCenterId);

                if (!$isPreview) {
                    $this->entityManager->persist($transaction);
                    $shouldFlush = true;
                }

                $isNewTransaction = true;
            } else {
                ++$duplicates;

                if (!$overwrite) {
                    if (null !== $importLog) {
                        $this->importLogger->incSkippedDuplicate($importLog);
                    }
                    $this->logger->info('[1C Import] row.skip_externalId', [
                        'company' => $companyId,
                        'externalId' => $externalId,
                        'rowNo' => $currentRow,
                    ]);
                    continue;
                }

                if (!$isPreview) {
                    if (!isset($prelockedIds[(string) $transaction->getId()])) {
                        throw new \DomainException('Состав операций счёта изменился параллельно. Повторите импорт.');
                    }
                    $this->settlementLifecycle->lock($transaction);
                }
                if (!$transaction->isImportedDescriptionOverridden()) {
                    $transaction->setDedupeHash($dedupeHash);
                }

                if (!$isPreview) {
                    $shouldFlush = true;
                }
            }

            if (!$isPreview) {
                $counterparty = $this->getOrCreateCounterpartyFromRow($row, $direction, $company);
            }

            if ($isNewTransaction) {
                $transaction
                    ->setDirection($direction)
                    ->setAmount($amount)
                    ->setCurrency($account->getCurrency())
                    ->setOccurredAt($occurredAt)
                    ->setBookedAt($occurredAt)
                    ->setDescription($purpose)
                    ->setDocType($docType)
                    ->setDocNumber($docNumber)
                    ->setRawData($rawData)
                    ->setIsTransfer($isTransfer)
                    ->setUpdatedAt(new \DateTimeImmutable());

                if ($counterparty instanceof Counterparty) {
                    $transaction->setCounterparty($counterparty);
                } else {
                    $transaction->setCounterparty(null);
                }
            } else {
                if (!$isPreview) {
                    $this->settlementLifecycle->changing($transaction, $counterparty instanceof Counterparty && $transaction->getCounterparty()?->getId() !== $counterparty->getId());
                }
                if (!$transaction->isImportedDescriptionOverridden()) {
                    $transaction->setDescription($purpose);
                }
                $transaction
                    ->setRawData($rawData)
                    ->setUpdatedAt(new \DateTimeImmutable());

                if ($counterparty instanceof Counterparty) {
                    $transaction->setCounterparty($counterparty);
                }
            }

            $transaction->setCardPayment($transaction->isTransfer()
                ? null
                : $this->cardPurchasePayeePolicy->extract($purpose, $transaction->getDirection()));

            if ($isPreview || !$shouldFlush) {
                continue;
            }

            try {
                $commit();

                if ($isNewTransaction) {
                    ++$created;
                    if (null !== $importLog) {
                        $this->importLogger->incCreated($importLog);
                    }
                    $this->logger->info('[1C Import] row.created', [
                        'company' => $companyId,
                        'externalId' => $externalId,
                        'rowNo' => $currentRow,
                    ]);

                    if (null === $createdMinDate || $occurredAt < $createdMinDate) {
                        $createdMinDate = $occurredAt;
                    }
                    if (null === $createdMaxDate || $occurredAt > $createdMaxDate) {
                        $createdMaxDate = $occurredAt;
                    }
                } else {
                    if (null !== $importLog) {
                        $this->importLogger->incMatched($importLog);
                    }
                    $this->logger->info('[1C Import] row.overwrite', [
                        'company' => $companyId,
                        'externalId' => $externalId,
                        'rowNo' => $currentRow,
                    ]);
                }
            } catch (UniqueConstraintViolationException $e) {
                if ($isNewTransaction) {
                    ++$duplicates;
                }
                if (null !== $importLog) {
                    $this->importLogger->incSkippedDuplicate($importLog);
                }
                $this->logger->warning('[1C Import] unique_violation_externalId', [
                    'company' => $companyId,
                    'externalId' => $externalId,
                    'rowNo' => $currentRow,
                    'message' => $e->getMessage(),
                ]);

                $this->entityManager->detach($transaction);
                if ($counterparty instanceof Counterparty) {
                    $this->entityManager->detach($counterparty);
                }
                $this->cpCache = [];

                continue;
            }
        }

        if ($created > 0 && null !== $createdMinDate) {
            $today = new \DateTimeImmutable('today');
            $toDate = $createdMaxDate ?? $createdMinDate;
            if ($createdMinDate <= $today) {
                $toDate = $today;
            }
            $this->accountBalanceService->recalculateDailyRange($company, $account, $createdMinDate, $toDate);
        }

        $summary = [
            'created' => $created,
            'duplicates' => $duplicates,
            'errors' => $errors,
            'skippedDuplicates' => $importLog?->getSkippedDuplicates() ?? 0,
            'minDate' => $createdMinDate,
            'maxDate' => $createdMaxDate,
        ];

        $this->logger->info('Bank1C import finished', array_merge($baseLogContext, [
            'result' => [
                'created' => $created,
                'duplicates' => $duplicates,
                'errors' => $errors,
                'skippedDuplicates' => $importLog?->getSkippedDuplicates() ?? 0,
                'minDate' => $createdMinDate?->format('Y-m-d'),
                'maxDate' => $createdMaxDate?->format('Y-m-d'),
            ],
        ]));

        // На всякий случай очистим кэш после импорта
        $this->cpCache = [];

        return $summary;
    }

    // --- Остальные методы (resolveDirection, resolveOccurredAt, resolveAmount, parseDate) без изменений ---

    private function resolveDirection(array $row): ?CashDirection
    {
        $direction = $this->getStringValue($row['direction'] ?? null);

        return match ($direction) {
            'inflow' => CashDirection::INFLOW,
            'outflow' => CashDirection::OUTFLOW,
            'self-transfer' => $this->resolveTransferDirection($row),
            default => null,
        };
    }

    private function resolveTransferDirection(array $row): CashDirection
    {
        $hasDebit = null !== $this->getStringValue($row['dateDebit'] ?? null);
        $hasCredit = null !== $this->getStringValue($row['dateCredit'] ?? null);

        if ($hasDebit && !$hasCredit) {
            return CashDirection::OUTFLOW;
        }
        if ($hasCredit && !$hasDebit) {
            return CashDirection::INFLOW;
        }

        return CashDirection::OUTFLOW;
    }

    private function resolveOccurredAt(array $row, CashDirection $direction): ?\DateTimeImmutable
    {
        $docDate = $this->parseDate($this->getStringValue($row['docDate'] ?? null));
        $dateDebit = $this->parseDate($this->getStringValue($row['dateDebit'] ?? null));
        $dateCredit = $this->parseDate($this->getStringValue($row['dateCredit'] ?? null));

        return match ($direction) {
            CashDirection::OUTFLOW => $dateDebit ?? $docDate,
            CashDirection::INFLOW => $dateCredit ?? $docDate,
        };
    }

    private function resolveAmount(array $row, CashDirection $direction): ?string
    {
        $rawAmount = $row['amount'] ?? null;
        if (!is_numeric($rawAmount)) {
            return null;
        }
        $amount = number_format(abs((float) $rawAmount), 2, '.', '');

        return $amount;
    }

    private function parseDate(?string $date): ?\DateTimeImmutable
    {
        if (null === $date || '' === $date) {
            return null;
        }
        $formats = ['d.m.Y', 'Y-m-d'];
        foreach ($formats as $format) {
            $parsed = \DateTimeImmutable::createFromFormat('!'.$format, $date);
            if ($parsed instanceof \DateTimeImmutable) {
                return $parsed;
            }
        }
        try {
            return new \DateTimeImmutable($date);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Получить/создать контрагента из строки превью с учётом направления.
     * Использует кэш, чтобы не плодить дублей до flush().
     */
    private function getOrCreateCounterpartyFromRow(array $row, CashDirection $direction, Company $company): ?Counterparty
    {
        $party = $this->statementParty($row, $direction);
        $name = $party['name'] ?? null;
        $inn = $party['inn'] ?? null;

        if (null === $inn || null === $name) {
            return null;
        }

        // Оплата картой: в выписке получатель — банк, контрагента заполняют правила или человек.
        if ($this->cardPurchasePayeePolicy->isBankStandIn($this->getStringValue($row['purpose'] ?? null), $name)) {
            return null;
        }

        $key = $company->getId().':'.$inn;

        // 1) В кэше?
        if (isset($this->cpCache[$key])) {
            return $this->cpCache[$key];
        }

        // 2) В БД или новый (persist без flush) — ищет и создаёт Company, кладём в кэш.
        return $this->cpCache[$key] = $this->counterpartyFacade->findOrCreateByInn(
            $company,
            $inn,
            $this->counterpartyNameNormalizer->normalize($name),
            $this->determineCounterpartyType($inn),
        );
    }

    /**
     * Противоположная сторона операции, как она названа в выписке.
     *
     * @param array<string, mixed> $row
     *
     * @return array{name: ?string, inn: ?string, accountClass: ?string}|null null — перевод между своими счетами
     */
    private function statementParty(array $row, CashDirection $direction): ?array
    {
        if ('self-transfer' === $this->getStringValue($row['direction'] ?? null)) {
            return null;
        }

        $side = CashDirection::OUTFLOW === $direction ? 'receiver' : 'payer';
        $account = (string) preg_replace('/\D+/', '', (string) $this->getStringValue($row[$side.'Account'] ?? null));

        return [
            'name' => $this->getStringValue($row[$side.'Name'] ?? null),
            'inn' => $this->normalizeInn($this->getStringValue($row[$side.'Inn'] ?? null)),
            // Номер счёта не сохраняем: достаточно балансового счёта (30232 — расчёты по картам).
            'accountClass' => strlen($account) >= 5 ? substr($account, 0, 5) : null,
        ];
    }

    private function determineCounterpartyType(string $inn): CounterpartyType
    {
        return match (strlen($inn)) {
            12 => CounterpartyType::INDIVIDUAL_ENTREPRENEUR,
            default => CounterpartyType::LEGAL_ENTITY,
        };
    }

    private function normalizePurposeForDedupe(?string $value): string
    {
        $value = (string) $value;
        $value = mb_strtolower($value);
        $value = preg_replace('/[\(\)\[\]\{\}]/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);

        return $value;
    }

    private function makeDedupeHash(string $companyId, string $moneyAccountId, \DateTimeImmutable $occurredAtUtc, int $amountMinor, string $purposeRaw): string
    {
        $payload = $companyId
            .'|'.$moneyAccountId
            .'|'.$occurredAtUtc->format('Y-m-d')
            .'|'.$amountMinor
            .'|'.$this->normalizePurposeForDedupe($purposeRaw);

        return hash('sha256', $payload);
    }

    // --- extractRawData / normalizeRawArray / generateExternalId / shouldMarkAsTransfer / containsInsensitive ---
    // (без изменений)

    private function extractRawData(array $row): array
    {
        $raw = $row['raw'] ?? $row['rawData'] ?? [];
        if (!is_array($raw)) {
            $raw = [];
        }

        $normalized = [];
        foreach ($raw as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            if (is_scalar($value) || null === $value) {
                $normalized[$key] = null === $value ? null : (string) $value;
            } elseif (is_array($value)) {
                $normalized[$key] = $this->normalizeRawArray($value);
            }
        }

        return $normalized;
    }

    private function normalizeRawArray(array $data): array
    {
        $normalized = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                if (is_scalar($value) || null === $value) {
                    $normalized[$key] = null === $value ? null : (string) $value;
                } elseif (is_array($value)) {
                    $normalized[$key] = $this->normalizeRawArray($value);
                }
            } else {
                $normalized[] = is_scalar($value) || null === $value
                    ? (null === $value ? null : (string) $value)
                    : (is_array($value) ? $this->normalizeRawArray($value) : null);
            }
        }

        return $normalized;
    }

    /** @param array<int, mixed> $preview
     * @return list<string>
     */
    private function overwriteExternalIds(array $preview, MoneyAccount $account): array
    {
        $occurrences = [];
        $ids = [];
        foreach ($preview as $row) {
            if (!is_array($row)) {
                continue;
            }
            $direction = $this->resolveDirection($row);
            if (null === $direction || null === $this->resolveOccurredAt($row, $direction) || null === $this->resolveAmount($row, $direction)) {
                continue;
            }
            $baseId = $this->generateExternalId($row, $account);
            $occurrences[$baseId] = ($occurrences[$baseId] ?? -1) + 1;
            $ids[] = $this->applyOccurrence($baseId, $occurrences[$baseId], $this->getStringValue($row['docType'] ?? null));
        }

        return array_values(array_unique($ids));
    }

    /** @param array<string, mixed> $row */
    private function generateExternalId(array $row, MoneyAccount $account): string
    {
        $parts = [
            $this->getStringValue($row['docType'] ?? null) ?? '',
            $this->getStringValue($row['docNumber'] ?? null) ?? '',
            $this->getStringValue($row['docDate'] ?? null) ?? '',
            $this->formatAmountForHash($row['amount'] ?? null),
            $this->normalizeAccount($this->getStringValue($row['payerAccount'] ?? null)) ?? '',
            $this->normalizeAccount($this->getStringValue($row['receiverAccount'] ?? null)) ?? '',
            $this->getStringValue($row['purpose'] ?? null) ?? '',
            $this->normalizeAccount($account->getAccountNumber()) ?? '',
        ];

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Выписка 1С не содержит идентификатора операции, а платёжные ордера частичного
     * исполнения по инкассо повторяют номер, дату, сумму и назначение исходного
     * распоряжения — две реальные операции неотличимы по содержимому. Различаем их
     * порядком появления в файле: он стабилен, поэтому повторный импорт того же
     * файла по-прежнему схлопывается в те же externalId.
     *
     * Первое вхождение сохраняет прежний хэш без суффикса: иначе все ранее
     * загруженные выписки перестали бы дедуплицироваться и задвоились бы при
     * повторной загрузке.
     *
     * ponytail: только платёжный ордер — единственный тип, где повтор номера
     * предусмотрен регламентом. Для остальных типов две одинаковые строки в одном
     * файле по-прежнему считаем ошибкой выгрузки и схлопываем: там повтор номера
     * означает задвоение, а не второе списание. Появятся потери по другому типу —
     * добавить его сюда, подтвердив контрольными суммами выписки.
     */
    private function applyOccurrence(string $externalId, int $occurrence, ?string $docType): string
    {
        if (0 === $occurrence) {
            return $externalId;
        }

        if ('платежный ордер' !== mb_strtolower(trim((string) $docType))) {
            return $externalId;
        }

        return hash('sha256', $externalId.'|occurrence:'.$occurrence);
    }

    private function shouldMarkAsTransfer(array $row, MoneyAccount $account): bool
    {
        $statementAccount = $this->normalizeAccount($account->getAccountNumber());
        $payerAccount = $this->normalizeAccount($this->getStringValue($row['payerAccount'] ?? null));
        $receiverAccount = $this->normalizeAccount($this->getStringValue($row['receiverAccount'] ?? null));

        if (null !== $statementAccount && $statementAccount === $payerAccount && $statementAccount === $receiverAccount) {
            return true;
        }

        $purpose = $this->getStringValue($row['purpose'] ?? null);
        if (null === $purpose) {
            return false;
        }

        $keywords = ['перевод средств между счетами', 'депозит', 'возврат депозит'];
        foreach ($keywords as $keyword) {
            if ($this->containsInsensitive($purpose, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function containsInsensitive(string $haystack, string $needle): bool
    {
        if (function_exists('mb_stripos')) {
            return false !== mb_stripos($haystack, $needle);
        }

        return false !== stripos($haystack, $needle);
    }

    private function formatAmountForHash(mixed $amount): string
    {
        if (!is_numeric($amount)) {
            return '0.00';
        }

        return number_format((float) $amount, 2, '.', '');
    }

    private function getStringValue(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }
        if (is_string($value)) {
            $value = trim($value);

            return '' === $value ? null : $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return null;
    }

    private function parseAmount(mixed $value): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            $normalized = str_replace(' ', '', $value);
            $normalized = str_replace(',', '.', $normalized);

            return (float) $normalized;
        }

        return 0.0;
    }

    private function normalizeAccount(?string $account): ?string
    {
        if (null === $account) {
            return null;
        }
        $normalized = preg_replace('/\s+/', '', $account);

        return '' === $normalized ? null : $normalized;
    }

    private function normalizeInn(?string $inn): ?string
    {
        if (null === $inn) {
            return null;
        }
        $normalized = preg_replace('/\D+/', '', $inn);

        return '' === $normalized ? null : $normalized;
    }

    private function determineDirection(
        ?string $statementAccount,
        ?string $payerAccount,
        ?string $receiverAccount,
        ?string $dateDebit,
        ?string $dateCredit,
    ): string {
        $isPayerMatch = null !== $statementAccount && null !== $payerAccount && $payerAccount === $statementAccount;
        $isReceiverMatch = null !== $statementAccount && null !== $receiverAccount && $receiverAccount === $statementAccount;

        if ($isPayerMatch && $isReceiverMatch) {
            return 'self-transfer';
        }
        if ($isPayerMatch) {
            return 'outflow';
        }
        if ($isReceiverMatch) {
            return 'inflow';
        }
        if (null !== $dateDebit && null === $dateCredit) {
            return 'outflow';
        }
        if (null !== $dateCredit && null === $dateDebit) {
            return 'inflow';
        }

        return 'outflow';
    }
}
