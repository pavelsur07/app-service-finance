<?php

declare(strict_types=1);

namespace App\Marketplace\Entity;

use App\Company\Entity\Company;
use App\Marketplace\Enum\MarketplaceConnectionAuthStatus;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Repository\MarketplaceConnectionRepository;
use Doctrine\ORM\Mapping as ORM;
use Webmozart\Assert\Assert;

#[ORM\Entity(repositoryClass: MarketplaceConnectionRepository::class)]
#[ORM\Table(name: 'marketplace_connections')]
#[ORM\Index(columns: ['company_id'], name: 'idx_connection_company')]
#[ORM\UniqueConstraint(name: 'uniq_company_marketplace_type', columns: ['company_id', 'marketplace', 'connection_type'])]
class MarketplaceConnection
{
    public const NAME_MAX_LENGTH = 100;

    #[ORM\Id]
    #[ORM\Column(type: 'guid', unique: true)]
    private string $id;

    #[ORM\ManyToOne(targetEntity: Company::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'RESTRICT')]
    private Company $company;

    #[ORM\Column(type: 'string', enumType: MarketplaceType::class)]
    private MarketplaceType $marketplace;

    #[ORM\Column(type: 'string', length: 20, enumType: MarketplaceConnectionType::class, options: ['default' => 'seller'])]
    private MarketplaceConnectionType $connectionType = MarketplaceConnectionType::SELLER;

    #[ORM\Column(type: 'text')]
    private string $apiKey;

    /** Зашифрованное представление apiKey (sodium secretbox, base64), null до backfill/записи через кодек. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $apiKeyEncrypted = null;

    /** Версия ключа шифрования (напр. 'v1'), null для legacy plaintext-строк. */
    #[ORM\Column(type: 'string', length: 32, nullable: true)]
    private ?string $apiKeyKeyVersion = null;

    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $clientId = null; // Client-Id для Ozon

    /** Название магазина, которое дал Владелец; null — показывается имя маркетплейса. */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(type: 'boolean')]
    private bool $isActive = true;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastSyncAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastSuccessfulSyncAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $lastSyncError = null;

    /**
     * Состояние аутентификации, которым управляет конвейер загрузки.
     *
     * Пишется из обработчика синхронизации, а не Владельцем: маркетплейс
     * отзывает ключ молча, и единственный, кто узнаёт об этом первым, — код,
     * получивший 401/403 в ответ.
     */
    #[ORM\Column(type: 'string', length: 20, enumType: MarketplaceConnectionAuthStatus::class, options: ['default' => 'ok'])]
    private MarketplaceConnectionAuthStatus $authStatus = MarketplaceConnectionAuthStatus::OK;

    /** Момент ПЕРВОГО отказа в текущей серии — то, что показывается в кабинете. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $authFailedAt = null;

    /** Отказов подряд; успех обнуляет. */
    #[ORM\Column(type: 'integer', options: ['default' => 0])]
    private int $authFailureCount = 0;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $settings = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $id,
        Company $company,
        MarketplaceType $marketplace,
        MarketplaceConnectionType $connectionType = MarketplaceConnectionType::SELLER,
    ) {
        Assert::uuid($id);
        $this->id = $id;
        $this->company = $company;
        $this->marketplace = $marketplace;
        $this->connectionType = $connectionType;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCompany(): Company
    {
        return $this->company;
    }

    public function getMarketplace(): MarketplaceType
    {
        return $this->marketplace;
    }

    public function getConnectionType(): MarketplaceConnectionType
    {
        return $this->connectionType;
    }

    public function getApiKey(): string
    {
        return $this->apiKey;
    }

    public function setApiKey(string $apiKey): self
    {
        $this->apiKey = $apiKey;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getApiKeyEncrypted(): ?string
    {
        return $this->apiKeyEncrypted;
    }

    public function getApiKeyKeyVersion(): ?string
    {
        return $this->apiKeyKeyVersion;
    }

    public function hasEncryptedApiKey(): bool
    {
        return null !== $this->apiKeyEncrypted && null !== $this->apiKeyKeyVersion;
    }

    /**
     * Записывает encrypted-пару. Вызывать только через ConnectionApiKeyCodec —
     * напрямую из контроллеров/адаптеров не использовать.
     */
    public function setEncryptedApiKey(string $ciphertext, string $keyVersion): self
    {
        $this->apiKeyEncrypted = $ciphertext;
        $this->apiKeyKeyVersion = $keyVersion;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): self
    {
        $this->clientId = $clientId;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /** Пробелы по краям срезаются, пустое название снимается. */
    public function rename(?string $name): self
    {
        $name = null === $name ? null : trim($name);
        if ('' === $name) {
            $name = null;
        }
        if (null !== $name) {
            Assert::maxLength($name, self::NAME_MAX_LENGTH);
        }

        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): self
    {
        $this->isActive = $isActive;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getLastSyncAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncAt;
    }

    public function setLastSyncAt(?\DateTimeImmutable $lastSyncAt): self
    {
        $this->lastSyncAt = $lastSyncAt;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getLastSuccessfulSyncAt(): ?\DateTimeImmutable
    {
        return $this->lastSuccessfulSyncAt;
    }

    public function setLastSuccessfulSyncAt(?\DateTimeImmutable $lastSuccessfulSyncAt): self
    {
        $this->lastSuccessfulSyncAt = $lastSuccessfulSyncAt;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getLastSyncError(): ?string
    {
        return $this->lastSyncError;
    }

    public function setLastSyncError(?string $lastSyncError): self
    {
        $this->lastSyncError = $lastSyncError;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function markSyncStarted(): self
    {
        $this->lastSyncAt = new \DateTimeImmutable();
        $this->lastSyncError = null;

        return $this;
    }

    public function markSyncSuccess(): self
    {
        $this->lastSyncAt = new \DateTimeImmutable();
        $this->lastSuccessfulSyncAt = new \DateTimeImmutable();
        $this->lastSyncError = null;

        return $this;
    }

    public function markSyncFailed(string $error): self
    {
        $this->lastSyncError = $error;

        return $this;
    }

    public function getAuthStatus(): MarketplaceConnectionAuthStatus
    {
        return $this->authStatus;
    }

    public function getAuthFailedAt(): ?\DateTimeImmutable
    {
        return $this->authFailedAt;
    }

    public function getAuthFailureCount(): int
    {
        return $this->authFailureCount;
    }

    public function getSettings(): ?array
    {
        return $this->settings;
    }

    public function setSettings(?array $settings): self
    {
        $this->settings = $settings;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function mergeSettings(array $settings): self
    {
        $this->settings = array_merge($this->settings ?? [], $settings);
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    /**
     * UUID проекта ОПиУ для данного маркетплейса.
     * Хранится в settings['project_direction_id'].
     * Используется при закрытии месяца для проставления проекта в PLDocument.
     */
    public function getProjectDirectionId(): ?string
    {
        return $this->settings['project_direction_id'] ?? null;
    }

    public function setProjectDirectionId(?string $projectDirectionId): self
    {
        $settings = $this->settings ?? [];
        $settings['project_direction_id'] = $projectDirectionId;
        $this->settings = $settings;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
