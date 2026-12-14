<?php

namespace Gesflow\Sender\Data;

use Carbon\CarbonImmutable;
use Gesflow\Sender\Enums\WhatsappNumberStatus;
use Gesflow\Sender\Support\Cast;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Un numéro WhatsApp du compte. Le premier est inclus ; les suivants sont
 * facturés chaque mois sur le solde.
 *
 * @implements Arrayable<string, mixed>
 */
final class WhatsappNumber implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  string|null  $phone  Le numéro, à passer à fromNumber() ou whatsappBot() ; null tant qu'il n'a jamais été connecté
     * @param  string  $name  Nom donné au numéro, sinon le numéro lui-même
     * @param  bool  $isDefault  Numéro qui envoie quand aucun n'est choisi (messages, codes OTP, alertes)
     * @param  bool  $isSuspended  Numéro supplémentaire dont le mois n'est pas payé : il n'envoie rien
     * @param  CarbonImmutable|null  $paidUntil  Fin du mois payé d'un numéro supplémentaire
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly ?string $phone,
        public readonly string $name,
        public readonly ?string $label,
        public readonly bool $isDefault,
        public readonly string $status,
        public readonly bool $isIncluded,
        public readonly bool $isSuspended,
        public readonly ?CarbonImmutable $paidUntil,
        public readonly bool $hasBot,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            phone: Cast::nullableString($data['phone'] ?? null),
            name: (string) ($data['name'] ?? $data['phone'] ?? ''),
            label: Cast::nullableString($data['label'] ?? null),
            isDefault: (bool) ($data['is_default'] ?? false),
            status: (string) ($data['status'] ?? ''),
            isIncluded: (bool) ($data['is_included'] ?? false),
            isSuspended: (bool) ($data['is_suspended'] ?? false),
            paidUntil: Cast::date($data['paid_until'] ?? null),
            hasBot: (bool) ($data['has_bot'] ?? false),
            attributes: $data,
        );
    }

    /**
     * L'état de la connexion sous forme d'enum (null pour un état que le SDK
     * ne connaît pas).
     */
    public function connectionStatus(): ?WhatsappNumberStatus
    {
        return WhatsappNumberStatus::tryFrom($this->status);
    }

    /**
     * Connecté et payé : le numéro peut envoyer des messages.
     */
    public function canSend(): bool
    {
        return $this->connectionStatus() === WhatsappNumberStatus::Connected && ! $this->isSuspended;
    }
}
