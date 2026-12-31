<?php

declare(strict_types=1);

namespace App\Company\Application;

use App\Company\Exception\CounterpartyNotFoundException;
use App\Company\Repository\CounterpartyRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/** Архив контрагента и возврат из него; повтор ничего не меняет. */
final readonly class ArchiveCounterpartyAction
{
    public function __construct(
        private CounterpartyRepository $repository,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(string $companyId, string $id, bool $archived): void
    {
        $counterparty = Uuid::isValid($id) ? $this->repository->findOneByIdAndCompany($id, $companyId) : null;
        if (null === $counterparty) {
            throw new CounterpartyNotFoundException();
        }
        if ($archived === $counterparty->isArchived()) {
            return;
        }
        $archived ? $counterparty->archive() : $counterparty->restore();
        $this->em->flush();
    }
}
