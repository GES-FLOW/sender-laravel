<?php

namespace Gesflow\Sender\Enums;

/**
 * État de la connexion d'un numéro WhatsApp du compte.
 */
enum WhatsappNumberStatus: string
{
    /** Envoie et reçoit des messages. */
    case Connected = 'connected';

    /** En cours de démarrage. */
    case Connecting = 'connecting';

    /** QR code à scanner depuis le tableau de bord. */
    case AwaitingScan = 'awaiting_scan';

    case Disconnected = 'disconnected';
}
