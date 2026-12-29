<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ModePublication;
use App\Http\Controllers\Controller;
use App\Models\Campus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OptionsEcoleController extends Controller
{
    public function enregistrer(Request $request, Campus $site): RedirectResponse
    {
        $champs = $request->validate([
            'publication_mode' => ['required', Rule::in(array_map(fn (ModePublication $m): string => $m->value, ModePublication::cases()))],
            'options' => ['nullable', 'array'],
            'options.*' => ['nullable', 'boolean'],
        ]);

        $avantMode = ($site->publication_mode ?? ModePublication::Direct)->value;
        $avantOptions = $site->optionsPage();

        $nouvellesOptions = [];
        $soumises = is_array($champs['options'] ?? null) ? $champs['options'] : [];
        foreach (array_keys(Campus::OPTIONS_PAGE) as $cle) {
            $nouvellesOptions[$cle] = (bool) ($soumises[$cle] ?? false);
        }

        $site->publication_mode = ModePublication::from($champs['publication_mode']);
        $site->page_options = $nouvellesOptions;
        $site->save();

        activity('ecoles')
            ->causedBy($request->user())
            ->performedOn($site)
            ->event('options_page')
            ->withProperties([
                'mode_avant' => $avantMode,
                'mode_apres' => $site->publication_mode->value,
                'desactivees_avant' => array_keys(array_filter($avantOptions, fn (bool $v): bool => ! $v)),
                'desactivees_apres' => $site->optionsDesactivees(),
            ])
            ->log('Droits et options de la page publique mis à jour');

        return back()->with('status', 'Droits et options de la page publique enregistrés.');
    }
}
