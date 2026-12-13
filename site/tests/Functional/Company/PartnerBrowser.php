<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

trait PartnerBrowser
{
    /** @return array<string,mixed> */
    private function cabinet(KernelBrowser $browser): array
    {
        $browser->request('GET', '/api/partners');
        self::assertResponseIsSuccessful();

        return json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    private function command(KernelBrowser $browser, string $op, array $input = []): array
    {
        $token = $this->cabinet($browser)['csrf'];
        $browser->jsonRequest('POST', '/api/partners/'.$op, ['operation' => $op] + $input, ['HTTP_X_CSRF_TOKEN' => $token]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $browser->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function unlock(KernelBrowser $browser): void
    {
        $this->command($browser, 'code');
        $email = self::getMailerMessage();
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $email);
        self::assertSame(1, preg_match('/[0-9]{6}/', (string) $email->getHtmlBody(), $matches));
        $this->command($browser, 'verify', ['code' => $matches[0]]);
        self::assertFalse($this->cabinet($browser)['locked']);
    }
}
