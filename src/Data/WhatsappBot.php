<?php

namespace Gesflow\Sender\Data;

use Carbon\CarbonImmutable;
use Gesflow\Sender\Support\Cast;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Le bot WhatsApp d'un numéro du compte : réglages, abonnement et activité
 * des 30 derniers jours.
 *
 * Les documents, médias, produits, actions et serveurs MCP du bot se
 * lisent avec get() : $bot->get('products'), $bot->get('actions.0.name').
 *
 * @implements Arrayable<string, mixed>
 */
final class WhatsappBot implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  bool  $isEnabled  Allumé par le client
     * @param  bool  $isActive  Allumé et abonnement en cours : il répond
     * @param  string|null  $whatsappNumber  Numéro sur lequel ce bot répond
     * @param  string  $tone  "friendly", "professional" ou "concise"
     * @param  string  $handoffMessage  Message réellement envoyé lors d'un transfert à l'équipe
     * @param  list<string>  $alertPhones  Numéros de l'équipe prévenus à chaque transfert et demande enregistrée
     * @param  string  $alertChannel  "whatsapp" ou "sms"
     * @param  bool  $requestsEnabled  Le bot enregistre les commandes, rendez-vous et devis confirmés
     * @param  string  $scheduleMode  "always" ou "outside_hours"
     * @param  array<string, array{open: string, close: string}|null>|null  $businessHours  Horaires par jour ISO ("1" = lundi)
     * @param  bool  $isTrial  Période en cours offerte par la plateforme
     * @param  list<string>  $actionNames  Noms des actions du commerçant que le bot peut appeler
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly bool $isEnabled,
        public readonly bool $isActive,
        public readonly ?string $whatsappNumber,
        public readonly string $name,
        public readonly string $tone,
        public readonly ?string $instructions,
        public readonly ?string $knowledge,
        public readonly string $handoffMessage,
        public readonly array $alertPhones,
        public readonly string $alertChannel,
        public readonly bool $requestsEnabled,
        public readonly ?string $requestFields,
        public readonly bool $weeklyReport,
        public readonly string $scheduleMode,
        public readonly ?array $businessHours,
        public readonly ?int $maxRepliesPerHour,
        public readonly bool $isSubscribed,
        public readonly ?CarbonImmutable $subscribedUntil,
        public readonly bool $isTrial,
        public readonly bool $autoRenew,
        public readonly ?float $monthlyPrice,
        public readonly ?float $pricePerReply,
        public readonly array $actionNames,
        public readonly ?CarbonImmutable $updatedAt,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, array{open: string, close: string}|null>|null $businessHours */
        $businessHours = is_array($data['business_hours'] ?? null) ? $data['business_hours'] : null;

        return new self(
            isEnabled: (bool) ($data['is_enabled'] ?? false),
            isActive: (bool) ($data['is_active'] ?? false),
            whatsappNumber: Cast::nullableString($data['whatsapp_number'] ?? null),
            name: (string) ($data['name'] ?? ''),
            tone: (string) ($data['tone'] ?? ''),
            instructions: Cast::nullableString($data['instructions'] ?? null),
            knowledge: Cast::nullableString($data['knowledge'] ?? null),
            handoffMessage: (string) ($data['default_handoff_message'] ?? $data['handoff_message'] ?? ''),
            alertPhones: array_values(array_map('strval', (array) ($data['alert_phones'] ?? []))),
            alertChannel: (string) ($data['alert_channel'] ?? ''),
            requestsEnabled: (bool) ($data['requests_enabled'] ?? false),
            requestFields: Cast::nullableString($data['request_fields'] ?? null),
            weeklyReport: (bool) ($data['weekly_report'] ?? false),
            scheduleMode: (string) ($data['schedule_mode'] ?? ''),
            businessHours: $businessHours,
            maxRepliesPerHour: Cast::nullableInt($data['max_replies_per_hour'] ?? null),
            isSubscribed: (bool) data_get($data, 'subscription.is_subscribed', false),
            subscribedUntil: Cast::date(data_get($data, 'subscription.subscribed_until')),
            isTrial: (bool) data_get($data, 'subscription.is_trial', false),
            autoRenew: (bool) data_get($data, 'subscription.auto_renew', false),
            monthlyPrice: Cast::nullableFloat(data_get($data, 'subscription.monthly_price')),
            pricePerReply: Cast::nullableFloat(data_get($data, 'subscription.price_per_reply')),
            actionNames: array_values(array_map(
                fn (mixed $action): string => (string) data_get($action, 'name', ''),
                (array) ($data['actions'] ?? []),
            )),
            updatedAt: Cast::date($data['updated_at'] ?? null),
            attributes: $data,
        );
    }

    /**
     * Activité des 30 derniers jours : conversations, réponses, transferts
     * et crédits dépensés.
     *
     * @return array{days: int, conversations: int, replies: int, handoffs: int, spent: float}
     */
    public function stats(): array
    {
        return [
            'days' => (int) $this->get('stats.days', 30),
            'conversations' => (int) $this->get('stats.conversations', 0),
            'replies' => (int) $this->get('stats.replies', 0),
            'handoffs' => (int) $this->get('stats.handoffs', 0),
            'spent' => Cast::float($this->get('stats.spent', 0)),
        ];
    }
}
