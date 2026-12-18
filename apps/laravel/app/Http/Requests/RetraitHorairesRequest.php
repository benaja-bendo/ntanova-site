<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Un retrait confirmé : seulement le jeton de la page de confirmation. La proposition vient de l'adresse, le compte de la session. */
final class RetraitHorairesRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['retrait' => ['required', 'string', 'max:4000']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'retrait.required' => 'Ce formulaire n’est plus valable : relisez la page avant de retirer.',
            'retrait.string' => 'Ce formulaire n’est plus valable : relisez la page avant de retirer.',
            'retrait.max' => 'Ce formulaire n’est plus valable : relisez la page avant de retirer.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        $site = $this->route('site');

        return route('horaires.site', ['site' => is_string($site) ? $site : '']);
    }
}
