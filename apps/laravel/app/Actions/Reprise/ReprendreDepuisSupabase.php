<?php

namespace App\Actions\Reprise;

use App\Exceptions\RepriseImpossible;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reprend les comptes, les rôles et les mandats d'une copie locale de la base Supabase.
 * Sans $ecrire, tout est lu, écrit puis annulé (essai à blanc) : la base cible n'est jamais changée.
 * Avec $ecrire, tout est écrit dans une seule transaction, ou rien.
 */
class ReprendreDepuisSupabase
{
    /** Une décision locale ne se perd pas dans un rejeu, même si les projections semblent identiques. */
    public const TABLES_HORS_REPRISE = ['relay_missions', 'publication_decisions', 'publication_agreements', 'campus_section_proposals'];

    /** Cible dédiée, aucune écriture locale pendant le rapprochement. */
    public const TABLES_CIBLES = ['users', 'model_has_roles', 'model_has_permissions', 'institutions', 'campuses', 'school_memberships', 'school_invitations',
        'field_submissions', 'campus_aliases', 'geo_divisions', 'import_exceptions', 'campus_public_numbers',
        'relay_applications', 'public_requests', 'education_domains', 'campus_cycles', 'campus_programs', 'campus_fees', 'campus_media',
        'school_reports', 'school_report_photos', 'school_report_contacts', 'relay_payout_credits', 'relay_payout_transfers', ...self::TABLES_HORS_REPRISE];

    public function __construct(
        private VerifierInstantane $instantane,
        private SourceSupabase $source,
        private AnalyserLaSource $analyse,
        private EcrireLaReprise $ecriture,
        private RapprocherLaReprise $rapprochement,
    ) {}

    /**
     * @param  Closure(string): void  $progres
     *
     * @throws RepriseImpossible
     */
    public function handle(bool $ecrire, bool $reprendre, bool $sourceDistante, Closure $progres, ?string $medias = null): RapportDeReprise
    {
        $this->source->verifier($sourceDistante);

        if (! $reprendre) {
            $this->exigerDesCiblesVides();
        }

        $rapport = new RapportDeReprise;
        $copies = new CopierImages($medias, $ecrire);

        try {
            $this->source->lire(function (Connection $source) use ($rapport, $ecrire, $reprendre, $progres, $copies): void {
                $plan = $this->analyse->handle($source, $rapport, $progres, $copies);

                $this->ecrireOuEssayer($source, $plan, $rapport, $ecrire, $reprendre, $progres, $copies);
            });
        } catch (RepriseImpossible $arret) {
            throw $arret;
        } catch (QueryException $erreur) {
            // Le message d'une erreur SQL peut citer la valeur fautive, donc une adresse : on n'en garde que le code.
            throw RepriseImpossible::ecritureRefusee($erreur::class, $this->sqlstate($erreur));
        }

        return $rapport;
    }

    /**
     * @param  Closure(string): void  $progres
     */
    private function ecrireOuEssayer(Connection $source, PlanDeReprise $plan, RapportDeReprise $rapport, bool $ecrire, bool $reprendre, Closure $progres, CopierImages $copies): void
    {
        $niveau = DB::transactionLevel();
        $validationEnCours = false;
        DB::beginTransaction();

        try {
            // La cible est dédiée. Figer les décisions et écritures entre les deux rapprochements.
            DB::statement('lock table '.implode(', ', self::TABLES_CIBLES).' in share row exclusive mode');
            if (! $reprendre) {
                $this->exigerDesCiblesVides();
            }
            $dejaImporte = $this->instantane->handle($source, $plan, $reprendre);
            if ($dejaImporte) {
                $this->rapprochement->handle($source, $plan);
            }
            $this->ecriture->handle($source, $plan, $rapport, $reprendre, $progres);

            $this->rapprochement->handle($source, $plan);
            $rendus = $copies->installer($dejaImporte);
            $attendu = count($plan->catalogue->tables['campus_media']) * 2 + count($plan->complement->tables['school_report_photos']);
            if ($rendus !== $attendu) {
                throw new RepriseImpossible('Le nombre de fichiers ne correspond pas au nombre de médias.');
            }
            $rapport->compter('fichiers.lus', $attendu);
            $rapport->compter('fichiers.'.($dejaImporte ? 'deja_presents' : 'repris'), $rendus);
            if ($ecrire) {
                $this->journaliser($rapport, $reprendre);
                $validationEnCours = true;
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (Throwable $erreur) {
            try {
                // La base peut déjà avoir validé le COMMIT quand la connexion tombe.
                if (! $validationEnCours) {
                    $copies->annuler();
                }
            } finally {
                if (DB::transactionLevel() > $niveau) {
                    DB::rollBack();
                }
            }

            if ($validationEnCours) {
                throw new RepriseImpossible('Validation SQL à confirmer. Conserver la cible et toutes les pièces pour rapprochement.');
            }

            throw $erreur;
        }
        $copies->terminer();
    }

    /**
     * Une seule entrée de journal, avec des nombres : jamais de nom, d'adresse ni d'identifiant de compte.
     */
    private function journaliser(RapportDeReprise $rapport, bool $reprendre): void
    {
        activity('reprise')
            ->causedByAnonymous()
            ->event('reprise_supabase')
            ->withProperties(['par' => 'console', 'reprendre' => $reprendre, 'nombres' => $rapport->nombres()])
            ->log('reprise depuis Supabase');
    }

    /**
     * @throws RepriseImpossible
     */
    private function exigerDesCiblesVides(): void
    {
        $nonVides = array_values(array_filter(self::TABLES_CIBLES, fn (string $table): bool => DB::table($table)->exists()));

        if ($nonVides !== []) {
            throw RepriseImpossible::ciblesNonVides($nonVides);
        }
    }

    private function sqlstate(QueryException $erreur): ?string
    {
        $code = $erreur->getPrevious()?->getCode() ?? $erreur->getCode();

        return is_string($code) && $code !== '' && $code !== '0' ? $code : null;
    }
}
