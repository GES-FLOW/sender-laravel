<?php

namespace Gesflow\Sender\Resources;

use Gesflow\Sender\Data\Page;
use Gesflow\Sender\Data\WhatsappBot;
use Gesflow\Sender\Data\WhatsappBotConversation;
use Gesflow\Sender\Data\WhatsappBotReply;
use Gesflow\Sender\Exceptions\NotFoundException;
use Gesflow\Sender\Http\Connector;
use Gesflow\Sender\Support\Cast;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;

/**
 * Le bot WhatsApp d'un numéro du compte (le numéro par défaut, sauf si un
 * autre est choisi), et l'état du bot avec chaque contact.
 *
 *     GesflowSender::whatsappBot()->test('Vous livrez à Pointe-Noire ?')->reply;
 *     GesflowSender::whatsappBot()->pause('242066123456', hours: 48);
 */
class WhatsappBots extends Resource
{
    /**
     * @param  string|null  $whatsappNumber  Numéro du compte dont on gère le bot (null : le numéro par défaut)
     */
    public function __construct(Connector $connector, protected ?string $whatsappNumber = null)
    {
        parent::__construct($connector);
    }

    /**
     * Réglages, abonnement, connaissances, actions et activité du bot.
     *
     * @throws NotFoundException Bot pas encore configuré, ou numéro inconnu
     */
    public function get(): WhatsappBot
    {
        return WhatsappBot::fromArray((array) $this->connector->get('whatsapp-bot', $this->numberQuery())['data']);
    }

    /**
     * Crée le bot (« name » obligatoire) ou modifie ses réglages : seuls les
     * champs donnés changent. Refusé aux clés sandbox.
     *
     *     GesflowSender::whatsappBot()->update([
     *         'name' => 'Awa',
     *         'knowledge' => 'Livraison à Brazzaville : 1 000 FCFA.',
     *         'schedule_mode' => 'outside_hours',
     *     ]);
     *
     * @param  array<string, mixed>  $settings  Champs de l'API : name, tone, instructions, knowledge, handoff_message, alert_phones, alert_channel, requests_enabled, request_fields, weekly_report, schedule_mode, business_hours, max_replies_per_hour, is_enabled, auto_renew
     */
    public function update(array $settings): WhatsappBot
    {
        return WhatsappBot::fromArray((array) $this->connector->put('whatsapp-bot', $settings, $this->numberQuery())['data']);
    }

    /**
     * Allume le bot : il faut un abonnement en cours, souscrit depuis le
     * tableau de bord.
     */
    public function enable(): WhatsappBot
    {
        return $this->update(['is_enabled' => true]);
    }

    public function disable(): WhatsappBot
    {
        return $this->update(['is_enabled' => false]);
    }

    /**
     * Ce que le bot répondrait, sans rien envoyer sur WhatsApp. Gratuit, dans
     * la limite d'un nombre d'essais par heure. Les actions du commerçant
     * sont réellement appelées, avec « simulation » à true.
     *
     *     $bot->test('Vous livrez à Pointe-Noire ?');
     *     $bot->test([
     *         ['role' => 'user', 'content' => 'Bonjour'],
     *         ['role' => 'assistant', 'content' => 'Bonjour ! Que puis-je pour vous ?'],
     *         ['role' => 'user', 'content' => 'Un gâteau pour samedi ?'],
     *     ]);
     *
     * @param  string|array<int, array{role: string, content: string}>  $conversation  Un message du client, ou une conversation (20 messages au plus) terminée par un message du client
     */
    public function test(string|array $conversation): WhatsappBotReply
    {
        if ($conversation === '' || $conversation === []) {
            throw new InvalidArgumentException('Indiquez le message du client à tester.');
        }

        $body = is_string($conversation) ? ['message' => $conversation] : ['messages' => array_values($conversation)];

        return WhatsappBotReply::fromArray((array) $this->connector->post('whatsapp-bot/test', $body, query: $this->numberQuery())['data']);
    }

    /**
     * Les contacts avec lesquels le bot a échangé, sur tous les numéros du
     * compte, les plus récents d'abord.
     *
     * @param  bool|null  $paused  true : seulement les conversations en pause ; false : seulement celles où le bot répond
     * @param  bool|null  $excluded  true : seulement les contacts exclus ; false : seulement les autres
     * @return Page<WhatsappBotConversation>
     */
    public function conversations(?bool $paused = null, ?bool $excluded = null, int $page = 1): Page
    {
        return Page::fromResponse($this->connector->get('whatsapp-bot/conversations', [
            'paused' => $paused === null ? null : (int) $paused,
            'excluded' => $excluded === null ? null : (int) $excluded,
            'page' => $page,
        ]), WhatsappBotConversation::fromArray(...));
    }

    /**
     * Toutes les conversations (filtrées comme conversations()), les pages
     * étant chargées au fil de l'itération.
     *
     * @return LazyCollection<int, WhatsappBotConversation>
     */
    public function conversationsCursor(?bool $paused = null, ?bool $excluded = null): LazyCollection
    {
        return $this->cursorOf(fn (int $page): Page => $this->conversations($paused, $excluded, $page));
    }

    /**
     * Votre équipe reprend la main : le bot ne répond plus à ce contact
     * pendant $hours heures (24 par défaut, 720 au plus).
     */
    public function pause(string $phone, ?int $hours = null): WhatsappBotConversation
    {
        return $this->conversationAction('pause', array_filter([
            'phone' => Cast::phone($phone),
            'hours' => $hours,
        ], fn (mixed $value): bool => $value !== null));
    }

    /**
     * Le bot répond de nouveau à ce contact, et tout de suite si son
     * dernier message (moins de 24 h) attend encore une réponse.
     */
    public function resume(string $phone): WhatsappBotConversation
    {
        return $this->conversationAction('resume', ['phone' => Cast::phone($phone)]);
    }

    /**
     * Le bot ne répond plus jamais à ce contact (famille, fournisseur, client
     * suivi par l'équipe), sur tous les numéros du compte, jusqu'à include().
     */
    public function exclude(string $phone): WhatsappBotConversation
    {
        return $this->conversationAction('exclude', ['phone' => Cast::phone($phone)]);
    }

    /**
     * Le bot répond de nouveau à un contact exclu, à partir de son prochain
     * message.
     */
    public function include(string $phone): WhatsappBotConversation
    {
        return $this->conversationAction('include', ['phone' => Cast::phone($phone)]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function conversationAction(string $action, array $data): WhatsappBotConversation
    {
        return WhatsappBotConversation::fromArray((array) $this->connector->post("whatsapp-bot/conversations/{$action}", $data)['data']);
    }

    /**
     * @return array<string, string|null>
     */
    protected function numberQuery(): array
    {
        return ['whatsapp_number' => $this->whatsappNumber === null ? null : Cast::phone($this->whatsappNumber)];
    }
}
