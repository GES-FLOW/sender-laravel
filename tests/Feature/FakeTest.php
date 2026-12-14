<?php

use Gesflow\Sender\Data\Message;
use Gesflow\Sender\Enums\Channel;
use Gesflow\Sender\Enums\MessageStatus;
use Gesflow\Sender\Enums\OtpStatus;
use Gesflow\Sender\Enums\TransactionType;
use Gesflow\Sender\Events\MessageReceived;
use Gesflow\Sender\Events\MessageStatusUpdated;
use Gesflow\Sender\Events\WebhookReceived;
use Gesflow\Sender\Exceptions\NotFoundException;
use Gesflow\Sender\Exceptions\RateLimitException;
use Gesflow\Sender\Exceptions\RequestRejectedException;
use Gesflow\Sender\Exceptions\ValidationException;
use Gesflow\Sender\Facades\GesflowSender;
use Gesflow\Sender\GesflowSender as GesflowSenderClient;
use Gesflow\Sender\Testing\GesflowSenderFake;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\ExpectationFailedException;

beforeEach(function () {
    Http::fake();
});

afterEach(function () {
    Http::assertNothingSent();
});

it('records the messages without calling the API', function () {
    $fake = GesflowSender::fake();

    $message = GesflowSender::sms('+242 06 612 34 56', 'Votre colis est en route.')->send();
    GesflowSender::whatsapp('242055000000')->image('https://cdn.example/facture.png', 'Votre facture')->send();

    expect($message)
        ->status->toBe(MessageStatus::Sent)
        ->from->toBe('GESFLOW')
        ->sandbox->toBeTrue()
        ->and(app(GesflowSenderClient::class))->toBe($fake);

    $fake->assertSentCount(2);
    $fake->assertSentTo('242066123456', fn (Message $message): bool => $message->text === 'Votre colis est en route.');
    $fake->assertSent(fn (Message $message, array $payload): bool => ($payload['media_type'] ?? null) === 'image');
    $fake->assertNotSent(fn (Message $message): bool => $message->text === 'Autre chose');
    GesflowSender::assertSentTo('242055000000');
});

it('uses the configured sender ID', function () {
    reconfigure(['sender_id' => 'MaMarque']);
    $fake = GesflowSender::fake();

    expect(GesflowSender::sms('242066123456', 'Bonjour')->send()->from)->toBe('MaMarque')
        ->and($fake->senderIds()[0]->value)->toBe('MaMarque');
});

it('simulates failures and scheduled messages like a sandbox key', function () {
    GesflowSender::fake();

    $failed = GesflowSender::sms('242000000000', 'Test')->send();
    $scheduled = GesflowSender::sms('242066123456', 'Plus tard')->at(Carbon::now()->addDay())->send();
    $cancelled = GesflowSender::messages()->cancel($scheduled->id);

    expect($failed->isFailed())->toBeTrue()
        ->and($failed->failureReason)->toBe('Échec simulé (numéro de test sandbox).')
        ->and($scheduled->status)->toBe(MessageStatus::Scheduled)
        ->and($cancelled->isFailed())->toBeTrue()
        ->and(GesflowSender::messages()->find($scheduled->id)->isFailed())->toBeTrue()
        ->and(fn () => GesflowSender::messages()->cancel($failed->id))->toThrow(RequestRejectedException::class)
        ->and(fn () => GesflowSender::messages()->find(999))->toThrow(NotFoundException::class);
});

it('sends bulk messages to numbers and to the contacts of groups and tags', function () {
    $fake = GesflowSender::fake();

    $group = GesflowSender::contactGroups()->create('Clients');
    $awa = GesflowSender::contacts()->create('Awa', '242066000001', groupIds: [$group->id]);
    GesflowSender::contacts()->create('Bob', '242066000002', tags: ['vip']);
    GesflowSender::contacts()->create('Cy', '242066000003');

    $batch = GesflowSender::bulkSms('Promo !')->to(['242066000009', '242066000001'])->toGroups([$group->id])->toTags(['vip'])->send();

    expect($batch)->toHaveCount(3)
        ->and($batch->campaignId)->not->toBeNull()
        ->and(GesflowSender::campaigns()->find($batch->campaignId)->stats->sent)->toBe(3)
        ->and(GesflowSender::contacts()->find($awa->id)->groups[0]->name)->toBe('Clients')
        ->and(GesflowSender::contactGroups()->list()->items[0]->contactsCount)->toBe(1);

    $fake->assertBulkSent(fn (array $payload): bool => $payload['text'] === 'Promo !');
    $fake->assertSentTo('242066000002');
    $fake->assertNotSentTo('242066000003');
});

it('sends and checks verification codes', function () {
    $fake = GesflowSender::fake();

    $verification = GesflowSender::otp()->send('242066123456', codeLength: 4);

    expect($verification->code)->toBe('1234')
        ->and(GesflowSender::otp()->check('242066123456', '0000')->status)->toBe(OtpStatus::Invalid)
        ->and(GesflowSender::otp()->check('242066123456', '1234')->valid)->toBeTrue()
        ->and(GesflowSender::otp()->check('242066123456', '1234')->status)->toBe(OtpStatus::NotFound);

    $fake->assertOtpSent('+242 06 612 34 56');
    $fake->assertSentCount(0);
});

it('blocks a code after five wrong attempts', function () {
    GesflowSender::fake();
    GesflowSender::otp()->send('242066123456');

    foreach (range(1, 4) as $attempt) {
        expect(GesflowSender::otp()->check('242066123456', '000000')->attemptsRemaining)->toBe(5 - $attempt);
    }

    expect(GesflowSender::otp()->check('242066123456', '000000')->status)->toBe(OtpStatus::MaxAttemptsReached)
        ->and(GesflowSender::otp()->check('242066123456', '123456')->status)->toBe(OtpStatus::MaxAttemptsReached);
});

it('replays a request sent again with the same idempotency key', function () {
    $fake = GesflowSender::fake();

    $first = GesflowSender::sms('242066123456', 'Commande 1042 expédiée')->idempotencyKey('commande-1042')->send();
    $second = GesflowSender::sms('242066123456', 'Commande 1042 expédiée')->idempotencyKey('commande-1042')->send();

    expect($second->id)->toBe($first->id)
        ->and(fn () => GesflowSender::sms('242066123456', 'Autre texte')->idempotencyKey('commande-1042')->send())
        ->toThrow(RequestRejectedException::class);

    $fake->assertSentCount(1);
});

it('simulates the account, the templates and the payments', function () {
    GesflowSender::fake();

    $template = GesflowSender::templates()->create('Relance', 'Bonjour {{ prenom }}');
    $payment = GesflowSender::payments()->initiate(10000, '242066123456', 'mtn');

    expect(GesflowSender::balance())->toBe(100000.0)
        ->and(GesflowSender::hasWhatsapp('242066123456'))->toBeTrue()
        ->and(GesflowSender::templates()->update($template->id, 'Relance', 'Bonsoir')->content)->toBe('Bonsoir')
        ->and(GesflowSender::templates()->list('rel')->total)->toBe(1)
        ->and($payment->amount)->toBe(round(GesflowSender::payments()->fees()->totalFor(10000), 4))
        ->and(GesflowSender::payments()->find($payment->id)->status)->toBe('pending')
        ->and(GesflowSender::payments()->list()->items)->toHaveCount(1)
        ->and(GesflowSender::inboundMessages()->list()->isEmpty())->toBeTrue();
});

it('fails the assertions when nothing matches', function () {
    $fake = GesflowSender::fake();

    expect(fn () => $fake->assertSent())->toThrow(ExpectationFailedException::class)
        ->and(fn () => $fake->assertOtpSent())->toThrow(ExpectationFailedException::class)
        ->and(fn () => $fake->assertBulkSent())->toThrow(ExpectationFailedException::class);

    $fake->assertNothingSent();
    GesflowSender::sms('242066123456', 'Test')->send();

    expect(fn () => $fake->assertNothingSent())->toThrow(ExpectationFailedException::class)
        ->and(fn () => $fake->assertSentCount(2))->toThrow(ExpectationFailedException::class)
        ->and(fn () => $fake->assertNotSentTo('242066123456'))->toThrow(ExpectationFailedException::class);
});

it('can be built directly', function () {
    $fake = new GesflowSenderFake('MaMarque');

    expect($fake->sms('242066123456', 'Bonjour')->send()->from)->toBe('MaMarque')
        ->and($fake->requests())->toHaveCount(1)
        ->and($fake->requests()[0]->get('phone'))->toBe('242066123456');
});

it('fails like the API when asked to', function () {
    $fake = GesflowSender::fake()->failWith(422, 'Solde de crédits insuffisant pour envoyer ce message.', endpoint: 'POST messages');

    expect(fn () => GesflowSender::sms('242066123456', 'Test')->send())
        ->toThrow(RequestRejectedException::class, 'Solde de crédits insuffisant')
        ->and(GesflowSender::balance())->toBe(100000.0);

    $fake->stopFailing();

    expect(GesflowSender::sms('242066123456', 'Test')->send()->isSent())->toBeTrue();
});

it('fails a given number of times, with validation errors', function () {
    GesflowSender::fake()
        ->failWith(422, 'Le numéro est invalide.', ['phone' => ['Le numéro est invalide.']], times: 1)
        ->failWith(429, 'Trop de requêtes.', endpoint: 'GET account');

    expect(fn () => GesflowSender::sms('242066123456', 'Test')->send())
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toBe(['phone' => ['Le numéro est invalide.']]))
        ->and(GesflowSender::sms('242066123456', 'Test')->send()->id)->toBeInt()
        ->and(fn () => GesflowSender::account())
        ->toThrow(fn (RateLimitException $exception) => expect($exception->retryAfter())->toBe(1));
});

it('sets the balance of the fake account', function () {
    GesflowSender::fake()->withBalance(250);

    expect(GesflowSender::balance())->toBe(250.0)
        ->and(GesflowSender::account()->remainingSms)->toBe(10);
});

it('simulates delivery reports and replies with their events', function () {
    Event::fake([MessageStatusUpdated::class, MessageReceived::class, WebhookReceived::class]);
    $fake = GesflowSender::fake();

    $message = GesflowSender::sms('242066123456', 'Votre colis est en route.')->send();
    $failed = $fake->updateStatus($message, MessageStatus::Failed, 'Abonné absent.');
    $reply = $fake->receive('+242 06 612 34 56', 'Merci !');

    expect($failed->failureReason)->toBe('Abonné absent.')
        ->and(GesflowSender::messages()->find($message->id)->isFailed())->toBeTrue()
        ->and($reply->phone)->toBe('242066123456')
        ->and(GesflowSender::inboundMessages()->list()->items[0]->text)->toBe('Merci !');

    Event::assertDispatched(MessageStatusUpdated::class, fn (MessageStatusUpdated $event): bool => $event->message->id === $message->id
        && $event->message->failureReason === 'Abonné absent.'
        && $event->deliveryId !== null);
    Event::assertDispatched(MessageReceived::class, fn (MessageReceived $event): bool => $event->message->text === 'Merci !');
    Event::assertDispatchedTimes(WebhookReceived::class, 2);
});

it('only sends SMS to Congolese mobiles, like the platform', function () {
    $fake = GesflowSender::fake();
    $group = GesflowSender::contactGroups()->create('Clients');
    GesflowSender::contacts()->create('Awa', '242066000001', groupIds: [$group->id]);
    GesflowSender::contacts()->create('Jean', '33612345678', groupIds: [$group->id]);

    expect(fn () => GesflowSender::sms('+33 6 12 34 56 78', 'Bonjour')->send())
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('phone'))
        ->and(fn () => GesflowSender::otp()->send('+33 6 12 34 56 78'))->toThrow(ValidationException::class)
        ->and(fn () => GesflowSender::bulkSms('Promo')->to(['242066000009', '33612345678'])->send())
        ->toThrow(fn (ValidationException $e) => expect($e->errors())->toHaveKey('phones.1'));

    $batch = GesflowSender::bulkSms('Promo')->toGroups([$group->id])->send();
    GesflowSender::whatsapp('+33 6 12 34 56 78', 'Bonjour')->send();
    GesflowSender::sms('06 612 34 56', 'Format local')->send();

    expect($batch)->toHaveCount(1)
        ->and($batch->skippedContacts)->toBe(1);

    $fake->assertSentTo('33612345678', fn (Message $message): bool => $message->channel === Channel::Whatsapp);
    $fake->assertSentTo('242066123456', fn (Message $message): bool => $message->text === 'Format local');
});

it('simulates the WhatsApp numbers of the account', function () {
    $fake = GesflowSender::fake();
    $extra = $fake->addWhatsappNumber('05 500 00 00', 'Boutique');

    $numbers = GesflowSender::whatsappNumbers();
    GesflowSender::whatsapp('242066123456', 'Bonjour')->fromNumber('242055000000')->send();

    expect($numbers)->toHaveCount(2)
        ->and($numbers[0]->phone)->toBe('242066000000')
        ->and($numbers[0]->isDefault)->toBeTrue()
        ->and($numbers[1]->name)->toBe('Boutique')
        ->and($extra->canSend())->toBeTrue()
        ->and(fn () => GesflowSender::whatsapp('242066123456', 'Bonjour')->fromNumber('242044000000')->send())
        ->toThrow(ValidationException::class, 'Aucun numéro WhatsApp 242044000000 n’est connecté à votre compte.');

    $fake->assertSent(fn (Message $message, array $payload): bool => $payload['whatsapp_number'] === '242055000000');
});

it('simulates the bot of each number', function () {
    $fake = GesflowSender::fake();
    $fake->addWhatsappNumber('242055000000');

    expect(fn () => GesflowSender::whatsappBot()->get())->toThrow(NotFoundException::class)
        ->and(fn () => GesflowSender::whatsappBot()->update(['tone' => 'concise']))->toThrow(ValidationException::class)
        ->and(fn () => GesflowSender::whatsappBot('242044000000')->get())->toThrow(NotFoundException::class);

    $created = GesflowSender::whatsappBot()->update(['name' => 'Awa', 'knowledge' => 'Livraison : 1 000 FCFA.', 'alert_phones' => ['06 612 34 56']]);
    $enabled = GesflowSender::whatsappBot()->enable();
    GesflowSender::whatsappBot('242055000000')->update(['name' => 'Bob']);

    expect($created)
        ->name->toBe('Awa')
        ->isEnabled->toBeFalse()
        ->isTrial->toBeTrue()
        ->alertPhones->toBe(['242066123456'])
        ->and($enabled->isActive)->toBeTrue()
        ->and($enabled->knowledge)->toBe('Livraison : 1 000 FCFA.')
        ->and(GesflowSender::whatsappBot('242055000000')->get()->name)->toBe('Bob')
        ->and(GesflowSender::whatsappNumbers()[1]->hasBot)->toBeTrue()
        ->and(GesflowSender::whatsappBot()->test('Vous livrez ?')->reply)->toBe('Réponse simulée de Awa à « Vous livrez ? ».');
});

it('simulates the bot conversations', function () {
    $fake = GesflowSender::fake();

    expect(fn () => GesflowSender::whatsappBot()->pause('242066123456'))->toThrow(NotFoundException::class);

    GesflowSender::whatsappBot()->update(['name' => 'Awa']);
    GesflowSender::contacts()->create('Awa Mabiala', '242066123456');

    $paused = GesflowSender::whatsappBot()->pause('242066123456', hours: 2);
    GesflowSender::whatsappBot()->exclude('242055123456');

    expect($paused)
        ->paused->toBeTrue()
        ->contactName->toBe('Awa Mabiala')
        ->pauseReason->toBe('manual')
        ->and($paused->pausedUntil?->greaterThan(Carbon::now()->addHour()))->toBeTrue()
        ->and(GesflowSender::whatsappBot()->conversations(paused: true)->items)->toHaveCount(1)
        ->and(GesflowSender::whatsappBot()->conversations(excluded: true)->items[0]->phone)->toBe('242055123456')
        ->and(GesflowSender::whatsappBot()->resume('242066123456')->isActive())->toBeTrue()
        ->and(GesflowSender::whatsappBot()->include('242055123456')->excluded)->toBeFalse()
        ->and(GesflowSender::whatsappBot()->conversationsCursor()->count())->toBe(2)
        ->and(fn () => GesflowSender::whatsappBot()->pause('242066123456', hours: 1000))->toThrow(ValidationException::class);
});

it('simulates the sub-accounts and their credit', function () {
    $fake = GesflowSender::fake()->withBalance(10000);
    $shop = $fake->addSubAccount('Boutique Mbemba', balance: 500, markupPercent: 20);
    $fake->addSubAccount('Agence Akiba');

    $given = GesflowSender::subAccounts()->transfer($shop->id, 2000, 'Facture 2026-014');
    $takenBack = GesflowSender::subAccounts()->takeBack($shop->id);

    expect($shop->smsPrice)->toBe(30.0)
        ->and(GesflowSender::subAccounts()->list()->items[0]->name)->toBe('Agence Akiba')
        ->and($given->balance)->toBe(8000.0)
        ->and($given->subAccount->balance)->toBe(2500.0)
        ->and($takenBack->amount)->toBe(2500.0)
        ->and($takenBack->subAccount->balance)->toBe(0.0)
        ->and(GesflowSender::balance())->toBe(10500.0)
        ->and(GesflowSender::transactions(TransactionType::CreditTransfer)->items[0]->amount)->toBe(-2000.0)
        ->and(fn () => GesflowSender::subAccounts()->transfer($shop->id, 50000))
        ->toThrow(ValidationException::class, 'Votre solde (10 500,00 FCFA) ne couvre pas ce transfert.')
        ->and(fn () => GesflowSender::subAccounts()->takeBack($shop->id))
        ->toThrow(RequestRejectedException::class, 'Ce sous-compte n’a pas de crédit à reprendre.')
        ->and(fn () => GesflowSender::subAccounts()->find(999))->toThrow(NotFoundException::class);
});
