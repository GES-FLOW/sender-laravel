<?php

namespace Gesflow\Sender\Http\Controllers;

use Gesflow\Sender\Data\BotActionCall;
use Gesflow\Sender\Data\InboundMessage;
use Gesflow\Sender\Data\Message;
use Gesflow\Sender\Events\MessageReceived;
use Gesflow\Sender\Events\MessageStatusUpdated;
use Gesflow\Sender\Events\WebhookReceived;
use Gesflow\Sender\Webhooks\BotActions;
use Gesflow\Sender\Webhooks\WebhookSignature;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use JsonSerializable;
use Stringable;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use UnexpectedValueException;

/**
 * Reçoit les webhooks (signature déjà vérifiée par le middleware) et les
 * transforme en événements Laravel.
 *
 * Un webhook est renvoyé avec le même X-Gesflow-Delivery tant que votre
 * application ne répond pas 2xx : une livraison déjà traitée avec succès
 * est ignorée, une livraison dont un listener a levé une exception sera
 * traitée de nouveau au prochain essai. Les livraisons traitées sont
 * mémorisées 24 heures dans le cache (webhooks.cache_store) : utilisez un
 * store partagé et persistant (redis, database…), pas « array ».
 *
 * Un appel d'action du bot WhatsApp (« bot.action ») attend une réponse :
 * le gestionnaire déclaré avec GesflowSender::botAction() est appelé et ce
 * qu'il retourne est renvoyé à la plateforme, qui le transmet au bot.
 */
class WebhookController
{
    public const EVENT_MESSAGE_STATUS = 'message.status';

    public const EVENT_MESSAGE_RECEIVED = 'message.received';

    public const EVENT_BOT_ACTION = 'bot.action';

    protected Cache $cache;

    public function __construct(
        protected Dispatcher $events,
        CacheFactory $cache,
        Config $config,
        protected BotActions $botActions,
    ) {
        $store = $config->get('gesflow-sender.webhooks.cache_store');

        $this->cache = $cache->store(is_string($store) && $store !== '' ? $store : null);
    }

    public function __invoke(Request $request): SymfonyResponse
    {
        $event = (string) $request->headers->get(WebhookSignature::EVENT_HEADER);
        $deliveryId = $request->headers->get(WebhookSignature::DELIVERY_HEADER);
        $deliveryId = $deliveryId !== null && $deliveryId !== '' ? $deliveryId : null;

        if ($event === self::EVENT_BOT_ACTION) {
            return $this->botAction($request, $deliveryId);
        }

        $cacheKey = $deliveryId !== null ? "gesflow-sender:webhook:{$deliveryId}" : null;

        if ($cacheKey !== null && $this->cache->has($cacheKey)) {
            return new JsonResponse(['received' => true, 'duplicate' => true]);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();

        $this->events->dispatch(new WebhookReceived($event, $payload, $deliveryId));

        if ($event === self::EVENT_MESSAGE_STATUS && isset($payload['id'])) {
            $this->events->dispatch(new MessageStatusUpdated(Message::fromArray($payload), $deliveryId));
        }

        if ($event === self::EVENT_MESSAGE_RECEIVED && is_array($payload['data'] ?? null)) {
            $this->events->dispatch(new MessageReceived(InboundMessage::fromArray($payload['data']), $deliveryId));
        }

        if ($cacheKey !== null) {
            $this->cache->put($cacheKey, true, Carbon::now()->addDay());
        }

        return new JsonResponse(['received' => true]);
    }

    /**
     * Runs the handler of the action the bot calls and answers with its
     * result. Every call is a new question: it is never deduplicated.
     */
    protected function botAction(Request $request, ?string $deliveryId): SymfonyResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();
        $call = BotActionCall::fromArray($payload, $deliveryId);

        $this->events->dispatch(new WebhookReceived(self::EVENT_BOT_ACTION, $payload, $deliveryId));

        if (! $this->botActions->has($call->action)) {
            return new JsonResponse([
                'message' => "L'action « {$call->action} » n'est pas gérée par cette application : déclarez-la avec GesflowSender::botAction().",
            ], 404);
        }

        return $this->botActionResponse($this->botActions->handle($call), $request);
    }

    /**
     * The answer read by the bot: JSON for arrays and objects, plain text
     * for strings, an empty answer for null.
     */
    protected function botActionResponse(mixed $result, Request $request): SymfonyResponse
    {
        return match (true) {
            $result instanceof SymfonyResponse => $result,
            $result instanceof Responsable => $result->toResponse($request),
            $result === null => new Response('', 204),
            is_array($result), is_bool($result), $result instanceof Arrayable, $result instanceof JsonSerializable => new JsonResponse($result),
            is_scalar($result), $result instanceof Stringable => new Response((string) $result, 200, ['Content-Type' => 'text/plain; charset=UTF-8']),
            default => throw new UnexpectedValueException('Une action du bot doit retourner un tableau, un texte, un objet JSON, une réponse HTTP ou null.'),
        };
    }
}
