<?php

declare(strict_types=1);

namespace App\Cash\Application\Document;

use App\Cash\Application\Service\Document\CashTransactionToDocumentService;
use App\Cash\Application\Service\Document\RefundPlReview;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DecideRefundPlAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private RefundPlReview $review,
        private CashTransactionToDocumentService $documents,
    ) {
    }

    public function __invoke(string $companyId, string $refundId, string $actorId, string $choice, string $version): void
    {
        $changed = $this->em->wrapInTransaction(function () use ($companyId, $refundId, $actorId, $choice, $version): bool {
            $db = $this->em->getConnection();
            $this->em->clear();
            $db->fetchOne('SELECT id FROM companies WHERE id = ? FOR SHARE', [$companyId]);
            // Порядок как при связывании. Все частичные возвраты сериализуются по исходной оплате.
            $ids = $db->fetchFirstColumn(<<<'SQL'
                SELECT t.id FROM cash_refund l JOIN cash_transaction t
                  ON t.company_id = l.company_id AND t.id IN (l.original_id, l.refund_id)
                WHERE l.company_id = ? AND l.refund_id = ? ORDER BY t.id FOR UPDATE OF t
                SQL, [$companyId, $refundId]);
            if (2 !== count($ids)) {
                throw new \DomainException('Связь возврата с оплатой не найдена.');
            }
            $plan = $this->review->plan($companyId, $refundId);
            if (!in_array($plan->original->getId(), $ids, true)) {
                throw new \DomainException('Исходная оплата изменилась.');
            }
            if ($plan->decision === $choice) {
                return false;
            }
            if ($plan->version !== $version || !in_array($choice, $plan->choices, true)) {
                throw new \DomainException('Решение недоступно. Проверьте сумму, документы и остаток сторно заново.');
            }
            $key = ['company_id' => $companyId, 'refund_id' => $refundId];
            if ('reset' === $choice) {
                $db->delete('cash_refund_pl', $key);

                return false;
            }
            if (null !== $plan->category && 'exclude' !== $choice) {
                $flow = $db->fetchOne('SELECT flow FROM pl_categories WHERE company_id = ? AND id = ? FOR SHARE', [$companyId, $plan->category->getId()]);
                if ($flow !== $plan->category->getFlow()->value) {
                    throw new \DomainException('Движение статьи изменилось. Проверьте решение заново.');
                }
            }
            $source = $plan->source;
            $reversal = $plan->reversal;
            $created = [];
            if ('exclude' !== $choice && null === $source) {
                $source = $this->documents->createFromCashTransaction($plan->original, $plan->recognition);
                $created[] = $source;
            }
            if ('reverse' === $choice && null === $reversal) {
                $reversal = $this->documents->createFromCashTransaction($plan->refund, $plan->refund->getAmount(), $source);
                $created[] = $reversal;
            }
            foreach ($created as $document) {
                $this->em->persist($document);
            }
            $this->em->flush();
            if ('balance' !== $choice) {
                $db->insert('cash_refund_pl', $key + [
                    'decision' => $choice,
                    'actor_id' => $actorId,
                    'decided_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                    'original_document_id' => 'exclude' === $choice ? null : $source?->getId(),
                    'refund_document_id' => $reversal?->getId(),
                ]);
            }
            foreach ($created as $document) {
                $this->documents->updatePlRegister($document);
            }

            return [] !== $created;
        });
        if ($changed) {
            $this->documents->invalidatePlRegisterCache($companyId);
        }
    }
}
