<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Документ ОПиУ для React-острова: варианты формы, чтение, копия, создание и правка. */
final class DocumentCardApiTest extends WebTestCaseBase
{
    use DocumentListFixturesTrait;

    private const string URL = '/api/finance/documents';

    private EntityManagerInterface $em;
    private Company $company;
    private KernelBrowser $client;
    private PLCategory $expense;
    private ProjectDirection $systemProject;
    private FinancialResponsibilityCenter $systemCenter;
    private ProjectDirection $project;
    private FinancialResponsibilityCenter $center;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        $this->em = $this->em();
        $this->company = $this->persistCompany(83);
        $this->expense = $this->persistCategory($this->company, 'Аренда', PLFlow::EXPENSE);
        $companyId = (string) $this->company->getId();
        $this->systemProject = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Общий', ProjectDirection::CODE_GENERAL);
        $this->systemCenter = new FinancialResponsibilityCenter($companyId, FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        $this->project = $this->persistProject($this->company, 'Краснодар');
        $this->center = new FinancialResponsibilityCenter($companyId, 'KRD', 'ЦФО Краснодар');
        foreach ([$this->systemProject, $this->systemCenter, $this->center, new FinancialResponsibilityCenterProject($companyId, $this->systemProject, $this->systemCenter), new FinancialResponsibilityCenterProject($companyId, $this->project, $this->center)] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $owner = $this->company->getUser();
        self::assertInstanceOf(User::class, $owner);
        $this->login($owner);
    }

    public function testAllocationGeneralWithChildrenRemainsAvailable(): void
    {
        $this->project->setParent($this->systemProject);
        $this->em->flush();
        self::assertFalse(array_column($this->get('/form')['projects'], 'disabled', 'id')[$this->systemProject->getId()]);
    }

    public function testAllocationGroupCannotBeInheritedOrChosenInLine(): void
    {
        $this->persistProject($this->company, 'Дочерний')->setParent($this->project);
        $this->em->flush();
        $pair = ['projectDirectionId' => $this->project->getId(), 'responsibilityCenterId' => $this->center->getId()];
        $this->send('POST', '', $this->body(['idempotencyKey' => Uuid::uuid7()->toString()] + $pair), 422);
        $body = $this->body(['idempotencyKey' => Uuid::uuid7()->toString()]);
        $body['operations'][0] = $pair + $body['operations'][0];
        $this->send('POST', '', $body, 422);
        self::assertSame(0, $this->countDocuments());
    }

    public function testAllocationGroupOnlyAllowedOnSameSavedLine(): void
    {
        $this->persistProject($this->company, 'Дочерний')->setParent($this->project);
        $document = $this->persistDocument('OLD', project: $this->project, responsibilityCenterId: $this->center->getId(), operations: [[$this->expense, '250.50', $this->project, $this->center->getId()]]);
        $path = '/'.$document->getId();
        $card = $this->get($path);
        $pair = ['projectDirectionId' => $this->project->getId(), 'responsibilityCenterId' => $this->center->getId()];
        $body = $this->body(['version' => $card['version']] + $pair);
        $body['operations'][0] = ['id' => $card['operations'][0]['id']] + $pair + $body['operations'][0];
        $this->send('PUT', $path, $body, 204);
        $body['version'] = $this->get($path)['version'];
        $body['operations'][] = ['id' => null] + $body['operations'][0];
        $this->send('PUT', $path, $body, 422);
        unset($body['version']);
        $body['operations'] = [$body['operations'][1]];
        $this->send('POST', '', ['sourceId' => $document->getId(), 'idempotencyKey' => Uuid::uuid7()->toString()] + $body, 422);
    }

    public function testNonInputCannotBeAssigned(): void
    {
        $this->expense->setType(\App\Finance\Enum\PLCategoryType::KPI);
        $this->em->flush();
        $response = $this->send('POST', '', $this->body(['idempotencyKey' => Uuid::uuid7()->toString()]), 422);
        self::assertArrayHasKey('operations[0].categoryId', $response['error']['fields']);
        self::assertFalse($this->get('/form')['categories'][0]['selectable']);
    }

    public function testOldSubtotalSurvivesEdit(): void
    {
        $this->expense->setType(\App\Finance\Enum\PLCategoryType::SUBTOTAL);
        $document = $this->persistDocument('OLD', operations: [[$this->expense, '250.50', null, null]]);
        $path = '/'.$document->getId();
        $card = $this->get($path);
        $body = $this->body(['version' => $card['version']]);
        $body['operations'][0]['id'] = $card['operations'][0]['id'];
        $this->send('PUT', $path, $body, 204);
        self::assertSame($this->expense->getId(), $this->get($path)['operations'][0]['category']['id']);
    }

    public function testCreatePickerProject(): void
    {
        $foreign = $this->persistProject($this->persistCompany(84), 'Чужой проект');
        $this->em->flush();
        $data = ['id' => Uuid::uuid7()->toString(), 'name' => 'Новый', 'parentId' => $this->project->getId()];
        $this->client->jsonRequest('POST', '/api/projects', $data);
        self::assertResponseStatusCodeSame(403);
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'projects_api')];
        foreach ([201, 201] as $status) {
            $this->client->jsonRequest('POST', '/api/projects', $data, $headers);
            $created = $this->decode($status);
            self::assertSame($data['id'], $created['id']);
            self::assertFalse($created['parentSelectable']);
        }
        $this->client->jsonRequest('POST', '/api/projects', ['parentId' => $this->systemProject->getId(), 'name' => 'Дочерний', 'id' => Uuid::uuid7()->toString()] + $data, $headers);
        self::assertTrue($this->decode(201)['parentSelectable']);
        $this->client->jsonRequest('POST', '/api/projects', ['parentId' => $foreign->getId(), 'id' => Uuid::uuid7()->toString()] + $data, $headers);
        self::assertResponseStatusCodeSame(422);
    }

    public function testFormReturnsOnlyOwnOptions(): void
    {
        $foreign = $this->persistCompany(84);
        $this->persistCategory($foreign, 'Чужая статья', PLFlow::EXPENSE);
        $this->persistProject($foreign, 'Чужой проект');
        $this->persistCenter($foreign, 'FOREIGN');
        $this->center->archive();
        $this->em->flush();

        $form = $this->get('/form');

        self::assertSame([['id' => $this->expense->getId(), 'name' => 'Аренда', 'level' => 1, 'parentId' => null, 'flow' => 'EXPENSE', 'selectable' => true]], $form['categories']);
        self::assertEqualsCanonicalizing(['Общий', 'Краснодар'], array_column($form['projects'], 'name'));
        self::assertSame([$this->systemCenter->getId()], array_column($form['responsibilityCenters'], 'id'), 'Архивный ЦФО в вариантах не нужен.');
        self::assertContains(['value' => 'OTHER', 'label' => '9. Прочие'], $form['types']);
        self::assertSame((new \DateTimeImmutable())->format('Y-m-d'), $form['defaultDate']);
    }

    public function testCardCarriesBasisRefundAndActions(): void
    {
        $document = $this->persistDocument('BACK', operations: [[$this->expense, '400.00'], [null, '7.00']], currency: 'RUB', date: '2026-11-24', direction: CashDirection::INFLOW);
        $document->setCounterparty($this->persistCounterparty($this->company, 'Арендодатель'));
        $this->em->flush();
        $this->em->clear();

        $card = $this->get('/'.$document->getId());

        self::assertSame(['BACK', '2026-11-24', 'OTHER', 'ACTIVE', true, 'Арендодатель', 'RUB', null], [$card['number'], $card['date'], $card['type'], $card['status'], $card['refund'], $card['counterparty']['name'], $card['currency'], $card['fx']]);
        self::assertSame(['1000.00', '407.00', '593.00', '1000.00', 'INFLOW'], [$card['basis']['amount'], $card['basis']['allocated'], $card['basis']['remaining'], $card['basis']['available'], $card['basis']['direction']]);
        $operations = array_column($card['operations'], null, 'amount');
        self::assertSame(['Аренда', 'EXPENSE', true, '-400.00'], [$operations['400.00']['category']['name'], $operations['400.00']['nature'], $operations['400.00']['refund'], $operations['400.00']['amountRub']]);
        self::assertSame([null, 'INCOME', false, null], [$operations['7.00']['category'], $operations['7.00']['nature'], $operations['7.00']['refund'], $operations['7.00']['amountRub']]);
        self::assertSame('MIXED', $card['nature']);
        self::assertSame(['edit' => true, 'copy' => false, 'delete' => true], $card['actions']);
        self::assertNotNull($card['links']['settlementSource']);
        self::assertNotNull($card['links']['settlementCard']);
        self::assertNull($card['links']['payroll']);
    }

    public function testForeignAndDeletedDocumentsAreNotFound(): void
    {
        $foreignCompany = $this->persistCompany(85);
        $foreign = $this->persistDocument('FOREIGN', company: $foreignCompany);
        $deleted = $this->persistDocument('DELETED', operations: [[$this->expense, '10.00']]);
        $deleted->markDeleted(null, 'test');
        $this->em->flush();

        foreach ([$foreign, $deleted] as $document) {
            foreach (['', '/copy'] as $suffix) {
                $this->get('/'.$document->getId().$suffix, 404);
            }
            $this->send('PUT', '/'.$document->getId(), $this->body(['version' => 'x']), 404);
            $this->send('POST', '', $this->body(['idempotencyKey' => Uuid::uuid7()->toString(), 'sourceId' => $document->getId()]), 404);
        }
    }

    public function testCreateAppliesSystemPairAndUpdatesRegister(): void
    {
        $key = Uuid::uuid7()->toString();

        self::assertSame(['id' => $key], $this->send('POST', '', $this->body(['idempotencyKey' => $key]), 201));

        $this->em->clear();
        $document = $this->reload($key);
        self::assertSame(DocumentStatus::ACTIVE, $document->getStatus());
        self::assertSame([$this->systemProject->getId(), $this->systemCenter->getId()], [$document->getProjectDirection()?->getId(), $document->getResponsibilityCenterId()]);
        $operation = $document->getOperations()->first();
        self::assertInstanceOf(DocumentOperation::class, $operation);
        self::assertSame([$this->systemProject->getId(), $this->systemCenter->getId(), '250.50', 'Октябрь'], [$operation->getProjectDirection()?->getId(), $operation->getResponsibilityCenterId(), $operation->getAmount(), $operation->getComment()]);
        self::assertSame(['2026-10-08' => '250.50'], $this->register());
    }

    public function testRepeatReturnsSameDocumentAndOtherDataConflicts(): void
    {
        $body = $this->body(['idempotencyKey' => Uuid::uuid7()->toString()]);
        $body['operations'][] = ['amount' => '10'] + $body['operations'][0];
        $this->send('POST', '', $body, 201);
        $this->em->clear();
        self::assertSame(['id' => $body['idempotencyKey']], $this->send('POST', '', $body, 201));
        $body['operations'][0]['amount'] = '999.00';
        $error = $this->send('POST', '', $body, 409);

        self::assertSame('document_already_saved', $error['error']['code']);
        self::assertSame(1, $this->countDocuments());
        self::assertSame(['2026-10-08' => '260.50'], $this->register());
    }

    public function testCreateRequiresKey(): void
    {
        $this->send('POST', '', $this->body(), 422);
        foreach (['', 'abc', Uuid::uuid4()->toString()] as $key) {
            self::assertSame(['idempotencyKey'], array_keys($this->send('POST', '', $this->body(['idempotencyKey' => $key]), 422)['error']['fields']));
        }
        self::assertSame(['sourceId'], array_keys($this->send('POST', '', $this->body(['idempotencyKey' => Uuid::uuid7()->toString(), 'sourceId' => '']), 422)['error']['fields']));
        self::assertSame(0, $this->countDocuments());
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $operation
     * @param list<string> $fields
     */
    #[DataProvider('invalidData')]
    public function testInvalidFieldsAreReportedByRequestRow(array $header, array $operation, array $fields): void
    {
        $body = $this->body($header + ['idempotencyKey' => Uuid::uuid7()->toString()]);
        $body['operations'][] = $operation + $body['operations'][0];

        $error = $this->send('POST', '', $body, 422)['error'];

        self::assertSame('validation_failed', $error['code']);
        self::assertSame($fields, array_keys($error['fields']));
        self::assertSame(0, $this->countDocuments());
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, list<string>}> */
    public static function invalidData(): iterable
    {
        $unknown = '019aaaaa-0000-7000-8000-000000000000';
        yield 'пустая сумма' => [[], ['amount' => null], ['operations[1].amount']];
        yield 'сумма не число' => [[], ['amount' => '12abc'], ['operations[1].amount']];
        yield 'три знака' => [[], ['amount' => '1.234'], ['operations[1].amount']];
        yield 'слишком большая сумма' => [[], ['amount' => '12345678901234'], ['operations[1].amount']];
        yield 'неизвестная статья' => [[], ['categoryId' => $unknown], ['operations[1].categoryId']];
        yield 'неизвестный проект операции' => [[], ['projectDirectionId' => $unknown], ['operations[1].projectDirectionId']];
        yield 'длинное описание операции' => [[], ['comment' => str_repeat('я', 256)], ['operations[1].comment']];
        yield 'нет даты' => [['date' => null], [], ['date']];
        yield 'неизвестный тип' => [['type' => 'NOPE'], [], ['type']];
        yield 'длинный номер' => [['number' => str_repeat('1', 256)], [], ['number']];
        yield 'неизвестный контрагент' => [['counterpartyId' => $unknown], [], ['counterpartyId']];
        yield 'неизвестный ЦФО' => [['responsibilityCenterId' => $unknown], [], ['responsibilityCenterId']];
    }

    public function testForeignReferencesAreRejected(): void
    {
        $foreign = $this->persistCompany(86);
        $body = $this->body([
            'idempotencyKey' => Uuid::uuid7()->toString(),
            'counterpartyId' => $this->persistCounterparty($foreign, 'Чужой')->getId(),
            'projectDirectionId' => $this->persistProject($foreign, 'Чужой')->getId(),
            'responsibilityCenterId' => $this->persistCenter($foreign, 'ALIEN'),
        ]);
        $body['operations'][0]['categoryId'] = $this->persistCategory($foreign, 'Чужая', PLFlow::EXPENSE)->getId();

        self::assertEqualsCanonicalizing(
            ['counterpartyId', 'projectDirectionId', 'responsibilityCenterId', 'operations[0].categoryId'],
            array_keys($this->send('POST', '', $body, 422)['error']['fields']),
        );
    }

    public function testMissingFieldIsNotTreatedAsEmpty(): void
    {
        $body = $this->body(['idempotencyKey' => Uuid::uuid7()->toString()]);
        unset($body['counterpartyId']);

        $this->send('POST', '', $body, 422);
        self::assertSame(0, $this->countDocuments());
    }

    public function testProjectWithoutCenterIsRejected(): void
    {
        $error = $this->send('POST', '', $this->body(['idempotencyKey' => Uuid::uuid7()->toString(), 'projectDirectionId' => $this->project->getId()]), 422);

        self::assertSame(['code' => 'domain_rule_violated', 'message' => 'Укажите ЦФО для проекта.'], $error['error']);
    }

    public function testCopyKeepsStatusAndArchivedCenter(): void
    {
        $source = $this->persistDocument('SRC', project: $this->project, responsibilityCenterId: $this->center->getId(), operations: [[$this->expense, '100.00', $this->project, $this->center->getId(), 'Аренда']]);
        $source->setStatus(DocumentStatus::DRAFT);
        $this->center->archive();
        $this->em->flush();

        $copy = $this->get('/'.$source->getId().'/copy');
        self::assertNotSame($source->getId(), $copy['id']);
        self::assertSame(['SRC', $this->center->getId(), '100.00', 'Аренда', null], [$copy['number'], $copy['responsibilityCenter']['id'], $copy['operations'][0]['amount'], $copy['operations'][0]['comment'], $copy['basis']]);
        self::assertSame(1, $this->countDocuments(), 'Чтение копии ничего не создаёт.');

        // Архивный ЦФО проходит форму; сохранить с ним новую пару не даёт правило пары.
        $key = Uuid::uuid7()->toString();
        $this->send('POST', '', $this->body(['idempotencyKey' => $key, 'sourceId' => $source->getId()]), 201);
        self::assertSame(DocumentStatus::DRAFT, $this->reload($key)->getStatus());
        $this->send('POST', '', $this->body(['idempotencyKey' => $key, 'sourceId' => $source->getId()]), 201);
        self::assertSame(2, $this->countDocuments());
        self::assertSame([], $this->register(), 'Черновик в ОПиУ не входит.');
    }

    public function testRefundAndManagedDocumentsAreNotCopied(): void
    {
        $refund = $this->persistDocument('BACK', operations: [[$this->expense, '100.00']], currency: 'RUB', direction: CashDirection::INFLOW);
        $deal = $this->persistDocument('DEAL', operations: [[$this->expense, '100.00']]);
        $deal->setSource(PLDocumentSource::DEALS);
        $payroll = $this->persistDocument('PAY', operations: [[$this->expense, '100.00']], type: DocumentType::PAYROLL);
        $payroll->setSource(PLDocumentSource::PAYROLL);
        $this->em->flush();

        self::assertStringContainsString('Документ возврата нельзя скопировать', $this->get('/'.$refund->getId().'/copy', 422)['error']['message']);
        foreach ([$deal, $payroll] as $document) {
            $this->get('/'.$document->getId().'/copy', 422);
            $card = $this->get('/'.$document->getId());
            self::assertSame(['edit' => false, 'copy' => false, 'delete' => false], $card['actions']);
            $this->send('PUT', '/'.$document->getId(), $this->body(['version' => $card['version']]), 422);
        }
        self::assertNotNull($this->get('/'.$payroll->getId())['links']['payroll']);
        self::assertSame(3, $this->countDocuments());
    }

    public function testForeignCurrencyCardAndCopyAreConvertedToRubles(): void
    {
        $this->em->getConnection()->insert('fx_rate', ['currency' => 'USD', 'rate_date' => '2026-11-14', 'rate' => '82.5143']);
        $document = $this->persistDocument('USD-1', operations: [[$this->expense, '100.00']], currency: 'USD', date: '2026-11-20', paidOn: '2026-11-15');

        $card = $this->get('/'.$document->getId());
        self::assertSame(['USD', '100.00', '8251.43', '2026-11-14', '82514.30'], [$card['currency'], $card['operations'][0]['amount'], $card['operations'][0]['amountRub'], $card['fx']['rateDate'], $card['fx']['basisRub']]);
        $copy = $this->get('/'.$document->getId().'/copy');
        self::assertSame(['RUB', '8251.43', null], [$copy['currency'], $copy['operations'][0]['amount'], $copy['fx']]);

        $this->em->getConnection()->executeStatement('DELETE FROM fx_rate');
        $card = $this->get('/'.$document->getId());
        self::assertSame([null, null, null, false], [$card['fx']['rate'], $card['fx']['basisRub'], $card['operations'][0]['amountRub'], $card['actions']['copy']]);
        self::assertStringContainsString('Нет курса ЦБ РФ для USD', $this->get('/'.$document->getId().'/copy', 422)['error']['message']);
    }

    public function testUpdateMatchesOperationsByIdAndMovesRegister(): void
    {
        $document = $this->persistDocument('EDIT', project: $this->systemProject, responsibilityCenterId: $this->systemCenter->getId(), operations: [[$this->expense, '100.00', null, null, 'первая'], [$this->expense, '200.00', null, null, 'вторая'], [$this->expense, '300.00', null, null, 'третья']]);
        $card = $this->get('/'.$document->getId());
        $ids = array_column($card['operations'], 'id', 'comment');
        $row = $this->body()['operations'][0];

        // Первая удалена, порядок обратный, между сохранёнными — новая.
        $this->send('PUT', '/'.$document->getId(), $this->body([
            'version' => $card['version'],
            'date' => '2026-10-09',
            'projectDirectionId' => $this->systemProject->getId(),
            'responsibilityCenterId' => $this->systemCenter->getId(),
            'operations' => [
                ['id' => $ids['третья'], 'amount' => '30.00', 'comment' => 'третья'] + $row,
                ['id' => null, 'amount' => '4.00', 'comment' => 'новая'] + $row,
                ['id' => $ids['вторая'], 'amount' => '20.00', 'comment' => 'вторая'] + $row,
            ],
        ]), 204);

        $this->em->clear();
        $saved = [];
        foreach ($this->reload((string) $document->getId())->getOperations() as $operation) {
            $saved[(string) $operation->getComment()] = [$operation->getId(), $operation->getAmount()];
        }
        self::assertCount(3, $saved);
        self::assertSame([$ids['вторая'], '20.00'], $saved['вторая']);
        self::assertSame([$ids['третья'], '30.00'], $saved['третья']);
        self::assertSame('4.00', $saved['новая'][1]);
        self::assertSame(['2026-10-09' => '54.00'], $this->register());
    }

    public function testStaleVersionAndUnknownOperationConflict(): void
    {
        $document = $this->persistDocument('EDIT', operations: [[$this->expense, '100.00']]);
        $card = $this->get('/'.$document->getId());
        $body = $this->body(['version' => $card['version']]);
        $body['operations'][0]['id'] = Uuid::uuid7()->toString();
        self::assertSame('document_changed', $this->send('PUT', '/'.$document->getId(), $body, 409)['error']['code']);

        $body['operations'][0]['id'] = $card['operations'][0]['id'];
        $body['operations'][] = $body['operations'][0];
        $this->send('PUT', '/'.$document->getId(), $body, 409);
        array_pop($body['operations']);

        // Правку, сохранённую до запроса, ловит версия.
        $this->em->getConnection()->executeStatement("UPDATE documents SET description = 'чужая правка' WHERE id = ?", [$document->getId()]);
        $this->em->clear();
        self::assertSame('Документ изменён другим пользователем — откройте его заново.', $this->send('PUT', '/'.$document->getId(), $body, 409)['error']['message']);
        self::assertSame('чужая правка', $this->em->getConnection()->fetchOne('SELECT description FROM documents WHERE id = ?', [$document->getId()]));
    }

    public function testInvalidUpdateKeepsSavedDocument(): void
    {
        $document = $this->persistDocument('EDIT', operations: [[$this->expense, '100.00'], [$this->expense, '200.00']], currency: 'RUB', direction: CashDirection::OUTFLOW);
        $card = $this->get('/'.$document->getId());
        $row = $this->body()['operations'][0];
        $rows = [['id' => $card['operations'][1]['id'], 'categoryId' => Uuid::uuid4()->toString()] + $row, ['id' => null, 'amount' => null] + $row];

        self::assertSame(['operations[1].amount'], array_keys($this->send('PUT', '/'.$document->getId(), $this->body(['version' => $card['version'], 'operations' => $rows]), 422)['error']['fields']));
        $rows[1]['amount'] = '1.00';
        self::assertSame(['operations[0].categoryId'], array_keys($this->send('PUT', '/'.$document->getId(), $this->body(['version' => $card['version'], 'operations' => $rows]), 422)['error']['fields']));
        $rows = [['id' => $card['operations'][0]['id'], 'amount' => '1000.01'] + $row];
        self::assertSame('domain_rule_violated', $this->send('PUT', '/'.$document->getId(), $this->body(['version' => $card['version'], 'operations' => $rows]), 422)['error']['code']);

        $this->em->clear();
        self::assertSame($card['version'], $this->get('/'.$document->getId())['version']);
    }

    public function testArchivedCounterpartyAndCenterOfDocumentStayValid(): void
    {
        $counterparty = $this->persistCounterparty($this->company, 'Архивный');
        $document = $this->persistDocument('ARCH', counterparty: $counterparty, project: $this->project, responsibilityCenterId: $this->center->getId(), operations: [[$this->expense, '100.00', $this->project, $this->center->getId()]]);
        $counterparty->archive();
        $this->center->archive();
        $this->em->flush();
        $card = $this->get('/'.$document->getId());
        $refs = ['projectDirectionId' => $this->project->getId(), 'responsibilityCenterId' => $this->center->getId()];
        self::assertSame(['id' => $this->center->getId(), 'name' => 'ЦФО Краснодар [KRD]'], $card['operations'][0]['responsibilityCenter']);

        $this->send('PUT', '/'.$document->getId(), $this->body([
            'version' => $card['version'],
            'number' => 'ARCH-2',
            'counterpartyId' => $counterparty->getId(),
            'operations' => [['id' => $card['operations'][0]['id']] + $refs + $this->body()['operations'][0]],
        ] + $refs), 204);

        $this->em->clear();
        $saved = $this->reload((string) $document->getId());
        self::assertSame(['ARCH-2', $counterparty->getId(), $this->center->getId()], [$saved->getNumber(), $saved->getCounterparty()?->getId(), $saved->getResponsibilityCenterId()]);
    }

    /** Один документ — один контрагент: он переходит из шапки во все операции, и в новые. */
    public function testHeaderCounterpartyIsCarriedToAllOperations(): void
    {
        $document = $this->persistDocument('PARTY', counterparty: $this->persistCounterparty($this->company, 'Старый'), operations: [[$this->expense, '100.00']]);
        $new = $this->persistCounterparty($this->company, 'Новый');
        $this->em->flush();
        $card = $this->get('/'.$document->getId());
        $row = $this->body()['operations'][0];

        $this->send('PUT', '/'.$document->getId(), $this->body([
            'version' => $card['version'],
            'counterpartyId' => $new->getId(),
            'operations' => [['id' => $card['operations'][0]['id']] + $row, $row],
        ]), 204);

        self::assertSame([$new->getId(), $new->getId()], array_values(array_map(
            static fn (DocumentOperation $operation): ?string => $operation->getCounterparty()?->getId(),
            $this->reload((string) $document->getId())->getOperations()->toArray(),
        )));
    }

    public function testReadOnlyMemberSeesDocumentWithoutActions(): void
    {
        $document = $this->persistDocument('READ', operations: [[$this->expense, '100.00']]);
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Read Finance', [Module::FINANCE->value => AccessLevel::READ->value], $this->company);
        foreach ([$member, $role, CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($this->company)->withUser($member)->withAccessRole($role)->build()] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->login($member);

        $card = $this->get('/'.$document->getId());
        self::assertSame(['edit' => false, 'copy' => false, 'delete' => false], $card['actions']);
        self::assertNull($card['links']['settlementSource']);
        $this->get('/form');
        $this->send('PUT', '/'.$document->getId(), $this->body(['version' => $card['version']]), 403);
        $this->send('POST', '', $this->body(['idempotencyKey' => Uuid::uuid7()->toString()]), 403);
    }

    public function testWritesRequireCsrf(): void
    {
        $document = $this->persistDocument('CSRF', operations: [[$this->expense, '100.00']]);
        foreach (['POST' => self::URL, 'PUT' => self::URL.'/'.$document->getId()] as $method => $url) {
            $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($this->body(['idempotencyKey' => Uuid::uuid7()->toString()]), \JSON_THROW_ON_ERROR));
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(1, $this->countDocuments());
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function body(array $values = []): array
    {
        return $values + [
            'date' => '2026-10-08',
            'number' => 'N-1',
            'type' => 'OTHER',
            'counterpartyId' => null,
            'projectDirectionId' => null,
            'responsibilityCenterId' => null,
            'description' => null,
            'operations' => [['id' => null, 'categoryId' => $this->expense->getId(), 'amount' => '250.50', 'projectDirectionId' => null, 'responsibilityCenterId' => null, 'comment' => 'Октябрь']],
        ];
    }

    /** @return array<string, mixed> */
    private function get(string $path, int $status = 200): array
    {
        $this->client->request('GET', self::URL.$path);

        return $this->decode($status);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $body, int $status): array
    {
        $this->client->request($method, self::URL.$path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api'),
        ], content: json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->decode($status);
    }

    /** @return array<string, mixed> */
    private function decode(int $status): array
    {
        $content = (string) $this->client->getResponse()->getContent();
        self::assertSame($status, $this->client->getResponse()->getStatusCode(), mb_substr($content, 0, 1500));

        return '' === $content ? [] : json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
    }

    private function login(User $user): void
    {
        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }

    private function reload(string $id): Document
    {
        $this->em()->clear();
        $document = $this->em()->find(Document::class, $id);
        self::assertInstanceOf(Document::class, $document);

        return $document;
    }

    private function countDocuments(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id = ?', [$this->company->getId()]);
    }

    /** @return array<string, string> расход по дням */
    private function register(): array
    {
        /** @var array<string, string> $rows */
        $rows = $this->em()->getConnection()->fetchAllKeyValue('SELECT date::date::text, SUM(amount_expense) FROM pl_daily_totals WHERE company_id = ? GROUP BY 1 HAVING SUM(amount_expense) <> 0 ORDER BY 1', [$this->company->getId()]);

        return $rows;
    }
}
