<?php

namespace App\Http\Requests\Invitations;

use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Support\DatesScolaires;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class InviterParAdministrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->peutEnInterne('acces') === true;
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
                    ->where('institution_id', $this->input('institution_id'))
                    // Le retrait d'une fiche ferme la gestion de sa page, pas la nomination de sa direction.
                    ->when($this->input('role') === RoleEcole::GestionnaireDePage->value, fn ($rule) => $rule->whereNot('publication', 'retiree')),
            ],
            'verification_channel' => ['required', Rule::enum(CanalVerification::class)
                ->when($this->input('role') === RoleEcole::GestionnaireDePage->value, fn ($rule) => $rule->only([CanalVerification::Appel, CanalVerification::SurPlace]))],
            'verified_on' => ['required', 'date', 'before_or_equal:'.DatesScolaires::aujourdhui(), 'required_with:verification_channel'],
            'verification_note' => ['required', 'string', 'max:300'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['verified_on.before_or_equal' => DatesScolaires::FUTUR];
    }

    /** Le nom des champs, tel qu'il se lit à l'écran.
     * @return array<string,string>
     */
    public function attributes(): array
    {
        return ['email' => '« Adresse e-mail de la personne »', 'role' => '« Rôle »', 'institution_id' => '« Établissement »', 'campus_id' => '« Site »',
            'verification_channel' => '« Comment as-tu vérifié la désignation ? »', 'verified_on' => '« Date de la vérification »', 'verification_note' => '« Note »'];
    }
}
