<?php

declare(strict_types=1);

namespace App\Company\Application;

use App\Company\Application\DTO\CounterpartyFormData;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Company;
use App\Company\Exception\CounterpartyAlreadySavedException;
use App\Company\Exception\CounterpartyInnAlreadyExistsException;
use App\Company\Repository\CounterpartyRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/** Создание контрагента с ключом повтора: повтор после обрыва связи не создаёт второго. */
final readonly class CreateCounterpartyAction
{
    public function __construct(
        private SaveCounterpartyAction $save,
        private CounterpartyRepository $repository,
        private CounterpartyNameNormalizer $normalizer,
    ) {
    }

    /**
     * @param string $id ключ повтора — он же id контрагента
     *
     * @throws CounterpartyAlreadySavedException записан с другими данными
     * @throws CounterpartyInnAlreadyExistsException
     */
    public function __invoke(Company $company, string $id, CounterpartyFormData $data): void
    {
        if ($this->isRepeat($company, $id, $data)) {
            return;
        }
        try {
            ($this->save)($company, $data, id: $id);
        } catch (CounterpartyInnAlreadyExistsException|UniqueConstraintViolationException $exception) {
            // Параллельный повтор успел записать контрагента: его же ИНН или ключ и заняты.
            if ($this->isRepeat($company, $id, $data)) {
                return;
            }
            throw $exception instanceof CounterpartyInnAlreadyExistsException ? $exception : new \DomainException('Ключ повтора уже занят. Обновите страницу и повторите.', 0, $exception);
        }
    }

    /** @phpstan-impure параллельный запрос может записать контрагента между вызовами */
    private function isRepeat(Company $company, string $id, CounterpartyFormData $data): bool
    {
        $saved = $this->repository->findOneByIdAndCompany($id, (string) $company->getId());
        if (null === $saved) {
            return false;
        }
        $same = $this->normalizer->normalize((string) $data->name)->display === $saved->getName()
            && $data->inn === $saved->getInn()
            && $data->kpp === $saved->getKpp()
            && $data->type === $saved->getType();

        return $same ?: throw CounterpartyAlreadySavedException::named($saved->getName());
    }
}
