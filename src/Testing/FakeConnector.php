<?php

namespace Gesflow\Sender\Testing;

use Carbon\CarbonImmutable;
use Closure;
use Gesflow\Sender\Exceptions\ApiException;
use Gesflow\Sender\Http\Connector;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use LogicException;
use SensitiveParameter;

/**
 * L'API simulée en mémoire par GesflowSender::fake(), qui se comporte
 * comme avec une clé sandbox : rien n'est facturé, les messages passent à
 * « sent » (sauf vers le 242000000000, qui échoue toujours) et le code OTP
 * est fixe (123456, ou ses N premiers chiffres de 12345678).
 *
 * @internal
 */
final class FakeConnector extends Connector
{
    public const FAILING_PHONE = '242000000000';

    public const OTP_DIGITS = '12345678';

    public const DEFAULT_SENDER_ID = 'GESFLOW';

    /**
     * The account's default WhatsApp number in the fake.
     */
    public const WHATSAPP_NUMBER = '242066000000';

    /**
     * Mobile numbers of the Republic of the Congo, the only SMS recipients
     * the platform accepts.
     */
    public const CONGOLESE_MOBILE = '/^2420[456][0-9]{7}$/';

    public const NOT_CONGOLESE_MESSAGE = 'Les SMS sont uniquement autorisés vers des numéros mobiles congolais (06, 05 ou 04, ex. 242 06 600 00 00 ou 06 600 00 00).';

    /** @var list<RecordedRequest> */
    private array $requests = [];

    /** @var list<array{message: array<string, mixed>, payload: array<string, mixed>}> */
    private array $sent = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $records = [];

    /** @var array<string, int> */
    private array $lastIds = [];

    /** @var array<string, array{fingerprint: string, response: array<string, mixed>}> */
    private array $replays = [];

    /** @var array<string, array{verification: array<string, mixed>, code: string, attempts: int}> */
    private array $otps = [];

    /** @var array<int, array{status: int, message: string, errors: array<string, list<string>>, endpoint: string, remaining: int|null}> */
    private array $failures = [];

    /** @var array<string, array<string, mixed>> The account's WhatsApp numbers, by phone */
    private array $whatsappNumbers = [];

    /** @var array<string, array<string, mixed>> The bots, by WhatsApp number */
    private array $bots = [];

    /** @var array<string, array<string, mixed>> The bot's state with each contact, by phone */
    private array $conversations = [];

    private float $balance = 100000.0;

    public function __construct(private ?string $defaultSenderId = null)
    {
        parent::__construct(new Factory, 'https://gesflow-sender.test/api/v1', 'fake');

        $this->addWhatsappNumber(self::WHATSAPP_NUMBER, null, included: true);
    }

    /**
     * The fake keeps one state whatever the API key: requests made with
     * GesflowSender::withApiKey() are recorded with the others.
     */
    public function withApiKey(#[SensitiveParameter] string $apiKey): static
    {
        return $this;
    }

    /**
     * Makes the matching requests fail like the API would.
     *
     * @param  array<string, list<string>>  $errors
     */
    public function failWith(int $status, string $message, array $errors, string $endpoint, ?int $times): void
    {
        $this->failures[] = ['status' => $status, 'message' => $message, 'errors' => $errors, 'endpoint' => $endpoint, 'remaining' => $times];
    }

    public function stopFailing(): void
    {
        $this->failures = [];
    }

    public function setBalance(float $balance): void
    {
        $this->balance = $balance;
    }

    /**
     * Adds a connected WhatsApp number to the account.
     *
     * @return array<string, mixed>
     */
    public function addWhatsappNumber(string $phone, ?string $label, bool $included = false): array
    {
        $phone = self::normalizePhone($phone);

        return $this->whatsappNumbers[$phone] = [
            'phone' => $phone,
            'name' => $label ?? $phone,
            'label' => $label,
            'is_default' => $this->whatsappNumbers === [],
            'status' => 'connected',
            'is_included' => $included,
            'is_suspended' => false,
            'paid_until' => $included ? null : CarbonImmutable::now()->addMonth()->toIso8601String(),
            'has_bot' => false,
        ];
    }

    /**
     * Adds a sub-account, paying the account's prices plus its markup.
     *
     * @return array<string, mixed>
     */
    public function addSubAccount(string $name, float $balance, ?float $markupPercent): array
    {
        $price = fn (float $price): string => number_format($price * (1 + ($markupPercent ?? 0) / 100), 4, '.', '');

        return $this->store('sub-accounts', [
            'name' => $name,
            'status' => 'active',
            'credit_balance' => number_format($balance, 4, '.', ''),
            'currency' => 'XAF',
            'prices' => ['sms' => $price(25), 'whatsapp' => $price(10)],
            'markup_percent' => $markupPercent,
            'low_balance_threshold' => null,
            'auto_top_up_amount' => null,
            'created_at' => CarbonImmutable::now()->toIso8601String(),
            'closed_at' => null,
        ]);
    }

    /**
     * Changes the status of a message, as the delivery reports do.
     *
     * @return array<string, mixed>
     */
    public function updateMessageStatus(int $id, string $status, ?string $failureReason): array
    {
        $message = $this->find('messages', $id);

        return $this->records['messages'][$id] = array_merge($message, [
            'status' => $status,
            'failure_reason' => $status === 'failed' ? ($failureReason ?? 'Échec simulé.') : null,
            'sent_at' => $status === 'sent' ? ($message['sent_at'] ?? CarbonImmutable::now()->toJSON()) : $message['sent_at'],
        ]);
    }

    /**
     * Stores a received message, listed by GET /inbound-messages.
     *
     * @return array<string, mixed>
     */
    public function receive(string $phone, string $text, string $channel): array
    {
        return $this->store('inbound-messages', [
            'channel' => $channel,
            'phone' => $phone,
            'to' => $channel === 'whatsapp' ? null : ($this->defaultSenderId ?? self::DEFAULT_SENDER_ID),
            'text' => $text,
            'media_url' => null,
            'media_mimetype' => null,
            'media_name' => null,
            'received_at' => CarbonImmutable::now()->toJSON(),
            'read_at' => null,
        ]);
    }

    /**
     * @return list<RecordedRequest>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    /**
     * Messages créés par POST /messages et POST /messages/bulk, avec le
     * corps de la requête qui les a créés.
     *
     * @return list<array{message: array<string, mixed>, payload: array<string, mixed>}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    protected function send(string $method, string $path, array $options, ?string $idempotencyKey = null): array
    {
        $path = trim($path, '/');
        [$data, $files] = isset($options['multipart'])
            ? $this->multipartData((array) $options['multipart'])
            : [array_merge((array) ($options['query'] ?? []), (array) ($options['json'] ?? [])), []];

        $this->requests[] = new RecordedRequest($method, $path, $data, $idempotencyKey, $files);

        $this->failIfRequested($method, $path);

        if ($idempotencyKey === null) {
            return $this->respond($method, $path, $data, $files);
        }

        $fingerprint = hash('sha256', (string) json_encode([$method, $path, $data, $files]));

        if (isset($this->replays[$idempotencyKey])) {
            if (! hash_equals($this->replays[$idempotencyKey]['fingerprint'], $fingerprint)) {
                throw $this->error(422, 'Cette clé d’idempotence a déjà été utilisée pour une requête différente.');
            }

            return $this->replays[$idempotencyKey]['response'];
        }

        $response = $this->respond($method, $path, $data, $files);
        $this->replays[$idempotencyKey] = ['fingerprint' => $fingerprint, 'response' => $response];

        return $response;
    }

    /**
     * Throws the error configured with failWith() for this request, if any.
     */
    private function failIfRequested(string $method, string $path): void
    {
        foreach ($this->failures as $index => $failure) {
            if (! Str::is($failure['endpoint'], "{$method} {$path}")) {
                continue;
            }

            if ($failure['remaining'] !== null) {
                $remaining = $failure['remaining'] - 1;

                if ($remaining > 0) {
                    $this->failures[$index]['remaining'] = $remaining;
                } else {
                    unset($this->failures[$index]);
                    $this->failures = array_values($this->failures);
                }
            }

            throw $this->error($failure['status'], $failure['message'], $failure['errors']);
        }
    }

    /**
     * The fields and files of a multipart body, as the API reads them.
     *
     * @param  array<int|string, mixed>  $parts
     * @return array{0: array<string, mixed>, 1: array<string, array{filename: string, contents: string}>}
     */
    private function multipartData(array $parts): array
    {
        $data = [];
        $lists = [];
        $files = [];

        foreach ($parts as $part) {
            if (! is_array($part) || ! isset($part['name'])) {
                continue;
            }

            $name = (string) $part['name'];
            $contents = is_scalar($part['contents'] ?? null) ? (string) $part['contents'] : '';

            if (isset($part['filename'])) {
                $files[$name] = ['filename' => (string) $part['filename'], 'contents' => $contents];
            } elseif (str_ends_with($name, '[]')) {
                $lists[substr($name, 0, -2)][] = $contents;
            } else {
                $data[$name] = $contents;
            }
        }

        return [array_merge($data, $lists), $files];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array{filename: string, contents: string}>  $files
     * @return array<string, mixed>
     */
    private function respond(string $method, string $path, array $data, array $files = []): array
    {
        /** @var array<string, Closure(int...): array<string, mixed>> $routes */
        $routes = [
            'POST messages' => fn (): array => ['data' => $this->sendMessage($this->validateSend($data), $data)],
            'POST messages/bulk' => fn (): array => $this->sendBulk($this->validateSend($data), $files['file']['contents'] ?? null),
            'GET messages' => fn (): array => $this->paginate('messages', $data),
            'GET messages/{id}' => fn (int $id): array => ['data' => $this->find('messages', $id)],
            'POST messages/{id}/cancel' => fn (int $id): array => ['data' => $this->cancelMessage($id)],
            'GET campaigns' => fn (): array => $this->paginate('campaigns', $data),
            'GET campaigns/{id}' => fn (int $id): array => ['data' => $this->campaign($id)],
            'POST campaigns/{id}/cancel' => fn (int $id): array => $this->cancelCampaign($id),
            'POST verify/send' => fn (): array => ['data' => $this->sendOtp($this->validateSend($data))],
            'POST verify/check' => fn (): array => ['data' => $this->checkOtp($data)],
            'GET account' => fn (): array => ['data' => $this->account()],
            'GET account/transactions' => fn (): array => $this->paginate('transactions', $data, isset($data['type']) ? fn (array $transaction): bool => $transaction['type'] === $data['type'] : null),
            'GET sender-ids' => fn (): array => ['data' => [$this->senderId()]],
            'GET whatsapp/check-number' => fn (): array => ['data' => ['phone' => (string) ($data['phone'] ?? ''), 'has_whatsapp' => true]],
            'GET whatsapp/numbers' => fn (): array => ['data' => $this->listWhatsappNumbers()],
            'GET whatsapp-bot' => fn (): array => ['data' => $this->bot($data)],
            'PUT whatsapp-bot' => fn (): array => ['data' => $this->saveBot($data)],
            'POST whatsapp-bot/test' => fn (): array => ['data' => $this->testBot($data)],
            'GET whatsapp-bot/conversations' => fn (): array => $this->botConversations($data),
            'POST whatsapp-bot/conversations/pause' => fn (): array => ['data' => $this->changeConversation('pause', $data)],
            'POST whatsapp-bot/conversations/resume' => fn (): array => ['data' => $this->changeConversation('resume', $data)],
            'POST whatsapp-bot/conversations/exclude' => fn (): array => ['data' => $this->changeConversation('exclude', $data)],
            'POST whatsapp-bot/conversations/include' => fn (): array => ['data' => $this->changeConversation('include', $data)],
            'GET sub-accounts' => fn (): array => $this->listSubAccounts($data),
            'GET sub-accounts/{id}' => fn (int $id): array => ['data' => $this->find('sub-accounts', $id)],
            'POST sub-accounts/{id}/transfers' => fn (int $id): array => ['data' => $this->transferCredit($id, $data)],
            'GET contacts' => fn (): array => $this->paginate('contacts', $data, $this->contactFilter($data)),
            'POST contacts' => fn (): array => ['data' => $this->saveContact(null, $data)],
            'GET contacts/{id}' => fn (int $id): array => ['data' => $this->find('contacts', $id)],
            'PUT contacts/{id}' => fn (int $id): array => ['data' => $this->saveContact($id, $data)],
            'DELETE contacts/{id}' => fn (int $id): array => $this->destroy('contacts', $id),
            'GET contact-groups' => fn (): array => $this->paginate('contact-groups', $data),
            'POST contact-groups' => fn (): array => ['data' => $this->saveGroup(null, $data)],
            'PUT contact-groups/{id}' => fn (int $id): array => ['data' => $this->saveGroup($id, $data)],
            'DELETE contact-groups/{id}' => fn (int $id): array => $this->destroy('contact-groups', $id),
            'POST contact-groups/{id}/contacts' => fn (int $id): array => ['data' => $this->syncGroup($id, (array) ($data['contact_ids'] ?? []), attach: true)],
            'DELETE contact-groups/{id}/contacts' => fn (int $id): array => ['data' => $this->syncGroup($id, (array) ($data['contact_ids'] ?? []), attach: false)],
            'GET templates' => fn (): array => $this->paginate('templates', $data, $this->searchFilter($data, 'name')),
            'POST templates' => fn (): array => ['data' => $this->saveTemplate(null, $data)],
            'GET templates/{id}' => fn (int $id): array => ['data' => $this->find('templates', $id)],
            'PUT templates/{id}' => fn (int $id): array => ['data' => $this->saveTemplate($id, $data)],
            'DELETE templates/{id}' => fn (int $id): array => $this->destroy('templates', $id),
            'GET inbound-messages' => fn (): array => $this->paginate('inbound-messages', $data),
            'GET payments/fees-config' => fn (): array => $this->paymentFees(),
            'POST payments/initiate' => fn (): array => ['data' => $this->initiatePayment($data)],
            'GET payments/me' => fn (): array => $this->paginate('payments', $data),
            'GET payments/{id}' => fn (int $id): array => ['data' => $this->find('payments', $id)],
        ];

        foreach ($routes as $route => $handler) {
            [$routeMethod, $routePath] = explode(' ', $route, 2);
            $pattern = '#^'.str_replace('\{id\}', '(\d+)', preg_quote($routePath, '#')).'$#';

            if ($routeMethod === $method && preg_match($pattern, $path, $matches) === 1) {
                return $handler(...array_map('intval', array_slice($matches, 1)));
            }
        }

        throw new LogicException("GesflowSender::fake() ne simule pas {$method} /{$path}.");
    }

    /**
     * @param  array<string, mixed>  $data  Champs du message
     * @param  array<string, mixed>|null  $payload  Requête d'origine, enregistrée pour les assertions (null pour un code OTP)
     * @return array<string, mixed>
     */
    private function sendMessage(array $data, ?array $payload, ?int $campaignId = null): array
    {
        $now = CarbonImmutable::now();
        $phone = (string) $data['phone'];
        $channel = (string) ($data['channel'] ?? 'sms');
        $scheduledAt = isset($data['scheduled_at']) ? CarbonImmutable::parse((string) $data['scheduled_at']) : null;

        $status = match (true) {
            $scheduledAt !== null && $scheduledAt->isFuture() => 'scheduled',
            $phone === self::FAILING_PHONE => 'failed',
            default => 'sent',
        };

        $message = $this->store('messages', [
            'campaign_id' => $campaignId,
            'sandbox' => true,
            'channel' => $channel,
            'phone' => $phone,
            'text' => $data['text'] ?? null,
            'media_url' => $data['media_url'] ?? null,
            'media_type' => $data['media_type'] ?? null,
            'interactive_type' => match (true) {
                isset($data['latitude']) => 'location',
                isset($data['contacts']) => 'contact',
                default => null,
            },
            'interactive_payload' => match (true) {
                isset($data['latitude']) => ['latitude' => $data['latitude'], 'longitude' => $data['longitude'] ?? null, 'title' => $data['title'] ?? null],
                isset($data['contacts']) => ['contacts' => $data['contacts']],
                default => null,
            },
            'from' => $channel === 'whatsapp' ? 'WhatsApp' : (string) ($data['sender_id'] ?? $this->defaultSenderId ?? self::DEFAULT_SENDER_ID),
            'status' => $status,
            'failure_reason' => $status === 'failed' ? 'Échec simulé (numéro de test sandbox).' : null,
            'price' => '0.0000',
            'currency' => 'XAF',
            'scheduled_at' => $scheduledAt?->toJSON(),
            'deferred_until' => null,
            'sent_at' => $status === 'sent' ? $now->toJSON() : null,
            'replayed_at' => null,
            'replayable' => false,
            'created_at' => $now->toJSON(),
        ]);

        if ($payload !== null) {
            $this->sent[] = ['message' => $message, 'payload' => $payload];
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  string|null  $file  Contents of the contact file
     * @return array<string, mixed>
     */
    private function sendBulk(array $data, ?string $file = null): array
    {
        [$phones, $skippedRows, $skippedContacts] = $this->bulkRecipients($data, $file);
        $now = CarbonImmutable::now();

        $campaign = $this->store('campaigns', [
            'name' => (string) ($data['campaign_name'] ?? 'Envoi en masse du '.$now->format('d/m/Y H:i')),
            'channel' => (string) ($data['channel'] ?? 'sms'),
            'text' => $data['text'] ?? null,
            'from' => ($data['channel'] ?? 'sms') === 'whatsapp' ? 'WhatsApp' : (string) ($data['sender_id'] ?? $this->defaultSenderId ?? self::DEFAULT_SENDER_ID),
            'recipients_count' => count($phones),
            'scheduled_at' => isset($data['scheduled_at']) ? CarbonImmutable::parse((string) $data['scheduled_at'])->toJSON() : null,
            'created_at' => $now->toJSON(),
            'stats' => [],
        ]);

        $messages = array_map(
            fn (string $phone): array => $this->sendMessage(['phone' => $phone] + $data, $data, (int) $campaign['id']),
            $phones,
        );

        return [
            'data' => $messages,
            'meta' => ['count' => count($messages), 'skipped_rows' => $skippedRows] + ($skippedContacts > 0 ? ['skipped_contacts' => $skippedContacts] : []) + ['campaign_id' => $campaign['id']],
        ];
    }

    /**
     * Phone numbers of a CSV or TXT contact file, read like the platform
     * does: the first cell of each row holding 8 to 15 digits, a Congolese
     * mobile for SMS. XLSX files are not read by the fake.
     *
     * @return array{0: list<string>, 1: int} The numbers, and the rows skipped
     */
    private function filePhones(?string $file, bool $sms): array
    {
        if ($file === null || str_starts_with($file, "PK\x03\x04")) {
            return [[], 0];
        }

        $phones = [];
        $skipped = 0;

        foreach (preg_split('/\r\n|\r|\n/', $file) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $found = null;

            foreach (preg_split('/[;,\t]/', $line) ?: [] as $cell) {
                $digits = self::normalizePhone($cell);

                if (preg_match('/^[\d\s+().\-]+$/', trim($cell)) === 1 && strlen($digits) >= 8 && strlen($digits) <= 15) {
                    $found = $digits;

                    break;
                }
            }

            if ($found === null || ($sms && ! self::smsAllowed($found))) {
                $skipped++;
            } else {
                $phones[] = $found;
            }
        }

        return [$phones, $skipped];
    }

    /**
     * Les numéros donnés, ceux du fichier, puis ceux des contacts des
     * groupes et des tags demandés, sans doublon. En SMS, les contacts dont
     * le numéro n'est pas un mobile congolais sont ignorés.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: list<string>, 1: int, 2: int} Les numéros, les lignes du fichier et les contacts ignorés
     */
    private function bulkRecipients(array $data, ?string $file = null): array
    {
        $sms = ($data['channel'] ?? 'sms') === 'sms';
        $groupIds = array_map('intval', (array) ($data['group_ids'] ?? []));
        $tags = array_map('strval', (array) ($data['tags'] ?? []));
        [$filePhones, $skippedRows] = $this->filePhones($file, $sms);
        $phones = [...array_map('strval', (array) ($data['phones'] ?? [])), ...$filePhones];
        $skippedContacts = 0;

        foreach ($this->records['contacts'] ?? [] as $contact) {
            if (array_intersect($groupIds, array_column($contact['groups'], 'id')) === [] && array_intersect($tags, $contact['tags']) === []) {
                continue;
            }

            $phone = self::normalizePhone((string) $contact['phone']);

            if ($sms && ! self::smsAllowed($phone)) {
                $skippedContacts++;
            } else {
                $phones[] = $phone;
            }
        }

        return [array_values(array_unique($phones)), $skippedRows, $skippedContacts];
    }

    /**
     * The checks of the platform on the recipients and the sending number:
     * SMS only reach Congolese mobiles, and a chosen WhatsApp number must be
     * one of the account's.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validateSend(array $data): array
    {
        $errors = [];

        if (($data['channel'] ?? 'sms') === 'sms') {
            if (isset($data['phone']) && ! self::smsAllowed(self::normalizePhone((string) $data['phone']))) {
                $errors['phone'] = [self::NOT_CONGOLESE_MESSAGE];
            }

            foreach (array_values((array) ($data['phones'] ?? [])) as $index => $phone) {
                if (! self::smsAllowed(self::normalizePhone((string) $phone))) {
                    $errors["phones.{$index}"] = [self::NOT_CONGOLESE_MESSAGE];
                }
            }
        }

        if (($data['whatsapp_number'] ?? null) !== null && ! isset($this->whatsappNumbers[self::normalizePhone((string) $data['whatsapp_number'])])) {
            $errors['whatsapp_number'] = ["Aucun numéro WhatsApp {$data['whatsapp_number']} n’est connecté à votre compte."];
        }

        if ($errors !== []) {
            throw $this->error(422, (string) reset($errors)[0], $errors);
        }

        return $data;
    }

    /**
     * A Congolese mobile, or the sandbox number that always fails.
     */
    private static function smsAllowed(string $phone): bool
    {
        return $phone === self::FAILING_PHONE || preg_match(self::CONGOLESE_MOBILE, $phone) === 1;
    }

    /**
     * Digits with the country code, as the platform stores them: "00" is
     * dropped and a Congolese number in local format gets 242.
     */
    private static function normalizePhone(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) === 9 && str_starts_with($digits, '0') ? '242'.$digits : $digits;
    }

    /**
     * @return array<string, mixed>
     */
    private function cancelMessage(int $id): array
    {
        $message = $this->find('messages', $id);

        if ($message['status'] !== 'scheduled') {
            throw $this->error(422, "Ce message n'est plus programmé : il ne peut plus être annulé.");
        }

        return $this->records['messages'][$id] = array_merge($message, [
            'status' => 'failed',
            'failure_reason' => "Envoi programmé annulé par l'utilisateur.",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function campaign(int $id): array
    {
        $campaign = $this->find('campaigns', $id);
        $messages = array_filter($this->records['messages'] ?? [], fn (array $message): bool => $message['campaign_id'] === $id);
        $count = fn (string $status): int => count(array_filter($messages, fn (array $message): bool => $message['status'] === $status));
        $total = count($messages);

        $campaign['stats'] = [
            'total' => $total,
            'sent' => $count('sent'),
            'failed' => $count('failed'),
            'pending' => $count('processing'),
            'scheduled' => $count('scheduled'),
            'delivery_rate' => $total > 0 ? round($count('sent') / $total * 100, 1) : 0.0,
            'failure_rate' => $total > 0 ? round($count('failed') / $total * 100, 1) : 0.0,
            'cost' => 0.0,
        ];

        return $campaign;
    }

    /**
     * @return array<string, mixed>
     */
    private function cancelCampaign(int $id): array
    {
        $this->find('campaigns', $id);
        $cancelled = 0;

        foreach ($this->records['messages'] ?? [] as $messageId => $message) {
            if ($message['campaign_id'] === $id && $message['status'] === 'scheduled') {
                $this->cancelMessage($messageId);
                $cancelled++;
            }
        }

        if ($cancelled === 0) {
            throw $this->error(422, "Cette campagne n'a plus de message programmé à annuler.");
        }

        return ['data' => $this->campaign($id), 'meta' => ['cancelled' => $cancelled]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sendOtp(array $data): array
    {
        $phone = (string) $data['phone'];
        $channel = (string) ($data['channel'] ?? 'sms');
        $expiresIn = (int) ($data['expires_in'] ?? 300);
        $code = substr(self::OTP_DIGITS, 0, (int) ($data['code_length'] ?? 6));
        $text = (string) preg_replace(
            ['/\{\{\s*code\s*\}\}/', '/\{\{\s*minutes\s*\}\}/'],
            [$code, (string) max(1, intdiv($expiresIn, 60))],
            (string) ($data['template'] ?? 'Votre code de vérification est {{ code }}. Il expire dans {{ minutes }} minutes.'),
        );

        $message = $this->sendMessage([
            'channel' => $channel,
            'phone' => $phone,
            'text' => $text,
            'sender_id' => $data['sender_id'] ?? null,
        ], null);

        $verification = [
            'id' => (string) Str::ulid(),
            'phone' => $phone,
            'channel' => $channel,
            'status' => 'pending',
            'message_id' => $message['id'],
            'expires_at' => CarbonImmutable::now()->addSeconds($expiresIn)->toJSON(),
            'sandbox' => true,
            'code' => $code,
        ];

        $this->otps[$phone] = ['verification' => $verification, 'code' => $code, 'attempts' => 0];

        return $verification;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function checkOtp(array $data): array
    {
        $phone = (string) $data['phone'];
        $otp = $this->otps[$phone] ?? null;
        $maxAttempts = 5;

        $result = fn (string $status, int $attempts): array => [
            'id' => $otp['verification']['id'] ?? null,
            'phone' => $phone,
            'valid' => $status === 'approved',
            'status' => $status,
            'attempts_remaining' => $otp === null ? 0 : max(0, $maxAttempts - $attempts),
        ];

        if ($otp === null) {
            return $result('not_found', 0);
        }

        if (CarbonImmutable::parse((string) $otp['verification']['expires_at'])->isPast()) {
            return $result('expired', $otp['attempts']);
        }

        if ($otp['attempts'] >= $maxAttempts) {
            return $result('max_attempts_reached', $otp['attempts']);
        }

        $attempts = ++$this->otps[$phone]['attempts'];

        if (! hash_equals($otp['code'], (string) $data['code'])) {
            return $result($attempts >= $maxAttempts ? 'max_attempts_reached' : 'invalid', $attempts);
        }

        unset($this->otps[$phone]);

        return $result('approved', $attempts);
    }

    /**
     * @return array<string, mixed>
     */
    private function account(): array
    {
        return [
            'id' => 1,
            'name' => 'Compte de test',
            'credit_balance' => number_format($this->balance, 4, '.', ''),
            'currency' => 'XAF',
            'prices' => ['sms' => '25.0000', 'whatsapp' => '10.0000'],
            'remaining' => ['sms' => (int) floor($this->balance / 25), 'whatsapp' => (int) floor($this->balance / 10)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function senderId(): array
    {
        return [
            'id' => 1,
            'value' => $this->defaultSenderId ?? self::DEFAULT_SENDER_ID,
            'is_default' => true,
            'created_at' => CarbonImmutable::now()->toJSON(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function saveContact(?int $id, array $data): array
    {
        $current = $id === null ? null : $this->find('contacts', $id);
        $now = CarbonImmutable::now()->toJSON();
        $groupIds = array_map('intval', (array) ($data['group_ids'] ?? array_column($current['groups'] ?? [], 'id')));

        $attributes = [
            'name' => (string) $data['name'],
            'phone' => (string) $data['phone'],
            'tags' => array_values((array) ($data['tags'] ?? $current['tags'] ?? [])),
            'custom_fields' => (array) ($data['custom_fields'] ?? $current['custom_fields'] ?? []),
            'groups' => array_values(array_map(fn (int $groupId): array => $this->find('contact-groups', $groupId), $groupIds)),
            'created_at' => $current['created_at'] ?? $now,
            'updated_at' => $now,
        ];

        $contact = $id === null
            ? $this->store('contacts', $attributes)
            : $this->records['contacts'][$id] = ['id' => $id] + $attributes;

        $this->refreshGroups();

        return $contact;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function saveGroup(?int $id, array $data): array
    {
        $current = $id === null ? null : $this->find('contact-groups', $id);

        $attributes = [
            'name' => (string) $data['name'],
            'description' => $data['description'] ?? null,
            'contacts_count' => $current['contacts_count'] ?? 0,
            'created_at' => $current['created_at'] ?? CarbonImmutable::now()->toJSON(),
        ];

        return $id === null
            ? $this->store('contact-groups', $attributes)
            : $this->records['contact-groups'][$id] = ['id' => $id] + $attributes;
    }

    /**
     * @param  array<int, mixed>  $contactIds
     * @return array<string, mixed>
     */
    private function syncGroup(int $groupId, array $contactIds, bool $attach): array
    {
        $group = $this->find('contact-groups', $groupId);

        foreach (array_map('intval', $contactIds) as $contactId) {
            $contact = $this->find('contacts', $contactId);
            $groups = array_values(array_filter($contact['groups'], fn (array $existing): bool => $existing['id'] !== $groupId));

            if ($attach) {
                $groups[] = $group;
            }

            $this->records['contacts'][$contactId]['groups'] = $groups;
        }

        $this->refreshGroups();

        return $this->records['contact-groups'][$groupId];
    }

    /**
     * Recalcule le nombre de contacts de chaque groupe et retire des
     * contacts les groupes supprimés.
     */
    private function refreshGroups(): void
    {
        $groups = $this->records['contact-groups'] ?? [];

        foreach ($this->records['contacts'] ?? [] as $contactId => $contact) {
            $this->records['contacts'][$contactId]['groups'] = array_values(array_filter(
                $contact['groups'],
                fn (array $group): bool => isset($groups[$group['id']]),
            ));
        }

        foreach ($groups as $groupId => $group) {
            $this->records['contact-groups'][$groupId]['contacts_count'] = count(array_filter(
                $this->records['contacts'] ?? [],
                fn (array $contact): bool => in_array($groupId, array_column($contact['groups'], 'id'), true),
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function saveTemplate(?int $id, array $data): array
    {
        $current = $id === null ? null : $this->find('templates', $id);
        $now = CarbonImmutable::now()->toJSON();

        $attributes = [
            'name' => (string) $data['name'],
            'content' => (string) $data['content'],
            'created_at' => $current['created_at'] ?? $now,
            'updated_at' => $now,
        ];

        return $id === null
            ? $this->store('templates', $attributes)
            : $this->records['templates'][$id] = ['id' => $id] + $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentFees(): array
    {
        return [
            'min_amount' => 500.0,
            'provider_fee_percentage' => 0.035,
            'provider_fee_fixed' => 25.0,
            'tax_vat_percentage' => 0.18,
            'tax_ca_percentage' => 0.05,
            'country' => 'cg',
            'currency' => 'XAF',
            'phone_country_code' => '+242',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function initiatePayment(array $data): array
    {
        $fees = $this->paymentFees();
        $amount = (float) $data['amount'];
        $taxes = round($amount * $fees['tax_vat_percentage'] * (1 + $fees['tax_ca_percentage']), 4);
        $providerFee = round(($amount + $taxes) * $fees['provider_fee_percentage'], 4) + $fees['provider_fee_fixed'];
        $now = CarbonImmutable::now()->toIso8601String();

        return $this->store('payments', [
            'reference' => 'FAKE-'.Str::upper(Str::random(10)),
            'status' => 'pending',
            'status_label' => 'En attente',
            'base_amount' => number_format($amount, 4, '.', ''),
            'service_fee' => number_format($providerFee, 4, '.', ''),
            'transaction_fee' => number_format($taxes, 4, '.', ''),
            'amount' => number_format($amount + $providerFee + $taxes, 4, '.', ''),
            'currency' => 'XAF',
            'phone_number' => (string) $data['phone_number'],
            'operator' => (string) $data['operator'],
            'country' => 'cg',
            'failure_message' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listWhatsappNumbers(): array
    {
        return array_values(array_map(
            fn (array $number): array => array_merge($number, ['has_bot' => isset($this->bots[$number['phone']])]),
            $this->whatsappNumbers,
        ));
    }

    /**
     * The number whose bot is managed: "whatsapp_number", else the default.
     *
     * @param  array<string, mixed>  $data
     */
    private function botNumber(array $data): string
    {
        $phone = $data['whatsapp_number'] ?? null;

        if ($phone === null || $phone === '') {
            return self::WHATSAPP_NUMBER;
        }

        $number = self::normalizePhone((string) $phone);

        return isset($this->whatsappNumbers[$number]) ? $number : throw $this->error(404, "Aucun numéro WhatsApp {$phone} dans votre compte.");
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function bot(array $data): array
    {
        return $this->bots[$this->botNumber($data)]
            ?? throw $this->error(404, 'Le bot WhatsApp n’est pas encore configuré : enregistrez ses réglages (PUT /api/v1/whatsapp-bot).');
    }

    /**
     * Creates the bot of the number ("name" required) or changes the given
     * settings. The fake's bots come with a trial subscription, so they can
     * be switched on.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function saveBot(array $data): array
    {
        $number = $this->botNumber($data);
        $now = CarbonImmutable::now();
        $current = $this->bots[$number] ?? null;
        $settings = array_intersect_key($data, array_flip([
            'name', 'tone', 'instructions', 'knowledge', 'handoff_message', 'alert_channel', 'requests_enabled', 'request_fields',
            'weekly_report', 'schedule_mode', 'business_hours', 'max_replies_per_hour', 'is_enabled',
        ]));
        $errors = [];

        if ($current === null && ! filled($data['name'] ?? null)) {
            $errors['name'] = ['Le champ nom est obligatoire.'];
        }

        foreach (['tone' => ['friendly', 'professional', 'concise'], 'alert_channel' => ['whatsapp', 'sms'], 'schedule_mode' => ['always', 'outside_hours']] as $field => $allowed) {
            if (array_key_exists($field, $settings) && ! in_array($settings[$field], $allowed, true)) {
                $errors[$field] = ["La valeur du champ {$field} est invalide."];
            }
        }

        if ($errors !== []) {
            throw $this->error(422, (string) reset($errors)[0], $errors);
        }

        if (array_key_exists('alert_phones', $data) || array_key_exists('alert_phone', $data)) {
            $phones = array_key_exists('alert_phones', $data) ? (array) $data['alert_phones'] : array_filter([$data['alert_phone']]);
            $settings['alert_phones'] = array_values(array_unique(array_map(fn (mixed $phone): string => self::normalizePhone((string) $phone), $phones)));
        }

        $bot = array_merge($current ?? [
            'is_enabled' => false,
            'is_active' => false,
            'whatsapp_number' => $number,
            'name' => '',
            'tone' => 'friendly',
            'instructions' => null,
            'knowledge' => null,
            'handoff_message' => null,
            'default_handoff_message' => '',
            'alert_phones' => [],
            'alert_phone' => null,
            'alert_channel' => 'whatsapp',
            'requests_enabled' => false,
            'request_fields' => null,
            'weekly_report' => true,
            'schedule_mode' => 'always',
            'business_hours' => null,
            'max_replies_per_hour' => null,
            'subscription' => [
                'is_subscribed' => true,
                'subscribed_until' => $now->addMonth()->toIso8601String(),
                'is_trial' => true,
                'auto_renew' => false,
                'monthly_price' => 3000,
                'price_per_reply' => 2.5,
            ],
            'knowledge_characters' => 0,
            'knowledge_max_characters' => 60000,
            'documents' => [],
            'media' => [],
            'products' => [],
            'actions' => [],
            'mcp_servers' => [],
            'stats' => ['days' => 30, 'conversations' => 0, 'replies' => 0, 'handoffs' => 0, 'spent' => 0],
        ], $settings);

        if (array_key_exists('auto_renew', $data)) {
            $bot['subscription']['auto_renew'] = (bool) $data['auto_renew'];
        }

        $bot['is_enabled'] = (bool) $bot['is_enabled'];
        $bot['is_active'] = $bot['is_enabled'] && $bot['subscription']['is_subscribed'];
        $bot['default_handoff_message'] = filled($bot['handoff_message']) ? (string) $bot['handoff_message'] : 'Je transmets votre demande à un conseiller : il vous répondra dès que possible.';
        $bot['alert_phone'] = $bot['alert_phones'][0] ?? null;
        $bot['knowledge_characters'] = mb_strlen((string) $bot['knowledge']);
        $bot['updated_at'] = $now->toIso8601String();

        return $this->bots[$number] = $bot;
    }

    /**
     * A canned answer of the bot: no AI is called by the fake.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function testBot(array $data): array
    {
        $bot = $this->bots[$this->botNumber($data)] ?? throw $this->error(404, 'Le bot WhatsApp de ce numéro n’est pas encore configuré.');
        $messages = (array) ($data['messages'] ?? []);
        $last = $data['message'] ?? data_get(end($messages) ?: [], 'content');

        if (! is_string($last) || $last === '') {
            throw $this->error(422, 'Indiquez le message du client.', ['message' => ['Indiquez le message du client.']]);
        }

        return [
            'reply' => "Réponse simulée de {$bot['name']} à « {$last} ».",
            'handoff' => false,
            'handoff_reason' => null,
            'actions' => [],
            'file' => null,
            'request' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function botConversations(array $query): array
    {
        $flag = fn (string $key): ?bool => isset($query[$key]) ? filter_var($query[$key], FILTER_VALIDATE_BOOLEAN) : null;
        $paused = $flag('paused');
        $excluded = $flag('excluded');

        $records = array_values(array_filter(
            array_map(fn (array $conversation): array => $this->conversationState($conversation), array_reverse(array_values($this->conversations))),
            fn (array $state): bool => ($paused === null || $state['paused'] === $paused) && ($excluded === null || $state['excluded'] === $excluded),
        ));

        return $this->paginateRecords($records, $query);
    }

    /**
     * Pauses, resumes, excludes or includes a contact.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function changeConversation(string $change, array $data): array
    {
        if ($this->bots === []) {
            throw $this->error(404, 'Le bot WhatsApp n’est pas encore configuré.');
        }

        $phone = (string) ($data['phone'] ?? '');
        $hours = (int) ($data['hours'] ?? 24);

        if (preg_match('/^[0-9]{8,15}$/', $phone) !== 1) {
            throw $this->error(422, 'Le format du numéro est invalide.', ['phone' => ['Le format du numéro est invalide.']]);
        }

        if ($hours < 1 || $hours > 720) {
            throw $this->error(422, 'La durée de la pause doit être comprise entre 1 et 720 heures.', ['hours' => ['La durée de la pause doit être comprise entre 1 et 720 heures.']]);
        }

        $now = CarbonImmutable::now();
        $conversation = $this->conversations[$phone] ?? ['phone' => $phone, 'excluded_at' => null, 'paused_until' => null, 'pause_reason' => null];

        $conversation = match ($change) {
            'pause' => ['paused_until' => $now->addHours($hours)->toIso8601String(), 'pause_reason' => 'manual'] + $conversation,
            'resume' => ['paused_until' => null, 'pause_reason' => null] + $conversation,
            'exclude' => ['excluded_at' => $conversation['excluded_at'] ?? $now->toIso8601String()] + $conversation,
            default => ['excluded_at' => null] + $conversation,
        };

        unset($this->conversations[$phone]);

        return $this->conversationState($this->conversations[$phone] = $conversation);
    }

    /**
     * @param  array<string, mixed>  $conversation
     * @return array<string, mixed>
     */
    private function conversationState(array $conversation): array
    {
        $paused = $conversation['paused_until'] !== null && CarbonImmutable::parse((string) $conversation['paused_until'])->isFuture();
        $contact = array_values(array_filter($this->records['contacts'] ?? [], fn (array $contact): bool => $contact['phone'] === $conversation['phone']))[0] ?? null;

        return [
            'phone' => $conversation['phone'],
            'contact_name' => $contact['name'] ?? null,
            'excluded' => $conversation['excluded_at'] !== null,
            'excluded_at' => $conversation['excluded_at'],
            'paused' => $paused,
            'paused_until' => $paused ? $conversation['paused_until'] : null,
            'pause_reason' => $paused ? $conversation['pause_reason'] : null,
            'pause_reason_label' => $paused && $conversation['pause_reason'] === 'manual' ? 'Vous avez repris la main' : null,
            'handoff_at' => null,
            'handoff_reason' => null,
            'last_reply_at' => null,
        ];
    }

    /**
     * The open sub-accounts, by name.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function listSubAccounts(array $query): array
    {
        $open = array_values(array_filter($this->records['sub-accounts'] ?? [], fn (array $subAccount): bool => $subAccount['status'] !== 'closed'));

        usort($open, fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

        return $this->paginateRecords($open, ['page' => $query['page'] ?? 1, 'per_page' => 25]);
    }

    /**
     * Moves credit between the account and one of its sub-accounts.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function transferCredit(int $id, array $data): array
    {
        $subAccount = $this->find('sub-accounts', $id);
        $direction = $data['direction'] ?? null;
        $giving = $direction === 'to_sub_account';
        $wholeBalance = ! $giving && filter_var($data['whole_balance'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $amount = $data['amount'] ?? null;

        if (! in_array($direction, ['to_sub_account', 'to_main_account'], true)) {
            throw $this->error(422, 'Le sens du transfert est invalide.', ['direction' => ['Le sens du transfert est invalide.']]);
        }

        if (! $wholeBalance && (! is_numeric($amount) || $amount < 1 || $amount > 100000000)) {
            throw $this->error(422, 'Le montant doit être compris entre 1 et 100 000 000.', ['amount' => ['Le montant doit être compris entre 1 et 100 000 000.']]);
        }

        if ($giving && $subAccount['status'] === 'closed') {
            throw $this->error(422, 'Ce sous-compte est fermé : il ne reçoit plus de crédit.', ['amount' => ['Ce sous-compte est fermé : il ne reçoit plus de crédit.']]);
        }

        $subBalance = (float) $subAccount['credit_balance'];
        $available = $giving ? $this->balance : $subBalance;
        $amount = $wholeBalance ? round($available, 4) : round((float) $amount, 2);

        if ($amount <= 0) {
            throw $this->error(422, 'Ce sous-compte n’a pas de crédit à reprendre.');
        }

        if ($amount - $available > 0.00001) {
            $message = sprintf($giving ? 'Votre solde (%s) ne couvre pas ce transfert.' : 'Le solde du sous-compte (%s) ne couvre pas cette reprise.', number_format($available, 2, ',', ' ').' FCFA');

            throw $this->error(422, $message, ['amount' => [$message]]);
        }

        $this->balance += $giving ? -$amount : $amount;
        $subAccount['credit_balance'] = number_format($subBalance + ($giving ? $amount : -$amount), 4, '.', '');
        $this->records['sub-accounts'][$id] = $subAccount;
        $note = filled($data['note'] ?? null) ? ' — '.trim((string) $data['note']) : '';

        $this->store('transactions', [
            'type' => $giving ? 'credit_transfer' : 'credit_transfer_return',
            'label' => $giving ? 'Transfert de crédit' : 'Crédit repris',
            'amount' => number_format($giving ? -$amount : $amount, 4, '.', ''),
            'balance_after' => number_format($this->balance, 4, '.', ''),
            'description' => ($giving ? "Vers le sous-compte « {$subAccount['name']} »" : "Repris à « {$subAccount['name']} »").$note,
            'reference' => ['type' => 'account', 'id' => $id],
            'created_at' => CarbonImmutable::now()->toJSON(),
        ]);

        return [
            'direction' => $direction,
            'amount' => number_format($amount, 4, '.', ''),
            'credit_balance' => number_format($this->balance, 4, '.', ''),
            'sub_account' => $subAccount,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Closure(array<string, mixed>): bool
     */
    private function contactFilter(array $data): Closure
    {
        $search = $this->searchFilter($data, 'name', 'phone');
        $groupId = isset($data['group_id']) ? (int) $data['group_id'] : null;
        $tag = isset($data['tag']) ? (string) $data['tag'] : null;

        return fn (array $contact): bool => ($search === null || $search($contact))
            && ($groupId === null || in_array($groupId, array_column($contact['groups'], 'id'), true))
            && ($tag === null || in_array($tag, $contact['tags'], true));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return (Closure(array<string, mixed>): bool)|null
     */
    private function searchFilter(array $data, string ...$fields): ?Closure
    {
        $search = isset($data['search']) ? Str::lower((string) $data['search']) : null;

        if ($search === null || $search === '') {
            return null;
        }

        return fn (array $record): bool => array_filter(
            $fields,
            fn (string $field): bool => str_contains(Str::lower((string) ($record[$field] ?? '')), $search),
        ) !== [];
    }

    /**
     * Les plus récents d'abord, 25 par page comme l'API.
     *
     * @param  array<string, mixed>  $query
     * @param  (Closure(array<string, mixed>): bool)|null  $filter
     * @return array<string, mixed>
     */
    private function paginate(string $collection, array $query, ?Closure $filter = null): array
    {
        $records = array_reverse(array_values($this->records[$collection] ?? []));

        if ($filter !== null) {
            $records = array_values(array_filter($records, $filter));
        }

        return $this->paginateRecords($records, $query);
    }

    /**
     * Une page de ces enregistrements, déjà triés.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function paginateRecords(array $records, array $query): array
    {
        $perPage = max(1, (int) ($query['per_page'] ?? 25));
        $page = max(1, (int) ($query['page'] ?? 1));
        $total = count($records);

        return [
            'data' => array_slice($records, ($page - 1) * $perPage, $perPage),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function store(string $collection, array $attributes): array
    {
        $id = $this->lastIds[$collection] = ($this->lastIds[$collection] ?? 0) + 1;

        return $this->records[$collection][$id] = ['id' => $id] + $attributes;
    }

    /**
     * @return array<string, mixed>
     */
    private function find(string $collection, int $id): array
    {
        return $this->records[$collection][$id] ?? throw $this->error(404, 'Ressource introuvable.');
    }

    /**
     * @return array<string, mixed>
     */
    private function destroy(string $collection, int $id): array
    {
        $this->find($collection, $id);
        unset($this->records[$collection][$id]);
        $this->refreshGroups();

        return [];
    }

    /**
     * L'exception que lèverait le client pour cette réponse de l'API.
     */
    /**
     * @param  array<string, list<string>>  $errors
     */
    private function error(int $status, string $message, array $errors = []): ApiException
    {
        $body = $errors === [] ? ['message' => $message] : ['message' => $message, 'errors' => $errors];

        return ApiException::fromResponse(new Response(new Psr7Response(
            $status,
            ['Content-Type' => 'application/json'] + ($status === 429 || $status === 409 ? ['Retry-After' => '1'] : []),
            (string) json_encode($body),
        )));
    }
}
