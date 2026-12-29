<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Exception\DocumentFxRateMissingException;

/**
 * Копия — ручной документ без основания ДДС, то есть рублёвый: валютные суммы переводятся
 * в рубли по курсу оригинала, иначе доллары стали бы рублями один к одному.
 */
final readonly class DocumentCopyBuilder
{
    public function __construct(private DocumentRubValuation $rubValuation)
    {
    }

    /** @throws \DomainException документ сделки, зарплаты или возврата */
    public static function assertCopyable(Document $source): void
    {
        $source->assertNotManagedRevision();
        if (DocumentPlContribution::hasRefund($source)) {
            // У копии нет операции ДДС: возврат стал бы обычным расходом.
            throw new \DomainException('Документ возврата нельзя скопировать: копия попала бы в ОПиУ как обычный расход или доход. Создайте документ из операции ДДС.');
        }
    }

    /**
     * Несохранённая копия с новым ID.
     *
     * @throws \DomainException
     * @throws DocumentFxRateMissingException
     */
    public function build(Document $source, string $id): Document
    {
        self::assertCopyable($source);
        $rates = $this->rubValuation->forDocuments([$source]);
        $copy = (new Document($id, $source->getCompany()))
            ->setDate($source->getDate())
            ->setNumber($source->getNumber())
            ->setType($source->getType())
            ->setCounterparty($source->getCounterparty())
            ->setProjectDirection($source->getProjectDirection())
            ->setResponsibilityCenterId($source->getResponsibilityCenterId())
            ->setDescription($source->getDescription())
            ->setStatus($source->getStatus());
        foreach ($source->getOperations() as $operation) {
            $copy->addOperation((new DocumentOperation())
                ->setPlCategory($operation->getPlCategory())
                ->setAmount($rates->toRubOrFail($source, $operation->getAmount()))
                ->setProjectDirection($operation->getProjectDirection())
                ->setResponsibilityCenterId($operation->getResponsibilityCenterId())
                ->setComment($operation->getComment()));
        }

        return $copy;
    }
}
