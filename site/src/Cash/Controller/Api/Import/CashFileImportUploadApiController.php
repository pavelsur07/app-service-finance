<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Application\Import\File\UploadCashFileImportAction;
use App\Cash\Domain\Identifier\CanonicalUuid;
use App\Cash\Exception\CashImportStorageException;
use App\Cash\Exception\InvalidCashImportFileException;
use App\Cash\Http\CashFileImportPage;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Загрузка файла xlsx/xls/csv в выбранную кассу. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/file', name: 'api_cash_import_file_upload', methods: ['POST'])]
final class CashFileImportUploadApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly MoneyAccountRepository $accounts,
        private readonly UploadCashFileImportAction $upload,
    ) {
    }

    #[OA\Post(summary: 'Загрузить файл операций', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['money_account_id', 'import_file'], properties: [new OA\Property(property: 'money_account_id', type: 'string', format: 'uuid'), new OA\Property(property: 'import_file', type: 'string', format: 'binary')])))]
    #[OA\Response(response: 204, description: 'Файл принят, дальше — колонки')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'cash_import_file_invalid — касса не найдена или файл не подходит')]
    #[OA\Response(response: 503, description: 'cash_import_storage_failed — файл не сохранён, можно повторить')]
    public function __invoke(Request $request): JsonResponse
    {
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile) {
            throw new InvalidCashImportFileException('Загрузите файл для импорта.');
        }
        $accountId = $request->request->all()['money_account_id'] ?? null;
        $account = is_string($accountId) && CanonicalUuid::isValid($accountId) ? $this->accounts->findOneByIdAndCompanyId($accountId, (string) $this->companyService->getActiveCompany()->getId()) : null;
        if (null === $account || !$account->isActive()) {
            throw new InvalidCashImportFileException('Выбранная касса не найдена.');
        }
        try {
            $payload = ($this->upload)($account, $file->getPathname(), $file->getClientOriginalName(), $file->isValid());
        } catch (InvalidCashImportFileException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            throw new CashImportStorageException($exception);
        }
        $request->getSession()->set(CashFileImportPage::SESSION_KEY, $payload);

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
