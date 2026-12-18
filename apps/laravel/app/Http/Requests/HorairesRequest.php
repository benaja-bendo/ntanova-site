<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Metier\Acces\Horaire;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Un envoi d'horaires : les moments cochés et le jeton du formulaire. Le compte, le rôle et le mandat n'en viennent jamais. */
final class HorairesRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'horaires' => ['required', 'array', 'min:1', 'max:4'],
            'horaires.*' => ['required', 'string', 'distinct', Rule::enum(Horaire::class)],
            'envoi' => ['required', 'string', 'max:4000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'horaires.required' => 'Choisissez au moins un horaire.',
            'horaires.min' => 'Choisissez au moins un horaire.',
            'horaires.array' => 'Choisissez au moins un horaire.',
            'horaires.max' => 'Un horaire proposé n’est pas connu.',
            'envoi.required' => 'Ce formulaire n’est plus valable : relisez la page avant d’envoyer.',
            'envoi.max' => 'Ce formulaire n’est plus valable : relisez la page avant d’envoyer.',
            // En dernier : le motif couvrirait aussi « horaires.array » et « horaires.max ».
            'horaires.*' => 'Un horaire proposé n’est pas connu.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        $site = $this->route('site');

        return route('horaires.site', ['site' => is_string($site) ? $site : '']);
    }

    /** @return list<Horaire> */
    public function horaires(): array
    {
        $choix = $this->input('horaires');

        return Horaire::dansLOrdre(is_array($choix) ? $choix : []);
    }
}
