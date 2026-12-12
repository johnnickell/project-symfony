<?php

declare(strict_types=1);

namespace App\Adapter\Http\Input\Account;

/**
 * Enum AccountAuthOperation
 *
 * Enumerates the local cookie-authentication entrypoints
 */
enum AccountAuthOperation: string
{
    case LOGIN = 'login';
    case REFRESH = 'refresh';
    case LOGOUT = 'logout';
    case ACTIVATE = 'activation';
    case RESET_REQUEST = 'reset-request';
    case RESET_COMPLETE = 'reset-complete';
    case CHANGE_PASSWORD = 'password-change';
}
