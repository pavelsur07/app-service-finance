<?php

declare(strict_types=1);

use App\Balance\Application\ProcessAccrualAction;
use App\Kernel;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env', 'test');
[, $name, $company, $source] = $argv;
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$container->get(Connection::class)->executeStatement("SELECT set_config('application_name', ?, false)", [$name]);
echo "ready\n";
$container->get(ProcessAccrualAction::class)($company, $source);
$kernel->shutdown();
