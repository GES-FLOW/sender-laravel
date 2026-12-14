<?php

namespace Gesflow\Sender\Resources;

use Gesflow\Sender\Data\Page;
use Gesflow\Sender\Data\SubAccount;
use Gesflow\Sender\Data\SubAccountTransfer;
use Gesflow\Sender\Enums\TransferDirection;
use Illuminate\Support\LazyCollection;

/**
 * Les sous-comptes du compte (revendeurs, agences, boutiques) et leur
 * crédit. Réservé aux clés du compte principal.
 */
class SubAccounts extends Resource
{
    /**
     * Les sous-comptes ouverts, par nom (25 par page).
     *
     * @return Page<SubAccount>
     */
    public function list(int $page = 1): Page
    {
        return Page::fromResponse($this->connector->get('sub-accounts', ['page' => $page]), SubAccount::fromArray(...));
    }

    /**
     * Tous les sous-comptes ouverts, les pages étant chargées au fil de
     * l'itération.
     *
     * @return LazyCollection<int, SubAccount>
     */
    public function cursor(): LazyCollection
    {
        return $this->cursorOf(fn (int $page): Page => $this->list($page));
    }

    /**
     * Un sous-compte, fermé ou non.
     */
    public function find(int $id): SubAccount
    {
        return SubAccount::fromArray((array) $this->connector->get("sub-accounts/{$id}")['data']);
    }

    /**
     * Donne du crédit au sous-compte, pris sur le solde du compte principal.
     * Rien n'est payé ni facturé ; le mouvement figure dans l'historique des
     * deux comptes.
     *
     * @param  float  $amount  Montant en FCFA
     * @param  string|null  $note  Visible dans l'historique des deux comptes (150 caractères au plus)
     */
    public function transfer(int $id, float $amount, ?string $note = null, ?string $idempotencyKey = null): SubAccountTransfer
    {
        return $this->move($id, ['direction' => TransferDirection::ToSubAccount->value, 'amount' => $amount, 'note' => $note], $idempotencyKey);
    }

    /**
     * Reprend du crédit que le sous-compte n'a pas utilisé.
     *
     * @param  float|null  $amount  Montant en FCFA ; null reprend tout son solde
     */
    public function takeBack(int $id, ?float $amount = null, ?string $note = null, ?string $idempotencyKey = null): SubAccountTransfer
    {
        return $this->move($id, [
            'direction' => TransferDirection::ToMainAccount->value,
            ...($amount === null ? ['whole_balance' => true] : ['amount' => $amount]),
            'note' => $note,
        ], $idempotencyKey);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function move(int $id, array $data, ?string $idempotencyKey): SubAccountTransfer
    {
        $data = array_filter($data, fn (mixed $value): bool => $value !== null);

        return SubAccountTransfer::fromArray((array) $this->connector->post("sub-accounts/{$id}/transfers", $data, $idempotencyKey)['data']);
    }
}
