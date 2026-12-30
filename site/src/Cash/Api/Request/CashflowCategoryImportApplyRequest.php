<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Применение загрузки: всё, что вернул предпросмотр. */
final readonly class CashflowCategoryImportApplyRequest
{
    /**
     * @param string $payload содержимое файла, JSON
     * @param list<string> $newIds
     */
    public function __construct(
        #[Assert\Length(max: 2_097_152, maxMessage: 'Файл слишком большой.', countUnit: Assert\Length::COUNT_BYTES)]
        public string $payload,
        #[Assert\All([new Assert\Uuid(message: 'Неверный список новых статей.')])]
        public array $newIds,
        #[Assert\NotBlank(message: 'Откройте предпросмотр заново.')]
        public string $fingerprint,
    ) {
    }
}
