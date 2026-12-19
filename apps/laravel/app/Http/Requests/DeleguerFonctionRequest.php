<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleguerFonctionRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return [
            'email' => 'required|email|max:254', 'site' => 'required|uuid', 'fonction' => 'required|uuid', 'version' => 'required|integer|min:1',
            'debut' => 'nullable|date_format:Y-m-d\TH:i', 'fin' => 'nullable|date_format:Y-m-d\TH:i',
        ];
    }
}
