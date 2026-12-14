<?php

use Gesflow\Sender\Data\BotActionCall;
use Gesflow\Sender\Events\WebhookReceived;
use Gesflow\Sender\Facades\GesflowSender;
use Gesflow\Sender\Webhooks\BotActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Event;

/**
 * The body the platform posts when the bot calls an action.
 *
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function botActionPayload(string $action = 'suivi_commande', array $arguments = ['numero_commande' => 'A-1042'], bool $simulation = false): array
{
    return [
        'event' => 'bot.action',
        'action' => $action,
        'arguments' => $arguments,
        'contact' => ['phone' => '242066123456', 'name' => 'Awa Mabiala'],
        'simulation' => $simulation,
    ];
}

/**
 * An invokable handler resolved from the container.
 */
final class TrackOrder
{
    public function __invoke(BotActionCall $call): string
    {
        return "Commande {$call->argument('numero_commande')} : en route.";
    }
}

afterEach(function () {
    app(BotActions::class)->forget();
});

it('answers the bot with what the handler returns', function () {
    Event::fake([WebhookReceived::class]);
    $received = null;

    GesflowSender::botAction('suivi_commande', function (BotActionCall $call) use (&$received): array {
        $received = $call;

        return ['statut' => 'En route', 'livraison' => 'demain'];
    });

    postWebhook(botActionPayload(simulation: true), 'bot.action')
        ->assertOk()
        ->assertExactJson(['statut' => 'En route', 'livraison' => 'demain']);

    expect($received)->toBeInstanceOf(BotActionCall::class)
        ->action->toBe('suivi_commande')
        ->arguments->toBe(['numero_commande' => 'A-1042'])
        ->phone->toBe('242066123456')
        ->contactName->toBe('Awa Mabiala')
        ->deliveryId->toBe('a1b2c3d4-0000-4000-8000-000000000001')
        ->and($received->isSimulation())->toBeTrue()
        ->and($received->argument('numero_commande'))->toBe('A-1042')
        ->and($received->argument('absent', 'défaut'))->toBe('défaut');

    Event::assertDispatched(WebhookReceived::class, fn (WebhookReceived $event): bool => $event->event === 'bot.action'
        && $event->payload['action'] === 'suivi_commande');
});

it('answers text, empty answers and HTTP responses', function (mixed $answer, int $status, string $body, ?string $contentType) {
    GesflowSender::botAction('suivi_commande', fn (): mixed => $answer);

    $response = postWebhook(botActionPayload(), 'bot.action')->assertStatus($status);

    expect($response->getContent())->toBe($body)
        ->and($response->headers->get('Content-Type'))->toBe($contentType);
})->with([
    'text' => ['Commande en route.', 200, 'Commande en route.', 'text/plain; charset=UTF-8'],
    'number' => [3, 200, '3', 'text/plain; charset=UTF-8'],
    'boolean' => [true, 200, 'true', 'application/json'],
    'nothing' => [null, 204, '', null],
    'response' => [new JsonResponse(['erreur' => 'Commande inconnue'], 404), 404, '{"erreur":"Commande inconnue"}', 'application/json'],
]);

it('resolves an invokable class from the container', function () {
    GesflowSender::botAction('suivi_commande', TrackOrder::class);

    $response = postWebhook(botActionPayload(), 'bot.action')->assertOk();

    expect($response->getContent())->toBe('Commande A-1042 : en route.');
});

it('answers 404 to an action the application does not handle', function () {
    GesflowSender::botAction('suivi_commande', fn (): string => 'OK');

    postWebhook(botActionPayload('reserver_table'), 'bot.action')
        ->assertNotFound()
        ->assertJson(['message' => "L'action « reserver_table » n'est pas gérée par cette application : déclarez-la avec GesflowSender::botAction()."]);
});

it('never deduplicates the calls of the bot', function () {
    $calls = 0;
    GesflowSender::botAction('suivi_commande', function () use (&$calls): string {
        return 'Appel '.++$calls;
    });

    postWebhook(botActionPayload(), 'bot.action')->assertOk();
    $second = postWebhook(botActionPayload(), 'bot.action')->assertOk();

    expect($calls)->toBe(2)
        ->and($second->getContent())->toBe('Appel 2');
});

it('refuses the calls that are not signed by the platform', function () {
    $called = false;
    GesflowSender::botAction('suivi_commande', function () use (&$called): string {
        $called = true;

        return 'OK';
    });

    postWebhook(botActionPayload(), 'bot.action', secret: 'mauvais-secret')->assertForbidden();

    expect($called)->toBeFalse();
});

it('keeps the handlers when the client is faked', function () {
    GesflowSender::botAction('suivi_commande', fn (): array => ['statut' => 'En route']);
    GesflowSender::fake();

    postWebhook(botActionPayload(), 'bot.action')->assertOk()->assertExactJson(['statut' => 'En route']);
});

it('refuses a handler that cannot be called', function () {
    GesflowSender::botAction('suivi_commande', 'Classe\\Inexistante');
})->throws(InvalidArgumentException::class, "Le gestionnaire de l'action « suivi_commande » doit être une fonction ou une classe invocable.");
