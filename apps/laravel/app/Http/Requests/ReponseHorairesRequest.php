<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Une réponse à la question de NTanova : le texte (3 à 1 000 caractères, espaces des bords retirés) et le jeton du
 * formulaire affiché. La proposition vient de l'adresse, le compte de la session ; la base recontrôle le texte.
 */
final class ReponseHorairesRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'echange' => ['required', 'string', 'max:4000'],
            'reponse' => ['required', 'string', 'min:3', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $saisie = 'Écrivez votre réponse : de 3 à 1 000 caractères.';
        $formulaire = 'Ce formulaire n’est plus valable : relisez la page avant de répondre.';

        return [
            'echange.required' => $formulaire,
            'echange.string' => $formulaire,
            'echange.max' => $formulaire,
            'reponse.required' => $saisie,
            'reponse.string' => $saisie,
            'reponse.min' => $saisie,
            'reponse.max' => 'Votre réponse dépasse 1 000 caractères.',
        ];
    }

    public function texte(): string
    {
        return $this->string('reponse')->value();
    }

    protected function getRedirectUrl(): string
    {
        $site = $this->route('site');

        return route('horaires.site', ['site' => is_string($site) ? $site : '']);
    }
}
