<?php

namespace App\Http\Requests;

use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

class DefiDeuxAppareils extends TwoFactorLoginRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'appareil' => 'sometimes|in:principal,secours'];
    }

    public function hasValidCode(): bool
    {
        if ($this->input('appareil') !== 'secours') {
            return parent::hasValidCode();
        }

        $secret = $this->challengedUser()->backup_two_factor_secret;
        if (! $secret || ! $this->filled('code') ||
            ! app(TwoFactorAuthenticationProvider::class)->verify(decrypt($secret), $this->input('code'))) {
            return false;
        }
        $this->session()->forget('login.id');
        $this->session()->put('defi_secours', true);

        return true;
    }
}
