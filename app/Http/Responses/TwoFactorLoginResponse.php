<?php

namespace App\Http\Responses;

use App\Support\MfaSession;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;

class TwoFactorLoginResponse implements TwoFactorLoginResponseContract
{
    public function toResponse($request)
    {
        MfaSession::markVerified();

        $user = $request->user();
        $home = $user?->role === 'ethics_officer' ? '/backoffice/ethique' : '/backoffice/sav';

        return $request->wantsJson()
            ? new JsonResponse('', 204)
            : redirect()->intended($home);
    }
}
