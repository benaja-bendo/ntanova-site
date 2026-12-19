<?php

namespace App\Http\Requests\Invitations;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class RenvoyerInvitationRequest extends FormRequest
{
    /**
     * Le droit de renvoyer se vérifie sur l'invitation : Policy pour un directeur, middleware pour l'administration.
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
            'prolonger' => ['sometimes', 'boolean'],
        ];
    }
}
