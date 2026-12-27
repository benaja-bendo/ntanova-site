<?php

namespace App\Actions\Ecoles;

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\Institution;
use App\Models\User;
use App\Support\Acces\Consequence;
use App\Support\Enseignement;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ranger un lieu dans la bonne école, et revenir en arrière tant que rien de nouveau n'est arrivé.
 *
 * Le lieu garde son identifiant, son numéro et son adresse publique. Ce qui lui appartient le suit ; ce qui nomme une personne et
 * son école arrête tout. Aucun gain ni versement n'est lu ni écrit : ils portent le relais et son relevé, jamais l'école.
 *
 * @phpstan-type Deplacement array{decision: int, de: string, vers: string, cle: ?string, empreintes: array<string, string>, version: int, le: Carbon}
 */
final class DeplacerSite
{
    public const FAIT = 'deplacer';

    public const ANNULE = 'annuler_deplacement';

    /** Ce qui peut arriver à un lieu depuis son déplacement. Les visites de la page ne comptent pas. */
    private const SUIVIS = [
        'campus_cycles' => 'les niveaux ont changé', 'campus_programs' => 'les formations ont changé', 'campus_fees' => 'les prix ont changé',
        'campus_media' => 'les photos ont changé', 'campus_section_proposals' => 'une correction est arrivée', 'program_proposals' => 'une formation a été proposée',
        'campus_publication_proposals' => 'une mise en ligne a été préparée', 'publication_agreements' => 'un accord a été donné',
        'page_confirmations' => 'l’école a répondu à propos de sa page', 'school_reports' => 'un relevé ou un signalement est arrivé',
        'field_submissions' => 'un relevé est arrivé', 'public_requests' => 'un message est arrivé', 'representation_requests' => 'quelqu’un a demandé à représenter ce lieu',
        'access_cases' => 'une demande d’aide est arrivée', 'relay_missions' => 'une visite a été confiée à un relais', 'campus_aliases' => 'une ancienne adresse mène à ce lieu',
    ];

    /** Ces tables ne datent pas leurs changements. Un message lu n'est pas un message nouveau. */
    private const SANS_DATE = ['field_submissions' => 'status', 'public_requests' => null, 'campus_aliases' => null];

    public function __construct(private readonly BlocagesDeSite $blocages) {}

    public function handle(User $acteur, string $site, string $arrivee, int $version, string $motif): void
    {
        DB::transaction(function () use ($acteur, $site, $arrivee, $version, $motif): void {
            [$acteur, $lieu, $ecole] = $this->verrouiller($acteur, $site, $arrivee);
            abort_unless($lieu->page_version === $version, 409);
            $this->refuser($this->blocages->deplacement($lieu, $ecole));
            $avant = ['de' => $lieu->institution_id, 'vers' => $ecole->id, 'noms' => [$lieu->institution->name, $ecole->name], 'cle' => $lieu->registration_key];
            // Une fiche reprise de l'ancien site n'a pas de clé : elle n'en reçoit pas ici.
            $this->ranger($acteur, $lieu, $ecole, $lieu->registration_key === null ? null : ReconnaitreEcole::cle($ecole->name, $lieu->city, $lieu->district, $lieu->label), self::FAIT, $motif, $avant);
        }, 3);
    }

    public function annuler(User $acteur, string $site, int $version, string $motif): void
    {
        $fait = $this->dernier($site);
        abort_if($fait === null, 409);
        DB::transaction(function () use ($acteur, $site, $version, $motif, $fait): void {
            [$acteur, $lieu, $ecole] = $this->verrouiller($acteur, $site, $fait['de']);
            abort_unless($lieu->page_version === $version && $this->dernier($site)['decision'] === $fait['decision'], 409);
            $this->refuser($this->empechements($lieu, $ecole, $fait));
            $this->ranger($acteur, $lieu, $ecole, $fait['cle'], self::ANNULE, $motif, ['de' => $lieu->institution_id, 'vers' => $ecole->id, 'noms' => [$lieu->institution->name, $ecole->name], 'cle' => $lieu->registration_key]);
        }, 3);
    }

    /**
     * Le déplacement que l'on peut encore vouloir annuler, et ce qui l'empêche.
     *
     * @return array{ecole: Institution, le: Carbon, empechements: list<string>}|null
     */
    public function retour(Campus $site): ?array
    {
        $fait = $this->dernier($site->id);
        $ecole = $fait === null ? null : Institution::query()->find($fait['de']);

        return $fait === null || $ecole === null ? null : ['ecole' => $ecole, 'le' => $fait['le'], 'empechements' => $this->empechements($site, $ecole, $fait)];
    }

    public function consequence(Campus $site, Institution $arrivee): Consequence
    {
        $depart = $site->institution;
        $seul = Campus::query()->where('institution_id', $depart->id)->whereKeyNot($site->id)->doesntExist();

        return new Consequence(
            'Déplacer ce lieu dans une autre école ?',
            '« '.$site->nomEtVille().' » quittera « '.$depart->name.' » et fera partie de « '.$arrivee->name.' ».',
            ['Lieu' => $site->nomEtVille(), 'École de départ' => $depart->nomEtLieux(), 'École d’arrivée' => $arrivee->nomEtLieux()],
            'Confirmer le déplacement',
            array_values(array_filter([
                $this->adresse($site),
                ...self::enPhrases(self::changements($site, $arrivee)),
                'Ses photos, ses formations, ses prix et ses relevés le suivent.',
                'Aucun compte, aucun accord et aucun élève ne change d’école. Les gains et les versements des relais ne bougent pas.',
                self::aUnMot($arrivee) ? 'Le mot de la direction de « '.$arrivee->name.' » n’y paraîtra pas tout seul.' : null,
                $seul ? '« '.$depart->name.' » n’aura plus aucun lieu. Elle reste enregistrée, sans page.' : null,
                'Tu pourras l’annuler tant que rien de nouveau n’arrive sur ce lieu.',
            ])),
        );
    }

    public function consequenceRetour(Campus $site, Institution $ecole): Consequence
    {
        return new Consequence(
            'Annuler ce déplacement ?',
            '« '.$site->nomEtVille().' » quittera « '.$site->institution->name.' » et reviendra dans « '.$ecole->name.' ».',
            ['Lieu' => $site->nomEtVille(), 'École actuelle' => $site->institution->nomEtLieux(), 'École retrouvée' => $ecole->nomEtLieux()],
            'Confirmer le retour',
            array_values(array_filter([
                $this->adresse($site),
                ...self::enPhrases(self::changements($site, $ecole)),
                'Les deux gestes restent dans l’historique.',
            ])),
            renoncer: 'Garder le déplacement',
        );
    }

    /**
     * Ce que la page dit de l'école, et qui change avec elle. Rien quand les deux écoles disent la même chose.
     *
     * @return list<array{quoi: string, avant: string, apres: string}>
     */
    public static function changements(Campus $site, Institution $arrivee): array
    {
        $depart = $site->institution;
        $logo = fn (Institution $ecole): string => CampusMedia::query()->visibles()->where('institution_id', $ecole->id)->where('kind', 'logo')->exists() ? 'son logo' : 'aucun logo';
        $lignes = [
            ['Nom', $depart->name, $arrivee->name], ['Sigle', $depart->acronym, $arrivee->acronym],
            ['Type d’école', Enseignement::TYPES[$depart->kind] ?? null, Enseignement::TYPES[$arrivee->kind] ?? null],
            ['Année de création', $depart->founded_year, $arrivee->founded_year], ['Site internet', $depart->website_url, $arrivee->website_url],
            ['Page Facebook', $depart->facebook_public ? $depart->facebook_url : null, $arrivee->facebook_public ? $arrivee->facebook_url : null],
        ];
        $lignes = array_map(fn (array $une): array => ['quoi' => $une[0], 'avant' => (string) ($une[1] ?? '') ?: 'non renseigné', 'apres' => (string) ($une[2] ?? '') ?: 'non renseigné'], $lignes);
        $lignes[] = ['quoi' => 'Logo', 'avant' => $logo($depart), 'apres' => $logo($arrivee)];

        // Deux logos ne se comparent pas en mots : ils se disent quand même différents.
        return array_values(array_filter($lignes, fn (array $une): bool => $une['avant'] !== $une['apres'] || $une['avant'] === 'son logo'));
    }

    /**
     * @param  list<array{quoi: string, avant: string, apres: string}>  $changements
     * @return list<string>
     */
    private static function enPhrases(array $changements): array
    {
        $dit = fn (string $valeur): string => in_array($valeur, ['non renseigné', 'aucun logo', 'son logo'], true) ? $valeur : '« '.$valeur.' »';

        return array_map(fn (array $un): string => $un['quoi'].' : '.$dit($un['avant']).' → '.$dit($un['apres']).'.', $changements);
    }

    private static function aUnMot(Institution $ecole): bool
    {
        return Campus::query()->active()->where('institution_id', $ecole->id)->whereNotNull('statement_body')->exists();
    }

    private function adresse(Campus $site): string
    {
        return $site->public_number === null ? 'Ce lieu n’a pas encore d’adresse publique.'
            : ($site->publication === Publication::Publiee ? 'Sa page reste en ligne. ' : '').'Son adresse publique ne change pas : '.parse_url($site->adressePublique(), PHP_URL_PATH).'/';
    }

    /**
     * Toujours dans cet ordre, celui des créations d'écoles et des désaccords : le compte, les créations, les deux écoles, le lieu.
     *
     * @return array{User, Campus, Institution}
     */
    private function verrouiller(User $acteur, string $site, string $arrivee): array
    {
        $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
        abort_unless($acteur->peutEnInterne('decider') && $acteur->peutEnInterne('publier'), 403);
        ReconnaitreEcole::attendreSonTour();
        $depart = Campus::query()->whereHas('institution')->findOrFail($site)->institution_id;
        $ecoles = Institution::query()->whereKey([$depart, $arrivee])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lieu = Campus::query()->lockForUpdate()->findOrFail($site);
        abort_unless($ecoles->has($arrivee), 404);
        abort_unless($lieu->institution_id === $depart, 409);

        return [$acteur, $lieu->setRelation('institution', $ecoles[$depart]), $ecoles[$arrivee]];
    }

    /** @param array<string, mixed> $avant */
    private function ranger(User $acteur, Campus $lieu, Institution $ecole, ?string $cle, string $action, string $motif, array $avant): void
    {
        $lieu->institution_id = $ecole->id;
        $lieu->registration_key = $cle;
        $lieu->page_version++;
        $lieu->save();
        DB::table('publication_decisions')->insert(['campus_id' => $lieu->id, 'actor_id' => $acteur->id, 'action' => $action, 'reason' => encrypt($motif),
            'private_snapshot' => encrypt($avant + ['empreintes' => $this->empreintes($lieu->id)]), 'version' => $lieu->page_version, 'created_at' => now()]);
        activity('ecoles')->performedOn($lieu)->causedBy($acteur)->event($action)
            ->withProperties(['de' => $avant['de'], 'vers' => $avant['vers'], 'version' => $lieu->page_version])
            ->log($action === self::FAIT ? 'Lieu déplacé dans une autre école' : 'Déplacement du lieu annulé');
    }

    /** @return Deplacement|null */
    private function dernier(string $site): ?array
    {
        $ligne = DB::table('publication_decisions')->where('campus_id', $site)->orderByDesc('id')->first();
        if ($ligne?->action !== self::FAIT) {
            return null;
        }
        try {
            return ['decision' => (int) $ligne->id, 'version' => (int) $ligne->version, 'le' => Carbon::parse($ligne->created_at)] + decrypt($ligne->private_snapshot);
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * @param  Deplacement  $fait
     * @return list<string>
     */
    private function empechements(Campus $site, Institution $ecole, array $fait): array
    {
        $arrive = array_keys(array_diff_assoc($this->empreintes($site->id), $fait['empreintes']));
        $nouveau = $arrive !== [] ? implode(', ', array_map(fn (string $table): string => self::SUIVIS[$table], $arrive))
            : ($site->page_version !== $fait['version'] ? 'la page a changé' : null);

        return [
            ...($nouveau === null ? [] : ['Depuis le déplacement, '.$nouveau.'. Il ne s’annule plus : déplace ce lieu de nouveau si c’est nécessaire.']),
            ...$this->blocages->deplacement($site, $ecole, $fait['cle']),
        ];
    }

    /** @return array<string, string> Ce qui est relié à ce lieu, table par table. */
    private function empreintes(string $site): array
    {
        $lire = function (string $table) use ($site): string {
            $colonne = array_key_exists($table, self::SANS_DATE) ? self::SANS_DATE[$table] : 'updated_at';

            return hash('sha256', DB::table($table)->where('campus_id', $site)->orderBy('id')->get(array_filter(['id', $colonne]))->toJson());
        };

        return array_map($lire, array_combine(array_keys(self::SUIVIS), array_keys(self::SUIVIS)));
    }

    /** @param list<string> $raisons */
    private function refuser(array $raisons): void
    {
        if ($raisons !== []) {
            throw ValidationException::withMessages(['deplacement' => $raisons]);
        }
    }
}
