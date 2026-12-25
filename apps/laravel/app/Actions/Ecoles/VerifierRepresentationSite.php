<?php

namespace App\Actions\Ecoles;

use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\GovernanceCase;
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
        'compte' => 'Cette école a un compte : c’est à elle de confirmer.',
        'promoteur' => 'Cette école a un promoteur enregistré : c’est à lui de confirmer.',
        'representation' => 'Une personne demande à représenter cette école. Traite d’abord sa demande.',
        'desaccord' => 'Un désaccord est ouvert sur cette école. Rien ne se publie sans elle tant qu’il dure.',
        'invitation' => 'Une invitation attend la réponse de cette école. Attends sa réponse, ou annule l’invitation.',
    ];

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

    /**
     * Ce qui bloque, avec sa nature pour y mener ; rien quand l'école confirme elle-même : la correction part alors chez elle.
     *
     * @return array{nature: string, motif: string}|null
     */
    public function blocage(Campus $site): ?array
    {
        $nature = $this->natures(new Collection([$site]))[$site->id];

        return $nature === null || ($nature === 'compte' && $this->enLigne($site)) ? null : ['nature' => $nature, 'motif' => self::MOTIFS[$nature]];
    }

    /**
     * La nature du premier motif de chaque site, ou rien. Une lecture par sorte de motif, jamais une par site.
     *
     * @param  Collection<int,Campus>  $sites
     * @return array<string,?string>
     */
    private function natures(Collection $sites): array
    {
        $natures = array_fill_keys($sites->modelKeys(), null);
        $perimetres = [
            'compte' => fn () => SchoolMembership::query()->ouvrentUnCompte(),
            'promoteur' => fn () => SchoolOwnership::query()->whereNull('revoked_at'),
            'representation' => fn () => RepresentationRequest::query()->whereIn('status', ['envoyee', 'precision']),
            'desaccord' => fn () => GovernanceCase::query()->whereNull('closed_at'),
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
     * @return array<string,array{sansRepresentation: bool, ecoleConfirme: bool, blocage: ?string}>
     */
    public function parSite(Collection $sites): array
    {
        $natures = $this->natures($sites);

        return $sites->mapWithKeys(fn (Campus $site): array => [$site->id => [
            'sansRepresentation' => $natures[$site->id] === null,
            'ecoleConfirme' => $confirme = $natures[$site->id] === 'compte' && $this->enLigne($site),
            'blocage' => $confirme ? null : self::MOTIFS[$natures[$site->id] ?? ''] ?? null,
        ]])->all();
    }

    public function estSansRepresentation(Campus $site): bool
    {
        return $this->motifBlocage($site) === null;
    }
}
