<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CompanyModules;
use App\OneC\Entity\OneCConnection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final readonly class HandshakeAction
{
    /** Глубина выгрузки открытых счетов вне периода, контракт v1 «Открытые счета вне периода». */
    public const OPEN_OUTSIDE_PERIOD_MONTHS = 12;

    public function __construct(
        private CompanyModules $modules,
        private EntityManagerInterface $em,
        private ConfigurationSupport $support,
        private CompanyFacade $companies,
        private ClockInterface $clock,
        private RateLimiterFactory $onecHandshakeLimiter,
    ) {
    }

    /** @return array<string, mixed> */
    public function __invoke(#[\SensitiveParameter] string $token, string $json): array
    {
        $hash = hash('sha256', $token);
        $credentials = $this->em->getConnection()->fetchAssociative('SELECT id, company_id, status FROM onec_connection WHERE token_hash = ?', [$hash]);
        if (false === $credentials) {
            throw new \DomainException('Неверный токен подключения.', 401);
        }
        if ('disabled' === $credentials['status'] || \in_array(CompanyModule::ONEC->value, $this->modules->disabled($credentials['company_id']), true)) {
            throw new \DomainException('Подключение отключено.', 403);
        }
        if (!$this->onecHandshakeLimiter->create($credentials['id'])->consume()->isAccepted()) {
            throw new \DomainException('Повторите рукопожатие через минуту.', 429);
        }
        $snapshot = HandshakeSnapshot::parse($json);

        // Во время разбора токен могли отозвать или перевыпустить.
        return $this->em->wrapInTransaction(function () use ($hash, $snapshot): array {
            $connection = $this->em->createQueryBuilder()
                ->select('c')->from(OneCConnection::class, 'c')
                ->where('c.tokenHash = :hash')->setParameter('hash', $hash)
                ->getQuery()->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult();
            if (!$connection instanceof OneCConnection) {
                throw new \DomainException('Неверный токен подключения.', 401);
            }
            if ('disabled' === $connection->status) {
                throw new \DomainException('Подключение отключено.', 403);
            }
            $now = $this->clock->now();
            $support = $this->support->evaluate($snapshot);
            $versions = $snapshot->versions;
            $settings = ['open_outside_period_months' => self::OPEN_OUTSIDE_PERIOD_MONTHS];
            if (isset($versions['statement_schema_version']) && 'unsupported' !== $support['level']) {
                $settings['statement_schema_version'] = $versions['statement_schema_version'];
                if (!$this->support->supportsLegacy($snapshot)) {
                    $versions['statements_only'] = '2.0';
                }
            }
            if ($connection->reconcileEnabled && 'unsupported' !== $support['level']) {
                $settings['statement_sync_modes'] = ['append_only', 'reconcile_v1'];
                $versions['statement_sync_mode'] = 'reconcile_v1';
            }
            $connection->handshake($snapshot->baseId, $versions, 'unsupported' !== $support['level'], $now);
            $this->em->flush();
            $organizations = $this->syncOrganizations($connection, $snapshot);

            return [
                'connection_id' => $connection->id,
                'status' => $connection->status,
                'server_time' => $now->format(\DATE_ATOM),
                'support' => $support,
                'organizations' => $organizations,
                'messages' => [],
                'settings' => $settings,
            ];
        });
    }

    /** @return list<array{guid: string, mapped: bool, company_name: ?string, export_allowed: bool}> */
    private function syncOrganizations(OneCConnection $connection, HandshakeSnapshot $snapshot): array
    {
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE onec_organization SET present = FALSE WHERE connection_id = ? AND present', [$connection->id]);
        $rows = $db->fetchAllAssociative(<<<'SQL'
            INSERT INTO onec_organization (connection_id, guid, name, inn, kpp, present, enabled, export_allowed)
            SELECT :id, guid, name, inn, kpp, TRUE, FALSE, FALSE FROM jsonb_to_recordset(CAST(:organizations AS jsonb))
                AS org(guid uuid, name text, inn text, kpp text)
            ON CONFLICT (connection_id, guid) DO UPDATE SET
                name = EXCLUDED.name, inn = EXCLUDED.inn, kpp = EXCLUDED.kpp, present = TRUE
            RETURNING guid, enabled, export_allowed
            SQL, ['id' => $connection->id, 'organizations' => json_encode($snapshot->organizations, \JSON_THROW_ON_ERROR)]);
        $this->syncAccounts($connection, $snapshot);
        // Организация привязывается только к компании своего подключения; имя чужих компаний не раскрывается.
        $name = null;
        if (\in_array(true, array_column($rows, 'enabled'), true)) {
            $company = $this->companies->findById($connection->companyId);
            $name = null === $company || $company->isDeletionRequested() ? null : (string) $company->getName();
        }

        return array_map(static function (array $row) use ($name): array {
            $mapped = $row['enabled'] && null !== $name;

            return ['guid' => (string) $row['guid'], 'mapped' => $mapped, 'company_name' => $mapped ? $name : null, 'export_allowed' => (bool) $row['export_allowed']];
        }, $rows);
    }

    private function syncAccounts(OneCConnection $connection, HandshakeSnapshot $snapshot): void
    {
        $db = $this->em->getConnection();
        $params = ['id' => $connection->id, 'orgs' => json_encode($snapshot->organizations, \JSON_THROW_ON_ERROR)];
        // Отсутствие bank_accounts в старой обработке сохраняет список. [] снимает present.
        $db->executeStatement(<<<'SQL'
            UPDATE onec_bank_account a SET present = FALSE
            WHERE a.connection_id = :id AND a.present AND NOT EXISTS (
                SELECT 1 FROM jsonb_to_recordset(CAST(:orgs AS jsonb)) o(guid uuid, bank_accounts jsonb)
                WHERE o.guid = a.organization_guid AND o.bank_accounts IS NULL
            )
            SQL, $params);
        $written = $db->fetchFirstColumn(<<<'SQL'
            INSERT INTO onec_bank_account AS a (connection_id, guid, organization_guid, number, bik, bank_name, currency, present)
            SELECT :id, b.guid, o.guid, b.number, b.bik, b.bank_name, b.currency, TRUE
            FROM jsonb_to_recordset(CAST(:orgs AS jsonb)) o(guid uuid, bank_accounts jsonb)
            CROSS JOIN LATERAL jsonb_to_recordset(o.bank_accounts) b(guid uuid, number text, bik text, bank_name text, currency text)
            ON CONFLICT (connection_id, guid) DO UPDATE SET
                organization_guid = EXCLUDED.organization_guid, number = EXCLUDED.number, bik = EXCLUDED.bik, bank_name = EXCLUDED.bank_name,
                currency = EXCLUDED.currency, present = TRUE
            WHERE a.money_account_id IS NULL OR
                (a.organization_guid = EXCLUDED.organization_guid AND a.number = EXCLUDED.number AND a.currency = EXCLUDED.currency)
            RETURNING guid
            SQL, $params);
        $accepted = array_flip($written);
        foreach ($snapshot->organizations as $organization) {
            foreach ($organization['bank_accounts'] ?? [] as $account) {
                if (!isset($accepted[$account['guid']])) {
                    throw new \InvalidArgumentException(sprintf('Изменились реквизиты привязанного счёта %s. Проверьте и снимите привязку перед повтором.', $account['guid']));
                }
            }
        }
    }
}
