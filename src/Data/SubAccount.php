<?php

namespace Gesflow\Sender\Data;

use Carbon\CarbonImmutable;
use Gesflow\Sender\Enums\SubAccountStatus;
use Gesflow\Sender\Support\Cast;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Un sous-compte : son solde, son statut et les réglages de facturation
 * choisis par le compte principal.
 *
 * @implements Arrayable<string, mixed>
 */
final class SubAccount implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  float|null  $smsPrice  Prix d'un SMS pour le sous-compte : celui du compte principal, majoré de la marge
     * @param  float|null  $markupPercent  Marge de revente appliquée à ses envois, en % (null : au prix coûtant)
     * @param  float|null  $lowBalanceThreshold  Seuil d'alerte de solde (null : celui de la plateforme)
     * @param  float|null  $autoTopUpAmount  Crédit transféré automatiquement sous le seuil (null : aucune recharge automatique)
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $status,
        public readonly float $balance,
        public readonly string $currency,
        public readonly ?float $smsPrice,
        public readonly ?float $whatsappPrice,
        public readonly ?float $markupPercent,
        public readonly ?float $lowBalanceThreshold,
        public readonly ?float $autoTopUpAmount,
        public readonly ?CarbonImmutable $createdAt,
        public readonly ?CarbonImmutable $closedAt,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: (int) $data['id'],
            name: (string) $data['name'],
            status: (string) ($data['status'] ?? ''),
            balance: Cast::float($data['credit_balance'] ?? 0),
            currency: (string) ($data['currency'] ?? 'XAF'),
            smsPrice: Cast::nullableFloat(data_get($data, 'prices.sms')),
            whatsappPrice: Cast::nullableFloat(data_get($data, 'prices.whatsapp')),
            markupPercent: Cast::nullableFloat($data['markup_percent'] ?? null),
            lowBalanceThreshold: Cast::nullableFloat($data['low_balance_threshold'] ?? null),
            autoTopUpAmount: Cast::nullableFloat($data['auto_top_up_amount'] ?? null),
            createdAt: Cast::date($data['created_at'] ?? null),
            closedAt: Cast::date($data['closed_at'] ?? null),
            attributes: $data,
        );
    }

    /**
     * Le statut sous forme d'enum (null pour un statut que le SDK ne connaît pas).
     */
    public function subAccountStatus(): ?SubAccountStatus
    {
        return SubAccountStatus::tryFrom($this->status);
    }

    public function isActive(): bool
    {
        return $this->status === SubAccountStatus::Active->value;
    }

    /**
     * Ses envois sont refusés.
     */
    public function isSuspended(): bool
    {
        return $this->status === SubAccountStatus::Suspended->value;
    }

    /**
     * Fermé définitivement : il ne reçoit plus de crédit.
     */
    public function isClosed(): bool
    {
        return $this->status === SubAccountStatus::Closed->value;
    }
}
