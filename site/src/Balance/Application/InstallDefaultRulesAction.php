<?php

declare(strict_types=1);

namespace App\Balance\Application;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Правила шаблона профиля новой компании. Автопроведение и начисления не включаются: это решает владелец.
 * Ставит один раз: у компании с любыми настройками, даже с очищенными правилами, ничего не меняет.
 */
final readonly class InstallDefaultRulesAction
{
    public function __construct(private EntityManagerInterface $em, private Connection $db, private CashPresetCatalog $catalog)
    {
    }

    /** @return int число поставленных правил */
    public function __invoke(string $companyId): int
    {
        return $this->db->transactional(function () use ($companyId): int {
            $bookId = $this->db->fetchOne('SELECT id FROM balance_books WHERE company_id=? AND cash_settings IS NULL FOR UPDATE', [$companyId]);
            if (false === $bookId) {
                return 0;
            }
            // Шаблон читает базу через SQL, а ядро статей ДДС оставляет запись вызывающей транзакции.
            $this->em->flush();
            $rules = $this->catalog->build($companyId, CashPreset::DEFAULT_CURRENCY)['suggestions'] + $this->catalog->accruals($companyId)['suggestions'];
            if ([] === $rules) {
                return 0;
            }
            $settings = ['owner' => null, 'rules' => $rules, 'revision' => 1, 'presetVersion' => CashPreset::VERSION, 'presetKeys' => array_keys($rules), 'installed' => array_keys($rules)];
            $this->db->update('balance_books', ['cash_settings' => json_encode($settings, \JSON_THROW_ON_ERROR)], ['company_id' => $companyId]);
            $this->db->insert('balance_audit_events', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'book', 'object_id' => $bookId,
                'author_id' => null, 'action' => 'cash_settings', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'changes' => json_encode(['revision' => 1, 'batch' => 'default', 'presetVersion' => CashPreset::VERSION, 'before' => ['owner' => null, 'rules' => []], 'after' => ['owner' => null, 'rules' => $rules]], \JSON_THROW_ON_ERROR),
            ]);

            return \count($rules);
        });
    }
}
