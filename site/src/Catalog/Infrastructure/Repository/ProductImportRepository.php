<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Repository;

use App\Catalog\Entity\ProductImport;
use Doctrine\ORM\EntityManagerInterface;

final class ProductImportRepository
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    public function findById(string $id, string $companyId): ?ProductImport
    {
        return $this->entityManager->getRepository(ProductImport::class)->findOneBy(['id' => $id, 'companyId' => $companyId]);
    }

    public function getByIdOrFail(string $id, string $companyId): ProductImport
    {
        $import = $this->findById($id, $companyId);

        if (null === $import) {
            throw new \RuntimeException(sprintf('ProductImport "%s" not found.', $id));
        }

        return $import;
    }

    public function save(ProductImport $import): void
    {
        $this->entityManager->persist($import);
        $this->entityManager->flush();
    }
}
