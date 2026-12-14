<?php

namespace Gesflow\Sender\Enums;

/**
 * Nature d'un mouvement du solde.
 */
enum TransactionType: string
{
    case OpeningBalance = 'opening_balance';
    case Recharge = 'recharge';
    case Payment = 'payment';
    case MessageCharge = 'message_charge';
    case CampaignCharge = 'campaign_charge';
    case MessageAdjustment = 'message_adjustment';
    case MessageRefund = 'message_refund';
    case CancellationRefund = 'cancellation_refund';
    case Adjustment = 'adjustment';

    /** Abonnement mensuel au bot WhatsApp. */
    case BotSubscription = 'bot_subscription';

    /** Abonnement mensuel d'un numéro WhatsApp supplémentaire. */
    case WhatsappNumber = 'whatsapp_number';

    /** Crédit transféré du compte principal à un sous-compte (ou reçu par le sous-compte). */
    case CreditTransfer = 'credit_transfer';

    /** Crédit repris à un sous-compte par son compte principal. */
    case CreditTransferReturn = 'credit_transfer_return';

    /** Marge gagnée sur un envoi d'un sous-compte revendu avec une marge. */
    case ResaleMargin = 'resale_margin';

    /** Marge rendue : l'envoi du sous-compte a été remboursé. */
    case ResaleMarginReversal = 'resale_margin_reversal';
}
