<?php

namespace Gesflow\Sender\Data;

use Gesflow\Sender\Support\Cast;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Ce que le bot aurait répondu à un test : rien n'est envoyé sur WhatsApp
 * ni enregistré.
 *
 * @implements Arrayable<string, mixed>
 */
final class WhatsappBotReply implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  bool  $handoff  Le bot aurait transféré la conversation à l'équipe ($reply est alors le message de transfert)
     * @param  list<string>  $actions  Actions du commerçant appelées (avec « simulation » à true)
     * @param  string|null  $file  Titre de la photo ou du fichier que le bot enverrait avant sa réponse
     * @param  string|null  $request  Demande (commande, rendez-vous…) que le bot aurait enregistrée
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly string $reply,
        public readonly bool $handoff,
        public readonly ?string $handoffReason,
        public readonly array $actions,
        public readonly ?string $file,
        public readonly ?string $request,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            reply: (string) ($data['reply'] ?? ''),
            handoff: (bool) ($data['handoff'] ?? false),
            handoffReason: Cast::nullableString($data['handoff_reason'] ?? null),
            actions: array_values(array_map('strval', (array) ($data['actions'] ?? []))),
            file: Cast::nullableString($data['file'] ?? null),
            request: Cast::nullableString($data['request'] ?? null),
            attributes: $data,
        );
    }
}
