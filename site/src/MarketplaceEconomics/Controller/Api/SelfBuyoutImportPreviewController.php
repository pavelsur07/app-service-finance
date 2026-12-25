<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceEconomics\Api\Response\SelfBuyoutPreviewRowResponse;
use App\MarketplaceEconomics\Application\Service\SelfBuyoutImportParser;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use App\MarketplaceEconomics\Infrastructure\Xlsx\SelfBuyoutXlsxReader;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Предпросмотр файла отметок самовыкупа (xlsx): строки с найденным товаром или ошибкой. Ничего не пишет —
 * исправные строки остров отправляет на запись. Поле формы — `file`; CSRF — `X-CSRF-Token`.
 */
#[OA\Tag(name: 'MarketplaceEconomics')]
#[IsGranted('ROLE_COMPANY_USER')]
// подраздел «Маркетплейсов»: своё право «Самовыкупы» (ModuleAccessMap) и чтение маркетплейсов
#[IsGranted(ModuleAccess::MARKETPLACE_READ)]
#[IsGranted(ModuleAccess::SELF_BUYOUTS_WRITE)]
#[Route('/api/marketplace-economics/self-buyouts/import', name: 'api_marketplace_economics_self_buyouts_import', methods: ['POST'])]
final class SelfBuyoutImportPreviewController extends AbstractController
{
    public const int MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SelfBuyoutXlsxReader $reader,
        private readonly SelfBuyoutImportParser $parser,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Post(summary: 'Разобрать файл отметок самовыкупа', tags: ['MarketplaceEconomics'])]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['file'], properties: [
        new OA\Property(property: 'file', description: 'xlsx: «Дата», «Артикул», «Штук»; необязательно «Цена продажи, ₽», «Маркетплейс», «Вознаграждение, ₽», «Товар вернулся»', type: 'string', format: 'binary'),
    ])))]
    #[OA\Response(response: 200, description: 'Строки файла', content: new OA\JsonContent(required: ['rows', 'valid', 'invalid'], properties: [
        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(ref: new Model(type: SelfBuyoutPreviewRowResponse::class))),
        new OA\Property(property: 'valid', type: 'integer'),
        new OA\Property(property: 'invalid', type: 'integer'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Файл не загружен, не xlsx, больше 10 МБ или без нужных колонок')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InvalidSelfBuyoutException('Файл не загружен.');
        }
        if ('xlsx' !== strtolower($file->getClientOriginalExtension())) {
            throw new InvalidSelfBuyoutException('Нужен файл .xlsx.');
        }
        if ($file->getSize() > self::MAX_FILE_BYTES) {
            throw new InvalidSelfBuyoutException('Файл больше 10 МБ. Разбейте его на части.');
        }

        $rows = $this->parser->parse($companyId, $this->reader->read($file->getPathname()), $this->clock->now());
        $invalid = \count(array_filter($rows, static fn ($row): bool => null !== $row->error));

        return $this->json([
            'rows' => array_map(static fn ($row): array => (new SelfBuyoutPreviewRowResponse($row))->toArray(), $rows),
            'valid' => \count($rows) - $invalid,
            'invalid' => $invalid,
        ]);
    }
}
