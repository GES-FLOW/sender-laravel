<?php

namespace Gesflow\Sender\Enums;

/**
 * Sens d'un transfert de crédit entre le compte principal et un sous-compte.
 */
enum TransferDirection: string
{
    /** Le compte principal donne du crédit au sous-compte. */
    case ToSubAccount = 'to_sub_account';

    /** Le compte principal reprend du crédit inutilisé du sous-compte. */
    case ToMainAccount = 'to_main_account';
}
