<?php

namespace Gesflow\Sender\Data;

use Carbon\CarbonImmutable;
use Gesflow\Sender\Support\Cast;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * L'état du bot avec un contact : actif, en pause (transfert à l'équipe,
 * réponse d'un membre de l'équipe, pause manuelle) ou exclu.
 *
 * @implements Arrayable<string, mixed>
 */
final class WhatsappBotConversation implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  bool  $excluded  Le bot ne répond jamais à ce contact
     * @param  string|null  $pauseReason  "handoff", "human_reply", "manual" ou "limit" pendant une pause
     * @param  string|null  $pauseReasonLabel  La raison de la pause, en français
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly string $phone,
        public readonly ?string $contactName,
        public readonly bool $excluded,
        public readonly ?CarbonImmutable $excludedAt,
        public readonly bool $paused,
        public readonly ?CarbonImmutable $pausedUntil,
        public readonly ?string $pauseReason,
        public readonly ?string $pauseReasonLabel,
        public readonly ?CarbonImmutable $handoffAt,
        public readonly ?string $handoffReason,
        public readonly ?CarbonImmutable $lastReplyAt,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            phone: (string) $data['phone'],
            contactName: Cast::nullableString($data['contact_name'] ?? null),
            excluded: (bool) ($data['excluded'] ?? false),
            excludedAt: Cast::date($data['excluded_at'] ?? null),
            paused: (bool) ($data['paused'] ?? false),
            pausedUntil: Cast::date($data['paused_until'] ?? null),
            pauseReason: Cast::nullableString($data['pause_reason'] ?? null),
            pauseReasonLabel: Cast::nullableString($data['pause_reason_label'] ?? null),
            handoffAt: Cast::date($data['handoff_at'] ?? null),
            handoffReason: Cast::nullableString($data['handoff_reason'] ?? null),
            lastReplyAt: Cast::date($data['last_reply_at'] ?? null),
            attributes: $data,
        );
    }

    /**
     * Le bot répond à ce contact : ni exclu, ni en pause.
     */
    public function isActive(): bool
    {
        return ! $this->excluded && ! $this->paused;
    }
}
