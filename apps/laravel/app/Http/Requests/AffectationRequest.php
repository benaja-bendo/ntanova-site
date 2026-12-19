<?php

namespace App\Http\Requests;

use App\Models\TeachingAssignment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AffectationRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'groupe' => 'required|uuid',
            'email' => 'required|email|max:254',
            'matiere' => 'required|string|max:80',
            'debut' => 'required|date_format:Y-m-d',
            'fin' => 'required|date_format:Y-m-d|after:debut',
            'repondre_avant' => 'required|date_format:Y-m-d',
            'droits' => 'required|array|list|min:1|max:5',
            'droits.*' => ['required', 'string', 'distinct:strict', Rule::in(array_keys(TeachingAssignment::DROITS))],
            'confirmation' => 'accepted',
        ];
    }
}
