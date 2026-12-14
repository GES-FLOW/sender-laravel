<?php

use Gesflow\Sender\Enums\WhatsappNumberStatus;
use Gesflow\Sender\Exceptions\NotFoundException;
use Gesflow\Sender\Facades\GesflowSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A bot as the API returns it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function botData(array $overrides = []): array
{
    return array_merge([
        'is_enabled' => true,
        'is_active' => true,
        'whatsapp_number' => '242066000000',
        'name' => 'Awa',
        'tone' => 'friendly',
        'instructions' => null,
        'knowledge' => 'Livraison à Brazzaville : 1 000 FCFA.',
        'handoff_message' => null,
        'default_handoff_message' => 'Je transmets votre demande à un conseiller : il vous répondra dès que possible.',
        'alert_phones' => ['242066123456'],
        'alert_phone' => '242066123456',
        'alert_channel' => 'whatsapp',
        'requests_enabled' => true,
        'request_fields' => 'Nom, adresse de livraison',
        'weekly_report' => true,
        'schedule_mode' => 'outside_hours',
        'business_hours' => ['1' => ['open' => '08:00', 'close' => '18:00'], '7' => null],
        'max_replies_per_hour' => 15,
        'subscription' => [
            'is_subscribed' => true,
            'subscribed_until' => '2026-12-31T23:59:59+01:00',
            'is_trial' => false,
            'auto_renew' => true,
            'monthly_price' => 3000,
            'price_per_reply' => 2.5,
        ],
        'knowledge_characters' => 37,
        'knowledge_max_characters' => 60000,
        'documents' => [],
        'media' => [],
        'products' => [['id' => 1, 'name' => 'Gâteau au chocolat', 'price' => 15000]],
        'actions' => [['id' => 3, 'name' => 'suivi_commande', 'header_names' => ['Authorization']]],
        'mcp_servers' => [],
        'stats' => ['days' => 30, 'conversations' => 12, 'replies' => 40, 'handoffs' => 2, 'spent' => 100],
        'updated_at' => '2026-12-14T10:00:00+01:00',
    ], $overrides);
}

/**
 * The bot's state with a contact, as the API returns it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function conversationData(array $overrides = []): array
{
    return array_merge([
        'phone' => '242066123456',
        'contact_name' => 'Awa Mabiala',
        'excluded' => false,
        'excluded_at' => null,
        'paused' => true,
        'paused_until' => '2026-12-16T10:00:00+01:00',
        'pause_reason' => 'manual',
        'pause_reason_label' => 'Vous avez repris la main',
        'handoff_at' => null,
        'handoff_reason' => null,
        'last_reply_at' => '2026-12-14T09:00:00+01:00',
    ], $overrides);
}

it('lists the WhatsApp numbers of the account', function () {
    Http::fake([apiUrl('whatsapp/numbers') => Http::response(['data' => [
        ['phone' => '242066000000', 'name' => 'Service client', 'label' => 'Service client', 'is_default' => true, 'status' => 'connected', 'is_included' => true, 'is_suspended' => false, 'paid_until' => null, 'has_bot' => true],
        ['phone' => '242055000000', 'name' => '242055000000', 'label' => null, 'is_default' => false, 'status' => 'disconnected', 'is_included' => false, 'is_suspended' => true, 'paid_until' => '2026-12-01T00:00:00+01:00', 'has_bot' => false],
    ]])]);

    [$default, $extra] = GesflowSender::whatsappNumbers();

    expect($default)
        ->phone->toBe('242066000000')
        ->name->toBe('Service client')
        ->isDefault->toBeTrue()
        ->isIncluded->toBeTrue()
        ->hasBot->toBeTrue()
        ->and($default->connectionStatus())->toBe(WhatsappNumberStatus::Connected)
        ->and($default->canSend())->toBeTrue()
        ->and($extra->isSuspended)->toBeTrue()
        ->and($extra->label)->toBeNull()
        ->and($extra->paidUntil?->toDateString())->toBe('2026-12-01')
        ->and($extra->canSend())->toBeFalse();
});

it('sends from a chosen WhatsApp number', function () {
    Http::fake([
        apiUrl('messages') => Http::response(['data' => messageData(['channel' => 'whatsapp', 'from' => 'WhatsApp'])], 201),
        apiUrl('messages/bulk') => Http::response(['data' => [], 'meta' => ['count' => 0, 'skipped_rows' => 0, 'campaign_id' => 9]], 201),
    ]);

    GesflowSender::whatsapp('242066123456', 'Bonjour')->fromNumber('05 500 00 00')->send();
    GesflowSender::bulkWhatsapp('Promo')->to(['242066123456'])->fromNumber('+242 05 500 00 00')->send();

    Http::assertSent(fn (Request $request): bool => $request->url() === apiUrl('messages')
        && $request['whatsapp_number'] === '242055000000');
    Http::assertSent(fn (Request $request): bool => $request->url() === apiUrl('messages/bulk')
        && $request['whatsapp_number'] === '242055000000');
});

it('refuses to choose the WhatsApp number of an SMS', function () {
    GesflowSender::sms('242066123456', 'Bonjour')->fromNumber('242055000000');
})->throws(InvalidArgumentException::class, 'Option réservée à WhatsApp : le choix du numéro qui envoie.');

it('reads the bot of the default number or of a chosen one', function () {
    Http::fake([
        apiUrl('whatsapp-bot') => Http::response(['data' => botData()]),
        apiUrl('whatsapp-bot?whatsapp_number=242055000000') => Http::response(['message' => 'Le bot WhatsApp n’est pas encore configuré : enregistrez ses réglages (PUT /api/v1/whatsapp-bot).'], 404),
    ]);

    $bot = GesflowSender::whatsappBot()->get();

    expect($bot)
        ->isActive->toBeTrue()
        ->whatsappNumber->toBe('242066000000')
        ->name->toBe('Awa')
        ->handoffMessage->toBe('Je transmets votre demande à un conseiller : il vous répondra dès que possible.')
        ->alertPhones->toBe(['242066123456'])
        ->scheduleMode->toBe('outside_hours')
        ->businessHours->toBe(['1' => ['open' => '08:00', 'close' => '18:00'], '7' => null])
        ->maxRepliesPerHour->toBe(15)
        ->isSubscribed->toBeTrue()
        ->autoRenew->toBeTrue()
        ->monthlyPrice->toBe(3000.0)
        ->pricePerReply->toBe(2.5)
        ->actionNames->toBe(['suivi_commande'])
        ->and($bot->subscribedUntil?->year)->toBe(2026)
        ->and($bot->stats())->toBe(['days' => 30, 'conversations' => 12, 'replies' => 40, 'handoffs' => 2, 'spent' => 100.0])
        ->and($bot->get('products.0.name'))->toBe('Gâteau au chocolat');

    expect(fn () => GesflowSender::whatsappBot('05 500 00 00')->get())->toThrow(NotFoundException::class);
});

it('updates, switches on and off the bot of a number', function () {
    Http::fake([apiUrl('whatsapp-bot*') => Http::response(['data' => botData()])]);

    GesflowSender::whatsappBot('242055000000')->update(['name' => 'Awa', 'knowledge' => 'Ouvert le dimanche.']);
    GesflowSender::whatsappBot()->enable();
    GesflowSender::whatsappBot()->disable();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === apiUrl('whatsapp-bot?whatsapp_number=242055000000')
        && $request->data() === ['name' => 'Awa', 'knowledge' => 'Ouvert le dimanche.']);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === apiUrl('whatsapp-bot')
        && $request->data() === ['is_enabled' => true]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->data() === ['is_enabled' => false]);
});

it('tests the bot with a message or a conversation', function () {
    Http::fake([apiUrl('whatsapp-bot/test*') => Http::response(['data' => [
        'reply' => 'Oui, nous livrons à Pointe-Noire en 48 h.',
        'handoff' => false,
        'handoff_reason' => null,
        'actions' => ['suivi_commande'],
        'file' => 'Tarifs de livraison',
        'request' => null,
    ]])]);

    $reply = GesflowSender::whatsappBot()->test('Vous livrez à Pointe-Noire ?');
    GesflowSender::whatsappBot('242055000000')->test([
        ['role' => 'user', 'content' => 'Bonjour'],
        ['role' => 'assistant', 'content' => 'Bonjour ! Que puis-je pour vous ?'],
        ['role' => 'user', 'content' => 'Vous livrez à Pointe-Noire ?'],
    ]);

    expect($reply)
        ->reply->toBe('Oui, nous livrons à Pointe-Noire en 48 h.')
        ->handoff->toBeFalse()
        ->actions->toBe(['suivi_commande'])
        ->file->toBe('Tarifs de livraison')
        ->request->toBeNull();

    Http::assertSent(fn (Request $request): bool => $request->url() === apiUrl('whatsapp-bot/test')
        && $request->data() === ['message' => 'Vous livrez à Pointe-Noire ?']);
    Http::assertSent(fn (Request $request): bool => $request->url() === apiUrl('whatsapp-bot/test?whatsapp_number=242055000000')
        && count($request['messages']) === 3);
});

it('refuses an empty test', function () {
    GesflowSender::whatsappBot()->test('');
})->throws(InvalidArgumentException::class, 'Indiquez le message du client à tester.');

it('lists the conversations of the bot', function () {
    Http::fake([apiUrl('whatsapp-bot/conversations?paused=1&page=1') => Http::response([
        'data' => [conversationData()],
        'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 1],
    ])]);

    $conversation = GesflowSender::whatsappBot()->conversations(paused: true)->items[0];

    expect($conversation)
        ->phone->toBe('242066123456')
        ->contactName->toBe('Awa Mabiala')
        ->paused->toBeTrue()
        ->pauseReason->toBe('manual')
        ->pauseReasonLabel->toBe('Vous avez repris la main')
        ->and($conversation->pausedUntil?->toDateString())->toBe('2026-12-16')
        ->and($conversation->isActive())->toBeFalse();
});

it('pauses, resumes, excludes and includes a contact', function () {
    Http::fake([apiUrl('whatsapp-bot/conversations/*') => Http::response(['data' => conversationData()])]);

    $bot = GesflowSender::whatsappBot();
    $bot->pause('06 612 34 56', hours: 48);
    $bot->resume('+242 06 612 34 56');
    $bot->exclude('242066123456');
    $bot->include('242066123456');

    Http::assertSent(fn (Request $request): bool => $request->url() === apiUrl('whatsapp-bot/conversations/pause')
        && $request->data() === ['phone' => '242066123456', 'hours' => 48]);

    foreach (['resume', 'exclude', 'include'] as $action) {
        Http::assertSent(fn (Request $request): bool => $request->url() === apiUrl("whatsapp-bot/conversations/{$action}")
            && $request->data() === ['phone' => '242066123456']);
    }
});
