<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AiCategorization;

/**
 * Ответ сервиса по контракту `categorize_output`.
 */
final class CashCategorizationOutput
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * Разбор `categorize_output`: operation_id → статья и уверенность; null — нарушение контракта.
     *
     * @param array<string, mixed> $output
     *
     * @return array<string, array{categoryId: ?string, confidence: float}>|null
     */
    public static function items(array $output): ?array
    {
        $items = $output['items'] ?? null;
        if (!\is_array($items) || !array_is_list($items)) {
            return null;
        }
        $parsed = [];
        foreach ($items as $item) {
            if (!\is_array($item)) {
                return null;
            }
            $operationId = $item['operation_id'] ?? null;
            $categoryId = $item['category_id'] ?? null;
            $confidence = $item['confidence'] ?? null;
            if (!\is_string($operationId)
                || (null !== $categoryId && (!\is_string($categoryId) || 1 !== preg_match(self::UUID, $categoryId)))
                || !(\is_float($confidence) || \is_int($confidence))
                || $confidence < 0 || $confidence > 1) {
                return null;
            }
            $parsed[$operationId] = ['categoryId' => $categoryId, 'confidence' => (float) $confidence];
        }

        return $parsed;
    }
}
