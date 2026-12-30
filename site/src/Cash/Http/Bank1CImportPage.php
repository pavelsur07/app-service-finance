<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Exception\CashImportStateException;
use App\Cash\Exception\InvalidCashImportFileException;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Service\Accounts\AccountMasker;
use App\Cash\Service\Import\ClientBank1CImportService;
use App\Company\Entity\Company;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class Bank1CImportPage
{
    public const string SESSION_KEY = 'bank1c_import';

    public function __construct(
        private ClientBank1CImportService $normalizer,
        private MoneyAccountRepository $accounts,
        private AccountMasker $accountMasker,
        private CashImportSession $importSession,
    ) {
    }

    /**
     * Разобранная выписка для сессии: счёт определяется по самой выписке.
     *
     * @return array<string, mixed>
     */
    public function parse(Company $company, string $path, string $fileName): array
    {
        $raw = is_file($path) ? file_get_contents($path) : false;
        if (false === $raw) {
            throw new InvalidCashImportFileException('Не удалось прочитать файл импорта.');
        }
        $parsed = $this->normalizer->parseHeaderAndDocuments($this->normalizer->normalizeEncoding($raw));
        $header = $parsed['header'];
        $statementAccount = is_string($header['РасчСчет'] ?? null) ? trim($header['РасчСчет']) : '';
        if ('' === $statementAccount) {
            throw new InvalidCashImportFileException('В выписке не указан расчётный счёт.');
        }
        $account = $this->accounts->findOneByCompanyAndAccountNumber($company, $statementAccount)
            ?? throw new InvalidCashImportFileException(sprintf('Для выписки не найден активный счёт %s.', $this->accountMasker->mask($statementAccount) ?? $statementAccount));
        $preview = $this->normalizer->buildPreview(is_array($parsed['documents']) ? $parsed['documents'] : [], $statementAccount);
        foreach ($preview as &$row) {
            foreach (['payerAccount', 'receiverAccount'] as $field) {
                if (is_array($row) && isset($row[$field])) {
                    $row[$field] = $this->sanitizeAccountForView(is_string($row[$field]) ? $row[$field] : null);
                }
            }
        }
        unset($row);

        return [
            'company_id' => (string) $company->getId(),
            'file_name' => $fileName,
            'account_id' => $account->getId(),
            'statement_account' => $statementAccount,
            'statement_account_display' => $this->sanitizeAccountForView($statementAccount),
            'statement_period_start' => is_string($header['ДатаНачала'] ?? null) ? $header['ДатаНачала'] : null,
            'statement_period_end' => is_string($header['ДатаКонца'] ?? null) ? $header['ДатаКонца'] : null,
            'preview' => $preview,
        ];
    }

    public function state(SessionInterface $session, Company $company): CashImportSessionState
    {
        return $this->importSession->read($session, $company, self::SESSION_KEY) ?? throw CashImportStateException::lost();
    }

    /** Ключ предпросмотра: браузер возвращает его при импорте, чтобы не записать выписку из другой вкладки. */
    public function previewId(CashImportSessionState $state): string
    {
        return hash('sha256', serialize($state->payload));
    }

    public function generateDownloadName(string $originalFileName): string
    {
        $baseName = pathinfo($originalFileName, \PATHINFO_FILENAME);
        $sanitized = preg_replace('/[^A-Za-z0-9\-_]+/', '_', (string) $baseName);
        if (null === $sanitized || '' === $sanitized) {
            $sanitized = 'bank1c';
        }

        return rtrim($sanitized, '_').'_preview.csv';
    }

    /**
     * Для отображения номеров счетов: убираем мусор, оставляем цифры/пробелы/буллет,
     * схлопываем и делаем компактную маску "4070 28•••• 1479".
     */
    public function sanitizeAccountForView(?string $s): ?string
    {
        if (null === $s) {
            return null;
        }
        $s = $this->normalizer->normalizeWeirdSpaces($s);
        // Оставляем цифры, пробел и "•"
        $s = preg_replace('/[^0-9• ]+/u', '', $s) ?? $s;
        // Схлопываем множественные пробелы
        $s = preg_replace('/\s{2,}/u', ' ', $s) ?? $s;
        // Группы вида "28 • • • • 1479" → "28•••• 1479"
        $s = preg_replace('/(\d+)\s*(?:•\s*){2,}(\d{2,4})/u', '$1•••• $2', $s) ?? $s;

        return trim($s);
    }
}
