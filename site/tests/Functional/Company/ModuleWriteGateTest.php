<?php

declare(strict_types=1);

namespace App\Tests\Functional\Company;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Marketplace\Controller\CostCategoryDeleteController;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Write-гейты Stage 3 по HTTP, по одному репрезентативному эндпоинту на группу.
 *
 * Матрица на каждую группу:
 * - `read`  → GET 200, POST 403 (изолирует именно write-гейт: read-гейт подписчика пропускает);
 * - `write` → POST проходит гейт;
 * - пустой шаблон → GET 403 уже на чтении.
 *
 * Роль всегда получает `<module>:read`, иначе POST отклонил бы read-гейт подписчика и тест
 * остался бы зелёным даже без write-гейта.
 *
 * Проверяется и то, что гейт срабатывает раньше обработки формы и CSRF: POST без тела
 * обязан дать 403, а не 422 и не 500.
 *
 * Эндпоинт, который проверяет CSRF раньше входных данных, получает валидный токен (4-й
 * элемент провайдера): иначе 403 от CSRF неотличим от 403 гейта, и `write` не пройдёт,
 * а `read` останется зелёным даже без гейта.
 */
final class ModuleWriteGateTest extends WebTestCaseBase
{
    /**
     * @return iterable<string, array{0: Module, 1: string, 2: string, 3?: string}>
     */
    public static function moduleGateProvider(): iterable
    {
        yield 'finance' => [Module::FINANCE, '/counterparties/', '/api/counterparties', 'counterparties_api'];
        yield 'deals' => [Module::DEALS, '/deals', '/api/deals', 'deals_api'];
        yield 'catalog' => [Module::CATALOG, '/catalog/products', '/catalog/products/new'];
        yield 'admin' => [Module::ADMIN, '/integrations/telegram', '/integrations/telegram/generate-link'];
        yield 'marketplace' => [
            Module::MARKETPLACE,
            '/marketplace',
            '/marketplace/cost-pl-mapping/00000000-0000-7000-8000-000000000000/delete-category',
            CostCategoryDeleteController::CSRF_TOKEN_ID,
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('moduleGateProvider')]
    public function testReadOnlyRoleReadsButCannotWrite(Module $module, string $readUrl, string $writeUrl, ?string $csrfTokenId = null): void
    {
        $client = static::createClient();

        [$company, $memberUser] = $this->seedMemberWithPermissions(
            $module->value.'-read',
            [$module->value => AccessLevel::READ->value],
        );

        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $client->request('GET', $readUrl);
        self::assertResponseIsSuccessful();

        $this->postWrite($client, $writeUrl, $csrfTokenId);
        self::assertResponseStatusCodeSame(403);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('moduleGateProvider')]
    public function testWriteRolePassesTheGate(Module $module, string $readUrl, string $writeUrl, ?string $csrfTokenId = null): void
    {
        $client = static::createClient();

        [$company, $memberUser] = $this->seedMemberWithPermissions(
            $module->value.'-write',
            [$module->value => AccessLevel::WRITE->value],
        );

        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $this->postWrite($client, $writeUrl, $csrfTokenId);

        // Гейт пропустил: дальше может быть невалидная форма (200), редирект или ошибка CSRF,
        // но не 403. Отдельно исключаем 5xx — иначе сломанный endpoint формально прошёл бы тест.
        $status = $client->getResponse()->getStatusCode();
        self::assertNotSame(403, $status);
        self::assertLessThan(500, $status, 'write-endpoint не должен падать: статус '.$status);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('moduleGateProvider')]
    public function testEmptyPermissionsRoleIsDeniedEvenOnRead(Module $module, string $readUrl, string $writeUrl, ?string $csrfTokenId = null): void
    {
        $client = static::createClient();

        [$company, $memberUser] = $this->seedMemberWithPermissions($module->value.'-none', []);

        $client->loginUser($memberUser);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $client->request('GET', $readUrl);
        self::assertResponseStatusCodeSame(403);

        $this->postWrite($client, $writeUrl, $csrfTokenId);
        self::assertResponseStatusCodeSame(403);
    }

    private function postWrite(KernelBrowser $client, string $writeUrl, ?string $csrfTokenId): void
    {
        if (null !== $csrfTokenId && str_starts_with($writeUrl, '/api/')) {
            $client->jsonRequest('POST', $writeUrl, [], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, $csrfTokenId)]);

            return;
        }
        $body = null === $csrfTokenId ? [] : ['_token' => $this->csrfToken($client, $csrfTokenId)];
        $client->request('POST', $writeUrl, $body);
    }

    /**
     * @param array<string, string> $permissions
     *
     * @return array{0: Company, 1: User}
     */
    private function seedMemberWithPermissions(string $slug, array $permissions): array
    {
        $owner = UserBuilder::aUser()
            ->withEmail(sprintf('write-gate-owner-%s@example.test', $slug))
            ->withRoles(['ROLE_COMPANY_OWNER'])
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withOwner($owner)
            ->withName('Write Gate Company')
            ->build();

        $role = new CompanyRole(
            '77777777-7777-4777-8777-777777777777',
            'Шаблон '.$slug,
            $permissions,
            $company,
        );

        $memberUser = UserBuilder::aUser()
            ->withIndex(2)
            ->withEmail(sprintf('write-gate-member-%s@example.test', $slug))
            ->withRoles(['ROLE_COMPANY_USER'])
            ->build();
        $member = CompanyMemberBuilder::aMember()
            ->withCompany($company)
            ->withUser($memberUser)
            ->withRole(CompanyMember::ROLE_OPERATOR)
            ->withStatus(CompanyMember::STATUS_ACTIVE)
            ->withAccessRole($role)
            ->build();

        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->persist($role);
        $em->persist($memberUser);
        $em->persist($member);
        $em->flush();

        return [$company, $memberUser];
    }
}
