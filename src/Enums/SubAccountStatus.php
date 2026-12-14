<?php

namespace Gesflow\Sender\Enums;

/**
 * Statut d'un sous-compte.
 */
enum SubAccountStatus: string
{
    case Active = 'active';

    /** Ses envois sont refusés. */
    case Suspended = 'suspended';

    /** Fermé définitivement par le compte principal. */
    case Closed = 'closed';
}
