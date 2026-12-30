<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\Import\File\PrepareCashFileImportAction;
use App\Cash\Application\Service\Import\File\CashFileDescriptionPlan;
use App\Cash\Exception\CashImportStateException;
use App\Cash\Exception\InvalidCashFileMappingException;
use App\Cash\Infrastructure\Import\File\CashFileStorage;
use App\Cash\Service\Import\File\CashFileMappingValidator;
use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Shared\Service\Storage\ObjectStorageException;
use App\Shared\Service\Storage\ObjectStorageInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Шаги файлового импорта поверх состояния `cash_file_import` в сессии.
 *
 * @phpstan-import-type Plan from CashFileDescriptionPlan
 */
final readonly class CashFileImportPage
{
    public const string SESSION_KEY = 'cash_file_import';
    /** Ячейки и имя файла приходят в кодировке файла: неверный UTF-8 заменяется, как в прежнем HTML, а не роняет ответ. */
    public const array JSON = ['json_encode_options' => JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_INVALID_UTF8_SUBSTITUTE];

    public function __construct(
        private CashFileMappingValidator $mappingValidator,
        private CashImportSession $importSession,
        private ObjectStorageInterface $storage,
        private PrepareCashFileImportAction $prepareImport,
    ) {
    }

    public function actorId(?UserInterface $user): ?string
    {
        if ($user instanceof User) {
            return $user->getId();
        }
        $id = $user?->getUserIdentifier();

        return null !== $id && Uuid::isValid($id) ? $id : null;
    }

    public function state(SessionInterface $session, Company $company): CashImportSessionState
    {
        return $this->importSession->read($session, $company, self::SESSION_KEY) ?? throw CashImportStateException::lost();
    }

    /** Ключ загруженного файла в его счёте: браузер возвращает его, чтобы колонки не ушли к файлу из другой вкладки. */
    public function importKey(CashImportSessionState $state): string
    {
        return hash('sha256', $state->account->getId().'|'.$this->fileHash($state->payload));
    }

    /** @param array<string, mixed> $payload */
    public function fileHash(array $payload): string
    {
        $hash = $payload['file_hash'] ?? null;

        return is_string($hash) && '' !== $hash ? $hash : throw CashImportStateException::lost('Не удалось определить файл импорта. Загрузите файл заново.');
    }

    /** @param array<string, mixed> $payload */
    public function storageKey(array $payload): string
    {
        $extension = $payload['stored_ext'] ?? null;
        $key = CashFileStorage::storageKey($this->fileHash($payload), is_string($extension) ? $extension : '');

        return $this->storage->exists($key) ? $key : throw CashImportStateException::lost('Файл импорта не найден. Загрузите файл заново.');
    }

    /**
     * Колонки с формы: пустое — null, при колонке прихода или расхода «Сумма» не используется.
     *
     * @param array<array-key, mixed> $input
     *
     * @return array<string, string|null>
     */
    public function mapping(array $input): array
    {
        $this->mappingValidator->validate($input);
        $mapping = [];
        foreach (CashFileMappingValidator::FIELDS as $field) {
            $value = $input[$field] ?? null;
            $mapping[$field] = is_string($value) && '' !== trim($value) ? trim($value) : null;
        }
        if (null !== $mapping['inflow'] || null !== $mapping['outflow']) {
            $mapping['amount'] = null;
        }

        return $mapping;
    }

    /**
     * Новые колонки снимают план и согласие на обновления, даже если совпали с прежними.
     *
     * @param array<string, string|null> $mapping
     */
    public function saveMapping(SessionInterface $session, CashImportSessionState $state, array $mapping): void
    {
        $payload = ['mapping' => $mapping] + $state->payload;
        unset($payload['committed_job_id']);
        $this->invalidatePlan($session, $payload);
    }

    /** @param array<string, mixed> $payload */
    public function invalidatePlan(SessionInterface $session, array $payload): void
    {
        unset($payload['description_plan'], $payload['description_context'], $payload['selected_descriptions'], $payload['description_filter']);
        $session->set(self::SESSION_KEY, $payload);
    }

    /**
     * План текущего файла: готовый или новый. `$planId` — план с экрана: другой сейчас — отказ.
     *
     * @return array{payload: array<string, mixed>, plan: Plan}
     */
    public function plan(SessionInterface $session, Company $company, ?UserInterface $user, ?string $planId = null): array
    {
        $state = $this->state($session, $company);
        $payload = $state->payload;
        if (is_string($payload['committed_job_id'] ?? null)) {
            throw CashImportStateException::started();
        }
        $mapping = $payload['mapping'] ?? null;
        if (!is_array($mapping) || [] === $mapping) {
            throw CashImportStateException::mappingRequired();
        }
        $storedPlan = is_string($payload['description_plan'] ?? null) ? $payload['description_plan'] : null;
        if (null !== $planId && $planId !== $storedPlan) {
            throw CashImportStateException::changed();
        }
        $storageKey = $this->storageKey($payload);
        try {
            $prepared = ($this->prepareImport)($state->account, $this->fileHash($payload), $storageKey, $mapping, $this->actorId($user), is_string($payload['description_context'] ?? null) ? $payload['description_context'] : null, $storedPlan);
        } catch (InvalidCashFileMappingException $exception) {
            throw CashImportStateException::mappingRequired($exception->getMessage(), $exception);
        } catch (\DomainException $exception) {
            $this->invalidatePlan($session, $payload);
            if ($exception->getPrevious() instanceof \JsonException) {
                throw CashImportStateException::lost('Файл содержит некорректный текст. Проверьте кодировку UTF-8 и загрузите его заново.', $exception);
            }
            throw CashImportStateException::changed('План импорта устарел или повреждён. Проверьте новый план и повторно выберите обновления.', $exception);
        } catch (ObjectStorageException $exception) {
            $this->invalidatePlan($session, $payload);
            throw CashImportStateException::lost('Не удалось прочитать или сохранить план импорта. Загрузите файл заново.', $exception);
        }
        $payload['description_plan'] = $prepared['hash'];
        $payload['description_context'] = $prepared['context'];
        if ($prepared['changed'] || !is_array($payload['selected_descriptions'] ?? null)) {
            $payload['selected_descriptions'] = [];
        }
        // Сессия не блокируется, и одновременное чтение может вернуть в неё прежний выбор: экран присылает
        // свои отметки ещё раз при запуске.
        if ($payload !== $state->payload) {
            $session->set(self::SESSION_KEY, $payload);
        }

        return ['payload' => $payload, 'plan' => $prepared['plan']];
    }
}
