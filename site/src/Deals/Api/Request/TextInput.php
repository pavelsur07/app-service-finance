<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

/** Текст из JSON: без управляющих символов (нулевой байт обрезал бы его в БД) и пробелов по краям. */
final class TextInput
{
    public static function clean(?string $value): string
    {
        return trim((string) preg_replace('/\p{Cc}+/u', '', (string) $value));
    }

    /** Необязательное поле: пустой текст — null, как у форм Symfony. */
    public static function orNull(?string $value): ?string
    {
        $value = self::clean($value);

        return '' === $value ? null : $value;
    }
}
