<?php

declare(strict_types=1);

namespace App\Cash\Application\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanHistory;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Application\Service\PaymentPlan\TimelinePlanEditor;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as Status;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Company\Entity\Company;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ChangeTimelineAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private PaymentPlanRepository $plans,
        private PaymentPlanService $service,
        private TimelinePlanEditor $editor,
        private PaymentPlanHistory $history,
    ) {
    }

    /** @param array<string,mixed> $input
     * @return array{undo:?string}
     */
    public function __invoke(Company $company, string $actor, array $input, \DateTimeImmutable $today): array
    {
        return $this->em->wrapInTransaction(function () use ($company, $actor, $input, $today): array {
            $companyId = (string) $company->getId();
            $action = $input['action'] ?? '';
            $db = $this->em->getConnection();
            $db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$companyId.':timeline:'.$actor]);
            $batch = Uuid::uuid7()->toString();
            $before = $changed = $undo = [];
            if ('create' === $action) {
                $key = TimelinePlanEditor::id($input['key'] ?? null);
                if ('7' !== $key[14]) {
                    throw new \DomainException('Неверный ключ создания.');
                }
                $db->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
                if ($this->plans->findOneByIdAndCompanyId($key, $companyId)) {
                    return ['undo' => null];
                }
                $changed = $this->editor->createSeries($company, $input, $today);
                $rule = $changed[0]->getRecurrenceRule();
                if (null !== $rule) {
                    $this->em->persist($rule);
                }
                foreach ($changed as $plan) {
                    $this->em->persist($plan);
                }
            } else {
                if ('undo' === $action) {
                    $token = TimelinePlanEditor::id($input['token'] ?? null);
                    $undo = $this->history->last($companyId, $actor, $token);
                    $ids = array_keys($undo);
                } else {
                    $ids = TimelinePlanEditor::ids($input);
                }
                $target = $ids[0];
                if ('edit' === $action && true === ($input['following'] ?? false)) {
                    $ids = $db->fetchFirstColumn(<<<'SQL'
                        SELECT p.id FROM payment_plan p JOIN payment_plan seed ON seed.recurrence_rule_id=p.recurrence_rule_id
                        WHERE seed.id=? AND seed.company_id=? AND p.company_id=seed.company_id
                        AND COALESCE(p.original_date,p.document_date) >= COALESCE(seed.original_date,seed.document_date) AND p.status NOT IN ('PAID','CANCELED') ORDER BY p.id
                        SQL, [$target, $companyId]);
                    if (!in_array($target, $ids, true)) {
                        throw new NotFoundHttpException();
                    }
                } elseif ('edit' === $action && 1 !== count($ids)) {
                    throw new \DomainException('Выберите одну операцию.');
                }
                foreach ($ids as $id) {
                    $plan = $this->plans->findOneByIdAndCompanyId($id, $companyId) ?? throw new NotFoundHttpException();
                    $this->em->refresh($plan, LockMode::PESSIMISTIC_WRITE);
                    // План-перевод в прогноз не входит: его можно только отменить и вернуть отмену.
                    if (PaymentPlanType::TRANSFER === $plan->getType() && !in_array($action, ['cancel', 'undo'], true)) {
                        throw new NotFoundHttpException();
                    }
                    $expected = $undo[$id]['version'] ?? $input['versions'][$id] ?? null;
                    if ((null !== $expected && $expected !== $plan->getVersion()) || $db->fetchOne('SELECT 1 FROM payment_plan_match WHERE company_id=? AND plan_id=?', [$companyId, $id])) {
                        throw new \DomainException('План изменён или связан с операцией. Обновите календарь.');
                    }
                    if ('undo' === $action) {
                        $old = json_decode($undo[$id]['previous'], true, 512, \JSON_THROW_ON_ERROR);
                        if (!$old) {
                            $plan->setStatus(Status::CANCELED);
                            $plan->getRecurrenceRule()?->setActive(false);
                        } else {
                            $this->editor->apply($company, $old, $plan, $today, true);
                        }
                        continue;
                    }
                    $before[$id] = $this->history->state($plan);
                    $this->change($plan, $input, $today, $target !== $id);
                    $changed[] = $plan;
                }
                if (isset($token)) {
                    $this->history->undo($companyId, $actor, $token);

                    return ['undo' => null];
                }
            }
            try {
                $this->em->flush();
            } catch (UniqueConstraintViolationException $error) {
                if ('create' !== $action) {
                    throw $error;
                }
                throw new NotFoundHttpException('Ключ создания недоступен.');
            }
            foreach ($changed as $plan) {
                $this->history->record($plan, $actor, $before[$plan->getId()] ?? [], $batch);
            }

            return ['undo' => $batch];
        });
    }

    /** @param array<string,mixed> $input */
    private function change(PaymentPlan $plan, array $input, \DateTimeImmutable $today, bool $following): void
    {
        $action = $input['action'] ?? '';
        if ('return' === $action && Status::PAID === $plan->getStatus()) {
            $plan->setStatus(Status::PLANNED);

            return;
        }
        if (in_array($plan->getStatus(), [Status::PAID, Status::CANCELED], true)) {
            throw new \DomainException('Операция уже оплачена или отменена.');
        }
        if ('move' === $action) {
            $date = TimelinePlanEditor::date($input['date'] ?? null);
            TimelinePlanEditor::validateMove($plan->isFrozen(), $date, $today);
            $plan->setPlannedAt($date);
        } elseif ('edit' === $action) {
            if ($following) {
                $input['date'] = $plan->getPlannedAt()?->format('Y-m-d');
            }
            $this->editor->apply($plan->getCompany(), $input, $plan, $today);
        } elseif (in_array($action, ['approve', 'pay', 'cancel'], true)) {
            if (Status::DRAFT === $plan->getStatus()) {
                $this->service->transitionStatus($plan, Status::PLANNED->value);
            }
            $this->service->transitionStatus($plan, match ($action) {
                'approve' => Status::APPROVED->value,
                'pay' => Status::PAID->value,
                default => Status::CANCELED->value,
            });
        } else {
            throw new \DomainException('Неизвестное действие.');
        }
    }
}
