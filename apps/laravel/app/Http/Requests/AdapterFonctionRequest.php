<?php

namespace App\Http\Requests;

use App\Models\SchoolFunction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AdapterFonctionRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'fonction' => 'nullable|uuid', 'site' => 'nullable|uuid', 'modele' => ['required', Rule::in(array_keys(SchoolFunction::MODELES))],
            'nom' => 'required|string|max:80', 'droits' => 'sometimes|array|list', 'droits.*' => ['required', 'distinct:strict', Rule::in(array_keys(SchoolFunction::disponibles()))],
            'revision' => 'required|integer|min:0', 'geste' => 'required|in:apercu,confirmer', 'preuve' => 'required_if:geste,confirmer|string|size:64',
        ];
    }
}
