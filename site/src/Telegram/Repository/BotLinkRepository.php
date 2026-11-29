<?php

declare(strict_types=1);

namespace App\Telegram\Repository;

use App\Company\Entity\Company;
use App\Telegram\Entity\BotLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

class BotLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BotLink::class);
    }

    /**
     * Возвращает ссылки текущей компании, отсортированные по дате создания (новые сверху).
     *
     * @return BotLink[]
     */
    public function findByCompany(Company $company): array
    {
        return $this->findBy(['company' => $company], ['createdAt' => 'DESC']);
    }

    /**
     * Находит BotLink по токену с блокировкой записи (PESSIMISTIC_WRITE),
     * чтобы корректно пометить одноразовое использование и защититься от гонок.
     *
     * @companyScopeExempt поиск по секретному одноразовому токену привязки: компания определяется самой ссылкой
     */
    public function findOneByTokenForUpdate(string $token): ?BotLink
    {
        $qb = $this->createQueryBuilder('b')
            ->andWhere('b.token = :t')
            ->setParameter('t', $token)
            ->setMaxResults(1);

        $query = $qb->getQuery();
        $query->setLockMode(LockMode::PESSIMISTIC_WRITE);

        return $query->getOneOrNullResult();
    }
}
