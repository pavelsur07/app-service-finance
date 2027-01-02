<?php

declare(strict_types=1);

namespace App\OneC\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'onec_bank_account')]
class OneCBankAccount
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: OneCConnection::class)]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    public OneCConnection $connection;

    #[ORM\Id]
    #[ORM\Column(type: 'guid')]
    public string $guid;

    #[ORM\Column(type: 'guid')]
    public string $organizationGuid;

    #[ORM\Column(length: 20)]
    public string $number;

    #[ORM\Column(length: 9)]
    public string $bik;

    #[ORM\Column(length: 255)]
    public string $bankName;

    #[ORM\Column(length: 3)]
    public string $currency;

    #[ORM\Column]
    public bool $present = true;

    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $moneyAccountId = null;

    /** Операции раньше этой даты не создаются; NULL — без ограничения. Задаётся вместе с привязкой. */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    public ?\DateTimeImmutable $importFrom = null;
}
