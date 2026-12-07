<?php

namespace App\Entity;

use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;
use Gedmo\Mapping\Annotation\Timestampable;

#[Entity(repositoryClass: 'App\Repository\PaymentMappingRepository')]
class PaymentMapping
{
    public const TO_CAPTURE = 'to_capture';
    public const CAPTURED = 'captured';
    public const CANCELED = 'canceled';
    public const FAILED = 'failed';
    public const CAPTURE_FAILED = 'capture_failed';
    public const CANCEL_FAILED = 'cancel_failed';
    public const INVALID_PAYMENT_REASON_PREFIX = 'Rejected during Mirakl payment validation:';
    public const CAPTURED_INVALID_PAYMENT_REASON_PREFIX = 'Captured payment rejected during Mirakl payment validation:';

    #[Id]
    #[GeneratedValue]
    #[Column(type: 'integer')]
    private int $id;

    #[Column(type: 'string', nullable: true)]
    private ?string $miraklCommercialOrderId = null;

    #[Column(type: 'string', unique: true)]
    private string $stripeChargeId;

    #[Column(type: 'string')]
    private string $status = self::TO_CAPTURE;

    #[Column(type: 'string', length: 1024, nullable: true)]
    private ?string $statusReason = null;

    #[Column(type: 'integer', options: ['default' => 0])]
    private int $stripeRequestAttempt = 0;

    #[Column(type: 'integer', nullable: true)]
    private ?int $stripeAmount = null;

    #[Column(type: 'string', length: 3, nullable: true)]
    private ?string $stripeCurrency = null;

    #[Column(type: 'datetime', options: ['default' => new CurrentTimestamp()])]
    #[Timestampable(on: 'create')]
    private \DateTimeInterface $creationDatetime;

    #[Column(type: 'datetime', options: ['default' => new CurrentTimestamp()])]
    #[Timestampable(on: 'update')]
    private \DateTimeInterface $modificationDatetime;

    public function getId(): int
    {
        return $this->id;
    }

    public function getMiraklCommercialOrderId(): ?string
    {
        return $this->miraklCommercialOrderId;
    }

    public function setMiraklCommercialOrderId(?string $miraklCommercialOrderId): self
    {
        $this->miraklCommercialOrderId = $miraklCommercialOrderId;

        return $this;
    }

    public function getStripeChargeId(): string
    {
        return $this->stripeChargeId;
    }

    public function setStripeChargeId(string $stripeChargeId): self
    {
        $this->stripeChargeId = $stripeChargeId;

        return $this;
    }

    /**
     * @return mixed
     */
    public function getStatus()
    {
        return $this->status;
    }

    /**
     * @return mixed
     */
    public static function getAvailableStatus()
    {
        return [
            self::TO_CAPTURE,
            self::CAPTURED,
            self::CANCELED,
            self::FAILED,
            self::CAPTURE_FAILED,
            self::CANCEL_FAILED,
        ];
    }

    /**
     * @param string $status
     */
    public function setStatus($status): self
    {
        if (!in_array($status, (array) self::getAvailableStatus(), true)) {
            throw new \InvalidArgumentException('Invalid payment status');
        }

        $this->status = $status;

        return $this;
    }

    public function getStatusReason(): ?string
    {
        return $this->statusReason;
    }

    public function setStatusReason(?string $statusReason): self
    {
        $this->statusReason = $statusReason;

        return $this;
    }

    public function getStripeRequestAttempt(): int
    {
        return $this->stripeRequestAttempt;
    }

    public function startNewStripeRequestAttempt(): self
    {
        ++$this->stripeRequestAttempt;

        return $this;
    }

    /**
     * @return self
     */
    public function capture()
    {
        $this->statusReason = null;

        return $this->setStatus(self::CAPTURED);
    }

    /**
     * @return self
     */
    public function cancel()
    {
        $this->statusReason = null;

        return $this->setStatus(self::CANCELED);
    }

    public function getStripeAmount(): ?int
    {
        return $this->stripeAmount;
    }

    public function setStripeAmount(int $stripeAmount): self
    {
        $this->stripeAmount = $stripeAmount;

        return $this;
    }

    public function getStripeCurrency(): ?string
    {
        return $this->stripeCurrency;
    }

    public function setStripeCurrency(?string $stripeCurrency): self
    {
        $this->stripeCurrency = null === $stripeCurrency ? null : strtolower($stripeCurrency);

        return $this;
    }

    /**
     * @return mixed
     */
    public function getCreationDatetime()
    {
        return $this->creationDatetime;
    }

    public function setCreationDatetime(\DateTimeInterface $creationDatetime): self
    {
        $this->creationDatetime = $creationDatetime;

        return $this;
    }

    public function getModificationDatetime(): ?\DateTimeInterface
    {
        return $this->modificationDatetime;
    }

    public function setModificationDatetime(\DateTimeInterface $modificationDatetime): self
    {
        $this->modificationDatetime = $modificationDatetime;

        return $this;
    }
}
