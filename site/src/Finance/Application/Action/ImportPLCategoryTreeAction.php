<?php

declare(strict_types=1);

namespace App\Finance\Application\Action;

use App\Company\Entity\Company;
use App\Company\Infrastructure\Repository\CompanyRepository;
use App\Finance\Application\Command\ImportPLCategoryTreeCommand;
use App\Finance\Application\DTO\ImportPLCategoryTreeFieldChange;
use App\Finance\Application\DTO\ImportPLCategoryTreeResult;
use App\Finance\Application\DTO\ImportPLCategoryTreeRow;
use App\Finance\Application\DTO\ImportPLCategoryTreeSimilarRow;
use App\Finance\Application\DTO\PLCategoryTreeNode;
use App\Finance\Application\Service\PLCategoryNameSimilarity;
use App\Finance\Application\Service\PLRegisterUpdater;
use App\Finance\Entity\PLCategory;
use App\Finance\Exception\PLImportPreviewOutdatedException;
use App\Finance\Exception\PLTreeWouldDuplicateException;
use App\Finance\Report\PlFormulaVariables;
use App\Finance\Repository\PLCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Переносит дерево категорий ОПиУ из источника в компанию.
 *
 * Источник — список PLCategoryTreeNode в DFS pre-order, а не компания: одно и то
 * же дерево может прийти из другой компании этого же аккаунта или из файла,
 * выгруженного в чужом аккаунте. Откуда именно — Action не знает и знать не
 * должен.
 *
 * Матчинг узла: по code, если он задан у источника (code уникален в рамках
 * всей компании), иначе по (parent, name). Совпавшие узлы обновляются (или
 * остаются как есть без `updateExisting`), несовпавшие — создаются. Узлы
 * целевой компании, отсутствующие в источнике, никогда не удаляются и не
 * изменяются. С `expectedFingerprint` применяется только план, совпавший с
 * показанным в предпросмотре.
 *
 * Второго дерева импорт не строит: корневые статьи в непустую компанию создаются, только если
 * источник опознал не меньше половины её корневых статей (PLTreeWouldDuplicateException). В режиме
 * шаблона (`onlyCreate`) статья, похожая по названию на неопознанную статью компании, не создаётся
 * вместе со своими новыми потомками и возвращается в `similar`.
 */
final class ImportPLCategoryTreeAction
{
    private const MAX_LEVEL = 5;

    public function __construct(
        private readonly CompanyRepository $companyRepository,
        private readonly PLCategoryRepository $plCategoryRepository,
        private readonly EntityManagerInterface $em,
        private readonly PLCategoryNameSimilarity $similarity,
        private readonly PLRegisterUpdater $registerUpdater,
    ) {
    }

    public function __invoke(ImportPLCategoryTreeCommand $command): ImportPLCategoryTreeResult
    {
        $targetCompany = $this->companyRepository->findById($command->targetCompanyId);
        if (!$targetCompany instanceof Company) {
            throw new \DomainException('Целевая компания не найдена.');
        }

        $plan = $this->resolveMatches($targetCompany, $command->sourceNodes);
        $companyCategories = $this->plCategoryRepository->findTreeByCompany($targetCompany);
        [$similar, $skippedWithSimilar] = $command->onlyCreate ? $this->skipSimilar($plan, $companyCategories) : [[], []];
        $keepExisting = $command->onlyCreate || !$command->updateExisting;
        [$created, $updated, $unchangedCount] = $this->validateAndDiff($plan, $keepExisting);
        [$companyRoots, $recognizedRoots] = $this->guardAgainstSecondTree($plan, $companyCategories, $command->onlyCreate);

        // Строго до мутаций: метод сравнивает старый code совпавшего узла с
        // новым, а после applyFields() старого уже не существует.
        $unresolvedFormulaCodes = $this->unresolvedFormulaCodes($targetCompany, $plan, $keepExisting);

        $result = new ImportPLCategoryTreeResult($created, $updated, $unchangedCount, $unresolvedFormulaCodes, $similar, $companyRoots, $recognizedRoots, $skippedWithSimilar, $this->fingerprint($plan));
        if (null !== $command->expectedFingerprint && !hash_equals($command->expectedFingerprint, $result->fingerprint)) {
            throw PLImportPreviewOutdatedException::create();
        }

        // Мутации — только после того, как всё дерево прошло матчинг и
        // валидацию глубины. Порядок общий для create/update и совпадает с
        // исходным DFS pre-order (родитель раньше потомка), иначе setParent()
        // потомка мог бы увидеть ещё не обновлённого родителя. Если что-то
        // в дереве не проходит валидацию, эта часть вообще не достигается —
        // ни один узел не остаётся частично применённым в EntityManager.
        //
        // Одна транзакция на обе фазы (releaseChangingCodes делает свой
        // промежуточный flush): если основной flush() ниже упадёт, откатится
        // и уже отправленное освобождение кодов — иначе при ошибке можно
        // было бы закоммитить обнулённые code без их настоящих новых значений.
        if (!$command->dryRun) {
            // До applyFields(): после него прежнего движения уже нет.
            $flowChangedIds = [];
            foreach ($plan as $item) {
                if ('update' === $item['operation'] && $item['resolved']->getFlow() !== $item['sourceNode']->flow) {
                    $flowChangedIds[] = (string) $item['resolved']->getId();
                }
            }

            $this->em->wrapInTransaction(function () use ($plan, $targetCompany, $flowChangedIds): void {
                $this->releaseChangingCodes($plan);

                foreach ($plan as $item) {
                    if ('none' === $item['operation']) {
                        continue;
                    }

                    $this->applyFields($item['resolved'], $item['sourceNode'], $item['targetParent']);

                    if ('create' === $item['operation']) {
                        $this->em->persist($item['resolved']);
                    }
                }

                $this->em->flush();

                // Доход или расход регистр ОПиУ берёт из движения статьи.
                if ([] !== $flowChangedIds) {
                    $this->registerUpdater->recalcForCategories($targetCompany, $flowChangedIds);
                }
            });

            if ([] !== $flowChangedIds) {
                $this->registerUpdater->invalidateCacheForCompanyId((string) $targetCompany->getId());
            }
        }

        return $result;
    }

    /**
     * Отпечаток того, что импорт запишет: для каждой создаваемой и обновляемой статьи — все поля
     * источника и куда она встанет (существующая статья — по id, новая — по узлу источника).
     * Предпросмотр отдаёт его форме, применение сверяет со своим планом: любое расхождение в том,
     * что будет записано, — отказ.
     *
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> $plan
     */
    private function fingerprint(array $plan): string
    {
        $existingIdByKey = [];
        foreach ($plan as $item) {
            if (null !== $item['existing']) {
                $existingIdByKey[$item['sourceNode']->key] = (string) $item['existing']->getId();
            }
        }

        $ops = [];
        foreach ($plan as $item) {
            if ('none' === $item['operation']) {
                continue;
            }
            $node = $item['sourceNode'];
            $parentKey = $node->parent?->key;
            $ops[] = [
                $item['operation'],
                $item['existing']?->getId(),
                null === $parentKey ? null : ($existingIdByKey[$parentKey] ?? 'new:'.$parentKey),
                $node->name, $node->code, $node->type->value, $node->format->value, $node->flow->value,
                $node->expenseType->value, $node->weightInParent, $node->isVisible, $node->formula,
                $node->calcOrder, $node->sortOrder,
                // Обновление сверяется и с тем, что сейчас у статьи: правка коллеги после
                // предпросмотра меняет показанный дифф.
                null !== $item['existing'] ? array_map(
                    static fn (ImportPLCategoryTreeFieldChange $c): string => $c->field.'='.$c->from,
                    $this->fieldChanges($item['existing'], $node, $item['targetParent']),
                ) : [],
            ];
        }

        return hash('sha256', json_encode($ops, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * Убирает из плана новые узлы, у которых в компании уже есть неопознанная статья с похожим
     * названием, вместе с их новыми потомками: шаблонная «Налог на прибыль» рядом со своей
     * «Налог на прибыль / УСН» — дубль. Опознанные статьи компании (совпавшие по коду с другим узлом
     * источника) в кандидаты не входят: они уже заняты своим узлом. Одна статья компании гасит не
     * больше одного узла — как одна строка не может быть дублем нескольких.
     *
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> &$plan
     * @param PLCategory[] $companyCategories
     *
     * @return array{0: list<ImportPLCategoryTreeSimilarRow>, 1: list<ImportPLCategoryTreeRow>} похожие и пропущенные вместе с ними потомки
     */
    private function skipSimilar(array &$plan, array $companyCategories): array
    {
        $claimed = [];
        foreach ($plan as $item) {
            if (null !== $item['existing']) {
                $claimed[$item['existing']->getId()] = true;
            }
        }
        $candidates = array_values(array_filter($companyCategories, static fn (PLCategory $c): bool => !isset($claimed[$c->getId()])));
        if ([] === $candidates) {
            return [[], []];
        }

        // Два прохода: сначала точные совпадения, потом до разделителя — иначе «Аренда / склад»
        // шаблона забрала бы статью компании «Аренда», точно совпадающую с другой статьёй шаблона.
        $matched = [];
        foreach ([true, false] as $exactPass) {
            $blocked = [];
            foreach ($plan as $item) {
                $node = $item['sourceNode'];
                if (null !== $item['existing'] || isset($matched[$node->key])) {
                    continue;
                }
                if (null !== $node->parent && (isset($matched[$node->parent->key]) || isset($blocked[$node->parent->key]))) {
                    $blocked[$node->key] = true;

                    continue;
                }
                foreach ($candidates as $i => $candidate) {
                    if ($exactPass ? $this->similarity->same($node->name, $candidate->getName()) : $this->similarity->similar($node->name, $candidate->getName())) {
                        $matched[$node->key] = $candidate;
                        unset($candidates[$i]);

                        break;
                    }
                }
            }
        }

        $similar = [];
        $skippedDescendants = [];
        $skippedKeys = [];
        $kept = [];
        foreach ($plan as $item) {
            $node = $item['sourceNode'];
            if (null === $item['existing']) {
                if (isset($matched[$node->key])) {
                    $candidate = $matched[$node->key];
                    $similar[] = new ImportPLCategoryTreeSimilarRow($node->name, $node->code, $this->buildPath($node), (string) $candidate->getId(), $candidate->getName());
                    $skippedKeys[$node->key] = true;

                    continue;
                }
                if (null !== $node->parent && isset($skippedKeys[$node->parent->key])) {
                    $skippedKeys[$node->key] = true;
                    $skippedDescendants[] = new ImportPLCategoryTreeRow($node->name, $node->code, $this->buildPath($node));

                    continue;
                }
            }
            $kept[] = $item;
        }
        $plan = $kept;

        return [$similar, $skippedDescendants];
    }

    /**
     * Новые корневые статьи в непустую компанию — только если источник опознал не меньше
     * половины её корневых статей: иначе рядом с её деревом встал бы второй скелет (прод 21.10:
     * 0 из 3–9 у компаний со своим деревом, 18–21 из 21–27 у компаний на шаблоне).
     * Опознанный корень — статья компании, совпавшая с корневым узлом источника: корень компании,
     * совпавший с вложенным узлом, остаётся корнем, и корень источника над ним встал бы рядом.
     *
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> $plan
     * @param PLCategory[] $companyCategories
     *
     * @return array{0: int, 1: int} корневых статей компании, из них опознано
     */
    private function guardAgainstSecondTree(array $plan, array $companyCategories, bool $template): array
    {
        $claimed = [];
        $createsRoot = false;
        foreach ($plan as $item) {
            if (null !== $item['existing'] && null === $item['sourceNode']->parent) {
                $claimed[$item['existing']->getId()] = true;
            }
            if ('create' === $item['operation'] && null === $item['sourceNode']->parent) {
                $createsRoot = true;
            }
        }

        $roots = array_filter($companyCategories, static fn (PLCategory $c): bool => null === $c->getParent());
        $recognized = \count(array_filter($roots, static fn (PLCategory $c): bool => isset($claimed[$c->getId()])));
        $total = \count($roots);

        if ($createsRoot && $total > 0 && (0 === $recognized || $recognized * 2 < $total)) {
            throw PLTreeWouldDuplicateException::roots($recognized, $total, $template);
        }

        return [$total, $recognized];
    }

    /**
     * Токены формул, которых не будет в целевой компании после импорта.
     *
     * Формулы ссылаются на категории по `code`, а коды живут в рамках компании:
     * при переносе между аккаунтами формула легко приезжает к строке, на которую
     * ей больше не на что ссылаться. Импорт это не блокирует (решение Владельца),
     * но пользователь должен увидеть, что именно проверить руками.
     *
     * ponytail: токенизация регуляркой — парсера формул в проекте нет (`formula`
     * у PLCategory пока только хранится). Поэтому среди токенов попадаются имена
     * функций, о чём UI говорит прямо. Заменить на разбор, когда появится
     * настоящий парсер.
     *
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> $plan
     *
     * @return list<string>
     */
    private function unresolvedFormulaCodes(Company $targetCompany, array $plan, bool $keepExisting): array
    {
        $formulas = [];
        $sourceCodes = [];
        $releasedCodes = [];
        foreach ($plan as $item) {
            $node = $item['sourceNode'];

            // Без обновления совпавшая статья остаётся как есть: её формула не переносится,
            // а код не освобождается.
            if ($keepExisting && null !== $item['existing']) {
                continue;
            }

            if (null !== $node->formula && '' !== trim($node->formula)) {
                $formulas[] = $node->formula;
            }

            if (null !== $node->code) {
                $sourceCodes[$node->code] = true;
            }

            // Импорт умеет и освобождать код: узел, совпавший по (parent, name),
            // но пришедший из файла с другим кодом или вовсе без него, отдаёт
            // своё прежнее значение. Без учёта этого предупреждение молчало бы
            // ровно там, где ссылка и ломается.
            $existingCode = $item['existing']?->getCode();
            if (null !== $existingCode && $existingCode !== $node->code) {
                $releasedCodes[$existingCode] = true;
            }
        }

        // Коды, которые импорт убирает совсем: освобождённые и никем из
        // приносимых узлов не занятые обратно.
        $lostCodes = array_diff_key($releasedCodes, $sourceCodes);

        if ([] === $formulas && [] === $lostCodes) {
            return [];
        }

        // Коды целевой компании после импорта: текущие минус освобождаемые плюс
        // приносимые (код, освобождённый одним узлом и занятый другим, остаётся).
        $known = [];
        foreach ($this->plCategoryRepository->findCodesByCompany($targetCompany) as $code) {
            if (!isset($releasedCodes[$code])) {
                $known[$code] = true;
            }
        }

        $known += $sourceCodes;
        // Системные переменные — не статьи, но в формулах законны.
        $known += array_fill_keys(PlFormulaVariables::NAMES, true);

        // Известные коды вымарываются из формулы целиком до токенизации.
        // Иначе не разделить два смысла дефиса: «NET-PROFIT» может быть кодом
        // (code нормализуется только trim + upper, дефис в нём допустим), а
        // «REVENUE-COGS» — вычитанием двух кодов. Границы токена в шаблоне не
        // дают короткому коду съесть часть длинного имени.
        // Длинные коды маскируются первыми: дефис для границы токена
        // прозрачен, поэтому известный «NET» иначе выел бы середину столь же
        // известного «NET-PROFIT» и оставил ложный «PROFIT».
        $knownCodes = array_keys($known);
        usort($knownCodes, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $maskPatterns = [];
        foreach ($knownCodes as $code) {
            $maskPatterns[] = '/(?<![\p{Lu}\p{N}_])'.preg_quote($code, '/').'(?![\p{Lu}\p{N}_])/u';
        }

        $unresolved = [];
        foreach ($formulas as $formula) {
            $rest = (string) preg_replace($maskPatterns, ' ', $formula);

            preg_match_all('/[\p{Lu}\p{N}_]{1,64}/u', $rest, $matches);
            foreach ($matches[0] as $token) {
                // Числа (включая 1E10) и голые разделители кодами быть не могут.
                if (is_numeric($token) || 1 !== preg_match('/\p{Lu}/u', $token)) {
                    continue;
                }

                $unresolved[$token] = true;
            }
        }

        // Формулы категорий, которых в переносимом дереве нет, импорт не
        // трогает — но может выбить у них ссылку, освободив код. Сами эти
        // формулы остаются как есть, поэтому ищем в них только то, что импорт
        // действительно убирает; прочие уже битые ссылки к переносу не
        // относятся и в предупреждение не попадают.
        if ([] !== $lostCodes) {
            $managedIds = [];
            foreach ($plan as $item) {
                $existing = $item['existing'];
                if (null !== $existing) {
                    $managedIds[(string) $existing->getId()] = true;
                }
            }

            foreach ($this->plCategoryRepository->findFormulasByCompany($targetCompany) as $categoryId => $formula) {
                if (isset($managedIds[$categoryId])) {
                    continue;
                }

                foreach (array_keys($lostCodes) as $lostCode) {
                    if (1 === preg_match('/(?<![\p{Lu}\p{N}_])'.preg_quote((string) $lostCode, '/').'(?![\p{Lu}\p{N}_])/u', $formula)) {
                        $unresolved[(string) $lostCode] = true;
                    }
                }
            }
        }

        $unresolved = array_keys($unresolved);
        sort($unresolved);

        return $unresolved;
    }

    /**
     * `code` — стабильный идентификатор строки P&L, на который ссылаются
     * формулы (см. комментарий у `PLCategory::$code`). Уникальность code в
     * рамках компании обеспечена индексом `uniq_plcat_company_code`:
     * он был создан в `Version20251001120000`, удалён в
     * `Version20251105174115::up()` и восстановлен в `Version20260804120000`
     * после разбора существовавших дублей.
     *
     * Метод защищает от временной коллизии двух PLCategory с одинаковым code
     * внутри одного flush(): Doctrine выполняет все insert раньше всех
     * update, поэтому если update освобождает code, который в этом же
     * проходе хочет занять новый (create) узел, insert увидел бы ещё не
     * очищенное старое значение и упал бы на unique-индексе.
     *
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> $plan
     */
    private function releaseChangingCodes(array $plan): void
    {
        $releasedAny = false;

        foreach ($plan as $item) {
            if ('update' !== $item['operation']) {
                continue;
            }

            $existing = $item['existing'];
            if (!$existing instanceof PLCategory) {
                continue;
            }

            $newCode = $item['sourceNode']->code;

            if (null !== $existing->getCode() && $existing->getCode() !== $newCode) {
                $existing->setCode(null);
                $releasedAny = true;
            }
        }

        if ($releasedAny) {
            $this->em->flush();
        }
    }

    /**
     * Фаза 1 — матчинг. Для каждого source-узла резолвит существующий
     * target-узел (или новый placeholder) — без мутаций и без валидации
     * глубины. Нужно целиком заранее: узел, которым управляет источник, не
     * должен засчитываться как «сохранённый» потомок его текущего
     * target-родителя при последующей проверке глубины.
     *
     * Один и тот же существующий target-узел не может быть отдан двум разным
     * source-узлам: code-матч и (parent, name)-фолбэк матчят независимо и
     * теоретически могут указать на одну и ту же строку (например source
     * переименовывает узел с code, а другой source-узел без code случайно
     * называется как его старое имя). Первый source-узел в порядке обхода
     * забирает существующий узел, остальные создают новый — иначе один
     * source-узел молча потерялся бы, а результат зависел от порядка обхода.
     *
     * @param list<PLCategoryTreeNode> $sourceNodes
     *
     * @return list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}>
     */
    private function resolveMatches(Company $targetCompany, array $sourceNodes): array
    {
        /** @var array<string, PLCategory> $resolvedBySourceKey */
        $resolvedBySourceKey = [];
        /** @var array<string, true> $claimedTargetIds */
        $claimedTargetIds = [];
        $plan = [];
        // У компании без статей искать нечего: новые узлы до flush в БД не видны,
        // поэтому поиск по каждому узлу дал бы null ценой запроса на узел.
        $targetHasCategories = $this->plCategoryRepository->existsByCompanyId((string) $targetCompany->getId());

        foreach ($sourceNodes as $sourceNode) {
            $sourceParent = $sourceNode->parent;
            $targetParent = null !== $sourceParent ? $resolvedBySourceKey[$sourceParent->key] : null;

            $existing = $targetHasCategories ? $this->findExisting($targetCompany, $targetParent, $sourceNode) : null;
            if (null !== $existing && isset($claimedTargetIds[$existing->getId()])) {
                $existing = null;
            }

            $resolved = $existing ?? new PLCategory(Uuid::uuid7()->toString(), $targetCompany);
            $resolvedBySourceKey[$sourceNode->key] = $resolved;

            if (null !== $existing) {
                $claimedTargetIds[$existing->getId()] = true;
            }

            $plan[] = [
                'sourceNode' => $sourceNode,
                'targetParent' => $targetParent,
                'existing' => $existing,
                'resolved' => $resolved,
                'operation' => 'none',
            ];
        }

        return $plan;
    }

    /**
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> $plan
     */
    private function hasChildren(array $plan, PLCategoryTreeNode $node): bool
    {
        foreach ($plan as $item) {
            if ($item['sourceNode']->parent === $node) {
                return true;
            }
        }

        return false;
    }

    /**
     * Фаза 2 — валидация глубины и diff, без мутаций.
     *
     * @param list<array{sourceNode: PLCategoryTreeNode, targetParent: ?PLCategory, existing: ?PLCategory, resolved: PLCategory, operation: string}> &$plan
     *
     * @return array{0: ImportPLCategoryTreeRow[], 1: ImportPLCategoryTreeRow[], 2: int}
     */
    private function validateAndDiff(array &$plan, bool $keepExisting = false): array
    {
        /** @var array<string, true> $matchedTargetIds id существующих target-узлов, которыми управляет источник */
        $matchedTargetIds = [];
        foreach ($plan as $item) {
            if (null !== $item['existing']) {
                $matchedTargetIds[$item['existing']->getId()] = true;
            }
        }

        // Коды, которые остаются за совпавшими статьями компании: без обновления их никто не
        // освобождает, и новая статья с таким кодом упала бы на уникальном индексе.
        /** @var array<string, PLCategory> $keptCodes */
        $keptCodes = [];
        if ($keepExisting) {
            foreach ($plan as $item) {
                $code = $item['existing']?->getCode();
                if (null !== $code) {
                    $keptCodes[$code] = $item['existing'];
                }
            }
        }

        /** @var array<string, int> $targetLevelBySourceKey */
        $targetLevelBySourceKey = [];
        /** @var array<string, string> $targetPathBySourceKey путь статьи в компании после импорта */
        $targetPathBySourceKey = [];
        $created = [];
        $updated = [];
        $unchangedCount = 0;

        foreach ($plan as $i => $item) {
            $sourceNode = $item['sourceNode'];
            $sourceParent = $sourceNode->parent;
            $existing = $item['existing'];

            // Только создание: совпавшая категория остаётся на своём месте и
            // уровне — от него и считается глубина новых потомков.
            if ($keepExisting && null !== $existing) {
                // Потомков суммирует только подытог без формулы (PlReportCalculator):
                // строка ввода берёт свои факты, KPI и подытог с формулой — формулу.
                // Если в шаблоне это сумма потомков, а у компании нет, новые
                // статьи под ней молча выпали бы из итогов отчёта.
                if ($sourceNode->type->sumsChildren($sourceNode->formula)
                    && !$existing->getType()->sumsChildren($existing->getFormula())
                    && $this->hasChildren($plan, $sourceNode)
                ) {
                    throw new \DomainException(\sprintf('Категория "%s" (код %s) в компании считается не суммой вложенных статей, а в переносимом дереве это группа. Сделайте её подытогом без формулы или уберите код, иначе новые статьи под ней не попадут в отчёт.', $existing->getName(), (string) $existing->getCode()));
                }
                $targetLevelBySourceKey[$sourceNode->key] = $existing->getLevel();
                $targetPathBySourceKey[$sourceNode->key] = $this->categoryPath($existing);
                ++$unchangedCount;

                continue;
            }

            $targetLevel = null !== $sourceParent ? $targetLevelBySourceKey[$sourceParent->key] + 1 : 1;
            $targetLevelBySourceKey[$sourceNode->key] = $targetLevel;

            // Существующие потомки target, отсутствующие в источнике, не
            // трогаются и не удаляются — но переносятся вместе с этим узлом,
            // если он переносится глубже, и не должны провалиться за предел.
            // Потомки, которыми источник управляет отдельно (matched), сюда
            // не входят — их собственная глубина уже проверяется их
            // собственной записью плана.
            $preservedDepth = null !== $existing ? $this->preservedDescendantDepth($existing, $matchedTargetIds) : 0;

            if ($targetLevel + $preservedDepth > self::MAX_LEVEL) {
                throw new \DomainException(sprintf('Превышена максимальная вложенность (5 уровней) при переносе категории "%s".', $sourceNode->name));
            }

            // Путь там, где статья окажется в компании: без обновления совпавший родитель
            // остаётся на своём месте, и новая статья встаёт под ним, а не по пути источника.
            $path = (null !== $sourceParent ? $targetPathBySourceKey[$sourceParent->key].' / ' : '').$sourceNode->name;
            $targetPathBySourceKey[$sourceNode->key] = $path;

            if (null === $existing && null !== $sourceNode->code && isset($keptCodes[$sourceNode->code])) {
                throw new \DomainException(\sprintf('Код %s в компании уже у статьи "%s", которую источник сопоставил с другой строкой по названию. Без обновления существующих статей код не освободится — отметьте обновление или поправьте коды.', $sourceNode->code, $keptCodes[$sourceNode->code]->getName()));
            }

            if (null !== $existing) {
                $changes = $this->fieldChanges($existing, $sourceNode, $item['targetParent']);
                if ([] !== $changes) {
                    $plan[$i]['operation'] = 'update';
                    $updated[] = new ImportPLCategoryTreeRow($sourceNode->name, $sourceNode->code, $path, $changes);
                } else {
                    ++$unchangedCount;
                }
            } else {
                $plan[$i]['operation'] = 'create';
                $created[] = new ImportPLCategoryTreeRow($sourceNode->name, $sourceNode->code, $path);
            }
        }

        return [$created, $updated, $unchangedCount];
    }

    private function findExisting(Company $targetCompany, ?PLCategory $targetParent, PLCategoryTreeNode $source): ?PLCategory
    {
        $code = $source->code;
        if (null !== $code && '' !== $code) {
            return $this->plCategoryRepository->findOneBy([
                'company' => $targetCompany,
                'code' => $code,
            ]);
        }

        // Узел без кода опознаётся парой (родитель, имя). В целевой компании
        // одноимённых потомков может оказаться несколько — схема это позволяет,
        // если у них разные коды. Тогда findOneBy() вернул бы произвольного из
        // них: импорт обновил бы случайную строку и освободил её код, а
        // повторный прогон мог бы выбрать уже другую. Молча выбирать нельзя.
        $candidates = $this->plCategoryRepository->findBy([
            'company' => $targetCompany,
            'parent' => $targetParent,
            'name' => $source->name,
        ]);

        if (count($candidates) > 1) {
            throw new \DomainException(sprintf('В целевой компании несколько категорий с названием "%s" у одного родителя. Задайте переносимой категории уникальный код или переименуйте лишние, иначе непонятно, какую из них обновлять.', $source->name));
        }

        return $candidates[0] ?? null;
    }

    /**
     * Поля совпавшей статьи, которые импорт перезапишет. Пустой список — статья не меняется.
     *
     * @return list<ImportPLCategoryTreeFieldChange>
     */
    private function fieldChanges(PLCategory $existing, PLCategoryTreeNode $source, ?PLCategory $targetParent): array
    {
        $display = static fn (string|int|bool|null $v): string => match (true) {
            null === $v => '—',
            '' === $v => '(пустая строка)',
            true === $v => 'да',
            false === $v => 'нет',
            default => (string) $v,
        };

        // [поле, подпись, было, станет, меняет цифры отчёта]
        $fields = [
            ['name', 'Наименование', $existing->getName(), $source->name, false],
            ['code', 'Код', $existing->getCode(), $source->code, true],
            ['type', 'Тип строки', $existing->getType()->value, $source->type->value, true],
            ['format', 'Формат', $existing->getFormat()->value, $source->format->value, false],
            ['flow', 'Движение', $existing->getFlow()->value, $source->flow->value, true],
            ['expenseType', 'Тип расхода', $existing->getExpenseType()->value, $source->expenseType->value, false],
            ['weightInParent', 'Вес в родителе', $existing->getWeightInParent(), $source->weightInParent, true],
            ['isVisible', 'Показывать', $existing->isVisible(), $source->isVisible, false],
            ['formula', 'Формула', $existing->getFormula(), $source->formula, true],
            ['calcOrder', 'Порядок расчёта', $existing->getCalcOrder(), $source->calcOrder, true],
            ['sortOrder', 'Сортировка', $existing->getSortOrder(), $source->sortOrder, false],
        ];

        $changes = [];
        foreach ($fields as [$field, $label, $from, $to, $affectsReport]) {
            if ($from !== $to) {
                $changes[] = new ImportPLCategoryTreeFieldChange($field, $label, $display($from), $display($to), $affectsReport);
            }
        }

        if ($existing->getParent()?->getId() !== $targetParent?->getId()) {
            $changes[] = new ImportPLCategoryTreeFieldChange(
                'parent',
                'Родитель',
                null !== $existing->getParent() ? $this->categoryPath($existing->getParent()) : '— (верхний уровень)',
                null !== $source->parent ? $this->buildPath($source->parent) : '— (верхний уровень)',
                true,
            );
        }

        return $changes;
    }

    private function categoryPath(PLCategory $category): string
    {
        $names = [];
        for ($node = $category; null !== $node; $node = $node->getParent()) {
            array_unshift($names, $node->getName());
        }

        return implode(' / ', $names);
    }

    private function applyFields(PLCategory $target, PLCategoryTreeNode $source, ?PLCategory $targetParent): void
    {
        $target->setName($source->name);
        $target->setParent($targetParent);
        $target->setCode($source->code);
        $target->setType($source->type);
        $target->setFormat($source->format);
        $target->setFlow($source->flow);
        $target->setExpenseType($source->expenseType);
        $target->setWeightInParent($source->weightInParent);
        $target->setIsVisible($source->isVisible);
        $target->setFormula($source->formula);
        $target->setCalcOrder($source->calcOrder);
        $target->setSortOrder($source->sortOrder);
    }

    /**
     * @param array<string, true> $matchedTargetIds
     */
    private function preservedDescendantDepth(PLCategory $node, array $matchedTargetIds): int
    {
        $max = 0;
        foreach ($node->getChildren() as $child) {
            if (isset($matchedTargetIds[$child->getId()])) {
                continue;
            }

            $max = max($max, 1 + $this->preservedDescendantDepth($child, $matchedTargetIds));
        }

        return $max;
    }

    private function buildPath(PLCategoryTreeNode $sourceNode): string
    {
        $names = [];
        $node = $sourceNode;
        while (null !== $node) {
            array_unshift($names, $node->name);
            $node = $node->parent;
        }

        return implode(' / ', $names);
    }
}
