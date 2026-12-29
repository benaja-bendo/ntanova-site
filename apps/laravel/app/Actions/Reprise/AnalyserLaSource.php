<?php

namespace App\Actions\Reprise;

use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\RepriseImpossible;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Lit la source, par lots, sans rien écrire nulle part : décide qui est repris et pourquoi les autres ne le sont pas.
 * Une adresse qui se confond avec une autre une fois mise en minuscules arrête tout.
 */
class AnalyserLaSource
{
    public function __construct(
        private LireCatalogue $catalogue, private LireReleves $releves, private LireMessages $messages,
        private InventorierLeSolde $inventaire, private LireAttentes $attentes, private LirePaie $paie, private InventorierLesMedias $medias,
    ) {}

    public const LOT = 500;

    public const ROLES_ECOLE = [
        'responsable' => RoleEcole::ResponsableDePage,
        'tient_la_page' => RoleEcole::GestionnaireDePage,
    ];

    /**
     * @param  Closure(string): void  $progres
     *
     * @throws RepriseImpossible
     */
    public function handle(Connection $source, RapportDeReprise $rapport, Closure $progres, CopierImages $copies): PlanDeReprise
    {
        try {
            $catalogue = $this->catalogue->handle($source, $rapport, $copies);
            $comptes = $this->comptes($source, $rapport, $progres);
            [$relais, $suspendus] = $this->relais($source, $rapport, $comptes);
            $administrateurs = $this->administrateurs($source, $rapport, $comptes);
            [$mandats,$conflits] = $this->mandats($source, $rapport, $comptes, $catalogue, $progres);
            [$releves, $ecarts] = $this->releves->handle($source, $rapport, $catalogue, $comptes);
            $terrain = $this->attentes->handle($source, $releves, $relais, $copies, $rapport);
            [$gains, $versements, $soldes] = $this->paie->handle($source, $comptes, $administrateurs, $releves, $rapport);
            $tables = [...$terrain, 'relay_payout_credits' => $gains, 'relay_payout_transfers' => $versements];
            foreach (ComplementRelais::FAMILLES as $table => $famille) {
                $rapport->compter($famille.'.lus', count($tables[$table]));
            }
            $complement = new ComplementRelais($tables, $soldes);
            $messages = $this->messages->handle($source, $rapport, $catalogue->sites);
            $this->inventaire->handle($source, $rapport, $mandats);
            $inventaireMedias = $this->medias->handle($source, $rapport, $copies->dossier);
        } catch (RepriseImpossible $arret) {
            throw $arret;
        } catch (Throwable $erreur) {
            // Une table, un schéma ou une colonne absents : la source n'est pas une copie de Supabase.
            throw $erreur instanceof QueryException && in_array($erreur->getCode(), ['42P01', '42703', '3F000', '42883'], true)
                ? RepriseImpossible::sourceIllisible()
                : $erreur;
        }

        return new PlanDeReprise($comptes, $relais, $administrateurs, $catalogue, $mandats, $suspendus, $releves, [...$catalogue->ecarts, ...$ecarts, ...$conflits], $messages, $complement, $inventaireMedias);
    }

    /**
     * Les comptes de la source, avec leur nom d'affichage, par lots d'identifiants croissants.
     */
    public static function requeteComptes(Connection $source): Builder
    {
        $google = $source->table('auth.identities')
            ->where('provider', 'google')->groupBy('user_id')
            ->selectRaw("user_id, count(*) as total, min(provider_id) as sujet,
                min(identity_data->>'sub') as sub, min(identity_data->>'email') as email,
                bool_and(identity_data->'email_verified' = 'true'::jsonb) as verifie");

        return $source->table('auth.users as u')
            ->leftJoinSub($google, 'g', 'g.user_id', '=', 'u.id')
            ->selectRaw('case when g.total = 1 and g.verifie and g.sujet = g.sub and length(trim(g.sujet)) between 1 and 255
                and lower(trim(g.email)) = lower(trim(u.email)) and u.email_confirmed_at is not null then g.sujet end as google_subject,
                g.total as google_identities')
            ->leftJoin('public.profiles as p', 'p.id', '=', 'u.id')
            ->addSelect('u.id', 'u.email', 'u.encrypted_password', 'u.email_confirmed_at', 'u.created_at', 'u.banned_until', 'u.deleted_at', 'u.is_anonymous', 'p.display_name');
    }

    /**
     * @param  Closure(string): void  $progres
     * @return array<string, true>
     */
    private function comptes(Connection $source, RapportDeReprise $rapport, Closure $progres): array
    {
        $maintenant = Carbon::parse((string) $source->scalar('select now()'));
        $repris = [];
        $proprietaires = [];
        $collisions = [];

        self::requeteComptes($source)->chunkById(self::LOT, function ($lot) use (&$repris, &$proprietaires, &$collisions, $rapport, $maintenant, $progres): void {
            foreach ($lot as $ligne) {
                $rapport->compter('comptes.lus');
                if ($ligne->google_identities !== null && $ligne->google_subject === null) {
                    $rapport->signaler('Google en attente de vérification auprès du fournisseur', $ligne->id);
                }
                $motif = CompteSupabase::motifDeRefus($ligne, $maintenant);

                if ($motif !== null) {
                    $rapport->compter("ignore.compte.$motif");
                    if ($motif === 'sans_mot_de_passe') {
                        $rapport->signaler('compte en attente de preuve de connexion', $ligne->id);
                    }

                    continue;
                }

                $adresse = (string) CompteSupabase::adresse($ligne);

                if (isset($proprietaires[$adresse])) {
                    $collisions[$adresse] ??= [$proprietaires[$adresse]];
                    $collisions[$adresse][] = $ligne->id;

                    continue;
                }

                $proprietaires[$adresse] = $ligne->id;
                if ($ligne->google_subject !== null) {
                    $rapport->compter('comptes.google');
                }
                $repris[$ligne->id] = true;
            }

            $progres('comptes lus : '.$rapport->nombre('comptes.lus'));
        }, 'u.id', 'id');

        if ($collisions !== []) {
            foreach ($collisions as $ids) {
                foreach ($ids as $id) {
                    $rapport->signaler('adresses confondues (comptes)', $id);
                }
            }

            throw RepriseImpossible::collisionDAdresses(array_values($collisions));
        }

        return $repris;
    }

    /**
     * @param  array<string, true>  $comptes
     * @return array{0: array<string, true>, 1: list<string>} Les relais actifs, puis les suspendus.
     */
    private function relais(Connection $source, RapportDeReprise $rapport, array $comptes): array
    {
        $actifs = [];
        $suspendus = [];

        $source->table('public.relais')->select('id', 'statut')->chunkById(self::LOT, function ($lot) use (&$actifs, &$suspendus, $rapport, $comptes): void {
            foreach ($lot as $ligne) {
                $rapport->compter('relais.lus');

                if (! isset($comptes[$ligne->id])) {
                    $rapport->compter('relais.compte_non_repris');
                    $rapport->signaler('relais dont le compte n’est pas repris', $ligne->id);

                    continue;
                }

                if ($ligne->statut === 'actif') {
                    $actifs[$ligne->id] = true;
                } elseif ($ligne->statut === 'en_attente') {
                    $rapport->compter('relais.en_attente');
                } else {
                    $suspendus[] = $ligne->id;
                    $rapport->compter('relais.suspendus');
                }
            }
        });

        return [$actifs, $suspendus];
    }

    /**
     * @param  array<string, true>  $comptes
     * @return array<string, true>
     */
    private function administrateurs(Connection $source, RapportDeReprise $rapport, array $comptes): array
    {
        $administrateurs = [];

        $source->table('prive.admins')->select('id')->chunkById(self::LOT, function ($lot) use (&$administrateurs, $rapport, $comptes): void {
            foreach ($lot as $ligne) {
                $rapport->compter('admins.lus');

                if (! isset($comptes[$ligne->id])) {
                    $rapport->compter('admins.compte_non_repris');
                    $rapport->signaler('administrateurs dont le compte n’est pas repris', $ligne->id);

                    continue;
                }

                $administrateurs[$ligne->id] = true;
            }
        });

        return $administrateurs;
    }

    /**
     * Les mandats qui se tiennent, avec exactement les établissements et les sites qu'ils citent. Un mandat qui
     * ne se tient pas n'est pas forcé : il est compté par motif et signalé par son identifiant.
     *
     * @param  array<string, true>  $comptes
     * @param  Closure(string): void  $progres
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>}
     */
    private function mandats(Connection $source, RapportDeReprise $rapport, array $comptes, CatalogueLu $catalogue, Closure $progres): array
    {
        $candidats = [];

        $source->table('public.school_memberships as m')
            ->select('id', 'account_id', 'institution_id', 'campus_id', 'role', 'status', 'can_authorize_public_phone', 'granted_at', 'status_changed_at', 'revoked_at')
            // Lue par to_jsonb : une copie antérieure à la délégation des frais n'a pas la colonne.
            ->selectRaw("to_jsonb(m)->>'can_authorize_fees' as delegation_frais")
            ->chunkById(self::LOT, function ($lot) use (&$candidats, $rapport, $comptes): void {
                foreach ($lot as $ligne) {
                    $rapport->compter('mandats.lus');
                    $motif = $this->motifLocalDeRefus($ligne, $comptes);

                    if ($motif !== null) {
                        $this->ignorerMandat($rapport, $ligne->id, $motif);

                        continue;
                    }

                    $candidats[] = $ligne;
                }
            });

        $progres('mandats lus : '.$rapport->nombre('mandats.lus'));

        $mandats = [];
        $conflits = [];
        $cle = fn (object $ligne): string => implode('|', [$ligne->account_id, $ligne->institution_id, $ligne->campus_id ?? '-', $ligne->role]);
        $ouverts = array_count_values(array_map($cle, array_filter($candidats, fn (object $ligne): bool => $ligne->status !== StatutMandat::Retire->value)));

        foreach ($candidats as $ligne) {
            $motif = $this->motifDeRefusSelonLeCatalogue($ligne, $catalogue->etablissements, $catalogue->sites);
            $statut = StatutMandat::from($ligne->status);

            if ($motif === null && $statut !== StatutMandat::Retire && $ouverts[$cle($ligne)] > 1) {
                $motif = 'doublon_ouvert';
                $rapport->compter('mandats.a_part');
                $conflits[] = [
                    'id' => hash('sha256', 'mandat:'.$ligne->id), 'family' => 'mandats',
                    'source_table' => 'public.school_memberships', 'reason' => $motif, 'source_record' => json_encode($ligne, JSON_THROW_ON_ERROR),
                ];
            }

            if ($motif !== null) {
                $this->ignorerMandat($rapport, $ligne->id, $motif);

                continue;
            }

            $telephone = $ligne->role === 'responsable' || $ligne->can_authorize_public_phone;
            $rapport->compter('mandats.'.$ligne->role);
            // La cible réserve les frais à la direction : le droit n'est pas repris, et l'écart se lit mandat par mandat.
            if ($statut !== StatutMandat::Retire && ($ligne->role === 'responsable' || $ligne->delegation_frais === 'true')) {
                $rapport->compter('mandats.frais_non_repris');
                $rapport->signaler('droit sur les frais non repris (réservé à la direction)', $ligne->id);
            }
            if ($telephone) {
                $rapport->compter('mandats.telephone');
            }
            $mandats[] = [
                'can_authorize_public_phone' => $telephone,
                'id' => $ligne->id,
                'user_id' => $ligne->account_id,
                'institution_id' => $ligne->institution_id,
                'campus_id' => $ligne->campus_id,
                'role' => self::ROLES_ECOLE[$ligne->role]->value,
                'status' => $statut->value,
                'granted_by' => null,
                'granted_at' => CompteSupabase::horodatage($ligne->granted_at),
                'status_changed_at' => CompteSupabase::horodatage($ligne->status_changed_at),
                'revoked_at' => CompteSupabase::horodatage($ligne->revoked_at),
                'created_at' => CompteSupabase::horodatage($ligne->granted_at),
                'updated_at' => CompteSupabase::horodatage($ligne->status_changed_at),
            ];
        }

        return [$mandats, $conflits];
    }

    /**
     * Les motifs qui se lisent dans le mandat seul.
     *
     * @param  array<string, true>  $comptes
     */
    private function motifLocalDeRefus(object $ligne, array $comptes): ?string
    {
        $statut = StatutMandat::tryFrom((string) $ligne->status);

        return match (true) {
            ! isset($comptes[$ligne->account_id]) => 'compte_non_repris',
            ! isset(self::ROLES_ECOLE[$ligne->role]) => 'role_inconnu',
            $statut === null => 'statut_inconnu',
            ($statut === StatutMandat::Retire) !== ($ligne->revoked_at !== null) => 'retrait_incoherent',
            $ligne->role === 'tient_la_page' && $ligne->campus_id === null => 'gestionnaire_sans_site',
            default => null,
        };
    }

    /**
     * @param  array<string, array<string, mixed>>  $etablissements
     * @param  array<string, array<string, mixed>>  $sites
     */
    private function motifDeRefusSelonLeCatalogue(object $ligne, array $etablissements, array $sites): ?string
    {
        if (! isset($etablissements[$ligne->institution_id])) {
            return 'etablissement_absent_ou_non_reprenable';
        }

        if ($ligne->campus_id === null) {
            return null;
        }

        return match (true) {
            ! isset($sites[$ligne->campus_id]) => 'site_absent_ou_non_reprenable',
            $sites[$ligne->campus_id]['institution_id'] !== $ligne->institution_id => 'site_hors_etablissement',
            default => null,
        };
    }

    private function ignorerMandat(RapportDeReprise $rapport, string $id, string $motif): void
    {
        $rapport->compter("ignore.mandat.$motif");
        $rapport->signaler("mandats non repris : $motif", $id);
    }
}
