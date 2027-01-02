<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Domain\ValueObject\CounterpartyName;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Enum\CounterpartyType;
use App\Company\Facade\DTO\CounterpartyChoiceDTO;
use App\Company\Repository\CounterpartyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Единственная точка доступа соседних модулей к справочнику контрагентов для форм.
 *
 * Каждый метод принимает companyId: изоляция по компании не опциональна.
 */
final class CounterpartyFacade
{
    /** @param list<string> $ids
     * @return array<string,string>
     */
    public function getLabelsByIds(string $companyId, array $ids, bool $activeOnly = false, bool $forShare = false): array
    {
        if (!Uuid::isValid($companyId)) {
            return [];
        }
        $ids = array_values(array_filter($ids, static fn (string $id): bool => Uuid::isValid($id)));

        return $this->repository->getLabelsByIds($companyId, $ids, $activeOnly, $forShare);
    }

    public function __construct(
        private readonly CounterpartyRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly CounterpartyNameNormalizer $normalizer = new CounterpartyNameNormalizer(),
    ) {
    }

    /** @return array{core: string, legalFormHint: ?string} */
    public function normalizedNameParts(string $name): array
    {
        $normalized = $this->normalizer->normalize($name);

        return ['core' => $normalized->core, 'legalFormHint' => $normalized->legalFormHint];
    }

    /**
     * Записать предложенный ИНН только в ту же карточку с тем же названием.
     * Вызывающий проверяет состав группы и владеет транзакцией и flush.
     */
    public function assignMissingInn(string $companyId, string $counterpartyId, string $expectedName, string $inn): bool
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Проставление ИНН требует транзакции.');
        }
        if (1 !== preg_match('/^[0-9]{10}([0-9]{2})?$/D', $inn)) {
            return false;
        }

        $counterparty = $this->repository->findOneByIdAndCompany($counterpartyId, $companyId, forUpdate: true);
        if (null === $counterparty || $counterparty->getName() !== $expectedName) {
            return false;
        }
        $currentInn = trim((string) $counterparty->getInn());
        if ('' !== $currentInn) {
            return $inn === $currentInn;
        }
        $counterparty->assignTaxIds($inn, $counterparty->getKpp());

        return true;
    }

    /**
     * Варианты выбора для формы: архивные не предлагаются, но уже выбранный архивный
     * остаётся в списке — иначе правка старой записи молча потеряет ссылку.
     *
     * @return list<CounterpartyChoiceDTO>
     */
    public function getSelectable(string $companyId, ?string $keepId = null): array
    {
        if (!Uuid::isValid($companyId)) {
            return [];
        }

        $keepId = null !== $keepId && Uuid::isValid($keepId) ? $keepId : null;

        return array_map(
            static fn (Counterparty $counterparty): CounterpartyChoiceDTO => new CounterpartyChoiceDTO(
                $counterparty->getId(),
                $counterparty->getName(),
                $counterparty->getInn(),
                $counterparty->getKpp(),
                $counterparty->isArchived(),
                $counterparty->getDisplayName(),
                $counterparty->getType(),
            ),
            $this->repository->findSelectableByCompany($companyId, $keepId),
        );
    }

    /**
     * Контрагент строго в рамках компании — для форм, которым нужна сама сущность.
     */
    public function findEntityByIdAndCompany(string $counterpartyId, string $companyId, bool $forUpdate = false): ?Counterparty
    {
        if (!Uuid::isValid($counterpartyId) || !Uuid::isValid($companyId)) {
            return null;
        }

        return $this->repository->findOneByIdAndCompany($counterpartyId, $companyId, $forUpdate);
    }

    /**
     * ИНН контрагентов компании из списка, которые уже заведены (как хранятся).
     *
     * @param list<string> $inns
     *
     * @return list<string>
     */
    public function findExistingInns(string $companyId, array $inns): array
    {
        if (!Uuid::isValid($companyId) || [] === $inns) {
            return [];
        }

        $existing = [];
        foreach ($this->repository->findBy(['company' => $companyId, 'inn' => $inns]) as $counterparty) {
            $inn = $counterparty->getInn();
            if (null !== $inn) {
                $existing[] = $inn;
            }
        }

        return $existing;
    }

    /**
     * Действующие контрагенты компании с этими ИНН.
     *
     * @param list<string> $inns
     *
     * @return array<string, array{name: string, inn: string}> по id контрагента
     */
    public function activeByInns(string $companyId, array $inns): array
    {
        if (!Uuid::isValid($companyId) || [] === $inns) {
            return [];
        }
        $found = [];
        foreach ($this->repository->findBy(['company' => $companyId, 'inn' => $inns, 'isArchived' => false], ['name' => 'ASC', 'id' => 'ASC']) as $counterparty) {
            $found[(string) $counterparty->getId()] = ['name' => (string) $counterparty->getName(), 'inn' => (string) $counterparty->getInn()];
        }

        return $found;
    }

    /**
     * Контрагент компании по ИНН; если его нет — создаётся с этим именем и ИНН.
     * Новый контрагент только persist(): flush — за вызывающим Action/Handler.
     */
    public function findOrCreateByInn(Company $company, string $inn, CounterpartyName $name, CounterpartyType $type): Counterparty
    {
        $existing = $this->repository->findOneBy(['company' => $company, 'inn' => $inn]);
        if ($existing instanceof Counterparty) {
            return $existing;
        }

        $counterparty = new Counterparty(Uuid::uuid7()->toString(), $company, $name, $type);
        $counterparty->assignTaxIds($inn, null);
        $this->entityManager->persist($counterparty);

        return $counterparty;
    }

    /**
     * Контрагент компании по нормализованному названию (ядро + подсказка ОПФ); если
     * его нет — создаётся. Новый контрагент только persist().
     */
    public function findOrCreateByNormalizedName(Company $company, CounterpartyName $name, CounterpartyType $type): Counterparty
    {
        $existing = $this->repository->findOneByNormalizedName((string) $company->getId(), $name->core, $name->legalFormHint);
        if ($existing instanceof Counterparty) {
            return $existing;
        }

        $counterparty = new Counterparty(Uuid::uuid7()->toString(), $company, $name, $type);
        $this->entityManager->persist($counterparty);

        return $counterparty;
    }
}
