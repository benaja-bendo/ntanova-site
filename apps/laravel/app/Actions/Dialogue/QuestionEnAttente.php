<?php

namespace App\Actions\Dialogue;

use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * La question que la personne allait poser quand on lui a demandé un compte. La session n'en garde
 * que des codes publics, jamais un texte : tout est relu sur la page publiée avant d'être affiché.
 */
final class QuestionEnAttente
{
    private const CLE = 'question_en_cours';

    private const CODES = ['formation', 'groupe', 'classe', 'sujet'];

    public function __construct(private ResoudreContexteQuestion $contexte, private DirectionJoignable $direction) {}

    /**
     * La question désignée par l'adresse demandée avant la connexion, relue par les routes.
     *
     * @return ?array{ecole:string,libelle:?string,url:string}
     */
    public function demandee(Request $request): ?array
    {
        $adresse = $request->session()->get('url.intended');
        if (! is_string($adresse)) {
            return null;
        }
        $demande = Request::create($adresse);
        try {
            $route = Route::getRoutes()->match($demande);
        } catch (HttpException) {
            return null;
        }
        if ($route->getName() !== 'dialogue.ecrire') {
            return null;
        }

        return $this->retenir($request, ['numero' => (string) $route->parameter('numero')]
            + array_filter(Arr::only($demande->query(), self::CODES), 'is_string'));
    }

    /**
     * Garde la question jusqu'à son envoi, pour la proposer à nouveau.
     *
     * @param  array<string,string>  $codes
     * @return ?array{ecole:string,libelle:?string,url:string}
     */
    public function retenir(Request $request, array $codes): ?array
    {
        $question = $this->relire($codes, $request->user());
        if ($question === null) {
            return null;
        }
        $request->session()->put(self::CLE, $question['codes']);

        return Arr::except($question, 'codes');
    }

    /** @return ?array{ecole:string,libelle:?string,url:string} */
    public function retenue(Request $request): ?array
    {
        $codes = $request->session()->get(self::CLE);
        $question = is_array($codes) ? $this->relire($codes, $request->user()) : null;

        return $question === null ? null : Arr::except($question, 'codes');
    }

    public function envoyee(Request $request, string $numero): void
    {
        if ($request->session()->get(self::CLE.'.numero') === $numero) {
            $request->session()->forget(self::CLE);
        }
    }

    /**
     * Seulement pour une école publiée et joignable par cette personne.
     *
     * @param  array<string,string>  $codes
     * @return ?array{ecole:string,libelle:?string,url:string,codes:array<string,string>}
     */
    private function relire(array $codes, ?User $auteur): ?array
    {
        if ($auteur?->estBloqueDialogue()) {
            return null;
        }
        $site = Campus::query()->publiques()->with('institution:id,name')->where('public_number', $codes['numero'])->first();
        if (! $site || ! $this->direction->handle($site, $auteur)) {
            return null;
        }
        try {
            $selection = $this->contexte->resoudre($site, $codes['formation'] ?? null, $codes['groupe'] ?? null, $codes['classe'] ?? null);
        } catch (HttpException) {
            return null;
        }
        $sujet = $codes['sujet'] ?? '';
        $codes = ['numero' => (string) $site->public_number] + $selection['retour_query']
            + (array_key_exists($sujet, SchoolEnquiry::SUJETS) ? ['sujet' => $sujet] : []);

        return [
            'ecole' => implode(' · ', array_unique(array_filter([$site->institution->name, $site->label]))),
            'libelle' => $selection['label'],
            'url' => route('dialogue.ecrire', $codes),
            'codes' => $codes,
        ];
    }
}
