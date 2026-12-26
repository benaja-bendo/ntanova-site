<?php

namespace App\Actions\Ecoles;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Détermine si un site est dépourvu de représentation scolaire vérifiée ou ambiguë (règle D1).
 * Une simple création de compte ou un signalement ne constitue jamais une représentation.
 */
final class VerifierRepresentationSite
{
    /** Ce qui empêche NTanova de décider seule, du plus fort au plus léger. */
    private const MOTIFS = [
        'desaccord' => DesaccordOuvert::MOTIF,
        'compte' => 'Cette école a un compte : c’est à elle de confirmer.',
        'promoteur' => 'Cette école a un promoteur enregistré : c’est à lui de confirmer.',
        'representation' => 'Une personne demande à représenter cette école. Traite d’abord sa demande.',
        'invitation' => 'Une invitation attend la réponse de cette école. Attends sa réponse, ou annule l’invitation.',
    ];

    /** Avant la mise en ligne, le compte de l'école ne ferme rien : elle confirme, ou une deuxième personne d'ici relit. */
    public const RELECTURE = 'Cette école a un compte : elle doit confirmer sa page avant qu’elle paraisse.';

    /** L'école a un compte, mais personne ne peut répondre en ce moment. */
    public const PERSONNE = 'Personne dans cette école ne peut confirmer sa page aujourd’hui : son accès est suspendu, pas encore ouvert, ou ne couvre pas toute la page.';

    /** Le mot vient de la direction : sans compte, personne ne l'écrit à sa place. */
    public const MOT_SANS_COMPTE = 'Cette école n’a pas encore de compte. Ce mot vient de sa direction : NTanova ne l’écrit pas à sa place.';

    public const MOT_EN_ATTENTE = 'Cette école n’a pas de compte. Ce mot vient de sa direction : il ne peut pas paraître sans elle. Annule cette demande.';

    /** Un accès suspendu ou à venir reste un compte : personne ne décide à la place de cette école. */
    public function aUnCompte(Campus $site): bool
    {
        return SchoolMembership::query()->ouvrentUnCompte()->covering($site)->exists();
    }

    /** Ce que NTanova prépare pour cette page passe d'abord par l'école. */
    public function ecoleConfirme(Campus $site): bool
    {
        return $this->enLigne($site) && $this->aUnCompte($site);
    }

    private function enLigne(Campus $site): bool
    {
        return $site->publication === Publication::Publiee && $site->public_number !== null;
    }

    /** Un mot écrit par NTanova avant que cette règle existe attend encore : il ne paraît pas, il s'annule. */
    public function exigerCompteDuMot(CampusSectionProposal $item, Campus $site): void
    {
        if ($item->section === 'mot_direction' && $item->operation === 'enregistrer' && $item->membership_id === null && ! $this->aUnCompte($site)) {
            throw ValidationException::withMessages(['demande' => self::MOT_EN_ATTENTE]);
        }
    }

    /** Une demande préparée quand l'école n'avait pas de compte ne se publie plus sans elle. */
    public function exigerSansCompte(Campus $site): void
    {
        if ($this->ecoleConfirme($site)) {
            throw ValidationException::withMessages(['representation' => 'Cette école a maintenant un compte : envoie-lui cette demande, elle la confirmera.']);
        }
    }

    /**
     * Les personnes qui peuvent répondre aujourd'hui, jamais l'auteur de la correction. Ce qui est commun à plusieurs
     * sites revient à la direction de l'établissement.
     *
     * @return Collection<int,User>
     */
    public function quiConfirme(Campus $site, bool $commun = false, ?string $auteurId = null): Collection
    {
        return User::query()->whereNotNull('email_verified_at')
            ->when($auteurId, fn ($q) => $q->whereKeyNot($auteurId))
            ->whereIn('id', SchoolMembership::query()->open()->covering($site)
                ->permet($commun ? PermissionEcole::ProposerCommun : PermissionEcole::ProposerSite)
                ->when($commun && Campus::query()->active()->where('institution_id', $site->institution_id)->whereKeyNot($site->id)->exists(),
                    fn ($q) => $q->whereNull('campus_id'))
                ->select('user_id'))
            ->get();
    }

    public function motifBlocage(Campus $site): ?string
    {
        return self::MOTIFS[$this->natures(new Collection([$site]))[$site->id] ?? ''] ?? null;
    }

    /** Pourquoi la personne qui prépare une première page ne peut pas la publier seule. */
    public function motifPremierePublication(Campus $site): ?string
    {
        return $this->motifBlocage($site) === null ? null : $this->blocage($site)['motif'] ?? self::RELECTURE;
    }

    /**
     * Ce qui bloque, avec sa nature pour y mener.
     *
     * @return array{nature: string, motif: string}|null
     */
    public function blocage(Campus $site): ?array
    {
        $sites = new Collection([$site]);
        $nature = $this->bloquantes($this->natures($sites))[$site->id];

        return $nature === null ? null : ['nature' => $nature, 'motif' => self::MOTIFS[$nature]];
    }

    /**
     * Un compte ne bloque pas la saisie : en ligne, la correction part chez l'école ; avant, c'est la page entière.
     *
     * @param  array<string,?string>  $natures
     * @return array<string,?string>
     */
    private function bloquantes(array $natures): array
    {
        return array_map(fn (?string $nature): ?string => $nature === 'compte' ? null : $nature, $natures);
    }

    /**
     * La nature du premier motif de chaque site, ou rien. Une lecture par sorte de motif, jamais une par site.
     *
     * @param  Collection<int,Campus>  $sites
     * @return array<string,?string>
     */
    private function natures(Collection $sites): array
    {
        $desaccords = $this->desaccords($sites);

        return $sites->mapWithKeys(fn (Campus $site): array => [$site->id => in_array($site->institution_id, $desaccords, true) ? 'desaccord' : null])
            ->replace(array_filter($this->representants($sites->whereNotIn('institution_id', $desaccords))))->all();
    }

    /**
     * Un désaccord passe avant tout le reste, et vaut pour tous les sites de l'école.
     *
     * @param  Collection<int,Campus>  $sites
     * @return list<string>
     */
    private function desaccords(Collection $sites): array
    {
        return $sites->isEmpty() ? [] : DesaccordOuvert::ecoles()->whereIn('institution_id', $sites->pluck('institution_id')->unique()->all())->pluck('institution_id')->all();
    }

    /**
     * @param  Collection<int,Campus>  $sites
     * @return array<string,?string>
     */
    private function representants(Collection $sites): array
    {
        $natures = array_fill_keys($sites->modelKeys(), null);
        $perimetres = [
            'compte' => fn () => SchoolMembership::query()->ouvrentUnCompte(),
            'promoteur' => fn () => SchoolOwnership::query()->whereNull('revoked_at'),
            'representation' => fn () => RepresentationRequest::query()->whereIn('status', ['envoyee', 'precision']),
            'invitation' => fn () => SchoolInvitation::query()->encoreOffertes(),
        ];
        foreach ($perimetres as $nature => $demandes) {
            $restants = $sites->whereIn('id', array_keys($natures, null, true));
            if ($restants->isEmpty()) {
                break;
            }
            $trouves = $demandes()->where(fn (Builder $q) => $q->whereIn('campus_id', $restants->modelKeys())
                // Sans site, la ligne vaut pour tout l'établissement ; une demande de représentation nomme toujours le sien.
                ->when($q->getModel() instanceof RepresentationRequest === false, fn (Builder $tout) => $tout
                    ->orWhere(fn (Builder $e) => $e->whereNull('campus_id')->whereIn('institution_id', $restants->pluck('institution_id')->all()))))->get();
            foreach ($restants as $site) {
                if ($trouves->contains(fn (Model $t): bool => $t->getAttribute('campus_id') === null
                    ? $t->getAttribute('institution_id') === $site->institution_id : $t->getAttribute('campus_id') === $site->id)) {
                    $natures[$site->id] = $nature;
                }
            }
        }

        return $natures;
    }

    /**
     * Ce que demandent les écrans pour choisir un bouton : l'école confirme-t-elle, ou personne ne la représente-t-il ?
     *
     * @param  Collection<int,Campus>  $sites
     * @return array<string,array{aUnCompte: bool, desaccord: bool, sansRepresentation: bool, ecoleConfirme: bool, ecoleConfirmePage: bool, blocage: ?string}>
     */
    public function parSite(Collection $sites): array
    {
        $natures = $this->natures($sites);
        $bloquantes = $this->bloquantes($natures);
        // Un désaccord n'efface pas le compte de l'école : il ferme seulement ce qui passerait par lui.
        $enDesaccord = $sites->whereIn('id', array_keys($natures, 'desaccord', true));
        $comptes = array_keys($this->representants($enDesaccord), 'compte', true);

        return $sites->mapWithKeys(fn (Campus $site): array => [$site->id => [
            'aUnCompte' => $natures[$site->id] === 'compte' || in_array($site->id, $comptes, true),
            'desaccord' => $natures[$site->id] === 'desaccord',
            'sansRepresentation' => $natures[$site->id] === null,
            'ecoleConfirme' => $natures[$site->id] === 'compte' && $this->enLigne($site),
            // Hors ligne, c'est la page entière qui passe par l'école.
            'ecoleConfirmePage' => $natures[$site->id] === 'compte' && ! $this->enLigne($site),
            'blocage' => self::MOTIFS[$bloquantes[$site->id] ?? ''] ?? null,
        ]])->all();
    }

    public function estSansRepresentation(Campus $site): bool
    {
        return $this->motifBlocage($site) === null;
    }
}
