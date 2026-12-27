<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResultatRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return [
            'geste' => 'required|in:saisir,effacer,publier,corriger,retirer,accepter,refuser',
            'revision' => 'required|integer|min:0',
            'note' => 'required_if:geste,saisir,corriger|nullable|integer|min:0|max:20',
            'motif' => 'required_if:geste,corriger,retirer|nullable|string|max:300',
            'correction' => 'required_if:geste,accepter,refuser|nullable|uuid',
            'confirmation' => 'accepted_if:geste,effacer,publier,accepter',
        ];
    }

    /** Un refus revient à l'élève concerné, comme un enregistrement. */
    protected function getRedirectUrl(): string
    {
        return parent::getRedirectUrl().'#eleve-'.$this->route('inscription');
    }
}
