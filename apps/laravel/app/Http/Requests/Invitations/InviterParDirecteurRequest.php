<?php

namespace App\Http\Requests\Invitations;

use App\Actions\Mandats\InviterSelonModele;
use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class InviterParDirecteurRequest extends FormRequest
{
    /**
     * Un directeur n'invite que sur un site de son périmètre. Un site inconnu et un site
     * d'une autre école reçoivent la même réponse.
     */
    public function authorize(): bool
    {
        $identifiant = $this->input('campus_id');

        if (! is_string($identifiant) || ! Str::isUuid($identifiant)) {
            return true;
        }

        return $this->user()?->can('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, Campus::query()->find($identifiant), $this->attributes->get('mandat')]) === true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'campus_id' => ['required', 'uuid'],
            // Un modèle tout prêt, ou un accès composé par l'école avec la version que la direction vient de lire.
            'modele' => ['required', 'string', 'regex:/^('.implode('|', array_keys(InviterSelonModele::MODELES)).'|[0-9a-f-]{36}\.[1-9][0-9]{0,5})$/'],
            'debut' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'fin' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'modele.*' => 'Choisissez ce que vous confiez à cette personne.',
            'campus_id.*' => 'Choisissez un lieu.',
            'email.*' => 'Écrivez son adresse e-mail complète, par exemple prenom@exemple.com.',
        ];
    }
}
