<?php

namespace Gesflow\Sender\Data;

use Gesflow\Sender\Enums\TransferDirection;
use Gesflow\Sender\Support\Cast;
use Illuminate\Contracts\Support\Arrayable;
use JsonSerializable;

/**
 * Un transfert de crédit entre le compte principal et un sous-compte.
 *
 * @implements Arrayable<string, mixed>
 */
final class SubAccountTransfer implements Arrayable, JsonSerializable
{
    use InteractsWithAttributes;

    /**
     * @param  float  $amount  Montant transféré, en FCFA
     * @param  float  $balance  Solde du compte principal après le transfert
     * @param  SubAccount  $subAccount  Le sous-compte après le transfert
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public readonly TransferDirection $direction,
        public readonly float $amount,
        public readonly float $balance,
        public readonly SubAccount $subAccount,
        public readonly array $attributes,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            direction: TransferDirection::from((string) $data['direction']),
            amount: Cast::float($data['amount'] ?? 0),
            balance: Cast::float($data['credit_balance'] ?? 0),
            subAccount: SubAccount::fromArray((array) $data['sub_account']),
            attributes: $data,
        );
    }
}
