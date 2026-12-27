<?php

declare(strict_types=1);

// Второй пользователь или вкладка для CashAssignmentRaceTest: подтверждает или отменяет пакет в своём процессе.
require dirname(__DIR__, 3).'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
$kernel = new App\Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$em = $container->get(Doctrine\ORM\EntityManagerInterface::class);
$em->getConnection()->fetchOne("SELECT set_config('application_name', ?, false)", [(string) getenv('RACE_NAME')]);
$company = $em->find(App\Company\Entity\Company::class, (string) getenv('RACE_COMPANY'));
assert($company instanceof App\Company\Entity\Company);
[$actor, $batch] = [(string) getenv('RACE_ACTOR'), (string) getenv('RACE_BATCH')];
try {
    $result = 'undo' === getenv('RACE_OPERATION')
        ? $container->get(App\Cash\Application\Transaction\UndoCashAssignmentAction::class)($company, $actor, $batch)
        : $container->get(App\Cash\Application\Transaction\ConfirmCashAssignmentAction::class)($company, $actor, $batch, (string) getenv('RACE_KEY'), explode(',', (string) getenv('RACE_IDS')));
    echo json_encode(['result' => 'done', 'count' => $result['count']]);
} catch (App\Cash\Exception\CashAssignmentConflictException $e) {
    echo json_encode(['result' => 'conflict', 'fields' => array_keys($e->fields())]);
}
$kernel->shutdown();
