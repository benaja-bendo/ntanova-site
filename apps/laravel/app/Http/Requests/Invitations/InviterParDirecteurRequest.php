<?php

namespace App\Http\Requests\Invitations;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class InviterParDirecteurRequest extends FormRequest
{
    /**
     * Un directeur n'invite qu'un gestionnaire de page, sur un site de son périmètre. Un site inconnu et un site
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
        ];
    }
}
