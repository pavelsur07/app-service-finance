<?php

declare(strict_types=1);

namespace App\Tests\Support\Cash;

use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Запросы к `/api/cash/import/*` с токеном `cash_api`; подключать к WebTestCaseBase. */
trait CashImportApi
{
    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function api(KernelBrowser $client, string $method, string $url, ?array $body = null): array
    {
        $server = 'GET' === $method ? [] : ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        $client->jsonRequest($method, $url, $body ?? [], $server);
        $content = (string) $client->getResponse()->getContent();
        $decoded = '' === $content || 204 === $client->getResponse()->getStatusCode() ? [] : json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function ok(KernelBrowser $client, string $method, string $url, ?array $body = null): array
    {
        $data = $this->api($client, $method, $url, $body);
        self::assertLessThan(300, $client->getResponse()->getStatusCode(), (string) json_encode($data, \JSON_UNESCAPED_UNICODE));

        return $data;
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function fails(KernelBrowser $client, int $status, string $code, string $method, string $url, ?array $body = null): array
    {
        $data = $this->api($client, $method, $url, $body);
        self::assertSame([$status, $code], [$client->getResponse()->getStatusCode(), $data['error']['code'] ?? null], (string) json_encode($data, \JSON_UNESCAPED_UNICODE));

        return $data['error'];
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array{code: string, message: string}|null
     */
    private function uploadImport(KernelBrowser $client, string $url, \Symfony\Component\HttpFoundation\File\UploadedFile $file, array $fields = []): ?array
    {
        $client->request('POST', $url, $fields, ['import_file' => $file], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        $content = (string) $client->getResponse()->getContent();
        if (204 === $client->getResponse()->getStatusCode()) {
            return null;
        }

        $error = json_decode($content, true, 512, \JSON_THROW_ON_ERROR)['error'] ?? null;
        self::assertIsArray($error, $content);
        self::assertIsString($error['code'] ?? null);
        self::assertIsString($error['message'] ?? null);

        return $error;
    }
}
