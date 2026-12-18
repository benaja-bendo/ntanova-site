<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Une décision explicite sur une invitation : son identifiant et le choix, rien d'autre ne compte. */
final class InvitationRequest extends FormRequest
{
    protected $redirectRoute = 'invitations';

    /** @return array<string,list<string>> */
    public function rules(): array
    {
        return [
            'invitation' => ['required', 'string', 'uuid'],
            'decision' => ['required', 'string', 'in:accepter,refuser'],
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return [
            'invitation.required' => 'Choisissez une invitation de la liste.',
            'invitation.uuid' => 'Choisissez une invitation de la liste.',
            'decision.required' => 'Choisissez « Accepter » ou « Refuser ».',
            'decision.in' => 'Choisissez « Accepter » ou « Refuser ».',
        ];
    }

    public function accepte(): bool
    {
        return $this->string('decision')->value() === 'accepter';
    }
}
