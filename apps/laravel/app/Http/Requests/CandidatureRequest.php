<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CandidatureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->peutEnInterne('acces') === true;
    }

    /** @return array<string,string> */
    public function rules(): array
    {
        return ['revision' => 'required|integer|min:1', 'geste' => 'required|in:accepter,refuser,suspendre,retablir',
            'message' => 'required_if:geste,refuser,suspendre|nullable|string|max:300'];
    }
}
