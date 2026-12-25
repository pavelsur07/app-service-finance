<?php

declare(strict_types=1);

require dirname(__DIR__, 3).'/vendor/autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
$kernel = new App\Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$em = $container->get(Doctrine\ORM\EntityManagerInterface::class);
$em->getConnection()->fetchOne("SELECT set_config('application_name', ?, false)", [$argv[1]]);
echo "ready\n";
flush();
echo $container->get(App\Payroll\Application\PayrollAction::class)->change($argv[2], $argv[3], '2026-03', 1, 'post');
