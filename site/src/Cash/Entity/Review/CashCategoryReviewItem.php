<?php

declare(strict_types=1);

namespace App\Cash\Entity\Review;

use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategoryReviewReason;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Enum\Review\CashCategorySource;
use App\Cash\Repository\Review\CashCategoryReviewItemRepository;
use App\Shared\Infrastructure\Doctrine\MicrosecondDateTimeImmutableType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Uuid;
use Webmozart\Assert\Assert;

/**
 * Вердикт проверяющего по операции: «верно» или «исправлено» (статья было → стало).
 * Каскад удаления операции идёт по индексу `idx_cash_category_review_item_transaction`.
 *
 * Пока проверка не закрыта, `reviewId` пуст и вердикт можно поменять; открытый вердикт у операции
 * один — частичный unique `uniq_cash_category_review_item_open`. Вердикт действует, пока статья
 * операции равна `categoryAfterId`: иначе операцию надо решить снова.
 */
#[ORM\Entity(repositoryClass: CashCategoryReviewItemRepository::class)]
#[ORM\Table(name: 'cash_category_review_item')]
#[ORM\UniqueConstraint(name: 'uniq_cash_category_review_item_open', columns: ['transaction_id'], options: ['where' => '(review_id IS NULL)'])]
#[ORM\Index(name: 'idx_cash_category_review_item_company_review', columns: ['company_id', 'review_id'])]
#[ORM\Index(name: 'idx_cash_category_review_item_transaction', columns: ['transaction_id'])]
#[ORM\Index(name: 'idx_cash_category_review_item_review', columns: ['review_id'])]
class CashCategoryReviewItem
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $id;

    #[ORM\Column(type: Types::GUID)]
    private string $companyId;

    #[ORM\Column(type: Types::GUID)]
    private string $transactionId;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $reviewId = null;

    #[ORM\Column(length: 16, enumType: CashCategoryReviewItemKind::class)]
    private CashCategoryReviewItemKind $kind;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $reasons;

    #[ORM\Column(length: 16, enumType: CashCategorySource::class)]
    private CashCategorySource $source;

    #[ORM\Column(length: 16, enumType: CashCategoryReviewVerdict::class)]
    private CashCategoryReviewVerdict $verdict;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $categoryBeforeId;

    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $categoryAfterId;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $selfCheck;

    #[ORM\Column(type: Types::GUID)]
    private string $decidedByUserId;

    /** С микросекундами: сравнивается с `audit_log.created_at` — изменилась ли статья после решения. */
    #[ORM\Column(type: MicrosecondDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $decidedAt;

    /**
     * Первое решение по операции: снимок причин, вида, источника и статьи «было».
     *
     * @param list<CashCategoryReviewReason> $reasons
     */
    public function __construct(
        string $companyId,
        string $transactionId,
        CashCategoryReviewItemKind $kind,
        array $reasons,
        CashCategorySource $source,
        ?string $categoryBeforeId,
        ?string $categoryAfterId,
        bool $selfCheck,
        string $decidedByUserId,
        \DateTimeImmutable $decidedAt,
        ?string $id = null,
    ) {
        if (null !== $id) {
            Assert::uuid($id);
        }
        Assert::uuid($companyId);
        Assert::uuid($transactionId);
        $this->id = $id ?? Uuid::uuid7()->toString();
        $this->companyId = $companyId;
        $this->transactionId = $transactionId;
        $this->snapshot($kind, $reasons, $source, $categoryBeforeId);
        $this->decide($categoryAfterId, $selfCheck, $decidedByUserId, $decidedAt);
    }

    /**
     * Решение (первое или повторное до закрытия проверки): статья «стало». Снимок первого решения —
     * вид, причины, источник, статья «было» — не меняется, поэтому точность источника и состав
     * выборки не зависят от того, сколько раз решали. Вердикт — «исправлено», если «стало» ≠ «было».
     */
    public function decide(?string $categoryAfterId, bool $selfCheck, string $decidedByUserId, \DateTimeImmutable $decidedAt): void
    {
        Assert::null($this->reviewId, 'Проверка уже закрыта.');
        Assert::uuid($decidedByUserId);
        Assert::nullOrUuid($categoryAfterId);

        $this->verdict = $categoryAfterId === $this->categoryBeforeId
            ? CashCategoryReviewVerdict::CONFIRMED
            : CashCategoryReviewVerdict::CORRECTED;
        $this->categoryAfterId = $categoryAfterId;
        $this->selfCheck = CashCategoryReviewVerdict::CONFIRMED === $this->verdict && $selfCheck;
        $this->decidedByUserId = $decidedByUserId;
        $this->decidedAt = $decidedAt;
    }

    /**
     * Статью сменили вне проверки — прежнее решение ни о чём не говорит: снимок «было» берётся заново.
     *
     * @param list<CashCategoryReviewReason> $reasons
     */
    public function restart(CashCategoryReviewItemKind $kind, array $reasons, CashCategorySource $source, ?string $categoryBeforeId): void
    {
        Assert::null($this->reviewId, 'Проверка уже закрыта.');
        $this->snapshot($kind, $reasons, $source, $categoryBeforeId);
    }

    /** @param list<CashCategoryReviewReason> $reasons */
    private function snapshot(CashCategoryReviewItemKind $kind, array $reasons, CashCategorySource $source, ?string $categoryBeforeId): void
    {
        Assert::nullOrUuid($categoryBeforeId);
        Assert::same(CashCategoryReviewItemKind::QUEUE === $kind, [] !== $reasons, 'Причины есть только у очереди.');
        $this->kind = $kind;
        $this->reasons = array_map(static fn (CashCategoryReviewReason $reason): string => $reason->value, $reasons);
        $this->source = $source;
        $this->categoryBeforeId = $categoryBeforeId;
    }

    public function attachTo(string $reviewId): void
    {
        Assert::uuid($reviewId);
        Assert::null($this->reviewId, 'Вердикт уже в закрытой проверке.');
        $this->reviewId = $reviewId;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCompanyId(): string
    {
        return $this->companyId;
    }

    public function getTransactionId(): string
    {
        return $this->transactionId;
    }

    public function getReviewId(): ?string
    {
        return $this->reviewId;
    }

    public function getKind(): CashCategoryReviewItemKind
    {
        return $this->kind;
    }

    /** @return list<CashCategoryReviewReason> */
    public function getReasons(): array
    {
        return array_map(static fn (string $reason): CashCategoryReviewReason => CashCategoryReviewReason::from($reason), $this->reasons);
    }

    public function getSource(): CashCategorySource
    {
        return $this->source;
    }

    public function getVerdict(): CashCategoryReviewVerdict
    {
        return $this->verdict;
    }

    public function getCategoryBeforeId(): ?string
    {
        return $this->categoryBeforeId;
    }

    public function getCategoryAfterId(): ?string
    {
        return $this->categoryAfterId;
    }

    public function isSelfCheck(): bool
    {
        return $this->selfCheck;
    }

    public function getDecidedByUserId(): string
    {
        return $this->decidedByUserId;
    }

    public function getDecidedAt(): \DateTimeImmutable
    {
        return $this->decidedAt;
    }
}
