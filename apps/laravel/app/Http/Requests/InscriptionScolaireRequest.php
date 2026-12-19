<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InscriptionScolaireRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return [
            'reference' => 'required|string|max:40|regex:/^[A-Za-z0-9-]+$/D', 'alias' => 'required|string|max:80',
            'annee' => 'required|string|regex:/^[0-9]{4}-[0-9]{4}$/D',
            'formation' => 'required|string|max:100', 'groupe' => 'required|string|max:60',
            'debut' => 'required|date_format:Y-m-d', 'fin' => 'required|date_format:Y-m-d|after:debut',
            'fictif' => 'accepted', 'reinscription' => 'sometimes|accepted',
        ];
    }
}
