<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class RecuperationRequest extends FormRequest
{
    /** @return array<string,list<string|Closure>> */
    public function rules(): array
    {
        $regles = ['courriel' => ['required', 'string', 'email:rfc', 'max:254']];
        if ($this->routeIs('recuperation.update')) {
            $regles['code'] = ['required', 'string', 'regex:/^[0-9a-f]{32}$/iD'];
            $regles['mot_de_passe'] = ['bail', 'required', 'string', 'confirmed', 'min:15', static function (string $champ, mixed $valeur, Closure $refus): void {
                if (! is_string($valeur) || strlen($valeur) > 72 || str_contains($valeur, "\0")) {
                    $refus('Le mot de passe dépasse 72 octets ou contient un caractère interdit.');
                }
            }];
        }

        return $regles;
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['code.regex' => 'Copiez les 32 caractères du code reçu.', 'mot_de_passe.min' => 'Choisissez au moins 15 caractères.', 'mot_de_passe.confirmed' => 'Les mots de passe ne correspondent pas.', 'courriel.email' => 'Vérifiez votre adresse e-mail.', 'required' => 'Remplissez tous les champs.'];
    }
}
