<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

/** Необязательный текст из JSON: пробелы по краям убраны, пустой — null, как у форм Symfony. */
final class TextInput
{
    public static function orNull(?string $value): ?string
    {
        $value = trim((string) $value);

        return '' === $value ? null : $value;
    }
}
