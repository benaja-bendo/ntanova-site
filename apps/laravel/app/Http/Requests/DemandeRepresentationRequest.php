<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DemandeRepresentationRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return [
            'numero' => 'required_without:signalement|prohibits:signalement|nullable|digits:6',
            'signalement' => 'required_without:numero|nullable|uuid',
            'role' => 'required|in:gestionnaire_de_page,directeur',
            'message' => 'required|string|min:8|max:500',
        ];
    }
}
