<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Entity\User;
use App\Company\Repository\CompanyMemberRepository;
use App\Company\Repository\CounterpartyRepository;
use App\Deals\Api\Request\CancelSaleRequest;
use App\Deals\Api\Request\ConfirmDeductionRequest;
use App\Deals\Api\Request\CorrectSaleRequest;
use App\Deals\Api\Request\DetachPaymentRequest;
use App\Deals\Api\Request\EditDealRequest;
use App\Deals\Api\Request\LinkPaymentRequest;
use App\Deals\Api\Request\PostSaleRequest;
use App\Deals\Api\Request\RefundDealRequest;
use App\Deals\Api\Request\TermsRequest;
use App\Deals\Entity\Deal;
use App\Deals\Entity\DealAdjustment;
use App\Deals\Entity\DealCharge;
use App\Deals\Entity\DealItem;
use App\Deals\Exception\AccessDenied;
use App\Deals\Exception\DealNotFound;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Repository\ChargeTypeRepository;
use App\Deals\Repository\DealRepository;
use App\Deals\Service\Request\AddDealAdjustmentRequest;
use App\Deals\Service\Request\AddDealChargeRequest;
use App\Deals\Service\Request\AddDealItemRequest;
use App\Deals\Service\Request\CreateDealRequest;
use App\Deals\Service\Request\RemoveDealChargeRequest;
use App\Deals\Service\Request\RemoveDealItemRequest;
use App\Deals\Service\Request\UpdateDealHeaderRequest;
use App\Deals\Service\Request\UpdateDealItemRequest;
use App\Shared\Domain\ValueObject\Money;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

final class DealManager
{
    private const AMOUNT_SCALE = 2;

    /** Предел колонки numeric(18,2) итогов сделки. */
    private const MAX_TOTAL = '9999999999999999.99';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DealTotalsCalculator $totalsCalculator,
        private readonly DealNumberGenerator $numberGenerator,
        private readonly CounterpartyRepository $counterpartyRepository,
        private readonly ChargeTypeRepository $chargeTypeRepository,
        private readonly CompanyMemberRepository $companyMemberRepository,
        private readonly DealRepository $dealRepository,
    ) {
    }

    public function createDeal(CreateDealRequest $req, User $user, Company $company, ?TermsRequest $terms = null, ?DealPlanning $planning = null): Deal
    {
        $this->assertCompanyAccess($user, $company);

        return $this->transactional(function () use ($req, $company, $planning, $terms): Deal {
            $id = $req->id ?? Uuid::uuid7()->toString();
            $existing = $this->findCreatedDeal($id, $company);
            if (null !== $existing) {
                $this->assertSameForm(
                    (null === $req->number || $existing->getNumber() === $this->normalizeNumber($req->number))
                    && $existing->getType() === $req->type
                    && $existing->getChannel() === $req->channel
                    && $existing->getTitle() === $req->title
                    && $existing->getCounterparty()?->getId() === $req->counterpartyId
                    && $this->sameDate($existing->getRecognizedAt(), $req->recognizedAt)
                    && (null === $planning || $planning->sameTerms((string) $company->getId(), $id, $terms)),
                );

                return $existing;
            }

            $number = $this->resolveDealNumber($req->number, $company);

            $deal = new Deal(
                id: $id,
                company: $company,
                number: $number,
                type: $req->type,
                channel: $req->channel,
                recognizedAt: $req->recognizedAt,
            );

            $deal->setTitle($req->title);
            $deal->setOccurredAt($req->occurredAt);
            $deal->setCurrency($req->currency);

            if ($req->counterpartyId) {
                $deal->setCounterparty($this->findCounterparty($req->counterpartyId, $company));
            }

            $this->totalsCalculator->recalc($deal);

            $this->em->persist($deal);

            return $deal;
        }, null === $terms || null === $planning ? null : static function (Deal $deal) use ($terms, $planning, $user): void {
            $planning->save($deal, (string) $user->getId(), $terms);
        });
    }

    public function updateDealHeader(
        UpdateDealHeaderRequest $req,
        Deal $deal,
        User $user,
        Company $company,
    ): Deal {
        return $this->change($deal, $user, $company, function () use ($req, $deal, $company): void {
            $this->assertDealEditable($deal);
            $this->applyHeader($req, $deal, $company);
        });
    }

    public function edit(Deal $deal, User $user, Company $company, EditDealRequest $request, DealPlanning $planning, DealCharges $charges, bool $financeWrite): void
    {
        $this->assertCompanyAccess($user, $company);
        $this->assertDealAccess($deal, $company);
        $this->em->lock($company, LockMode::PESSIMISTIC_READ);
        $this->em->refresh($deal, LockMode::PESSIMISTIC_WRITE);
        if ($deal->isCancelled() || null !== $request->header || null !== $request->charges) {
            $this->assertDealEditable($deal);
        }
        if (null !== $request->header) {
            $this->applyHeader($request->header->toCommand(), $deal, $company);
        }
        if (null !== $request->terms) {
            if ($deal->isConfirmed() && $this->em->getConnection()->fetchOne('SELECT 1 FROM deal_amendments WHERE company_id=? AND deal_id=?', [$company->getId(), $deal->getId()])) {
                throw new InvalidDealState('Меняйте подписанные условия через дополнительное соглашение на вкладке «Договор».');
            }
            $planning->save($deal, (string) $user->getId(), $request->terms);
        }
        if (null !== $request->charges) {
            $charges->replace($deal, $request->charges, $financeWrite);
            $this->totalsCalculator->recalc($deal);
            $deal->setUpdatedAt(new \DateTimeImmutable());
            if (bccomp($deal->getTotalDirectCost(), self::MAX_TOTAL, 2) > 0) {
                throw new ValidationFailed('Итог сделки слишком большой.');
            }
        }
    }

    private function applyHeader(UpdateDealHeaderRequest $req, Deal $deal, Company $company): void
    {
        $deal->setTitle($req->title);
        $deal->setType($req->type);
        $deal->setChannel($req->channel);
        $deal->setRecognizedAt($req->recognizedAt);
        // Прежний контрагент остаётся, даже если его успели убрать в архив: выбрать архивного заново нельзя.
        if ($req->counterpartyId !== $deal->getCounterparty()?->getId()) {
            $deal->setCounterparty(null === $req->counterpartyId ? null : $this->findCounterparty($req->counterpartyId, $company));
        }
        $deal->setUpdatedAt(new \DateTimeImmutable());
    }

    public function addItem(AddDealItemRequest $req, Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($req, $deal): void {
            $id = $req->id ?? Uuid::uuid7()->toString();
            $existing = $this->findById($deal->getItems(), $id);
            if (null !== $existing) {
                $this->assertSameForm(
                    $existing->getName() === $req->name
                    && $existing->getKind() === $req->kind
                    && $existing->getUnit() === $req->unit
                    && $this->sameAmount($existing->getQty(), $req->qty)
                    && $this->sameAmount($existing->getPrice(), $req->price)
                    && $existing->getVatMode() === $req->vatMode
                    && $existing->getVatRate() === $req->vatRate
                    && $existing->getPlannedCost() === $this->decimalAmount($req->plannedCost),
                );

                return;
            }
            $this->assertDealEditable($deal);

            $item = new DealItem(
                name: $req->name,
                kind: $req->kind,
                qty: $req->qty,
                price: $req->price,
                amount: $this->itemAmount($req->qty, $req->price),
                lineIndex: $this->nextLineIndex($deal),
                deal: $deal,
                id: $id,
                unit: $req->unit,
            );

            $this->applyPricing($item, $req);
            $deal->addItem($item);
            $deal->setUpdatedAt(new \DateTimeImmutable());
            $this->totalsCalculator->recalc($deal);

            $this->em->persist($item);
        });
    }

    public function updateItem(UpdateDealItemRequest $req, Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($req, $deal): void {
            $this->assertDealEditable($deal);
            $item = $this->findItem($deal, $req->itemId);

            $item->setName($req->name);
            $item->setKind($req->kind);
            $item->setQty($req->qty);
            $item->setPrice($req->price);
            if ((null !== $item->getVatMode() && null === $req->vatMode) || (null !== $item->getPlannedCost() && null === $req->plannedCost)) {
                throw new ValidationFailed('Укажите условия НДС и плановые затраты. Обновите карточку.');
            }
            $this->applyPricing($item, $req);
            $item->setUnit($req->unit);

            $deal->setUpdatedAt(new \DateTimeImmutable());
            $this->totalsCalculator->recalc($deal);
        });
    }

    public function removeItem(RemoveDealItemRequest $req, Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($req, $deal): void {
            $this->assertDealEditable($deal);
            $item = $this->findItem($deal, $req->itemId);

            $deal->removeItem($item);
            $deal->setUpdatedAt(new \DateTimeImmutable());
            $this->totalsCalculator->recalc($deal);

            $this->em->remove($item);
        });
    }

    public function addCharge(AddDealChargeRequest $req, Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($req, $deal, $company): void {
            $id = $req->id ?? Uuid::uuid7()->toString();
            $existing = $this->findById($deal->getCharges(), $id);
            if (null !== $existing) {
                $this->assertSameForm(
                    $existing->getChargeType()?->getId() === $req->chargeTypeId
                    && $existing->getInputVat() === $this->decimalAmount($req->inputVat)
                    && $existing->getDeductibleVat() === $this->decimalAmount($req->deductibleVat)
                    && $existing->getComment() === $req->comment
                    && $this->sameAmount($existing->getAmount(), $req->amount)
                    && $this->sameDate($existing->getRecognizedAt(), $req->recognizedAt),
                );

                return;
            }
            $this->assertDealEditable($deal);

            $chargeType = $this->chargeTypeRepository->findOneByIdForCompany($req->chargeTypeId, $company);
            if (!$chargeType || $chargeType->getCompany() !== $company || !$chargeType->isActive()) {
                throw new ValidationFailed('Тип расходов не найден или отключён.');
            }

            if ((null !== $req->deductibleVat && null === $req->inputVat) || bccomp($req->inputVat ?? '0', $req->amount, 2) >= 0 || bccomp($req->deductibleVat ?? '0', $req->inputVat ?? '0', 2) > 0) {
                throw new ValidationFailed('Вычет не может превышать входной НДС, а НДС должен быть меньше суммы расхода.');
            }

            $charge = new DealCharge(
                inputVat: $this->decimalAmount($req->inputVat),
                deductibleVat: $this->decimalAmount($req->deductibleVat),
                recognizedAt: $req->recognizedAt,
                amount: $req->amount,
                chargeType: $chargeType,
                deal: $deal,
                comment: $req->comment,
                id: $id,
            );

            $deal->addCharge($charge);
            $deal->setUpdatedAt(new \DateTimeImmutable());
            $this->totalsCalculator->recalc($deal);

            $this->em->persist($charge);
        });
    }

    public function removeCharge(RemoveDealChargeRequest $req, Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($req, $deal): void {
            $this->assertDealEditable($deal);
            $charge = $this->findCharge($deal, $req->chargeId);

            $deal->removeCharge($charge);
            $deal->setUpdatedAt(new \DateTimeImmutable());
            $this->totalsCalculator->recalc($deal);

            $this->em->remove($charge);
        });
    }

    public function addAdjustment(AddDealAdjustmentRequest $req, Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($req, $deal): void {
            $id = $req->id ?? Uuid::uuid7()->toString();
            $existing = $this->findById($deal->getAdjustments(), $id);
            if (null !== $existing) {
                $this->assertSameForm(
                    $existing->getType() === $req->type
                    && $existing->getComment() === $req->comment
                    && $this->sameAmount($existing->getAmount(), $req->amount)
                    && $this->sameDate($existing->getRecognizedAt(), $req->recognizedAt),
                );

                return;
            }
            $this->assertDealAllowsAdjustment($deal);
            $this->assertNoSale($deal);

            $adjustment = new DealAdjustment(
                recognizedAt: $req->recognizedAt,
                amount: $req->amount,
                type: $req->type,
                deal: $deal,
                comment: $req->comment,
                id: $id,
            );

            $deal->addAdjustment($adjustment);
            $deal->setUpdatedAt(new \DateTimeImmutable());
            $this->totalsCalculator->recalc($deal);

            $this->em->persist($adjustment);
        });
    }

    public function confirmDeal(Deal $deal, User $user, Company $company): Deal
    {
        return $this->change($deal, $user, $company, function () use ($deal): void {
            if ($deal->isConfirmed()) {
                throw new InvalidDealState('Сделка уже подтверждена.');
            }

            if ($deal->isCancelled()) {
                throw new InvalidDealState('Отменённую сделку нельзя подтвердить.');
            }

            $deal->markConfirmed();
        });
    }

    public function allocateCost(Deal $deal, User $user, Company $company, \App\Deals\Api\Request\AllocateCostRequest|\App\Deals\Api\Request\UnlinkCostRequest $request, DealCosts $costs): Deal
    {
        return $this->change($deal, $user, $company, static function () use ($deal, $user, $request, $costs): void {
            $costs->change($deal, (string) $user->getId(), $request);
        });
    }

    public function planningChange(Deal $deal, User $user, Company $company, TermsRequest|\App\Deals\Api\Request\AmendDealRequest|\App\Deals\Api\Request\ScheduleRequest $request, DealPlanning $planning): Deal
    {
        return $this->change($deal, $user, $company, function () use ($deal, $user, $request, $planning): void {
            if ($request instanceof TermsRequest) {
                $this->assertDealEditable($deal);
            }
            if ($request instanceof \App\Deals\Api\Request\AmendDealRequest) {
                $planning->amend($deal, (string) $user->getId(), $request);

                return;
            }
            $planning->save($deal, (string) $user->getId(), $request);
        });
    }

    public function financialChange(Deal $deal, User $user, Company $company, CorrectSaleRequest|RefundDealRequest|PostSaleRequest|LinkPaymentRequest|CancelSaleRequest|DetachPaymentRequest|ConfirmDeductionRequest $request, DealSales $sales): Deal
    {
        return $this->change($deal, $user, $company, function () use ($deal, $user, $request, $sales): void {
            $actor = (string) $user->getId();
            $sales->requireWrite((string) $deal->getCompany()->getId(), $actor);
            if ($request instanceof LinkPaymentRequest || $request instanceof PostSaleRequest) {
                if ('RUB' !== $request->currency || (null !== $deal->getCurrency() && $deal->getCurrency() !== $request->currency)) {
                    throw new ValidationFailed('Проведение доступно только для рублёвых сделок.');
                }
                if ($request instanceof PostSaleRequest || (null === $request->saleAmounts && null === $request->advances)) {
                    $deal->setCurrency($request->currency);
                }
            }
            if ($request instanceof CorrectSaleRequest || $request instanceof RefundDealRequest) {
                $sales->adjust($deal, $actor, $request);
            } elseif ($request instanceof LinkPaymentRequest) {
                $sales->linkPayment($deal, $actor, $request);
            } elseif ($request instanceof CancelSaleRequest) {
                $sales->cancel($deal, $actor, $request);
            } elseif ($request instanceof DetachPaymentRequest) {
                $sales->detach($deal, $actor, $request);
            } elseif ($request instanceof ConfirmDeductionRequest) {
                $this->assertNoSale($deal);
                $this->assertDealAllowsAdjustment($deal);
                $charge = $this->findCharge($deal, $request->chargeId);
                $sales->checkDeduction((string) $deal->getCompany()->getId(), $charge->getRecognizedAt(), $request->deductibleVat);
                $charge->confirmDeduction($request->deductibleVat);
                $this->totalsCalculator->recalc($deal);
            } else {
                $sales->post($deal, $actor, $request);
            }
        }, $request instanceof CorrectSaleRequest || $request instanceof RefundDealRequest || $request instanceof LinkPaymentRequest || $request instanceof DetachPaymentRequest);
    }

    private function assertNoSale(Deal $deal): void
    {
        if ($this->em->getConnection()->fetchOne('SELECT 1 FROM deal_sales WHERE company_id=? AND deal_id=? AND cancelled_at IS NULL', [$deal->getCompany()->getId(), $deal->getId()])) {
            throw new InvalidDealState('Сначала отмените проведение реализации.');
        }
    }

    public function cancelDeal(Deal $deal, User $user, Company $company, DealPlanning $planning): Deal
    {
        return $this->change($deal, $user, $company, function () use ($deal, $planning): void {
            if ($deal->isCancelled()) {
                throw new InvalidDealState('Сделка уже отменена.');
            }

            $this->assertNoSale($deal);
            if ($this->em->getConnection()->fetchOne(<<<'SQL'
                SELECT 1 FROM deal_payments p WHERE p.company_id=? AND p.deal_id=? AND p.detached_at IS NULL
                    AND p.gross-p.reassigned>coalesce((SELECT sum(r.gross) FROM deal_refunds r WHERE r.company_id=p.company_id AND r.payment_id=p.id),0)
                SQL, [$deal->getCompany()->getId(), $deal->getId()])) {
                throw new InvalidDealState('Сначала отвяжите платежи.');
            }
            if ($this->em->getConnection()->fetchOne('SELECT 1 FROM deal_cost_allocations WHERE company_id=? AND deal_id=? AND detached_at IS NULL', [$deal->getCompany()->getId(), $deal->getId()])) {
                throw new InvalidDealState('Сначала снимите распределение расходов ОПиУ.');
            }
            foreach ($planning->schedule((string) $deal->getCompany()->getId(), (string) $deal->getId()) as $row) {
                if (null !== $row['calendar'] && !in_array($row['calendar']['status'], ['CANCELED', 'PAID'], true)) {
                    throw new InvalidDealState('Сначала отмените плановые платежи в календаре.');
                }
            }
            $deal->markCancelled();
        });
    }

    /**
     * Изменение сделки под блокировкой её строки: статус и состав строк читаются заново, поэтому параллельный
     * запрос не теряется в итогах и не меняет уже подтверждённую сделку. Поля уже загруженных строк refresh
     * не обновляет: до вызова позиции, расходы и корректировки не читать.
     *
     * @param callable(): void $operation
     */
    private function change(Deal $deal, User $user, Company $company, callable $operation, bool $payment = false): Deal
    {
        $this->assertCompanyAccess($user, $company);
        $this->assertDealAccess($deal, $company);

        return $this->transactional(function () use ($deal, $operation, $payment): Deal {
            $this->em->lock($deal->getCompany(), LockMode::PESSIMISTIC_READ);
            if ($payment) {
                // Сериализуем разнесение и снятие связи до блокировки конкретных сделок.
                $this->em->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['deal-payments:'.$deal->getCompany()->getId()]);
            }
            $this->em->refresh($deal, LockMode::PESSIMISTIC_WRITE);
            $operation();
            foreach ([$deal->getTotalAmount(), $deal->getTotalDirectCost()] as $total) {
                if (bccomp(ltrim($total, '-'), self::MAX_TOTAL, 2) > 0) {
                    throw new ValidationFailed('Итог сделки слишком большой. Проверьте количество и цену.');
                }
            }

            return $deal;
        });
    }

    /** Повтор формы создания: блокировка по ключу держит второй запрос, пока первый не запишет сделку. */
    private function findCreatedDeal(string $id, Company $company): ?Deal
    {
        $this->em->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', ['key' => 'deal:'.$id]);

        return $this->dealRepository->findOneByIdForCompany(Uuid::fromString($id), $company);
    }

    /**
     * @template T of DealItem|DealCharge|DealAdjustment
     *
     * @param iterable<T> $rows
     *
     * @return T|null
     */
    private function findById(iterable $rows, string $id): DealItem|DealCharge|DealAdjustment|null
    {
        foreach ($rows as $row) {
            if ($row->getId() === $id) {
                return $row;
            }
        }

        return null;
    }

    /** Повтор той же формы — прежний результат; та же форма с другими данными — не молчаливый успех, а отказ. */
    private function assertSameForm(bool $same): void
    {
        if (!$same) {
            throw new ValidationFailed('Эта форма уже отправлена с другими данными. Обновите страницу и заполните её заново.');
        }
    }

    private function sameAmount(string $left, string $right): bool
    {
        return 0 === bccomp($left, $right, self::AMOUNT_SCALE);
    }

    private function sameDate(\DateTimeImmutable $left, \DateTimeImmutable $right): bool
    {
        return $left->format('Y-m-d') === $right->format('Y-m-d');
    }

    private function decimalAmount(?string $cost): ?string
    {
        return null === $cost ? null : Money::fromString($cost, 'RUB')->toDecimalString();
    }

    private function applyPricing(DealItem $item, AddDealItemRequest|UpdateDealItemRequest $req): void
    {
        $taxable = in_array($req->vatMode, ['included', 'extra'], true);
        if ($taxable !== (null !== $req->vatRate)) {
            throw new ValidationFailed('Проверьте ставку и способ расчёта НДС.');
        }
        $amount = Money::fromString($this->itemAmount($req->qty, $req->price), 'RUB');
        $vat = match ($req->vatMode) {
            'extra' => $amount->percentage((string) $req->vatRate),
            'included' => $amount->includedVat((int) $req->vatRate),
            'exempt' => Money::fromMinor(0, 'RUB'),
            default => null,
        };
        if ('extra' === $req->vatMode && null !== $vat) {
            $amount = $amount->add($vat);
        }
        $item->setAmount($amount->toDecimalString());
        $item->setPricing($req->vatMode, $req->vatRate, $vat?->toDecimalString(), $this->decimalAmount($req->plannedCost));
    }

    /** До копейки по обычным правилам. */
    private function itemAmount(string $qty, string $price): string
    {
        return bcround(bcmul($qty, $price, 2 * self::AMOUNT_SCALE), self::AMOUNT_SCALE);
    }

    private function nextLineIndex(Deal $deal): int
    {
        $max = 0;
        foreach ($deal->getItems() as $item) {
            $max = max($max, $item->getLineIndex());
        }

        return $max + 1;
    }

    private function transactional(callable $operation, ?callable $afterFlush = null): Deal
    {
        $this->em->beginTransaction();

        try {
            $result = $operation();
            $created = null !== $afterFlush && $this->em->getUnitOfWork()->isScheduledForInsert($result);
            $this->em->flush();
            if ($created) {
                $afterFlush($result);
            }
            $this->em->commit();

            return $result;
        } catch (UniqueConstraintViolationException $exception) {
            $this->rollbackSafely();

            // ID из формы уже занят другой сделкой или компанией: форму отправили после переключения.
            throw new ValidationFailed('Такая запись уже есть. Откройте страницу заново и повторите.', previous: $exception);
        } catch (\Throwable $exception) {
            $this->rollbackSafely();

            throw $exception;
        }
    }

    private function rollbackSafely(): void
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            $this->em->rollback();
        }
    }

    private function assertCompanyAccess(User $user, Company $company): void
    {
        if ($company->getUser() === $user) {
            return;
        }

        $member = $this->companyMemberRepository->findActiveOneByCompanyAndUser($company, $user);
        if (!$member) {
            throw new AccessDenied('Нет доступа к компании.');
        }
    }

    private function assertDealAccess(Deal $deal, Company $company): void
    {
        if (!$deal->getId()) {
            throw new DealNotFound('Сделка не найдена.');
        }

        if ($deal->getCompany() !== $company) {
            throw new AccessDenied('Сделка не относится к этой компании.');
        }
    }

    private function assertDealEditable(Deal $deal): void
    {
        if ($deal->isConfirmed()) {
            throw new InvalidDealState('Подтверждённую сделку нельзя изменить: можно только добавить корректировку.');
        }

        if ($deal->isCancelled()) {
            throw new InvalidDealState('Отменённую сделку нельзя изменить.');
        }
    }

    private function assertDealAllowsAdjustment(Deal $deal): void
    {
        if ($deal->isCancelled()) {
            throw new InvalidDealState('К отменённой сделке нельзя добавить корректировку.');
        }
    }

    private function resolveDealNumber(?string $number, Company $company): string
    {
        if (null === $number) {
            return $this->numberGenerator->generate($company);
        }

        $normalized = $this->normalizeNumber($number);

        if (!$normalized) {
            throw new ValidationFailed('Укажите номер сделки.');
        }

        return $normalized;
    }

    private function normalizeNumber(string $number): string
    {
        return trim($number);
    }

    private function findCounterparty(string $counterpartyId, Company $company): Counterparty
    {
        $counterparty = $this->counterpartyRepository->find($counterpartyId);

        if (!$counterparty || $counterparty->getCompany() !== $company || $counterparty->isArchived()) {
            throw new ValidationFailed('Контрагент не найден или в архиве.');
        }

        return $counterparty;
    }

    private function findItem(Deal $deal, string $itemId): DealItem
    {
        foreach ($deal->getItems() as $item) {
            if ($item->getId() === $itemId) {
                return $item;
            }
        }

        throw new ValidationFailed('Позиция не найдена.');
    }

    private function findCharge(Deal $deal, string $chargeId): DealCharge
    {
        foreach ($deal->getCharges() as $charge) {
            if ($charge->getId() === $chargeId) {
                return $charge;
            }
        }

        throw new ValidationFailed('Расход не найден.');
    }
}
