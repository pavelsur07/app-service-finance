<?php

declare(strict_types=1);

namespace App\Company\Api\Request;

use App\Company\Enum\CounterpartyType;
use Symfony\Component\Validator\Constraints as Assert;

/** Отбор списка контрагентов; имена параметров — как в адресе страницы. */
final readonly class CounterpartyListRequest
{
    public const int PER_PAGE = 50;
    private const int MAX_PER_PAGE = 200;

    public function __construct(
        #[Assert\Length(max: 255, maxMessage: 'Запрос не длиннее 255 символов.')]
        public string $q = '',
        public ?CounterpartyType $type = null,
        public bool $show_archived = false,
        #[Assert\Positive(message: 'Страница — целое число от 1.')]
        public int $page = 1,
        #[Assert\Range(notInRangeMessage: 'Размер списка — от {{ min }} до {{ max }}.', min: 1, max: self::MAX_PER_PAGE)]
        public int $limit = self::PER_PAGE,
    ) {
    }
}
