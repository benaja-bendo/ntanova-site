<?php

namespace App\Http\Requests;

use App\Enums\RubriquePublique;
use Illuminate\Foundation\Http\FormRequest;

class DonnerAccordRequest extends FormRequest
{
    /** @return array<string,string> */
    public function rules(): array
    {
        $brut = $this->route('rubrique');
        $section = $brut instanceof RubriquePublique
            ? $brut
            : (is_string($brut) ? RubriquePublique::tryFrom($brut) : null);
        abort_unless($section instanceof RubriquePublique, 404);

        return ['fin' => 'nullable|date_format:Y-m-d|after_or_equal:'.now('Africa/Brazzaville')->toDateString(), 'accord' => 'accepted', 'preuve' => 'required|string|size:64', ...match ($section) {
            RubriquePublique::Frais => ['tarifs' => 'required|array|list|min:1|max:60'],
            RubriquePublique::Telephone => ['numero' => 'required|string|max:32'],
        }];
    }
}
