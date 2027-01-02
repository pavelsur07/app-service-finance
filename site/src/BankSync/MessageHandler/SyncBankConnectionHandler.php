<?php

declare(strict_types=1);

namespace App\BankSync\MessageHandler;

use App\BankSync\Application\BankAccountCatalog;
use App\BankSync\Application\DTO\BankStatementDayDTO;
use App\BankSync\Application\OAuthTokenRefresher;
use App\BankSync\Domain\BankAccess;
use App\BankSync\Domain\BankProviderInterface;
use App\BankSync\Entity\BankAccount;
use App\BankSync\Entity\BankConnection;
use App\BankSync\Enum\BankDirection;
use App\BankSync\Exception\BankApiRequestFailedException;
use App\BankSync\Exception\BankApiUnavailableException;
use App\BankSync\Exception\BankAuthorizationNotConfiguredException;
use App\BankSync\Exception\BankAuthorizationRejectedException;
use App\BankSync\Exception\BankChannelNotConfiguredException;
use App\BankSync\Exception\BankConnectionBusyException;
use App\BankSync\Exception\UnknownBankCodeException;
use App\BankSync\Infrastructure\Bank\BankProviderRegistry;
use App\BankSync\Infrastructure\OAuth\BankConnectionTokenLock;
use App\BankSync\Infrastructure\Security\BankCredentialsCodec;
use App\BankSync\Message\SyncBankConnectionMessage;
use App\BankSync\Repository\BankAccountRepository;
use App\BankSync\Repository\BankConnectionRepository;
use App\BankSync\Repository\BankImportCursorRepository;
use App\Cash\Application\DTO\BankStatementDayInput;
use App\Cash\Application\DTO\BankStatementDayResult;
use App\Cash\Application\DTO\BankStatementLineInput;
use App\Cash\Application\DTO\StatementImportAccount;
use App\Cash\Facade\CashFacade;
use App\Shared\Security\Exception\DecryptionException;
use App\Shared\Security\Exception\InvalidEncryptedPayloadException;
use App\Shared\Security\Exception\MissingEncryptionKeyException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Загрузка выписки по подключению. Точка входа владеет транзакциями:
 * 0. OAuth: access истекает — обновление под блокировкой токенов подключения (сессионная,
 *    HTTP вне транзакции), новые токены — commit сразу; отказ банка → `needs_reauth`,
 *    одно warning, сообщение завершается без ретрая. Любая смена учётных данных или
 *    статуса здесь — под этой блокировкой на перечитанной строке;
 * 1. журнал импорта — свой commit, чтобы загрузку было видно, пока она идёт;
 * 2. счета банка (HTTP) → каталог `bank_sync_account` (своя транзакция под advisory-
 *    блокировкой подключения) → только привязанные `Enabled`-счета, денежный счёт — по
 *    привязке через `CashFacade` → сессионная блокировка импорта счёта;
 * 3. каждый день от курсора: все страницы (HTTP, вне транзакции) → одна транзакция со
 *    строками дня, пересчётом остатков и курсором;
 * 4. итог в журнал — свой commit; при сбое журнал закрывается с ошибкой, если EM открыт.
 *
 * 401 API данных: статический токен → `needs_reauth`; OAuth → принудительное обновление
 * и один повтор в этом же прогоне; 401 и на обновлённый токен или отказ обновления →
 * `needs_reauth`. Учётные данные, заменённые за время прогона, не гасятся.
 *
 * Номер счёта и строки выписки в warning/error не пишутся.
 */
#[AsMessageHandler]
final readonly class SyncBankConnectionHandler
{
    /** Глубина первой загрузки счёта, дней. */
    public const FIRST_RUN_DAYS = 7;

    /** Сколько ждать блокировку токенов подключения, секунд. */
    private const MAX_SYNC_ATTEMPTS = 2;
    private const TOKEN_LOCK_TIMEOUT_SECONDS = 30;

    public function __construct(
        private BankConnectionRepository $connections,
        private BankImportCursorRepository $cursors,
        private BankProviderRegistry $providers,
        private BankCredentialsCodec $credentialsCodec,
        private OAuthTokenRefresher $tokenRefresher,
        private BankConnectionTokenLock $tokenLock,
        private CashFacade $cashFacade,
        private BankAccountCatalog $accountCatalog,
        private BankAccountRepository $bankAccounts,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SyncBankConnectionMessage $message): void
    {
        $context = [
            'sync_id' => $message->syncId,
            'company_id' => $message->companyId,
            'bank_connection_id' => $message->connectionId,
        ];
        $this->logger->info('Bank sync started', $context);

        $connection = $this->connections->findOneByIdAndCompanyId($message->connectionId, $message->companyId)
            ?? throw $this->unrecoverable('Bank sync: connection not found', $context);
        if (!$connection->canSync()) {
            $this->logger->info('Bank sync skipped: connection is not active', $context + ['status' => $connection->getStatus()->value]);

            return;
        }
        $context['bank_code'] = $connection->getBankCode()->value;

        try {
            $provider = $this->providers->get($connection->getBankCode());
        } catch (UnknownBankCodeException) {
            throw $this->unrecoverable('Bank sync: no provider for the bank', $context);
        }
        $access = $this->freshAccess($connection, $context);
        if (null === $access) {
            return;
        }
        // 401 → не больше одного обновления и повтора за прогон, в этом же сообщении: на
        // ретраях транспорта счётчика нет, и токен, отвергаемый и после обновления, крутил
        // бы обновления до failed-очереди вместо `needs_reauth`.
        for ($attempt = 1;; ++$attempt) {
            // Учётные данные, с которыми идут запросы: 401 на них не должен погасить новые,
            // сохранённые пользователем или другим процессом за время загрузки.
            $usedCredentials = $connection->getCredentialsEncrypted();
            $counters = new SyncCounters();
            $importLogId = $this->cashFacade->startStatementImportLog($message->companyId, 'bank:'.$connection->getBankCode()->value);
            $this->entityManager->flush();

            try {
                $this->syncAccounts($connection, $provider, $access, $counters, $context, $importLogId);
                $this->cashFacade->finishStatementImportLog($message->companyId, $importLogId, $counters->summary());
                $this->entityManager->flush();
                break;
            } catch (\Throwable $exception) {
                $this->closeFailedLog($message->companyId, $importLogId, $counters, $exception, $context);
                if ($this->isForbidden($exception)) {
                    // Сервис не входит в права токена: обновление не поможет, нужен вход с правами.
                    $this->rejectUsedCredentials($connection, $usedCredentials, 'insufficient_scope', $context);

                    return;
                }
                if (!$this->isUnauthorized($exception)) {
                    throw $this->translate($exception, $context + $counters->toLogContext());
                }
                $access = $this->handleUnauthorized($connection, $access, $usedCredentials, self::MAX_SYNC_ATTEMPTS > $attempt, $context);
                if (null === $access) {
                    return;
                }
            }
        }

        $this->logger->info('Bank sync finished', $context + $counters->toLogContext());
    }

    /**
     * @param array<string, string> $context
     */
    private function syncAccounts(
        BankConnection $connection,
        BankProviderInterface $provider,
        BankAccess $access,
        SyncCounters $counters,
        array $context,
        string $importLogId,
    ): void {
        $bankAccounts = $provider->listAccounts($access);
        $counters->accountsFound = \count($bankAccounts);
        /** @var list<BankAccount> $accounts */
        $accounts = $this->entityManager->wrapInTransaction(fn (): array => $this->accountCatalog->synchronize(
            $connection->getCompanyId(),
            $connection->getId(),
            $bankAccounts,
            new \DateTimeImmutable(),
        ));

        foreach ($accounts as $account) {
            $accountContext = $context + ['bank_account_id' => $account->getId()];
            if (!$account->isLoadable()) {
                // info, не warning: непривязанный или закрытый в банке счёт — обычное дело,
                // клиент видит его на странице «Счета банка».
                if ($account->isPresentInBank()) {
                    ++$counters->accountsUnlinked;
                    $this->logger->info('Bank sync: bank account is not loaded (not linked or disabled in the bank)', $accountContext + [
                        'linked' => null !== $account->getMoneyAccountId(),
                        'enabled_in_bank' => $account->isEnabledInBank(),
                    ]);
                }
                continue;
            }

            $moneyAccountId = (string) $account->getMoneyAccountId();
            $target = $this->cashFacade->getStatementImportAccount($connection->getCompanyId(), $moneyAccountId);
            if (null === $target || $target->currency !== $account->getCurrency()) {
                $this->logger->warning('Bank sync skipped: linked money account is inactive or in another currency', $accountContext + [
                    'money_account_id' => $moneyAccountId,
                ]);
                continue;
            }
            ++$counters->accountsMatched;

            // Импорт в счёт сериализован с файловым и 1С: занятый счёт догрузится следующим
            // прогоном с курсора.
            if (!$this->cashFacade->tryLockAccountForStatementImport($connection->getCompanyId(), $target->moneyAccountId)) {
                $this->logger->warning('Bank sync skipped: another import of the account is running', $context + [
                    'money_account_id' => $target->moneyAccountId,
                ]);
                continue;
            }

            try {
                $this->syncAccount($connection, $provider, $access, $account, $target, $counters, $accountContext, $importLogId);
            } finally {
                $this->releaseAccountLock($connection->getCompanyId(), $target->moneyAccountId, $context);
            }
        }
    }

    /**
     * @param array<string, string> $context
     */
    private function syncAccount(
        BankConnection $connection,
        BankProviderInterface $provider,
        BankAccess $access,
        BankAccount $account,
        StatementImportAccount $target,
        SyncCounters $counters,
        array $context,
        string $importLogId,
    ): void {
        $bankCode = $connection->getBankCode();
        $accountNumber = $account->getAccountNumber();
        $cursor = $this->cursors->findOrNew($connection->getCompanyId(), $bankCode, $accountNumber);
        $today = new \DateTimeImmutable('today');

        for ($date = $cursor->nextStartDate($today, self::FIRST_RUN_DAYS); $date <= $today; $date = $date->modify('+1 day')) {
            $day = $provider->fetchStatementDay($access, $accountNumber, $date);
            if ($day->skippedLines > 0) {
                $counters->errors += $day->skippedLines;
                $this->logger->warning('Bank sync: statement lines could not be parsed', $context + [
                    'money_account_id' => $target->moneyAccountId,
                    'date' => $date->format('Y-m-d'),
                    'skipped' => $day->skippedLines,
                ]);
            }

            /** @var BankStatementDayResult|null $result */
            $result = $this->entityManager->wrapInTransaction(function () use ($connection, $account, $target, $day, $cursor, $date, $importLogId): ?BankStatementDayResult {
                $this->cashFacade->lockFinancePeriodUntilCommit($connection->getCompanyId());
                // Привязку могли сменить, пока банк отдавал день: пишем только в счёт, к
                // которому счёт банка привязан сейчас, и держим строку до commit.
                if ($this->bankAccounts->lockLoadableMoneyAccountId($connection->getCompanyId(), $account->getId()) !== $target->moneyAccountId) {
                    return null;
                }
                $result = $this->cashFacade->importBankStatementDay(
                    $connection->getCompanyId(),
                    $target->moneyAccountId,
                    $connection->getBankCode()->value,
                    $this->dayInput($day),
                    $importLogId,
                );
                // Курсор — в той же транзакции, что строки дня: не обгоняет данные.
                $cursor->markImported($date);
                $this->cursors->add($cursor);

                return $result;
            });
            if (null === $result) {
                $this->logger->info('Bank sync: bank account link changed during the load, account stopped', $context + [
                    'money_account_id' => $target->moneyAccountId,
                    'date' => $date->format('Y-m-d'),
                ]);

                return;
            }

            $counters->created += $result->created;
            $counters->skippedDuplicates += $result->skippedDuplicates;
            $counters->errors += $result->errors + $result->closedPeriod;
        }
    }

    private function dayInput(BankStatementDayDTO $day): BankStatementDayInput
    {
        $lines = [];
        foreach ($day->lines as $line) {
            $lines[] = new BankStatementLineInput(
                $line->externalId,
                BankDirection::CREDIT === $line->direction,
                $line->amount,
                $line->currency,
                $line->occurredAt,
                $line->description,
            );
        }

        return new BankStatementDayInput($day->date, $lines);
    }

    /**
     * Токен для запросов к банку; OAuth-токены, истекающие скоро (или отвергнутый
     * `$rejectedAccessToken`), обновляются под блокировкой токенов подключения. Отказ
     * обновления переводит подключение в `needs_reauth` там же, под блокировкой.
     *
     * @param array<string, string> $context
     *
     * @return BankAccess|null null — загружать нечего: нужен повторный вход или подключение
     *                         перестало быть активным
     *
     * @throws BankConnectionBusyException
     */
    private function freshAccess(BankConnection $connection, array $context, #[\SensitiveParameter] ?string $rejectedAccessToken = null): ?BankAccess
    {
        try {
            if (null === $rejectedAccessToken && !$this->tokenRefresher->needsRefresh($connection)) {
                return $this->access($connection, $context);
            }
        } catch (DecryptionException|InvalidEncryptedPayloadException|MissingEncryptionKeyException $exception) {
            throw $this->undecryptable($connection, $exception, $context);
        }

        return $this->underTokenLock($connection, $context, function () use ($connection, $context, $rejectedAccessToken): ?BankAccess {
            try {
                $refreshed = $this->tokenRefresher->refreshIfNeeded($connection, $rejectedAccessToken);
            } catch (BankApiUnavailableException|BankApiRequestFailedException|BankChannelNotConfiguredException|BankAuthorizationNotConfiguredException $exception) {
                // Обновление токена — те же правила, что для запросов данных.
                throw $this->translate($exception, $context);
            } catch (BankAuthorizationRejectedException $exception) {
                $this->markNeedsReauth($connection, 'refresh_rejected', $exception, $context);

                return null;
            } catch (DecryptionException|InvalidEncryptedPayloadException|MissingEncryptionKeyException $exception) {
                throw $this->undecryptable($connection, $exception, $context);
            } catch (UnknownBankCodeException) {
                throw $this->unrecoverable('Bank sync: OAuth credentials without authorization provider', $context);
            }

            if ($refreshed) {
                try {
                    $this->entityManager->flush();
                } catch (\Throwable $exception) {
                    // Банк уже выдал новый refresh и мог погасить прежний: подключению, скорее
                    // всего, понадобится повторный вход.
                    $this->logger->error('Bank sync: refreshed OAuth tokens were not saved', $context + ['exception_class' => $exception::class]);

                    throw $exception;
                }
                $this->logger->info('Bank sync: OAuth tokens refreshed', $context);
            }

            return $this->access($connection, $context);
        });
    }

    /**
     * Смена учётных данных или статуса подключения — только под блокировкой токенов, на
     * перечитанной строке: её держат и callback входа, и сохранение формы. Неактивное к
     * этому моменту подключение не трогается.
     *
     * @template T
     *
     * @param array<string, string> $context
     * @param \Closure(): (T|null) $change
     *
     * @return T|null
     *
     * @throws BankConnectionBusyException
     */
    private function underTokenLock(BankConnection $connection, array $context, \Closure $change): mixed
    {
        if (!$this->tokenLock->acquire($connection->getId(), self::TOKEN_LOCK_TIMEOUT_SECONDS)) {
            $this->logger->warning('Bank sync: connection tokens are locked by another process', $context);

            throw new BankConnectionBusyException($connection->getId());
        }

        try {
            $this->entityManager->refresh($connection);
            if (!$connection->canSync()) {
                $this->logger->info('Bank sync skipped: connection stopped being active', $context + ['status' => $connection->getStatus()->value]);

                return null;
            }

            return $change();
        } finally {
            $this->releaseTokenLock($connection->getId(), $context);
        }
    }

    /**
     * @param array<string, string> $context
     */
    private function access(BankConnection $connection, array $context): BankAccess
    {
        try {
            $token = $this->credentialsCodec->token($connection);
        } catch (DecryptionException|InvalidEncryptedPayloadException|MissingEncryptionKeyException $exception) {
            throw $this->undecryptable($connection, $exception, $context);
        }

        return new BankAccess($connection->getId(), $connection->getBankCode(), $connection->getBaseUrl(), $token);
    }

    /**
     * @param array<string, string> $context
     */
    private function undecryptable(BankConnection $connection, \Throwable $exception, array $context): UnrecoverableMessageHandlingException
    {
        return $this->unrecoverable('Bank sync: connection credentials cannot be decrypted', $context + [
            'exception_class' => $exception::class,
            'credentials_key_version' => $connection->getCredentialsKeyVersion(),
        ]);
    }

    private function isForbidden(\Throwable $exception): bool
    {
        return $exception instanceof BankApiRequestFailedException && 403 === $exception->getStatusCode();
    }

    private function isUnauthorized(\Throwable $exception): bool
    {
        return $exception instanceof BankApiRequestFailedException && 401 === $exception->getStatusCode();
    }

    /**
     * Банк ответил 401 на запрос данных. Статический токен не обновить — нужен новый, если
     * его ещё не заменили. OAuth, если повтор ещё разрешён: access могли отозвать раньше
     * срока — обновление (или токены уже заменил другой процесс) и доступ для повтора.
     * Отвергнут и обновлённый — `needs_reauth`, если его тем временем не заменили.
     *
     * @param array<string, string> $context
     *
     * @return BankAccess|null доступ для повтора; null — загрузка завершена
     */
    private function handleUnauthorized(BankConnection $connection, BankAccess $access, string $usedCredentials, bool $mayRetry, array $context): ?BankAccess
    {
        if (!$this->entityManager->isOpen()) {
            $this->logger->error('Bank sync: access rejected but the entity manager is closed', $context);

            return null;
        }

        try {
            $isOAuth = null !== $this->credentialsCodec->oauthTokens($connection);
        } catch (DecryptionException|InvalidEncryptedPayloadException|MissingEncryptionKeyException $exception) {
            throw $this->undecryptable($connection, $exception, $context);
        }

        if (!$isOAuth || !$mayRetry) {
            $this->rejectUsedCredentials($connection, $usedCredentials, 'token_rejected', $context);

            return null;
        }

        $fresh = $this->freshAccess($connection, $context, $access->token);
        if (null !== $fresh) {
            $this->logger->warning('Bank sync: access token rejected, retrying with refreshed token', $context);
        }

        return $fresh;
    }

    /**
     * Учётные данные, с которыми шла загрузка, банк не принимает — `needs_reauth`, если их
     * тем временем не заменили (новый вход, другой процесс).
     *
     * @param array<string, string> $context
     */
    private function rejectUsedCredentials(BankConnection $connection, string $usedCredentials, string $reason, array $context): void
    {
        if (!$this->entityManager->isOpen()) {
            $this->logger->error('Bank sync: access rejected but the entity manager is closed', $context);

            return;
        }

        $this->underTokenLock($connection, $context, function () use ($connection, $usedCredentials, $reason, $context): null {
            if ($connection->getCredentialsEncrypted() === $usedCredentials) {
                $this->markNeedsReauth($connection, $reason, null, $context);
            } else {
                $this->logger->info('Bank sync: rejected token was already replaced', $context);
            }

            return null;
        });
    }

    /**
     * Банк больше не принимает учётные данные подключения: загрузка останавливается до
     * нового входа. Вызывается под блокировкой токенов на перечитанной строке. Одно
     * warning на переход; в очередь такое подключение больше не ставится.
     *
     * @param array<string, string> $context
     */
    private function markNeedsReauth(BankConnection $connection, string $reason, ?BankAuthorizationRejectedException $exception, array $context): void
    {
        if (!$connection->markNeedsReauth($reason)) {
            return;
        }
        $this->entityManager->flush();

        $this->logger->warning('Bank sync: connection needs reauthorization', $context + [
            'reason' => $reason,
            'status_code' => $exception?->getStatusCode() ?? 'none',
            'oauth_error' => $exception?->getOauthError() ?? 'none',
        ]);
    }

    /**
     * @param array<string, string> $context
     */
    private function releaseTokenLock(string $connectionId, array $context): void
    {
        try {
            $this->tokenLock->release($connectionId);
        } catch (\Throwable $exception) {
            // Соединение потеряно — PostgreSQL снял сессионную блокировку сам.
            $this->logger->warning('Bank sync: connection token lock release failed', $context + ['exception_class' => $exception::class]);
        }
    }

    /**
     * @param array<string, string> $context
     */
    private function closeFailedLog(
        string $companyId,
        string $importLogId,
        SyncCounters $counters,
        \Throwable $exception,
        array $context,
    ): void {
        // На закрытом EM (сбой внутри транзакции дня) журнал не записать; lease снимается
        // всё равно, журнал закроет ночной ремонт.
        if (!$this->entityManager->isOpen()) {
            $this->cashFacade->abandonStatementImportLog($importLogId);

            return;
        }

        try {
            $this->cashFacade->finishStatementImportLog($companyId, $importLogId, $counters->summary($exception::class));
            $this->entityManager->flush();
        } catch (\Throwable $logException) {
            $this->logger->warning('Bank sync: import log was not saved after failure', $context + [
                'exception_class' => $logException::class,
            ]);
        }
    }

    /**
     * @param array<string, string> $context
     */
    private function releaseAccountLock(string $companyId, string $moneyAccountId, array $context): void
    {
        try {
            $this->cashFacade->releaseAccountStatementImportLock($companyId, $moneyAccountId);
        } catch (\Throwable $exception) {
            // Соединение потеряно — PostgreSQL снял сессионную блокировку сам.
            $this->logger->warning('Bank sync: account lock release failed', $context + [
                'money_account_id' => $moneyAccountId,
                'exception_class' => $exception::class,
            ]);
        }
    }

    /**
     * @param array<string, int|string> $context
     */
    private function translate(\Throwable $exception, array $context): \Throwable
    {
        if ($exception instanceof BankApiUnavailableException) {
            // Обычное исключение, а не RecoverableMessageHandlingException: Symfony ретраит
            // Recoverable бесконечно, в обход max_retries. Повторы — retry_strategy транспорта.
            $this->logger->warning('Bank sync: bank API temporarily unavailable', $context + [
                'status_code' => $exception->getStatusCode() ?? 'none',
            ]);

            return $exception;
        }

        if ($exception instanceof BankChannelNotConfiguredException || $exception instanceof BankAuthorizationNotConfiguredException) {
            // Сертификат канала или пара приложения не настроены: чинит человек, ретраи бесполезны.
            $this->logger->error('Bank sync: bank TLS channel or sign-in is not configured', $context + [
                'problem' => $exception->getMessage(),
            ]);

            return new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }

        if ($exception instanceof BankApiRequestFailedException) {
            $this->logger->error('Bank sync: bank API rejected the request', $context + [
                'status_code' => $exception->getStatusCode() ?? 'none',
            ]);

            return new UnrecoverableMessageHandlingException($exception->getMessage(), 0, $exception);
        }

        return $exception;
    }

    /**
     * @param array<string, string> $context
     */
    private function unrecoverable(string $reason, array $context): UnrecoverableMessageHandlingException
    {
        $this->logger->error($reason, $context);

        return new UnrecoverableMessageHandlingException($reason);
    }
}
