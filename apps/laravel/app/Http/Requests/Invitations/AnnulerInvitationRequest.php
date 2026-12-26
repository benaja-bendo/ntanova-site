<?php

namespace App\Http\Requests\Invitations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class AnnulerInvitationRequest extends FormRequest
{
    /**
     * Le droit d'annuler se vérifie sur l'invitation : Policy pour un directeur, middleware pour l'administration.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'motif' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return ['motif' => '« Motif de l’annulation »'];
    }
}
