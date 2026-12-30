<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application;

use App\Cash\Application\Category\SaveCashflowCategoryAction;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Tests\Builders\Company\CompanyBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class SaveCashflowCategoryActionTest extends TestCase
{
    public function testSavesCategoryAndInheritsParentFlowKind(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $parent = $this->category('11111111-1111-4111-8111-111111111111', $company)
            ->setFlowKind(CashflowFlowKind::INVESTING);
        $category = $this->category('22222222-2222-4222-8222-222222222222', $company)
            ->setParent($parent);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with($category);
        $entityManager->expects(self::once())->method('flush');

        ($this->action($entityManager))($category);

        self::assertSame(CashflowFlowKind::INVESTING, $category->getFlowKind());
    }

    public function testRejectsNestingDeeperThanFiveLevels(): void
    {
        $company = CompanyBuilder::aCompany()->build();

        $parent = null;
        for ($level = 1; $level <= 5; ++$level) {
            $current = $this->category(sprintf('%08d-1111-4111-8111-111111111111', $level), $company);
            if (null !== $parent) {
                $current->setParent($parent);
            }
            $parent = $current;
        }

        $sixth = $this->category('99999999-9999-4999-8999-999999999999', $company)
            ->setParent($parent);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Максимальная вложенность — 5 уровней');

        ($this->action($entityManager))($sixth);
    }

    public function testRejectsParentFromAnotherCompany(): void
    {
        $foreignParent = $this->category(
            '11111111-1111-4111-8111-111111111111',
            CompanyBuilder::aCompany()->withIndex(2)->build(),
        );
        $category = $this->category(
            '22222222-2222-4222-8222-222222222222',
            CompanyBuilder::aCompany()->withIndex(1)->build(),
        )->setParent($foreignParent);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Родительская статья принадлежит другой компании.');

        ($this->action($entityManager))($category);
    }

    public function testRejectsRegularCategoryUnderTechnicalSystemCategory(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $technical = $this->category('11111111-1111-4111-8111-111111111111', $company)
            ->setFlowKind(CashflowFlowKind::TECHNICAL)
            ->markAsSystem(CashflowCategory::CODE_TECHNICAL);
        $category = $this->category('22222222-2222-4222-8222-222222222222', $company)
            ->setParent($technical);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('не может содержать пользовательские статьи');

        ($this->action($entityManager))($category);
    }

    public function testRejectsRegularCategoryUnderUnallocatedSystemCategory(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $unallocated = $this->category('11111111-1111-4111-8111-111111111111', $company)
            ->markAsSystem(CashflowCategory::CODE_UNALLOCATED);
        $category = $this->category('22222222-2222-4222-8222-222222222222', $company)
            ->setParent($unallocated);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('не может содержать пользовательские статьи');

        ($this->action($entityManager))($category);
    }

    public function testAllowsRegularCategoryUnderActivitySystemCategory(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $operating = $this->category('11111111-1111-4111-8111-111111111111', $company)
            ->markAsSystem(CashflowCategory::CODE_OPERATING);
        $category = $this->category('22222222-2222-4222-8222-222222222222', $company)
            ->setParent($operating);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->with($category);
        $entityManager->expects(self::once())->method('flush');

        ($this->action($entityManager))($category);

        self::assertSame($operating, $category->getParent());
    }

    public function testRejectsTechnicalFlowKindForRegularRoot(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $category = $this->category('11111111-1111-4111-8111-111111111111', $company)
            ->setFlowKind(CashflowFlowKind::TECHNICAL);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Технический вид деятельности разрешён только системным категориям');

        ($this->action($entityManager))($category);
    }

    public function testRejectsMovedSubtreeDeeperThanFiveLevels(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $parent = null;
        for ($level = 1; $level <= 4; ++$level) {
            $current = $this->category(sprintf('%08d-1111-4111-8111-111111111111', $level), $company);
            if (null !== $parent) {
                $current->setParent($parent);
            }
            $parent = $current;
        }

        $subtree = $this->category('55555555-5555-4555-8555-555555555555', $company);
        $this->category('66666666-6666-4666-8666-666666666666', $company)->setParent($subtree);
        $subtree->setParent($parent);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Максимальная вложенность — 5 уровней');

        ($this->action($entityManager))($subtree);
    }

    public function testDetachedCategoryKeepsInheritedFlowKind(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $parent = $this->category('11111111-1111-4111-8111-111111111111', $company)
            ->setFlowKind(CashflowFlowKind::INVESTING);
        $category = $this->category('22222222-2222-4222-8222-222222222222', $company)
            ->setParent($parent)
            ->syncFlowKindWithParent()
            ->setParent(null);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('flush');

        ($this->action($entityManager))($category);

        self::assertSame(CashflowFlowKind::INVESTING, $category->getFlowKind());
        self::assertTrue($category->isRoot());
    }

    public function testRejectsInvalidEntity(): void
    {
        $category = $this->category(
            '22222222-2222-4222-8222-222222222222',
            CompanyBuilder::aCompany()->build(),
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');

        $violations = new ConstraintViolationList([
            new ConstraintViolation('Код уже используется в этой компании.', null, [], null, 'code', null),
        ]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Код уже используется в этой компании.');

        ($this->action($entityManager, $violations))($category);
    }

    /** @var list<CashflowCategory> статьи теста: «сохранённое» дерево для блокировки */
    private array $categories = [];

    private function category(string $id, Company $company): CashflowCategory
    {
        return $this->categories[] = (new CashflowCategory($id, $company))->setName('Статья');
    }

    private function action(
        EntityManagerInterface $entityManager,
        ?ConstraintViolationList $violations = null,
    ): SaveCashflowCategoryAction {
        $validator = $this->createMock(ValidatorInterface::class);
        $validator->method('validate')->willReturn($violations ?? new ConstraintViolationList());

        if ($entityManager instanceof MockObject) {
            $connection = $this->createStub(Connection::class);
            $connection->method('transactional')->willReturnCallback(static fn (callable $func): mixed => $func($connection));
            $entityManager->method('getConnection')->willReturn($connection);
            // Статьи этих тестов уже записаны: их размещение вернёт lockTreePlacements().
            $entityManager->method('contains')->willReturn(true);
        }

        // Сохранённое дерево совпадает с объектами теста: перепроверка под блокировкой ничего не меняет.
        $repository = $this->createStub(CashflowCategoryRepository::class);
        $repository->method('lockTreePlacements')->willReturnCallback(fn (): array => array_combine(
            array_map(static fn (CashflowCategory $c): string => (string) $c->getId(), $this->categories),
            array_map(static fn (CashflowCategory $c): array => ['parentId' => $c->getParent()?->getId(), 'code' => $c->getCode(), 'flowKind' => $c->getEffectiveFlowKind()->value], $this->categories),
        ));

        return new SaveCashflowCategoryAction($entityManager, $validator, $repository);
    }
}
