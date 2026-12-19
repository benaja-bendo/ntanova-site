<?php

namespace App\Http\Requests;

use App\Models\SchoolReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class NouveauSignalementRequest extends FormRequest
{
    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'envoi' => 'required|uuid',
            'nom' => 'required|string|max:200',
            'ville' => 'required|string|max:120',
            'quartier' => 'nullable|string|max:120',
            'type' => ['required', Rule::in(array_keys(SchoolReport::TYPES))],
            'precision' => 'nullable|string|max:500',
            'source' => $this->routeIs('admin.*') ? 'prohibited' : 'required|in:particulier,direction',
        ];
    }
}
