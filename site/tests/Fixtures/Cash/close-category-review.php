<?php

declare(strict_types=1);

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 3).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 3).'/.env');
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
[, $companyId, $userId, $reviewId, $monthKey] = $argv;
$container->get(EntityManagerInterface::class)->getConnection()->fetchOne(
    "SELECT set_config('application_name', ?, false)", ['category-review-'.$reviewId],
);
echo "ready\n";
flush();
try {
    $container->get(CloseCashCategoryReviewAction::class)($companyId, $reviewId, CashCategoryReviewMonth::fromKey($monthKey, new DateTimeImmutable()) ?? throw new RuntimeException('month'), $userId);
    echo "closed\n";
} catch (CashCategoryReviewStateException $exception) {
    echo $exception->getMessage()."\n";
} finally {
    $kernel->shutdown();
}
