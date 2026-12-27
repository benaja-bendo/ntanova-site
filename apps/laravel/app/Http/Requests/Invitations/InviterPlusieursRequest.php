<?php

namespace App\Http\Requests\Invitations;

use App\Enums\RoleEcole;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Support\AdressesEcole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class InviterPlusieursRequest extends FormRequest
{
    /** Comme pour une invitation seule : un lieu inconnu et un lieu d'une autre école reçoivent la même réponse. */
    public function authorize(): bool
    {
        $lieu = $this->input('campus_id');
        if (! is_string($lieu) || ! Str::isUuid($lieu)) {
            return true;
        }

        return $this->user()?->can('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, Campus::query()->find($lieu), $this->attributes->get('mandat')]) === true;
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['liste' => ['required', 'string', 'max:10000'], 'campus_id' => ['required', 'uuid']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['liste.required' => 'Collez au moins une adresse e-mail.', 'liste.max' => 'Cette liste est trop longue. Collez seulement les adresses.', 'campus_id.*' => 'Choisissez un lieu.'];
    }

    /** Un refus revient au formulaire de la liste, même après une page de vérification rechargée. */
    protected function getRedirectUrl(): string
    {
        return AdressesEcole::invitationsPlusieurs($this->attributes->get('mandat'));
    }
}
