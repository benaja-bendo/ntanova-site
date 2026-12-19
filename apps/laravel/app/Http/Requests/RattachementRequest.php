<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RattachementRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return ['site' => 'required|uuid', 'reference' => 'required|string|max:40|regex:/^[A-Za-z0-9-]+$/D',
            'annee' => 'required|string|regex:/^[0-9]{4}-[0-9]{4}$/D', 'fictif' => 'accepted'];
    }
}
