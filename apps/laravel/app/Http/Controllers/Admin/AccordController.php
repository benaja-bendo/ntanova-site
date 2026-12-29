<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\AccordDePublication;
use App\Actions\Pages\ComparerAccord;
use App\Actions\Pages\NoterAccord;
use App\Actions\Pages\NumeroEnseigne;
use App\Actions\Pages\RetirerAncienneValeur;
use App\Actions\Recherche\TexteRecherche;
use App\Enums\RubriquePublique;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RetourATraiter;
use App\Models\Campus;
use App\Models\PublicationAgreement;
use App\Support\Demandes\Motif;
use App\Support\Demandes\QuiAgit;
use App\Support\MessageDeSuivi;
use App\Support\TelephoneCongo;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AccordController extends Controller
{
    public function index(Request $request, NoterAccord $noter): View
    {
        $agent = $request->user();
        $decider = $agent->peutEnInterne('decider');
        $publier = $agent->peutEnInterne('publier');
        abort_unless($decider || $publier, 403);
        $etats = [...($decider ? ['soumis'] : []), ...($publier ? ['verifie', ...PublicationAgreement::EN_LIGNE] : [])];
        $ecole = trim((string) ($request->validate(['ecole' => 'nullable|string|max:120'])['ecole'] ?? ''));
        $peutNoter = $agent->peutEnInterne('publier_sans_compte');

        $traitee = PublicationAgreement::query()->with(['campus.institution', 'mandat.fonction'])->find($request->session()->get(MessageDeSuivi::TRAITEE));

        // Ses propres accords donnés par une école attendent une autre personne ; ceux qu'il a notés restent les siens.
        $accords = PublicationAgreement::query()->whereKeyNot($traitee?->id)->where(fn ($q) => $q->where('author_id', '!=', $agent->id)->orWhere('source', PublicationAgreement::NOTE))
            ->whereIn('status', $etats)->whereHas('campus.institution');

        return view('admin.accords', [
            'traitee' => $traitee,
            // Un accord déjà en ligne reste dans la liste, mais n'attend plus rien.
            'reste' => $traitee ? (clone $accords)->whereIn('status', PublicationAgreement::EN_ATTENTE)->count() : 0,
            'accords' => $accords->with(['campus.institution', 'mandat.fonction'])
                ->orderByRaw("case when status in ('soumis', 'verifie') then 0 when status = 'constate' then 2 else 1 end")->orderByDesc('id')->paginate(15)->withQueryString(),
            'aRenouveler' => $this->aRenouveler(),
            'droits' => QuiAgit::droits($agent->gestesInternes()),
            'peutNoter' => $peutNoter,
            'ecole' => $ecole,
            'trouvees' => $peutNoter && $ecole !== ''
                ? $this->chercher($ecole)->map(fn (Campus $site): array => ['site' => $site, 'obstacle' => $noter->obstacle($site)])
                : null,
        ]);
    }

    /**
     * Les accords finis, que la page ne montre plus, puis ceux qui finissent sous trente jours. La date est chiffrée : une seule lecture.
     *
     * @return Collection<int,PublicationAgreement>
     */
    private function aRenouveler(): Collection
    {
        $seuil = now('Africa/Brazzaville')->addDays(30)->toDateString();

        return PublicationAgreement::query()->affiches()->whereHas('campus', fn ($site) => $site->active())->with('campus.institution')->get()
            ->filter(fn (PublicationAgreement $accord): bool => filled($accord->payload['fin'] ?? null) && $accord->payload['fin'] <= $seuil)
            ->sortBy(fn (PublicationAgreement $accord): string => $accord->payload['fin'])->values();
    }

    public function site(Request $request, Campus $site, RubriquePublique $rubrique, NoterAccord $noter, AccordDePublication $accord,
        ComparerAccord $comparer, VerifierRepresentationSite $representation, RetirerAncienneValeur $anciennes, NumeroEnseigne $enseigne): View
    {
        $agent = $request->user();
        abort_unless($agent->peutEnInterne('publier'), 403);
        $site->load(['institution', 'cycles' => fn ($q) => $q->actifs()->orderBy('cycle')]);
        $versions = PublicationAgreement::query()->where('campus_id', $site->id)->where('section', $rubrique)->orderByDesc('edition');
        $attente = (clone $versions)->whereIn('status', PublicationAgreement::EN_ATTENTE)->first();
        $enLigne = (clone $versions)->affiches()->first();
        $peutNoter = $agent->peutEnInterne('publier_sans_compte');
        $notee = $attente?->note() ? $attente : null;
        // Une école qui a plusieurs sites arrive sur un autre que celui-ci : la phrase doit le nommer.
        $voisins = Campus::query()->active()->where('institution_id', $site->institution_id)->whereKeyNot($site->id)->get();
        $siteANommer = $voisins->isEmpty() ? null : $site->displayName($voisins);
        $obstacle = $noter->obstacle($site);

        return view('admin.accord-site', [
            'site' => $site, 'rubrique' => $rubrique, 'peutNoter' => $peutNoter,
            'obstacle' => $obstacle !== null && $siteANommer !== null ? str_replace('« Page publique »', '« Page publique » du site « '.$siteANommer.' »', $obstacle) : $obstacle,
            'aUnCompte' => $representation->aUnCompte($site),
            'siteANommer' => $siteANommer,
            'attente' => $attente,
            'obstaclePublication' => $notee ? $accord->obstacle($notee, $site, $agent) : null,
            'peutPublier' => $notee && ($peutNoter || ($notee->confirmed_at !== null && $notee->author_id !== $agent->id)),
            'comparaison' => $notee?->intact() ? $comparer->handle($notee, $site) : null,
            'enLigne' => $enLigne,
            // Un retrait urgent masque le numéro tout de suite ; l'accord, lui, se clôt avec la deuxième décision.
            'masque' => $enLigne !== null && $rubrique === RubriquePublique::Telephone && $enseigne->masque($site, (string) $enLigne->payload['numero']),
            'ancienne' => $anciennes->lire($site, $rubrique),
            'ancienneMasquee' => $rubrique === RubriquePublique::Telephone && filled($site->public_phone) && $enseigne->masque($site, $site->public_phone),
            'enseigneIdentique' => $enLigne?->note() && $rubrique === RubriquePublique::Telephone
                && TelephoneCongo::memesNumeros($enseigne->public($site), $enLigne->payload['numero']),
            'anciens' => (clone $versions)->whereNotNull('closed_at')->paginate(10),
            'preuve' => $noter->preuve($site, $rubrique, $agent),
            'saisie' => $this->saisie($request, $site, $rubrique, $notee),
            'grilleEnLigne' => $rubrique === RubriquePublique::Frais && ComparerAccord::grilleEnLigne($site) !== [],
        ]);
    }

    public function noter(Request $request, Campus $site, RubriquePublique $rubrique, NoterAccord $noter, NumeroEnseigne $enseigne): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier_sans_compte'), 403);
        $retour = to_route('admin.accords.site', [$site, $rubrique]);
        $lignes = $request->input('tarifs');
        // Sans script, la grille s'agrandit en renvoyant ce qui est déjà écrit.
        if (in_array($request->input('geste'), ['ajouter', 'enlever'], true) && is_array($lignes)) {
            $lignes = $request->input('geste') === 'ajouter'
                ? array_slice([...array_values($lignes), []], 0, 60)
                : array_slice(array_values($lignes), 0, max(1, count($lignes) - 1));

            return $retour->withInput(['tarifs' => $lignes] + $request->except('_token'))->withFragment('tarif-'.count($lignes));
        }
        $accord = $noter->noter($request->user(), $site->id, $rubrique, $request->all());
        RetourATraiter::remplacer($request, 'accords.'.$accord->id);

        return $retour->with('status', $enseigne->attendQuelquUn($accord, $site, $request->user())
            ? 'Accord noté. Il attend une deuxième personne avant de paraître.' : 'Accord noté. Relis ce que verront les familles, puis publie.');
    }

    /** L'école demande d'ôter un prix ou un numéro repris de l'ancien site : aucun accord n'est noté pour cela. */
    public function retirerAncienne(Request $request, Campus $site, RubriquePublique $rubrique, RetirerAncienneValeur $retirer, NumeroEnseigne $repli): RedirectResponse
    {
        abort_unless($request->user()->peutEnInterne('publier'), 403);
        $champs = $request->validate(['ancienne' => 'required|string|size:64', 'motif' => 'nullable|string']);
        $retrait = $retirer->handle($request->user(), $site->id, $rubrique, $champs['ancienne'], Motif::lire($champs['motif'] ?? null, 'Raison du retrait', 'motif', 300));
        $enseigne = $rubrique === RubriquePublique::Telephone ? $repli->public($site->refresh()) : null;

        return to_route('admin.accords.site', [$site, $rubrique])->with('status', match (true) {
            $retrait['deja'] => $retirer->dejaFait($rubrique, count($retrait['lignes'])),
            $enseigne !== null => 'Retiré. Ce numéro n’est plus sur la page, qui reste en ligne. Elle montre maintenant le numéro de l’enseigne : '.$rubrique->affichage('+'.$enseigne).'.',
            $rubrique === RubriquePublique::Telephone => 'Retiré. Ce numéro n’est plus sur la page. La page, elle, reste en ligne.',
            count($retrait['lignes']) > 1 => 'Retiré. Ces prix ne sont plus sur la page. La page, elle, reste en ligne.',
            default => 'Retiré. Ce prix n’est plus sur la page. La page, elle, reste en ligne.',
        });
    }

    public function traiter(Request $request, string $id, AccordDePublication $action): RedirectResponse
    {
        $permission = in_array($request->input('geste'), ['publier', 'retirer', 'annuler'], true) ? 'publier' : 'decider';
        abort_unless($request->user()->peutEnInterne($permission), 403);
        $champs = $request->validate(['revision' => 'required|integer|min:1', 'geste' => 'required|in:verifier,publier,refuser,retirer,annuler',
            'motif' => 'nullable|string', 'partout' => 'nullable|boolean']);
        $item = PublicationAgreement::query()->findOrFail($id);
        try {
            $motif = in_array($champs['geste'], ['refuser', 'retirer'], true) ? Motif::lire($champs['motif'] ?? null, match (true) {
                $item->note() => 'Raison du retrait',
                $champs['geste'] === 'refuser' => Motif::REFUS,
                default => Motif::ACCORD,
            }, 'motif', 300) : null;
        } catch (ValidationException $erreur) {
            return back()->withErrors($erreur->validator)->withInput(['demande' => $id] + array_filter($request->only(['geste', 'motif']), is_string(...)));
        }
        $ancre = $champs['geste'] === 'verifier' && $request->user()->peutEnInterne('publier') ? '#publier-'.$id : '';
        $action->traiter($request->user(), $id, $champs['geste'], $request->integer('revision'), $motif, $request->boolean('partout'));

        return ($item->note() ? to_route('admin.accords.site', [$item->campus_id, $item->section]) : redirect(route('admin.accords').$ancre))->with('status', match ($champs['geste']) {
            'publier' => MessageDeSuivi::apresPublication(),
            'verifier' => $request->user()->peutEnInterne('publier') ? MessageDeSuivi::RESTE_A_PUBLIER : MessageDeSuivi::RESTE_A_UN_AUTRE,
            'retirer' => 'Accord retiré. Cette information ne figure plus sur la page.',
            'refuser' => MessageDeSuivi::apresGeste('refuser', false),
            'annuler' => 'Accord annulé. Rien n’a paru sur la page.',
            default => abort(422),
        })->with(MessageDeSuivi::TRAITEE, in_array($champs['geste'], ['publier', 'refuser'], true) ? $id : null);
    }

    /** @return Collection<int,Campus> */
    private function chercher(string $texte): Collection
    {
        $terme = TexteRecherche::normaliser($texte);

        return Campus::query()->active()->publiques()->with('institution:id,name')
            ->where(fn ($q) => $q->whereRaw('public_number::text = ?', [TexteRecherche::numero($texte)])
                ->when($terme !== '', fn ($choix) => $choix->orWhereHas('institution', fn ($ecole) => $ecole->whereRaw('strpos('.TexteRecherche::sql('name').', ?) > 0', [$terme]))))
            ->orderBy('public_number')->limit(10)->get()->toBase();
    }

    /**
     * Ce que le formulaire montre d'avance : la saisie refusée, sinon l'accord noté à corriger, sinon la grille en ligne si
     * elle est demandée. Le numéro déjà en ligne ou peint sur l'enseigne ne se recopie jamais : c'est à l'école de le dire.
     *
     * @return array<string,mixed>
     */
    private function saisie(Request $request, Campus $site, RubriquePublique $rubrique, ?PublicationAgreement $notee): array
    {
        if ($request->old('preuve') !== null) {
            return $request->old();
        }
        if ($notee !== null) {
            $temoin = $notee->evidence ?? [];

            return $notee->payload + ['accord_le' => $notee->jour(), 'accord_qui' => $temoin['fonction'] ?? null,
                'accord_canal' => $temoin['canal'] ?? null, 'nom' => $temoin['nom'] ?? null, 'trace' => $temoin['trace'] ?? null];
        }
        if ($rubrique === RubriquePublique::Telephone) {
            return [];
        }
        if ($request->query('base') === 'enligne' && ($grille = ComparerAccord::grilleEnLigne($site)) !== []) {
            return ['tarifs' => $grille];
        }

        return ['tarifs' => [$site->cycles->count() === 1 ? ['cycle' => $site->cycles->first()->cycle] : []]];
    }
}
