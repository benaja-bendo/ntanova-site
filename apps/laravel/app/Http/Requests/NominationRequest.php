<?php

namespace App\Http\Requests;

use App\Support\DatesScolaires;
use Illuminate\Foundation\Http\FormRequest;

class NominationRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        return [
            'email' => 'required|email|max:254', 'site' => 'nullable|uuid', 'sortant' => 'nullable|uuid',
            'canal' => 'required|in:appel,sur_place,ecrit', 'date' => 'required|date_format:Y-m-d|before_or_equal:'.DatesScolaires::aujourdhui(),
            'note' => 'required|string|min:3|max:300', 'confirmation' => 'accepted', 'accord' => 'nullable|in:public,collectif',
            'effet' => 'nullable|date_format:Y-m-d\TH:i',
        ];
    }

    /** @return array<string,string> */
    public function messages(): array
    {
        return ['date.before_or_equal' => DatesScolaires::FUTUR];
    }

    /** Le nom des champs, tel qu'il se lit à l'écran : le promoteur et NTanova n'ont pas les mêmes mots.
     * @return array<string,string>
     */
    public function attributes(): array
    {
        [$canal, $date, $note, $confirmation] = $this->routeIs('promoteur.*')
            ? ['Forme de la décision', 'Date de la décision', 'Motif, lu seulement par NTanova', 'Je confirme cette désignation et sa date d’effet.']
            : ['Comment as-tu vérifié ?', 'Jour de la vérification', 'Qui a confirmé, et comment', 'J’ai vérifié cette responsabilité sans passer par la personne concernée.'];

        return ['email' => '« Adresse e-mail de la personne qui dirigera »', 'effet' => '« À partir de quand »', 'canal' => '« '.$canal.' »', 'date' => '« '.$date.' »', 'note' => '« '.$note.' »', 'confirmation' => $confirmation];
    }
}
