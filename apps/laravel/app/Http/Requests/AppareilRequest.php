<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AppareilRequest extends FormRequest
{
    protected $redirectRoute = 'appareils';

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return match (true) {
            $this->routeIs('appareils.destroy') => ['ancien' => ['required', 'uuid']],
            $this->routeIs('appareils.store') => ['code' => ['required', 'string', 'regex:/^[0-9]{6}$/D']],
            default => ['ancien' => ['nullable', 'uuid'], 'nom' => ['required', 'string', 'max:50']],
        };
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['nom.required' => 'Donnez un nom à cet appareil.', 'nom.max' => 'Limitez le nom à 50 caractères.', 'code.regex' => 'Saisissez les six chiffres.', 'code.required' => 'Saisissez le code du nouvel appareil.', 'ancien.uuid' => 'Sélectionnez un appareil de la liste.'];
    }
}
