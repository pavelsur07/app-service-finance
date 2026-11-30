<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Загрузить план»: файл по дням → предпросмотр (новые, изменённые, удаляемые дни, строки с ошибками)
 * без записи. Строки с заполненными штуками уходят на «Применить» скрытым полем вместе с отпечатком.
 */
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
final class SalesPlanFileUploadController extends AbstractController
{
    public const string CSRF_ID = 'msp_plan_file';
    public const int MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanXlsxReader $reader,
        private readonly ImportSalesPlanAction $import,
    ) {
    }

    #[Route('/marketplace/sales-plan/plan/file/upload', name: 'marketplace_sales_plan_file_upload', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->request->get('_token', ''))) {
            throw $this->createAccessDeniedException('Недействительный CSRF-токен');
        }
        $month = self::month($request->request->get('month'));

        $file = $request->files->get('plan_file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->fail('Файл не загружен.', $month);
        }
        if ('xlsx' !== strtolower($file->getClientOriginalExtension())) {
            return $this->fail('Нужен файл xlsx — скачайте его кнопкой «Скачать план».', $month);
        }
        if ($file->getSize() > self::MAX_FILE_BYTES) {
            return $this->fail('Файл больше 10 МБ. Разбейте его на части.', $month);
        }

        try {
            $rows = array_values(array_filter($this->reader->read($file->getPathname()), static fn (SalesPlanFileRow $row): bool => '' !== $row->qty));
            $result = ($this->import)($companyId, $rows);
        } catch (InvalidSalesPlanException $e) {
            return $this->fail($e->getMessage(), $month);
        }

        return $this->render('marketplace_sales_plan/plan_import.html.twig', [
            'activeTab' => 'plan',
            'fileName' => $file->getClientOriginalName(),
            'rowsCount' => \count($rows),
            'result' => $result,
            'month' => $month,
            'rowsJson' => json_encode(
                array_map(static fn (SalesPlanFileRow $row): array => [$row->rowNumber, $row->listingId, $row->date, $row->qty, $row->check, $row->unitCost], $rows),
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE,
            ),
        ]);
    }

    public static function month(mixed $value): ?string
    {
        return \is_string($value) && 1 === preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    private function fail(string $message, ?string $month): Response
    {
        $this->addFlash('danger', $message);

        return $this->redirectToRoute('marketplace_sales_plan_plan', array_filter(['month' => $month]));
    }
}
