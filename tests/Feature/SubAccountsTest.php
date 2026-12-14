<?php

use Gesflow\Sender\Enums\SubAccountStatus;
use Gesflow\Sender\Enums\TransferDirection;
use Gesflow\Sender\Facades\GesflowSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A sub-account as the API returns it.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function subAccountData(array $overrides = []): array
{
    return array_merge([
        'id' => 58,
        'name' => 'Boutique Mbemba',
        'status' => 'active',
        'credit_balance' => '14250.0000',
        'currency' => 'XAF',
        'prices' => ['sms' => '24.0000', 'whatsapp' => '3.0000'],
        'markup_percent' => 20,
        'low_balance_threshold' => '2000.0000',
        'auto_top_up_amount' => null,
        'created_at' => '2026-12-01T08:00:00+01:00',
        'closed_at' => null,
    ], $overrides);
}

it('lists and reads the sub-accounts', function () {
    Http::fake([
        apiUrl('sub-accounts?page=1') => Http::response(pageOf([subAccountData()])),
        apiUrl('sub-accounts/58') => Http::response(['data' => subAccountData(['status' => 'closed', 'closed_at' => '2026-12-10T08:00:00+01:00'])]),
    ]);

    $subAccount = GesflowSender::subAccounts()->list()->items[0];
    $closed = GesflowSender::subAccounts()->find(58);

    expect($subAccount)
        ->id->toBe(58)
        ->name->toBe('Boutique Mbemba')
        ->balance->toBe(14250.0)
        ->smsPrice->toBe(24.0)
        ->whatsappPrice->toBe(3.0)
        ->markupPercent->toBe(20.0)
        ->lowBalanceThreshold->toBe(2000.0)
        ->autoTopUpAmount->toBeNull()
        ->and($subAccount->isActive())->toBeTrue()
        ->and($closed->subAccountStatus())->toBe(SubAccountStatus::Closed)
        ->and($closed->isClosed())->toBeTrue()
        ->and($closed->closedAt?->toDateString())->toBe('2026-12-10');
});

it('goes through every sub-account', function () {
    Http::fake([
        apiUrl('sub-accounts?page=1') => Http::response(pageOf([subAccountData()], currentPage: 1, lastPage: 2, total: 2)),
        apiUrl('sub-accounts?page=2') => Http::response(pageOf([subAccountData(['id' => 59, 'name' => 'Pressing du Centre'])], currentPage: 2, lastPage: 2, total: 2)),
    ]);

    expect(GesflowSender::subAccounts()->cursor()->map->name->all())->toBe(['Boutique Mbemba', 'Pressing du Centre']);
});

it('gives credit to a sub-account and takes it back', function () {
    Http::fake([apiUrl('sub-accounts/58/transfers') => Http::sequence()
        ->push(['data' => ['direction' => 'to_sub_account', 'amount' => '5000.0000', 'credit_balance' => '45000.0000', 'sub_account' => subAccountData(['credit_balance' => '19250.0000'])]], 201)
        ->push(['data' => ['direction' => 'to_main_account', 'amount' => '19250.0000', 'credit_balance' => '64250.0000', 'sub_account' => subAccountData(['credit_balance' => '0.0000'])]], 201)
        ->push(['data' => ['direction' => 'to_main_account', 'amount' => '1000.0000', 'credit_balance' => '65250.0000', 'sub_account' => subAccountData()]], 201),
    ]);

    $given = GesflowSender::subAccounts()->transfer(58, 5000, 'Facture 2026-014', idempotencyKey: 'facture-2026-014');
    $takenBack = GesflowSender::subAccounts()->takeBack(58);
    GesflowSender::subAccounts()->takeBack(58, 1000);

    expect($given)
        ->direction->toBe(TransferDirection::ToSubAccount)
        ->amount->toBe(5000.0)
        ->balance->toBe(45000.0)
        ->and($given->subAccount->balance)->toBe(19250.0)
        ->and($takenBack->direction)->toBe(TransferDirection::ToMainAccount)
        ->and($takenBack->subAccount->balance)->toBe(0.0);

    Http::assertSent(fn (Request $request): bool => $request->header('Idempotency-Key') === ['facture-2026-014']
        && $request->data() === ['direction' => 'to_sub_account', 'amount' => 5000.0, 'note' => 'Facture 2026-014']);
    Http::assertSent(fn (Request $request): bool => Str::isUuid($request->header('Idempotency-Key')[0])
        && $request->data() === ['direction' => 'to_main_account', 'whole_balance' => true]);
    Http::assertSent(fn (Request $request): bool => $request->data() === ['direction' => 'to_main_account', 'amount' => 1000.0]);
});
