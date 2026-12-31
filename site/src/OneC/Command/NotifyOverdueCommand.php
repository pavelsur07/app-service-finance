<?php

declare(strict_types=1);

namespace App\OneC\Command;

use App\Company\Facade\CompanyFacade;
use App\Notification\DTO\EmailMessage;
use App\Notification\DTO\NotificationContext;
use App\Notification\Service\NotificationRouter;
use App\OneC\Infrastructure\Query\ExchangeQuery;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:onec:notify-overdue', description: 'Предупредить владельцев о пропуске обмена с 1С')]
final class NotifyOverdueCommand extends Command
{
    public function __construct(private readonly Connection $db, private readonly CompanyFacade $companies, private readonly NotificationRouter $notifications)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $condition = ExchangeQuery::OVERDUE;
        $incidents = $this->db->fetchAllAssociative(<<<SQL
            SELECT c.company_id, e.connection_id, e.organization_guid, e.kind, o.name, GREATEST(e.enabled_at, e.success_at) AS since
            FROM onec_exchange e JOIN onec_connection c ON c.id = e.connection_id
            JOIN onec_organization o ON o.connection_id = c.id AND o.guid = e.organization_guid
            WHERE $condition AND e.notified_at IS NULL ORDER BY since LIMIT 200
            SQL);
        $failed = false;
        foreach ($incidents as $item) {
            $company = $item['company_id'];
            $email = $this->companies->findById($company)?->getUser()?->getEmail();
            if (!$email) {
                continue;
            }
            $params = [$company, $item['connection_id'], $item['organization_guid'], $item['kind'], $item['since']];
            // Roll back the claim if the worker exits before delivery.
            $sent = $this->db->transactional(function () use ($condition, $params, $item, $email, $company): bool {
                $claimed = $this->db->fetchOne(<<<SQL
                    UPDATE onec_exchange e SET notified_at = clock_timestamp()
                    FROM onec_connection c JOIN onec_organization o ON o.connection_id = c.id
                    WHERE c.id = e.connection_id AND o.guid = e.organization_guid
                      AND c.company_id = ? AND e.connection_id = ? AND e.organization_guid = ? AND e.kind = ?
                      AND GREATEST(e.enabled_at, e.success_at) = ? AND e.notified_at IS NULL AND $condition
                    RETURNING e.notified_at
                SQL, $params);
                if (false === $claimed) {
                    return true;
                }
                $kind = 'invoices' === $item['kind'] ? 'счета покупателям' : 'банковские выписки';
                $text = sprintf('Более 24 часов нет успешного обмена с 1С для организации «%s» (%s). Откройте карточку подключения и проверьте историю пакетов.', $item['name'], $kind);
                try {
                    $sent = $this->notifications->send('email', new EmailMessage($email, 'Проверьте обмен с 1С', 'notifications/email/default.html.twig', vars: ['message' => $text]),
                        new NotificationContext(companyId: $company, idempotencyKey: hash('sha256', implode(':', $params))));
                } catch (\Throwable) {
                    $sent = false;
                }
                if (!$sent) {
                    $this->db->executeStatement('UPDATE onec_exchange SET notified_at = NULL WHERE connection_id = ? AND organization_guid = ? AND kind = ? AND notified_at = ?',
                        [$item['connection_id'], $item['organization_guid'], $item['kind'], $claimed]);
                }

                return $sent;
            });
            $failed = $failed || !$sent;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
