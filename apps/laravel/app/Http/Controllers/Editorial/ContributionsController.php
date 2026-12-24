<?php

namespace App\Http\Controllers\Editorial;

use App\Actions\Dialogue\ResoudreContexteQuestion;
use App\Actions\Messages\Deposer;
use App\Actions\Messages\Formulaire;
use App\Actions\Messages\MenerAUneEcole;
use App\Models\Campus;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ContributionsController
{
    public function __construct(private ResoudreContexteQuestion $contexte) {}

    private const CHOIX = ['formation', 'groupe', 'classe'];

    /** Aucun texte saisi ne transite dans l'adresse ni dans une redirection avec old(). */
    public function contact(Request $request, ?string $numero = null): Response
    {
        $parametres = $request->query();
        $motif = $request->routeIs('contact.liaison') ? 'liaison' : ($parametres['motif'] ?? null);
        $motif = is_string($motif) && isset(Formulaire::MOTIFS[$motif]) ? $motif : null;
        $sujet = $parametres['sujet'] ?? null;
        $numero ??= Formulaire::numero($parametres['ecole'] ?? null);
        $valeurs = [
            'sujet' => is_string($sujet) && isset(Formulaire::SUJETS[$sujet]) ? $sujet : (Formulaire::MOTIFS[$motif][2] ?? ($numero ? 'ecole' : null)),
            'motif' => $motif, 'origine' => $this->origine($request), 'fiche' => $numero,
            ...array_filter(Arr::only($parametres, self::CHOIX), 'is_string'),
        ];

        return $this->page('contact', $valeurs);
    }

    public function contribuer(Request $request): Response
    {
        $parametres = $request->query();
        $type = $parametres['type'] ?? null;
        $nature = is_string($type) ? (Formulaire::TYPES[$type] ?? null) : null;
        $numero = $nature !== 'absente' ? Formulaire::numero($parametres['ecole'] ?? null) : null;

        return $this->page($nature, ['origine' => $this->origine($request), 'fiche' => $numero]);
    }

    public function fiche(string $numero): JsonResponse
    {
        $fiche = Formulaire::fiche($numero);

        return response()->json($fiche ?? ['erreur' => 'Fiche indisponible.'], $fiche ? 200 : 404, ['X-Robots-Tag' => 'noindex']);
    }

    private function origine(Request $request): string
    {
        $origine = $request->query()['depuis'] ?? null;

        return is_string($origine) && isset(Formulaire::ORIGINES[$origine]) ? $origine : 'direct';
    }

    public function envoyer(Request $request, Formulaire $formulaire, Deposer $deposer, MenerAUneEcole $ecoles): Response
    {
        abort_unless(config('contributions.ouvertes'), 503);
        $post = $request->request->all();
        $nature = $request->routeIs('contact.envoyer') ? 'contact' : ($post['nature'] ?? null);
        abort_unless($nature && ($request->routeIs('contact.envoyer') || in_array($nature, Formulaire::TYPES, true)), 422);
        abort_if($request->allFiles() || strlen($request->getContent()) > 65536, 413);

        ['valeurs' => $valeurs, 'erreurs' => $erreurs] = $formulaire->controler($nature, $post);
        $cle = $post['envoi'] ?? null;
        $revision = filter_var($post['revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if (! $revision || ! is_string($cle) || strlen($cle) > 1024) {
            $erreurs['demande'] = 'Cet envoi est incomplet. Vérifiez le texte avant de l’envoyer comme un nouveau message.';

            return $this->page($nature, $valeurs, $erreurs, statut: 422, renouveler: true);
        }
        if ($erreurs) {
            return $this->page($nature, $valeurs, $erreurs, $cle, $revision, 422);
        }
        // Le message garde le choix en clair ; les codes ne servent qu'à le retrouver.
        $contenu = Arr::except($valeurs, self::CHOIX);
        if ($choix = $this->choix(Formulaire::numero($valeurs['fiche'] ?? null), $valeurs)) {
            $contenu['selection'] = $choix['libelle'];
        }
        try {
            ['code' => $code, 'reference' => $reference] = $deposer->handle(
                $nature, $contenu, $cle, $revision, (string) $request->ip(), filled($post['siteWeb'] ?? null),
            );
        } catch (QueryException) {
            // Le journal d'erreurs ne doit contenir ni saisie, ni réponse du transport.
            return $this->page($nature, $valeurs, [
                'demande' => 'La réception est incertaine. Réessayez sans modifier le texte pour éviter un doublon.',
            ], $cle, $revision, 503);
        }

        $refus = match ($code) {
            'expiree' => 'Cette tentative a expiré. Vérifiez votre texte puis envoyez-le comme un nouveau message.',
            'limite_atteinte' => 'La limite de modifications a été atteinte. Ce dernier texte n’a pas été enregistré.',
            'plafond' => 'Trop de demandes arrivent en ce moment. Conservez votre texte et réessayez plus tard.',
            'fiche_absente' => 'La fiche n’est plus disponible. Vérifiez votre texte et indiquez le nom de l’école.',
            default => null,
        };
        if ($refus) {
            $renouveler = $code !== 'plafond';
            if ($code === 'fiche_absente') {
                unset($valeurs['fiche']);
            }

            return $this->page($nature, $valeurs, [
                'demande' => $refus.($reference ? ' Référence de la première demande : '.$reference : ''),
            ], $renouveler ? null : $cle, $renouveler ? 1 : $revision, $renouveler ? 409 : 429, $renouveler);
        }

        return response()->view('editorial.recu', [
            ...compact('nature', 'code', 'reference'), 'reponse' => $valeurs['reponse'],
            'brouillon' => $this->brouillon($nature, $valeurs),
            'connues' => $nature === 'absente' ? $ecoles->dejaPubliques($contenu) : [],
        ])->header('X-Robots-Tag', 'noindex');
    }

    /**
     * @param  array<string,mixed>  $valeurs
     * @param  array<string,string>  $erreurs
     */
    private function page(?string $nature, array $valeurs, array $erreurs = [], ?string $cle = null, int $revision = 1, int $statut = 200, bool $renouveler = false): Response
    {
        $numero = Formulaire::numero($valeurs['fiche'] ?? null);
        $fiche = Formulaire::fiche($numero);
        if ($numero && ! $fiche) {
            abort_if(! $erreurs, 404);
            unset($valeurs['fiche']);
            $erreurs['fiche'] = 'Cette fiche n’est plus publiée. Indiquez le nom de l’école.';
            $numero = $cle = null;
            $renouveler = true;
        }
        $motif = Formulaire::MOTIFS[$valeurs['motif'] ?? ''] ?? null;
        $contact = $nature === 'contact';
        $choix = $contact ? $this->choix($numero, $valeurs) : null;
        $donnees = [
            ...compact('nature', 'valeurs', 'fiche', 'motif', 'erreurs', 'revision', 'renouveler', 'choix'),
            'ouvertes' => (bool) config('contributions.ouvertes'),
            'cle' => $nature ? ($cle ?? Deposer::cle($nature, $numero)) : null,
            'brouillon' => $this->brouillon($nature, $valeurs),
        ];
        $reponse = response()->view($contact ? 'editorial.contact' : 'editorial.contribuer', $donnees, $statut);
        if ($statut !== 200 || $numero || $motif || (! $contact && ! config('contributions.ouvertes'))) {
            $reponse->header('X-Robots-Tag', 'noindex');
        }

        return $reponse;
    }

    /**
     * Relit sur la fiche publiée la formation, le groupe ou la classe désignés par leurs codes.
     *
     * @param  array<string,mixed>  $valeurs
     * @return ?array{libelle:string,codes:array<string,string>}
     */
    private function choix(?string $numero, array $valeurs): ?array
    {
        if ($numero === null || ! Arr::hasAny($valeurs, self::CHOIX)) {
            return null;
        }
        $site = Campus::query()->publiques()->where('public_number', $numero)->first();
        if (! $site) {
            return null;
        }
        try {
            $selection = $this->contexte->resoudre($site, $valeurs['formation'] ?? null, $valeurs['groupe'] ?? null, $valeurs['classe'] ?? null);
        } catch (HttpException) {
            return null;
        }

        return $selection['label'] === null ? null : ['libelle' => $selection['label'], 'codes' => $selection['retour_query']];
    }

    /** @param array<string,mixed> $valeurs */
    private function brouillon(?string $nature, array $valeurs): string
    {
        return implode(':', ['ntanova', 'demande', $nature, $valeurs['fiche'] ?? '', $valeurs['motif'] ?? '']);
    }
}
