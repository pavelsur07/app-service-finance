<?php

declare(strict_types=1);

namespace App\Tests\Unit\OneC;

use App\OneC\Message\ImportPackage;
use App\OneC\MessageHandler\ImportFailureSubscriber;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class ImportFailureSubscriberTest extends TestCase
{
    public function testDatabaseOutageDoesNotInterruptFailureHandling(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('executeStatement')->willThrowException(new \RuntimeException('private data'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::anything(), ['connection_id' => 'connection', 'package_id' => 'package']);
        $event = new WorkerMessageFailedEvent(new Envelope(new ImportPackage('company', 'connection', 'package')), 'async_pipeline', new \RuntimeException());
        (new ImportFailureSubscriber($db, $logger))->onFailure($event);
    }
}
