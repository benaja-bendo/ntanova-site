<?php

namespace App\Http\Controllers;

use App\Actions\Pages\ConfirmerFiche;
use App\Models\Campus;
use App\Models\PageProposal;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AnnuaireController extends Controller
{
    public function index(Request $request): View
    {
        $validation = Validator::make($request->query(), ['q' => 'nullable|string|max:100', 'ville' => 'nullable|string|max:120']);
        abort_if($validation->fails(), 400);
        $choix = $validation->validated();
        $recherche = trim($choix['q'] ?? '');
        $ville = $choix['ville'] ?? '';
        $villes = Campus::query()->publiques()->whereNotNull('city')->distinct()->orderBy('city')->pluck('city');
        $requete = Campus::query()->publiques()->with('institution:id,name,brand_colour,emblem')
            ->select(['institution_id', 'label', 'public_number', 'public_slug', 'city', 'district', 'neighbourhood'])
            ->when($ville !== '', fn ($q) => $q->where('city', $ville));

        if ($recherche !== '') {
            // Les recherches usuelles tiennent aussi sur un PostgreSQL sans extension unaccent.
            $texte = "concat_ws(' ', (select name from institutions where id=campuses.institution_id),
                label, city, district, neighbourhood, public_number)";
            $normalise = "lower(translate($texte, 'ÀÂÄÁÇÉÊÈËÎÏÔÖÙÛÜŸàâäáçéêèëîïôöùûüÿ-', 'aaaaceeeeiioouuuyaaaaceeeeiioouuuy '))";
            foreach (explode(' ', Str::squish(Str::lower(Str::ascii(str_replace('-', ' ', $recherche))))) as $mot) {
                if ($mot !== '') {
                    $requete->whereRaw("strpos($normalise, ?) > 0", [$mot]);
                }
            }
        }
        $sites = $requete->orderBy('public_number')->paginate(24)->appends($choix);

        return view('annuaire', compact('sites', 'villes', 'ville', 'recherche'));
    }

    public function fiche(string $slug, string $numero, ConfirmerFiche $confirmation): View|RedirectResponse
    {
        $site = Campus::query()->publiques()->with('institution:id,name,brand_colour,emblem')
            ->where('public_number', $numero)->where('public_slug', $slug)->first();
        if (! $site) {
            return $this->ancienneAdresse($slug.'-'.$numero);
        }

        return view('fiche', [
            ...$confirmation->presentation($site),
            'ecole' => $site->institution, 'nom' => $site->institution->name,
            'libelle' => $site->label,
            'lieu' => implode(' · ', array_filter([$site->city, $site->district, $site->neighbourhood])),
            'numero' => $site->public_number,
            'version' => $site->page_version,
            'horaires' => implode(' ', $site->shifts),
            'texte' => PageProposal::libelle($site->shifts),
        ]);
    }

    public function lienCourt(string $numero): RedirectResponse
    {
        $site = Campus::query()->publiques()->where('public_number', $numero)->firstOrFail();

        return redirect()->to($site->adressePublique().'/');
    }

    public function ancienneAdresse(string $chemin): RedirectResponse
    {
        $site = Campus::query()->publiques()
            ->whereIn('id', fn ($query) => $query->from('campus_aliases')
                ->select('campus_id')->where('address_path', $chemin))->firstOrFail();

        return redirect()->to($site->adressePublique().'/');
    }
}
