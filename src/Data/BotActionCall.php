<?php

namespace Gesflow\Sender\Data;

use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Un appel d'une action par le bot WhatsApp (webhook « bot.action ») : le
 * bot a besoin d'une information de votre application (suivi de commande,
 * disponibilités…) pour répondre au client.
 *
 * @implements Arrayable<string, mixed>
 */
final class BotActionCall implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  string  $action  Nom de l'action, tel que déclaré sur la page du bot (« suivi_commande »)
     * @param  array<string, string|int|float|bool|null>  $arguments  Valeurs des paramètres déclarés, choisies par le bot (null si le client ne l'a pas donnée)
     * @param  string|null  $phone  Numéro du client qui écrit au bot (null pendant un test)
     * @param  string|null  $contactName  Nom du client dans vos contacts ou sur WhatsApp
     * @param  bool  $simulation  Appel fait par un test (simulateur du bot, bouton « Tester l'action ») : ne créez rien de réel
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly string $action,
        public readonly array $arguments,
        public readonly ?string $phone,
        public readonly ?string $contactName,
        public readonly bool $simulation,
        public readonly ?string $deliveryId,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data  Le corps du webhook
     */
    public static function fromArray(array $data, ?string $deliveryId = null): self
    {
        /** @var array<string, string|int|float|bool|null> $arguments */
        $arguments = is_array($data['arguments'] ?? null) ? $data['arguments'] : [];
        $phone = data_get($data, 'contact.phone');
        $name = data_get($data, 'contact.name');

        return new self(
            action: (string) ($data['action'] ?? ''),
            arguments: $arguments,
            phone: is_scalar($phone) && (string) $phone !== '' ? (string) $phone : null,
            contactName: is_scalar($name) && (string) $name !== '' ? (string) $name : null,
            simulation: (bool) ($data['simulation'] ?? false),
            deliveryId: $deliveryId,
            attributes: $data,
        );
    }

    /**
     * La valeur d'un paramètre de l'action.
     */
    public function argument(string $name, mixed $default = null): mixed
    {
        return $this->arguments[$name] ?? $default;
    }

    /**
     * Appel fait par un test : répondez comme d'habitude, sans rien créer
     * de réel (commande, réservation…).
     */
    public function isSimulation(): bool
    {
        return $this->simulation;
    }
}
