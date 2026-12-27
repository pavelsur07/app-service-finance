<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Deals\Api\Request\EditChargeRequest;
use App\Deals\Api\Request\TextInput;
use App\Deals\Entity\Deal;
use App\Deals\Entity\DealCharge;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Repository\ChargeTypeRepository;
use App\Finance\Facade\FinanceFacade;
use Doctrine\ORM\EntityManagerInterface;

/** Вызывается после FOR UPDATE сделки. */
final readonly class DealCharges
{
    public function __construct(private EntityManagerInterface $em, private ChargeTypeRepository $types, private FinanceFacade $finance)
    {
    }

    /** @param list<EditChargeRequest> $rows */
    public function replace(Deal $deal, array $rows, bool $financeWrite): void
    {
        $company = $deal->getCompany();
        $old = [];
        foreach ($deal->getCharges() as $charge) {
            $old[$charge->getId()] = $charge;
        }
        $active = [];
        foreach ($this->types->findActiveByCompany($company) as $type) {
            $active[$type->getId()] = $type;
        }
        $seen = [];
        $categories = [];
        foreach ($rows as $row) {
            $id = strtolower((string) $row->id);
            $prefix = "charges[$id].";
            if (isset($seen[$id])) {
                throw new ValidationFailed('Повтор расхода.', [$prefix.'id' => 'Повтор расхода.']);
            }
            $seen[$id] = true;
            $charge = $old[$id] ?? null;
            $type = $active[strtolower((string) $row->chargeTypeId)] ?? null;
            if (null === $type && $charge?->getChargeType()?->getId() === strtolower((string) $row->chargeTypeId)) {
                $type = $charge->getChargeType();
            }
            if (null === $type) {
                throw new ValidationFailed('Тип расходов не найден или отключён.', [$prefix.'chargeTypeId' => 'Выберите активный тип расхода.']);
            }
            $vat = null === $row->inputVat ? null : bcadd($row->inputVat, '0', 2);
            $amount = bcadd((string) $row->amount, '0', 2);
            if (bccomp($vat ?? '0', $amount, 2) >= 0 || (null !== $charge?->getDeductibleVat() && (null === $vat || bccomp($charge->getDeductibleVat(), $vat, 2) > 0))) {
                throw new ValidationFailed('Проверьте входной НДС.', [$prefix.'inputVat' => 'НДС должен быть меньше суммы и не ниже вычета.']);
            }
            $category = $financeWrite ? (null === $row->expenseCategoryId ? null : strtolower($row->expenseCategoryId)) : $charge?->expenseCategoryId();
            if ($financeWrite && null !== $category) {
                $categories[$category] = $prefix.'expenseCategoryId';
            }
            $day = new \DateTimeImmutable((string) $row->recognizedAt);
            if (null === $charge) {
                $charge = new DealCharge($day, $amount, $type, $deal, id: $id);
                $deal->addCharge($charge);
                $this->em->persist($charge);
            }
            $charge->revise($type, $day, $amount, $vat, TextInput::orNull($row->comment), $category);
            unset($old[$id]);
        }
        if ([] !== $categories) {
            try {
                $this->finance->lockExpenseCategories((string) $company->getId(), array_keys($categories));
            } catch (\DomainException) {
                foreach ($categories as $category => $field) {
                    try {
                        $this->finance->lockExpenseCategories((string) $company->getId(), [$category]);
                    } catch (\DomainException) {
                        throw new ValidationFailed('Статья не найдена', [$field => 'Статья не найдена']);
                    }
                }
                throw new ValidationFailed('Статья не найдена');
            }
        }
        foreach ($old as $charge) {
            $deal->removeCharge($charge);
            $this->em->remove($charge);
        }
    }
}
