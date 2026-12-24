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
}
