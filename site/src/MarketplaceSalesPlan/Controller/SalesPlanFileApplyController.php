<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Применить» предпросмотр файла плана: строки из скрытого поля пересчитываются под блокировкой и
 * пишутся, только если план совпал с показанным (отпечаток).
 */
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
final class SalesPlanFileApplyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ImportSalesPlanAction $import,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan/file/apply', name: 'marketplace_sales_plan_file_apply', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if (!$this->isCsrfTokenValid(SalesPlanFileUploadController::CSRF_ID, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }
        $month = SalesPlanFileUploadController::month($request->request->get('month'));

        try {
            $result = ($this->import)($companyId, self::rows((string) $request->request->get('rows', '')), (string) $request->request->get('fingerprint', ''));
            $this->addFlash('success', $result->isEmpty()
                ? 'Изменений нет: план уже совпадает с файлом.'
                : sprintf('План обновлён: новых дней %d, изменённых %d, удалённых %d.', $result->count('new'), $result->count('changed'), $result->count('deleted')));
        } catch (\DomainException $e) {
            // Устаревший предпросмотр, порченое скрытое поле.
            $this->addFlash('danger', $e->getMessage());
        }

        return $this->redirectToRoute('marketplace_sales_plan_plan', array_filter(['month' => $month]));
    }

    /**
     * @return list<SalesPlanFileRow>
     */
    private static function rows(string $json): array
    {
        try {
            $data = json_decode($json, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!\is_array($data) || !array_is_list($data)) {
            throw new InvalidSalesPlanException('Данные предпросмотра повреждены. Загрузите файл заново.');
        }

        $rows = [];
        foreach ($data as $row) {
            if (!\is_array($row) || !array_is_list($row) || 6 !== \count($row) || !\is_int($row[0])
                || 5 !== \count(array_filter(\array_slice($row, 1), \is_string(...)))) {
                throw new InvalidSalesPlanException('Данные предпросмотра повреждены. Загрузите файл заново.');
            }
            /* @var array{int, string, string, string, string, string} $row */
            $rows[] = new SalesPlanFileRow(...$row);
        }

        return $rows;
    }
}
