<?php

namespace App\Actions\Reprise;

use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\StatutMandat;
use App\Exceptions\RepriseImpossible;
use App\Models\PageProposal;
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
    public const LOT = 500;

    private const ROLES_ECOLE = [
        'responsable' => RoleEcole::ResponsableDePage,
        'tient_la_page' => RoleEcole::GestionnaireDePage,
    ];

    /**
     * @param  Closure(string): void  $progres
     *
     * @throws RepriseImpossible
     */
    public function handle(Connection $source, RapportDeReprise $rapport, Closure $progres): PlanDeReprise
    {
        try {
            $comptes = $this->comptes($source, $rapport, $progres);
            [$relais, $suspendus] = $this->relais($source, $rapport, $comptes);
            $administrateurs = $this->administrateurs($source, $rapport, $comptes);
            [$etablissements, $sites, $mandats] = $this->mandats($source, $rapport, $comptes, $progres);
            $numeros = $source->scalar("select to_regclass('public.campus_public_numbers')") !== null
                ? $source->table('public.campus_public_numbers')->orderBy('number')->pluck('number')->all()
                : [];
        } catch (RepriseImpossible $arret) {
            throw $arret;
        } catch (Throwable $erreur) {
            // Une table, un schéma ou une colonne absents : la source n'est pas une copie de Supabase.
            throw $erreur instanceof QueryException && in_array($erreur->getCode(), ['42P01', '42703', '3F000'], true)
                ? RepriseImpossible::sourceIllisible()
                : $erreur;
        }

        return new PlanDeReprise($comptes, $relais, $administrateurs, $etablissements, $sites, $mandats, $numeros, $suspendus);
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
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
     */
    private function mandats(Connection $source, RapportDeReprise $rapport, array $comptes, Closure $progres): array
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

        $etablissements = $this->etablissementsCites($source, array_values(array_unique(array_column($candidats, 'institution_id'))));
        $prets = [];
        $sites = $this->sitesCites($source, array_values(array_unique(array_filter(array_column($candidats, 'campus_id')))), $prets);

        $mandats = [];
        $ouverts = [];
        $etablissementsRepris = [];
        $sitesRepris = [];

        foreach ($candidats as $ligne) {
            $motif = $this->motifDeRefusSelonLeCatalogue($ligne, $etablissements, $sites);
            $statut = StatutMandat::from($ligne->status);
            $cleOuverte = implode('|', [$ligne->account_id, $ligne->institution_id, $ligne->campus_id ?? '-', $ligne->role]);

            if ($motif === null && $statut !== StatutMandat::Retire && isset($ouverts[$cleOuverte])) {
                $motif = 'doublon_ouvert';
            }

            if ($motif !== null) {
                $this->ignorerMandat($rapport, $ligne->id, $motif);

                continue;
            }

            if ($statut !== StatutMandat::Retire) {
                $ouverts[$cleOuverte] = true;
            }

            $etablissementsRepris[$ligne->institution_id] = $etablissements[$ligne->institution_id];

            if ($ligne->campus_id !== null) {
                $sitesRepris[$ligne->campus_id] = $sites[$ligne->campus_id];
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

        $rapport->compter('sites.prets_en_brouillon', count(array_intersect_key($prets, $sitesRepris)));

        foreach ($sitesRepris as $site) {
            if ($site['deleted_at'] !== null) {
                $rapport->signaler('site à la corbeille à la source, repris à la corbeille', $site['id']);
            } elseif ($site['private_status'] === 'a_verifier') {
                $rapport->signaler('site retiré à qualifier avant ouverture privée', $site['id']);
            }
        }

        return [array_values($etablissementsRepris), array_values($sitesRepris), $mandats];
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

    /**
     * Les établissements cités qui respectent les contraintes de la cible, par identifiant.
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function etablissementsCites(Connection $source, array $ids): array
    {
        $trouves = [];

        foreach (array_chunk($ids, self::LOT) as $lot) {
            foreach ($source->table('public.institutions')->whereIn('id', $lot)->get(['id', 'name', 'kind', 'created_at', 'updated_at']) as $ligne) {
                $nom = trim((string) $ligne->name);

                if (mb_strlen($nom) < 1 || mb_strlen($nom) > 200) {
                    continue;
                }

                $trouves[$ligne->id] = [
                    'id' => $ligne->id,
                    'name' => $ligne->name,
                    'kind' => $ligne->kind ?? 'non_indique',
                    'created_at' => CompteSupabase::horodatage($ligne->created_at),
                    'updated_at' => CompteSupabase::horodatage($ligne->updated_at),
                ];
            }
        }

        return $trouves;
    }

    /**
     * Les sites cités qui respectent les contraintes de la cible, par identifiant.
     *
     * La cible n'a pas l'état « prête » : un tel site, pas encore publié, est repris en brouillon.
     *
     * @param  list<string>  $ids
     * @param  array<array-key, true>  $prets  Reçoit les sites « prêts » à la source.
     * @return array<string, array<string, mixed>>
     */
    private function sitesCites(Connection $source, array $ids, array &$prets): array
    {
        $trouves = [];

        foreach (array_chunk($ids, self::LOT) as $lot) {
            foreach ($source->table('public.campuses as c')->whereIn('id', $lot)
                ->select(['id', 'institution_id', 'label', 'publication', 'retired_at', 'created_at', 'updated_at'])
                ->selectRaw("to_jsonb(c)->>'trashed_at' as corbeille")
                ->selectRaw("to_jsonb(c)->>'public_number' as numero, to_jsonb(c)->>'slug' as slug, coalesce(to_jsonb(c)->>'shifts','[]') as horaires")->get() as $ligne) {
                $publication = $ligne->publication === 'prete' ? Publication::Brouillon : Publication::tryFrom((string) $ligne->publication);
                $libelleValide = $ligne->label === null || (mb_strlen(trim($ligne->label)) >= 1 && mb_strlen($ligne->label) <= 120);

                if ($publication === null || ! $libelleValide || ($publication === Publication::Retiree && $ligne->retired_at === null)) {
                    continue;
                }

                $horaires = json_decode($ligne->horaires, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($horaires) || ! array_is_list($horaires) || array_diff($horaires, array_keys(PageProposal::HORAIRES)) !== []
                    || count($horaires) !== count(array_unique($horaires)) || ($ligne->numero !== null && (! preg_match('/^[1-9][0-9]{5}$/D', $ligne->numero) || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $ligne->slug ?? '')))) {
                    throw new RepriseImpossible('Adresse ou horaires à vérifier avant reprise.');
                }
                if ($ligne->publication === 'prete') {
                    $prets[$ligne->id] = true;
                }
                $trouves[$ligne->id] = [
                    'id' => $ligne->id,
                    'institution_id' => $ligne->institution_id,
                    'public_number' => $ligne->numero === null ? null : (int) $ligne->numero,
                    'public_slug' => $ligne->numero === null ? null : $ligne->slug,
                    'shifts' => $ligne->horaires,
                    'label' => $ligne->label,
                    'publication' => $publication->value,
                    'private_status' => $publication === Publication::Retiree ? 'a_verifier' : 'ouvert',
                    'retired_at' => CompteSupabase::horodatage($ligne->retired_at),
                    'deleted_at' => CompteSupabase::horodatage($ligne->corbeille),
                    'created_at' => CompteSupabase::horodatage($ligne->created_at),
                    'updated_at' => CompteSupabase::horodatage($ligne->updated_at),
                ];
            }
        }

        return $trouves;
    }
}
