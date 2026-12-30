<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/**
 * Действие проверки статей невозможно: не всё решено, период уже закрыт, операция вне проверки, статья недоступна.
 */
final class CashCategoryReviewStateException extends \DomainException
{
    public static function undecided(int $count): self
    {
        return new self(sprintf('Не решено операций: %d. Проверку можно закрыть, когда у каждой есть вердикт.', $count));
    }

    public static function notInReview(): self
    {
        return new self('Операция больше не в текущей проверке. Обновите страницу.');
    }

    public static function categoryChanged(): self
    {
        return new self('Операция изменилась, пока открыт экран. Обновите страницу и проверьте снова.');
    }

    public static function categoryRequired(): self
    {
        return new self('У операции нет статьи: выберите статью и нажмите «Исправить».');
    }

    public static function categoryUnavailable(): self
    {
        return new self('Эту статью выбрать нельзя: нужна действующая статья без вложенных, не системная.');
    }

    public static function aiCheckPending(): self
    {
        return new self('ИИ ещё перепроверяет операции. Закройте проверку, когда придёт ответ, — обычно в течение часа.');
    }

    public static function nothingToUndo(): self
    {
        return new self('Отменять нечего: операция не решена. Обновите страницу.');
    }

    public static function monthClosed(): self
    {
        return new self('Проверка за этот месяц уже закрыта. Обновите страницу.');
    }

    public static function stale(): self
    {
        return new self('Форма устарела. Обновите страницу.');
    }
}
