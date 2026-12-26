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
            'message' => 'required_if:geste,refuser,suspendre|nullable|string|min:3|max:300'];
    }

    /** Le nom du champ, tel qu'il se lit à l'écran.
     * @return array<string,string>
     */
    public function attributes(): array
    {
        return ['message' => $this->input('geste') === 'suspendre' ? '« Motif de la suspension »' : '« Motif du refus »'];
    }
}
