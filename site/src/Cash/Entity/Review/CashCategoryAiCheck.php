<?php

declare(strict_types=1);

namespace App\Cash\Entity\Review;

use App\Cash\Repository\Review\CashCategoryAiCheckRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Webmozart\Assert\Assert;

/**
 * ИИ-перепроверка статьи операции: последний запрос и ответ на него. Одна строка на операцию.
 * Ответ относится к статье на момент запроса: сменили статью — он ничего не значит, операцию можно спросить снова.
 */
#[ORM\Entity(repositoryClass: CashCategoryAiCheckRepository::class)]
#[ORM\Table(name: 'cash_category_ai_check')]
#[ORM\Index(name: 'idx_cash_category_ai_check_company_task', columns: ['company_id', 'task_id'])]
class CashCategoryAiCheck
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    private string $transactionId;

    #[ORM\Column(type: Types::GUID)]
    private string $companyId;

    #[ORM\Column(type: Types::GUID)]
    private string $taskId;

    #[ORM\Column(type: Types::GUID)]
    private string $checkedCategoryId;

    #[ORM\Column(type: Types::GUID)]
    private string $requestedByUserId;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $requestedAt;

    /** null — ответа ещё нет. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $answeredAt = null;

    /** Статья по мнению ИИ; null в отвеченной — ИИ не определил. */
    #[ORM\Column(type: Types::GUID, nullable: true)]
    private ?string $aiCategoryId = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 5, scale: 4, nullable: true)]
    private ?string $confidence = null;

    public function __construct(string $transactionId, string $companyId, string $taskId, string $checkedCategoryId, string $requestedByUserId, \DateTimeImmutable $requestedAt)
    {
        Assert::uuid($transactionId);
        Assert::uuid($companyId);
        $this->transactionId = $transactionId;
        $this->companyId = $companyId;
        $this->request($taskId, $checkedCategoryId, $requestedByUserId, $requestedAt);
    }

    /** Новый запрос: прежний ответ больше не действует, запоздалый ответ прежней задачи — чужой. */
    public function request(string $taskId, string $checkedCategoryId, string $requestedByUserId, \DateTimeImmutable $requestedAt): void
    {
        Assert::uuid($taskId);
        Assert::uuid($checkedCategoryId);
        Assert::uuid($requestedByUserId);
        $this->taskId = $taskId;
        $this->checkedCategoryId = $checkedCategoryId;
        $this->requestedByUserId = $requestedByUserId;
        $this->requestedAt = $requestedAt;
        $this->answeredAt = null;
        $this->aiCategoryId = null;
        $this->confidence = null;
    }

    public function answer(?string $aiCategoryId, float $confidence, \DateTimeImmutable $at): void
    {
        Assert::nullOrUuid($aiCategoryId);
        Assert::range($confidence, 0, 1);
        $this->aiCategoryId = $aiCategoryId;
        $this->confidence = number_format($confidence, 4, '.', '');
        $this->answeredAt = $at;
    }

    public function getTransactionId(): string
    {
        return $this->transactionId;
    }

    public function getCompanyId(): string
    {
        return $this->companyId;
    }

    public function getTaskId(): string
    {
        return $this->taskId;
    }

    public function getCheckedCategoryId(): string
    {
        return $this->checkedCategoryId;
    }

    public function getRequestedByUserId(): string
    {
        return $this->requestedByUserId;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getAnsweredAt(): ?\DateTimeImmutable
    {
        return $this->answeredAt;
    }

    public function getAiCategoryId(): ?string
    {
        return $this->aiCategoryId;
    }

    public function getConfidence(): ?string
    {
        return $this->confidence;
    }
}
