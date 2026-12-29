<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Finance\Enum\PLDocumentSource;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Страницы документа ОПиУ — оболочка острова: чужое и удалённое не открывается, право записи решает сервер. */
final class DocumentPageShellTest extends WebTestCaseBase
{
    use DocumentListFixturesTrait;

    private EntityManagerInterface $em;
    private Company $company;
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->em = $this->em();
        $this->company = $this->persistCompany(88);
        $owner = $this->company->getUser();
        self::assertInstanceOf(User::class, $owner);
        $this->login($owner);
    }

    public function testEachPageMountsTheIsland(): void
    {
        $id = $this->persistDocument('A-1')->getId();
        foreach (['/documents/new' => ['new', null, 'Новый документ ОПиУ'], "/documents/$id" => ['show', $id, 'Документ ОПиУ № A-1'], "/documents/$id/edit" => ['edit', $id, 'Документ ОПиУ № A-1'], "/documents/$id/copy" => ['copy', $id, 'Копия документа ОПиУ']] as $url => [$page, $expectedId, $title]) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $island = $crawler->filter('[data-island="finance-document"]');
            self::assertSame($page, $island->attr('data-page'));
            $props = json_decode((string) $island->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame([$expectedId, true], [$props['id'], $props['canWrite']]);
            self::assertNotSame('', $props['csrfToken']);
            self::assertStringContainsString($title, $crawler->filter('title')->text());
        }
    }

    public function testForeignAndDeletedDocumentsAreNotFound(): void
    {
        $foreign = $this->persistDocument('FOREIGN', company: $this->persistCompany(89));
        $deleted = $this->persistDocument('DELETED');
        $deleted->markDeleted(null, 'test');
        $this->em->flush();

        foreach ([$foreign->getId(), $deleted->getId()] as $id) {
            foreach (['', '/edit', '/copy', '/json'] as $suffix) {
                $this->client->request('GET', "/documents/$id$suffix");
                self::assertResponseStatusCodeSame(404, $suffix);
            }
        }
        $this->client->request('GET', '/documents/not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('managedSources')]
    public function testDocumentsManagedElsewhereOpenOnlyForReading(PLDocumentSource $source): void
    {
        $document = $this->persistDocument('MANAGED');
        $document->setSource($source);
        $this->em->flush();

        foreach (['' => 200, '/json' => 200, '/edit' => 403, '/copy' => 403] as $suffix => $status) {
            $this->client->request('GET', '/documents/'.$document->getId().$suffix);
            self::assertResponseStatusCodeSame($status, $suffix);
        }
    }

    /** @return iterable<string, array{PLDocumentSource}> */
    public static function managedSources(): iterable
    {
        yield 'сделка' => [PLDocumentSource::DEALS];
        yield 'зарплата' => [PLDocumentSource::PAYROLL];
    }

    #[DataProvider('accessLevels')]
    public function testAccessLevelDecides(AccessLevel $level, int $status): void
    {
        $id = $this->persistDocument('READ')->getId();
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Finance', [Module::FINANCE->value => $level->value], $this->company);
        foreach ([$member, $role, CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($this->company)->withUser($member)->withAccessRole($role)->build()] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->login($member);

        foreach (['', '/edit', '/json'] as $suffix) {
            $crawler = $this->client->request('GET', "/documents/$id$suffix");
            self::assertResponseStatusCodeSame($status, $suffix);
            if (200 === $status && '/json' !== $suffix) {
                self::assertFalse(json_decode((string) $crawler->filter('[data-island="finance-document"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR)['canWrite']);
            }
        }
    }

    /** @return iterable<string, array{AccessLevel, int}> */
    public static function accessLevels(): iterable
    {
        yield 'чтение' => [AccessLevel::READ, 200];
        yield 'нет доступа' => [AccessLevel::NONE, 403];
    }

    private function login(User $user): void
    {
        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }
}
