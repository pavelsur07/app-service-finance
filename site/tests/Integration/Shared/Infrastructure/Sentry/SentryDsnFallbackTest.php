<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Infrastructure\Sentry;

use Sentry\Options;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Scheduler не видит `SENTRY_DSN`: supercronic читает эту переменную сам и шлёт
 * в GlitchTip каждый крон с ненулевым кодом выхода одной общей карточкой
 * («error running command: exit status 1»), дублируя ошибки самих команд.
 * PHP-командам scheduler DSN приходит как `CRON_SENTRY_DSN`.
 */
final class SentryDsnFallbackTest extends KernelTestCase
{
    private const DSN = 'https://public@glitchtip.example.test/7';
    private const CRON_DSN = 'https://cron@glitchtip.example.test/8';

    /** @var array<string, array{server: mixed, env: mixed, getenv: string|false}> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            $this->restore($name, $value);
        }
        $this->saved = [];

        parent::tearDown();
    }

    public function testCronDsnIsUsedWhenSentryDsnIsEmpty(): void
    {
        $this->setEnv('SENTRY_DSN', '');
        $this->setEnv('CRON_SENTRY_DSN', self::CRON_DSN);

        self::assertSame(self::CRON_DSN, (string) $this->options()->getDsn());
    }

    public function testSentryDsnWinsOverCronDsn(): void
    {
        $this->setEnv('SENTRY_DSN', self::DSN);
        $this->setEnv('CRON_SENTRY_DSN', self::CRON_DSN);

        self::assertSame(self::DSN, (string) $this->options()->getDsn());
    }

    public function testNoDsnWhenBothAreEmpty(): void
    {
        $this->setEnv('SENTRY_DSN', '');
        $this->setEnv('CRON_SENTRY_DSN', null);

        self::assertNull($this->options()->getDsn());
    }

    private function options(): Options
    {
        self::bootKernel();

        return self::getContainer()->get('sentry.client.options');
    }

    private function setEnv(string $name, ?string $value): void
    {
        if (!\array_key_exists($name, $this->saved)) {
            $this->saved[$name] = ['server' => $_SERVER[$name] ?? null, 'env' => $_ENV[$name] ?? null, 'getenv' => getenv($name)];
        }

        if (null === $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            return;
        }

        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv($name.'='.$value);
    }

    /**
     * @param array{server: mixed, env: mixed, getenv: string|false} $value
     */
    private function restore(string $name, array $value): void
    {
        if (null === $value['server']) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $value['server'];
        }

        if (null === $value['env']) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $value['env'];
        }

        putenv(false === $value['getenv'] ? $name : $name.'='.$value['getenv']);
    }
}
