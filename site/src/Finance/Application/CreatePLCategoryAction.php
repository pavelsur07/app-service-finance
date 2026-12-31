<?php

declare(strict_types=1);

namespace App\Finance\Application;

use App\Finance\Entity\PLCategory;
use App\Finance\Exception\PLCategoryAlreadySavedException;
use App\Finance\Repository\PLCategoryRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/** Новая статья ОПиУ: встаёт последней среди соседних; id статьи — ключ повтора из формы. */
final readonly class CreatePLCategoryAction
{
    public function __construct(
        private PLCategoryRepository $categories,
        private SavePLCategoryAction $save,
    ) {
    }

    public function __invoke(PLCategory $draft): void
    {
        $draft->setSortOrder($this->categories->getNextSortOrder($draft->getCompany(), $draft->getParent()));
        try {
            ($this->save)($draft);
        } catch (UniqueConstraintViolationException $exception) {
            // Транзакция откатилась: статью записал параллельный повтор либо занят код или ключ.
            if (!$this->isRepeat($draft)) {
                throw new \DomainException('Код или ключ статьи уже занят. Обновите страницу и повторите.', 0, $exception);
            }
        }
    }

    /**
     * Статья с этим ключом уже записана с теми же данными. Порядок не сравнивается: его назначает сервер.
     *
     * @param bool $parsed все присланные поля разобраны: неразобранное в черновик не попало, и сравнение его не заметит
     *
     * @throws PLCategoryAlreadySavedException записана с другими данными
     */
    public function isRepeat(PLCategory $draft, bool $parsed = true): bool
    {
        $saved = $this->categories->findOneForCompany((string) $draft->getId(), (string) $draft->getCompany()->getId());
        if (null === $saved) {
            return false;
        }
        if (!$parsed || !$draft->hasSameContent($saved)) {
            throw PLCategoryAlreadySavedException::named($saved->getName());
        }

        return true;
    }
}
