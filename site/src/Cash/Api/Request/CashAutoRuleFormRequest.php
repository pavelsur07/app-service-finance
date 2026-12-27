<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Проверка (POST /api/cash/auto-rules/preview) и сохранение (POST …/save) формы правила.
 * `rule_id` — правка сохранённого правила, без него — новое.
 */
#[OA\Schema(schema: 'CashAutoRuleFormRequest', required: ['values'], properties: [
    new OA\Property(property: 'rule_id', description: 'Правило для правки; нет — новое правило', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'draft_id', description: 'Новое правило: в проверке — ID назначения (fromBatch), в сохранении — draft_id из ответа проверки', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'confirmation', description: 'Сохранение: подпись из ответа проверки', type: 'string', nullable: true),
    new OA\Property(property: 'values', ref: new Model(type: CashAutoRuleFormValues::class)),
])]
final readonly class CashAutoRuleFormRequest
{
    /**
     * @param array<mixed> $values
     */
    public function __construct(
        #[SerializedName('rule_id')]
        #[Assert\Uuid(strict: false)]
        public ?string $ruleId = null,
        #[SerializedName('draft_id')]
        #[Assert\Uuid(strict: false)]
        public ?string $draftId = null,
        public ?string $confirmation = null,
        public array $values = [],
        /** `?exclusion` формы правки: при проверке предложение сверяется с текущей редакцией правила. */
        #[Assert\Length(max: 64)]
        public ?string $exclusion = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        return CashAutoRuleFormValues::toFormData($this->values);
    }
}
