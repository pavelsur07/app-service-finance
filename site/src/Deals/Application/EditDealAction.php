<?php

declare(strict_types=1);

namespace App\Deals\Application;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Deals\Api\Request\EditDealRequest;
use App\Deals\Entity\Deal;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Service\DealCharges;
use App\Deals\Service\DealManager;
use App\Deals\Service\DealPlanning;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EditDealAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private DealManager $manager,
        private DealPlanning $planning,
        private DealCharges $charges,
    ) {
    }

    public function __invoke(Deal $deal, User $user, Company $company, EditDealRequest $request, bool $financeWrite): void
    {
        try {
            $this->em->wrapInTransaction(function () use ($deal, $user, $company, $request, $financeWrite): void {
                $this->manager->edit($deal, $user, $company, $request, $this->planning, $this->charges, $financeWrite);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new ValidationFailed('Идентификатор расхода уже используется.', previous: $e);
        }
    }
}
