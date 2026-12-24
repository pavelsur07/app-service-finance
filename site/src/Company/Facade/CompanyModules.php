<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Enum\CompanyModule;
use App\Company\Event\CompanyModuleChanged;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CompanyModules
{
    public function __construct(private Connection $db, private EventDispatcherInterface $events)
    {
    }

    /** @return list<string> */
    public function disabled(string $companyId): array
    {
        return $this->db->fetchFirstColumn('SELECT module_code FROM company_disabled_modules WHERE company_id = ? ORDER BY module_code', [$companyId]);
    }

    /** @param list<string> $disabled */
    public function replace(string $companyId, array $disabled, string $actorId): void
    {
        $this->db->transactional(function () use ($companyId, $disabled, $actorId): void {
            if (!$this->db->fetchOne('SELECT id FROM companies WHERE id = ? AND deletion_requested_at IS NULL FOR UPDATE', [$companyId])) {
                throw new \DomainException('Кабинет недоступен.');
            }
            $current = $this->disabled($companyId);
            foreach (array_diff(array_unique($disabled), $current) as $code) {
                $this->db->insert('company_disabled_modules', [
                    'id' => Uuid::uuid7()->toString(),
                    'company_id' => $companyId,
                    'module_code' => CompanyModule::from($code)->value,
                    'disabled_by' => $actorId,
                ]);
                $this->events->dispatch(new CompanyModuleChanged($companyId, CompanyModule::from($code), false));
            }
            foreach (array_diff($current, $disabled) as $code) {
                $this->db->delete('company_disabled_modules', ['company_id' => $companyId, 'module_code' => $code]);
                $this->events->dispatch(new CompanyModuleChanged($companyId, CompanyModule::from($code), true));
            }
        });
    }
}
