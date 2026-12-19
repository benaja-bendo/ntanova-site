<?php

namespace App\Http\Requests;

use App\Models\AccessCase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DemanderAssistanceRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        return ['motif' => ['required', Rule::in(array_keys(AccessCase::MOTIFS))],
            'numero' => 'nullable|integer|between:100000,999999', 'mandat' => 'nullable|uuid|prohibits:invitation',
            'invitation' => 'nullable|uuid', 'accord' => 'accepted'];
    }
}
