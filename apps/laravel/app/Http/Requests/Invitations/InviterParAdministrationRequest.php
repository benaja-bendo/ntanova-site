<?php

namespace App\Http\Requests\Invitations;

use App\Enums\CanalVerification;
use App\Enums\Role;
use App\Enums\RoleEcole;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InviterParAdministrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(Role::Administrateur) === true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /**
     * Un directeur ne s'invite qu'avec sa vérification auprès de l'école ; un gestionnaire de page est rattaché à un site.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $directeur = $this->input('role') === RoleEcole::Directeur->value;

        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'role' => ['required', Rule::enum(RoleEcole::class)->only([RoleEcole::Directeur, RoleEcole::GestionnaireDePage])],
            'institution_id' => ['required', 'uuid', Rule::exists('institutions', 'id')->whereNull('deleted_at')],
            'campus_id' => [
                Rule::requiredIf($this->input('role') === RoleEcole::GestionnaireDePage->value),
                'nullable',
                'uuid',
                Rule::exists('campuses', 'id')
                    ->whereNull('deleted_at')
                    ->where('private_status', 'ouvert')
                    ->whereNot('publication', 'retiree')
                    ->where('institution_id', $this->input('institution_id')),
            ],
            'verification_channel' => [Rule::requiredIf($directeur), 'nullable', Rule::enum(CanalVerification::class)],
            'verified_on' => [Rule::requiredIf($directeur), 'nullable', 'date', 'before_or_equal:today', 'required_with:verification_channel'],
            'verification_note' => [Rule::requiredIf($directeur), 'nullable', 'string', 'max:300'],
        ];
    }
}
