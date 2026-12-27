<?php

namespace App\Actions\Gouvernance;

use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Support\Demandes\MotsDEtat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Pendant un désaccord sur qui dirige une école, tout attend, sauf cacher une information en urgence.
 *
 * La règle tient ici, et nulle part ailleurs : chaque action qui accepte, publie, rouvre ou remet en ligne appelle `exiger()`,
 * après avoir verrouillé le site. `TraiterLitige::ouvrir()` verrouille tous les sites de l'école avant d'écrire : une publication
 * passe donc entière avant le désaccord, ou elle le voit. Le désaccord vaut pour tout l'établissement, même quand il nomme un site.
 */
final class DesaccordOuvert
{
    public const MOTIF = 'Un désaccord est ouvert sur cette école. Attends qu’il soit réglé avant de publier.';

    /** Refuser ou reprendre un retrait urgent rendrait l'information aux familles. */
    public const RESTE_CACHE = 'Un désaccord est ouvert sur cette école. Ce qui est caché le reste jusqu’à ce qu’il soit réglé.';

    /** Dit avant d'ouvrir un désaccord, puis avant de le clore. */
    public const A_L_OUVERTURE = 'Jusqu’à la clôture, rien de nouveau ne paraîtra pour tous les lieux de cette école. Seul un retrait urgent passera.';

    public const A_LA_CLOTURE = 'Les demandes gardées en attente reviendront dans « À traiter », à leur date.';

    public const RESTE_EN_ATTENTE = 'Un autre désaccord est ouvert sur cette école : ses demandes restent en attente.';

    /** L'école ne lit jamais le mot « désaccord », ni qui d'autre dit la diriger. */
    public const VERIFIE = 'NTanova vérifie d’abord qui représente votre école.';

    public const POUR_ECOLE = 'Votre demande est bien reçue. '.self::VERIFIE;

    public const AVANT_ENVOI = self::VERIFIE.' Votre demande attendra cette vérification.';

    public const PAS_ENCORE = self::VERIFIE.' Vous pourrez le faire ensuite.';

    /** Les états où une correction ou un accord attend d'être accepté ou publié. */
    public const CORRECTIONS = ['envoyee', 'acceptee', 'confirmee', 'soumis', 'verifie'];

    /** @return Builder<GovernanceCase> Les écoles concernées, à placer dans un « in ». */
    public static function ecoles(): Builder
    {
        return GovernanceCase::query()->whereNull('closed_at')->select('institution_id');
    }

    public static function sur(Campus $site): bool
    {
        return self::surEcole($site->institution_id);
    }

    public static function surEcole(string $ecole): bool
    {
        return self::ecoles()->where('institution_id', $ecole)->exists();
    }

    /**
     * Parmi ces sites, les écoles en désaccord : une seule lecture pour toute une page.
     *
     * @param  iterable<Campus>  $sites
     * @return list<string>
     */
    public static function parmi(iterable $sites): array
    {
        $ecoles = collect($sites)->pluck('institution_id')->unique()->values()->all();

        return $ecoles === [] ? [] : array_values(self::ecoles()->whereIn('institution_id', $ecoles)->distinct()->pluck('institution_id')->all());
    }

    /** Cette phrase vient d'un désaccord : l'écran dit aussi où le régler. */
    public static function estLaRaison(?string $phrase): bool
    {
        return in_array($phrase, [self::MOTIF, self::RESTE_CACHE], true);
    }

    /** Cette demande attend la fin d'un désaccord. Un retrait urgent, une question sans réponse et ce qui est déjà en ligne continuent. */
    public static function garde(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement|CampusPublicationProposal $item): bool
    {
        return in_array($item->status, $item instanceof CampusPublicationProposal ? CampusPublicationProposal::OUVERTES : self::CORRECTIONS, true)
            && ! ($item instanceof CampusSectionProposal && $item->cacheEnUrgence());
    }

    /** Cette demande de l'école attend NTanova, et la fin du désaccord. Un accord que l'école doit encore confirmer attend d'abord sa réponse ; un accord expiré n'attend plus rien. */
    public static function gardePourEcole(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool
    {
        return self::garde($item) && ! ($item instanceof PublicationAgreement && ($item->attendEcole() || $item->expire()));
    }

    /** L'état que lit l'école : jamais « bientôt en ligne » quand personne ne peut encore publier. */
    public static function etatPourEcole(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, bool $desaccord): string
    {
        return $desaccord && self::gardePourEcole($item) ? MotsDEtat::mot('desaccord', true) : $item->etat(true);
    }

    /** L'état que lit NTanova : ni « À relire » ni « À publier » quand personne ne peut le faire. */
    public static function etatPourNtanova(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item, bool $desaccord): string
    {
        return $desaccord && self::garde($item) ? MotsDEtat::mot('desaccord', false) : $item->etat();
    }

    /** Après un envoi de l'école, ne pas promettre une mise à jour que le désaccord retient. */
    public static function apresEnvoi(Campus $site, string $reponse): string
    {
        return self::sur($site) ? self::POUR_ECOLE : $reponse;
    }

    /** Après le oui de l'école, ne pas promettre une mise en ligne que le désaccord retient. */
    public static function apresConfirmation(Campus $site, string $reponse): string
    {
        return self::sur($site) ? 'Merci, c’est confirmé. '.self::VERIFIE.' Vous verrez ici quand ce sera en ligne.' : $reponse;
    }

    /** @throws ValidationException */
    public static function exiger(Campus $site, string $phrase = self::MOTIF): void
    {
        if (self::sur($site)) {
            throw ValidationException::withMessages(['representation' => $phrase]);
        }
    }
}
