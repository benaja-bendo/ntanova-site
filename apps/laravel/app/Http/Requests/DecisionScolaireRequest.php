<?php

namespace App\Http\Requests;

use App\Models\FamilyAuthorization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecisionScolaireRequest extends FormRequest
{
    public function role(): string
    {
        return $this->routeIs('famille.*') ? 'famille' : 'etudiant';
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $invitation = $this->routeIs('*.inviter');
        $famille = $this->role() === 'famille';
        $verifier = $invitation || $this->input('geste') === 'accepter';
        $gestes = ['accepter', 'refuser', 'preciser', 'retirer'];
        if ($famille) {
            $gestes[] = 'suspendre';
        }
        $regles = $invitation ? ['email' => 'required|email|max:254', 'repondre_avant' => 'required|date_format:Y-m-d'] : [
            'geste' => ['required', Rule::in($gestes)],
            'inscription' => 'required_if:geste,accepter|nullable|uuid', 'revision' => 'required|integer|min:1',
            'message' => 'required_if:geste,refuser,preciser|nullable|string|max:300',
        ];
        if ($verifier) {
            $regles += ['methode' => 'required|string|max:40', 'verification' => 'accepted'];
        }
        if ($verifier && $famille) {
            $regles += [
                'debut' => 'required|date_format:Y-m-d', 'fin' => 'required|date_format:Y-m-d|after:debut',
                'reexamen' => 'required|date_format:Y-m-d|after:debut|before_or_equal:fin',
                'droits' => 'required|array|list|min:1|max:3',
                'droits.*' => ['required', 'string', 'distinct:strict', Rule::in(array_keys(FamilyAuthorization::disponibles()))],
                'documents' => 'sometimes|array|list|max:50', 'documents.*' => 'required|distinct:strict|uuid',
                'representation' => 'accepted',
            ];
        }

        return $regles;
    }
}
