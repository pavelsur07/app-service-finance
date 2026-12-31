<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Company\Facade\CompanyFacade;
use App\Finance\Api\Request\PLCategoryImportApplyRequest;
use App\Finance\Api\Response\PLCategoryImportOptions;
use App\Finance\Api\Response\PLCategoryImportPlan;
use App\Finance\Api\Response\PLCategoryImportPreview;
use App\Finance\Application\Action\ApplyDefaultPLTemplateAction;
use App\Finance\Application\Action\ImportPLCategoryTreeAction;
use App\Finance\Application\Command\ImportPLCategoryTreeCommand;
use App\Finance\Application\DTO\ImportPLCategoryTreeResult;
use App\Finance\Application\DTO\PLCategoryTreeNode;
use App\Finance\Application\Service\PLCategoryTreeExporter;
use App\Finance\Application\Service\PLCategoryTreeFileReader;
use App\Finance\Enum\PLTemplateApplicationSource;
use App\Finance\Repository\PLCategoryRepository;
use App\Finance\Repository\PLTemplateApplicationRepository;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Импорт дерева статей ОПиУ в активную компанию для JSON API: из другой компании, файла или базового шаблона. */
final readonly class PLCategoryImport
{
    public function __construct(
        private CompanyFacade $companies,
        private PLCategoryRepository $categories,
        private PLTemplateApplicationRepository $templateApplications,
        private PLCategoryTreeExporter $exporter,
        private PLCategoryTreeFileReader $reader,
        private ImportPLCategoryTreeAction $import,
        private ApplyDefaultPLTemplateAction $applyTemplate,
    ) {
    }

    public function options(Company $target, User $user): PLCategoryImportOptions
    {
        $targetId = (string) $target->getId();
        $origin = $this->templateApplications->findLatestByCompanyId($targetId);

        return new PLCategoryImportOptions(
            array_values(array_filter(
                $this->companies->listAccessibleCompaniesForUser((string) $user->getId()),
                static fn (array $company): bool => $company['id'] !== $targetId,
            )),
            BusinessProfile::UNIVERSAL === $target->getBusinessProfile(),
            $target->getBusinessProfile()->label(),
            null === $origin ? null : [
                'profileLabel' => $origin->getProfile()->label(),
                'marketplace' => PLTemplateApplicationSource::MARKETPLACE_EXTENSION === $origin->getSource(),
                'appliedAt' => $origin->getAppliedAt()->format('Y-m-d'),
            ],
        );
    }

    public function previewCompany(Company $target, User $user, string $sourceCompanyId): PLCategoryImportPreview
    {
        return $this->previewBothModes($target, $this->companyNodes($target, $user, $sourceCompanyId));
    }

    public function previewFile(Company $target, string $fileName, string $json): PLCategoryImportPreview
    {
        return $this->previewBothModes($target, $this->reader->read($json), $fileName, $json);
    }

    public function previewTemplate(Company $target): PLCategoryImportPreview
    {
        return new PLCategoryImportPreview(null, null, PLCategoryImportPlan::fromResult($this->template($target, true)), null, null, null);
    }

    public function apply(Company $target, User $user, PLCategoryImportApplyRequest $request): ImportPLCategoryTreeResult
    {
        if ('template' === $request->source) {
            return $this->template($target, false);
        }
        $nodes = 'file' === $request->source
            ? $this->reader->read($request->payload ?? throw new \DomainException('Данные предпросмотра не получены — загрузите файл заново.'))
            : $this->companyNodes($target, $user, $request->sourceCompanyId ?? '');
        // Применяется ровно тот план, отпечаток которого был на экране.
        if (null === $request->fingerprint || '' === $request->fingerprint) {
            throw new \DomainException('Данные предпросмотра не получены — откройте предпросмотр заново.');
        }

        return ($this->import)(new ImportPLCategoryTreeCommand($nodes, (string) $target->getId(), false, updateExisting: $request->updateExisting, expectedFingerprint: $request->fingerprint));
    }

    private function template(Company $target, bool $dryRun): ImportPLCategoryTreeResult
    {
        return ($this->applyTemplate)((string) $target->getId(), $dryRun, PLTemplateApplicationSource::SCREEN, $target->getBusinessProfile());
    }

    /**
     * «Только добавить» — то, что применится по умолчанию, и «добавить и обновить». Режимы отказывают независимо:
     * обновление может упереться в предел вложенности, а «только добавить» — в совпавшую статью, которая без
     * обновления не годится в родители новым. Отказ обоих — ошибка предпросмотра.
     *
     * @param list<PLCategoryTreeNode> $nodes
     */
    private function previewBothModes(Company $target, array $nodes, ?string $fileName = null, ?string $payload = null): PLCategoryImportPreview
    {
        $run = function (bool $updateExisting) use ($nodes, $target): PLCategoryImportPlan|\DomainException {
            try {
                return PLCategoryImportPlan::fromResult(($this->import)(new ImportPLCategoryTreeCommand($nodes, (string) $target->getId(), true, updateExisting: $updateExisting)));
            } catch (\DomainException $e) {
                return $e;
            }
        };
        $keep = $run(false);
        $update = $run(true);
        if ($keep instanceof \DomainException && $update instanceof \DomainException) {
            throw $keep;
        }

        return new PLCategoryImportPreview(
            $fileName,
            $payload,
            $keep instanceof PLCategoryImportPlan ? $keep : null,
            $keep instanceof \DomainException ? $keep->getMessage() : null,
            $update instanceof PLCategoryImportPlan ? $update : null,
            $update instanceof \DomainException ? $update->getMessage() : null,
        );
    }

    /** @return list<PLCategoryTreeNode> */
    private function companyNodes(Company $target, User $user, string $sourceCompanyId): array
    {
        if (!$this->companies->userHasAccess($sourceCompanyId, (string) $user->getId())) {
            throw new AccessDeniedHttpException();
        }
        if ($sourceCompanyId === (string) $target->getId()) {
            throw new \DomainException('Источник и целевая компания совпадают.');
        }
        $source = $this->companies->findById($sourceCompanyId) ?? throw new \DomainException('Компания-источник не найдена.');

        return $this->exporter->fromEntities($this->categories->findTreeByCompany($source));
    }
}
