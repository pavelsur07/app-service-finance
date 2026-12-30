<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Api\Request\CashFileImportCommitRequest;
use App\Cash\Application\Import\File\ConfirmCashFileImportAction;
use App\Cash\Application\Import\File\DispatchCashFileImportJobAction;
use App\Cash\Entity\Import\CashFileImportJob;
use App\Cash\Exception\CashFileImportConfirmationException;
use App\Cash\Exception\CashFileImportSelectionException;
use App\Cash\Exception\CashImportStateException;
use App\Cash\Exception\InvalidCashFileMappingException;
use App\Cash\Http\CashFileImportPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use App\Shared\Service\Storage\ObjectStorageException;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Запуск импорта файла по плану с экрана. Повтор возвращает то же задание. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/file/commit', name: 'api_cash_import_file_commit', methods: ['POST'])]
final class CashFileImportCommitApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashFileImportPage $page,
        private readonly ConfirmCashFileImportAction $confirm,
        private readonly DispatchCashFileImportJobAction $dispatch,
    ) {
    }

    #[OA\Post(summary: 'Запустить импорт файла', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashFileImportCommitRequest::class)))]
    #[OA\Response(response: 200, description: 'Задание поставлено или уже было', content: new OA\JsonContent(required: ['job_id', 'delivered'], properties: [
        new OA\Property(property: 'job_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'delivered', description: 'false — задание сохранено, но очередь недоступна: доставку повторит восстановитель', type: 'boolean'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи, неверный X-CSRF-Token или план не от этого файла')]
    #[OA\Response(response: 409, description: 'cash_import_lost, cash_import_mapping_required, cash_import_started, cash_import_changed — на какой шаг вернуться')]
    #[OA\Response(response: 422, description: 'validation_failed')]
    public function __invoke(Request $request, #[MapRequestPayload(validationFailedStatusCode: 422)] CashFileImportCommitRequest $input): JsonResponse
    {
        $session = $request->getSession();
        $state = $this->page->state($session, $this->companyService->getActiveCompany());
        $payload = $state->payload;
        $mapping = $payload['mapping'] ?? null;
        if (!is_array($mapping) || [] === $mapping) {
            throw CashImportStateException::mappingRequired();
        }
        if ($input->planId !== ($payload['description_plan'] ?? null)) {
            throw CashImportStateException::changed();
        }
        if (is_string($payload['committed_job_id'] ?? null)) {
            return $this->json(['job_id' => $payload['committed_job_id'], 'delivered' => true === ($payload['delivered'] ?? null)]);
        }
        $fileName = $payload['file_name'] ?? null;
        $extension = $payload['stored_ext'] ?? null;
        $selection = is_array($payload['selected_descriptions'] ?? null) ? $payload['selected_descriptions'] : [];
        if (!is_string($fileName) || '' === $fileName) {
            throw CashImportStateException::lost('Не удалось определить имя файла. Загрузите файл заново.');
        }
        try {
            $job = ($this->confirm)($state->account, $fileName, $this->page->fileHash($payload), $mapping, is_string($extension) ? $extension : null, $this->page->actorId($this->getUser()), $input->planId, $selection, $input->visible, $input->selected);
        } catch (InvalidCashFileMappingException $exception) {
            throw CashImportStateException::mappingRequired($exception->getMessage(), $exception);
        } catch (CashFileImportSelectionException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (CashFileImportConfirmationException $exception) {
            $this->page->invalidatePlan($session, $payload);
            throw CashImportStateException::changed($exception->getMessage(), $exception);
        } catch (\DomainException $exception) {
            $this->page->invalidatePlan($session, $payload);
            throw CashImportStateException::changed('План импорта устарел или повреждён. Проверьте новый план и повторно выберите обновления.', $exception);
        } catch (ObjectStorageException $exception) {
            $this->page->invalidatePlan($session, $payload);
            throw CashImportStateException::lost('План импорта недоступен. Загрузите файл заново.', $exception);
        }
        $payload['selected_descriptions'] = $job->getOptions()['selected_descriptions'] ?? [];
        $payload['committed_job_id'] = $job->getId();
        $session->set(CashFileImportPage::SESSION_KEY, $payload);
        $delivered = CashFileImportJob::STATUS_QUEUED !== $job->getStatus() || ($this->dispatch)((string) $job->getCompany()->getId(), (string) $job->getId());
        // Повтор запуска вернёт тот же ответ: предупреждение об очереди не теряется.
        $session->set(CashFileImportPage::SESSION_KEY, ['delivered' => $delivered] + $payload);

        return $this->json(['job_id' => $job->getId(), 'delivered' => $delivered]);
    }
}
