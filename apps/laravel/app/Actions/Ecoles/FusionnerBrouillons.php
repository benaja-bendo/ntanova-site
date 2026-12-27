<?php

namespace App\Actions\Ecoles;

use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RelayPayoutCredit;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Acces\Consequence;
use App\Support\Enseignement;
use App\Support\MotsDuDossier;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Deux brouillons pour la même école, sans aucun compte : l'un reste, l'autre est rangé.
 *
 * La fiche rangée n'est ni effacée ni réécrite : elle quitte les listes, et son ancienne adresse mène à celle qui reste. Ce que la
 * fiche gardée disait avant est noté : annuler le rend. Aucun gain ni versement n'est écrit ; ils tiennent au relais et à son relevé.
 *
 * @phpstan-import-type Ligne from ComparerFiches
 *
 * @phpstan-type Note array{range: string, reste: string, ecole_rangee: ?string, noms: array{string, string}, champs: array<string, array<string, array<string, mixed>>>, deplacees: array<string, list<string>>, echanges: list<array{string, string, string, string, string, string}>, crees: list<string>, alias: list<string>, choix: list<string>, empreintes: array<string, string>, rangee: array<string, string>, ecole: string}
 */
final class FusionnerBrouillons
{
    /** Sur la fiche qui reste. */
    public const FAIT = 'fusionner';

    public const ANNULE = 'annuler_fusion';

    /** Sur la fiche rangée, puis ressortie. */
    public const RANGEE = 'ranger_fusion';

    public const SORTIE = 'sortir_fusion';

    public const GESTES = [self::FAIT, self::ANNULE, self::RANGEE, self::SORTIE];

    /** Ce qui parle du lieu sans être un renseignement de sa page : cela suit toujours. */
    private const SUIVENT = ['school_reports', 'field_submissions', 'public_requests', 'campus_aliases'];

    public function __construct(private readonly BlocagesDeSite $blocages, private readonly ComparerFiches $comparer) {}

    /** @param array<array-key, mixed> $choix par renseignement : « reste » ou « range » */
    public function handle(User $acteur, string $range, string $reste, string $preuve, array $choix, string $motif): void
    {
        DB::transaction(function () use ($acteur, $range, $reste, $preuve, $choix, $motif): void {
            [$acteur, $a, $b] = $this->verrouiller($acteur, $range, $reste);
            $this->refuser($this->blocages->fusion($a, $b));
            $comparaison = $this->comparer->handle($a, $b, true);
            if (! hash_equals($comparaison['preuve'], $preuve)) {
                throw ValidationException::withMessages(['fusion' => 'L’une des deux fiches a changé pendant ta lecture : relis la comparaison.']);
            }
            $retenues = $this->retenues($comparaison['lignes'], $choix);
            $seul = $a->institution_id !== $b->institution_id && Campus::query()->where('institution_id', $a->institution_id)->whereKeyNot($a->id)->doesntExist();
            $note = ['range' => $a->id, 'reste' => $b->id, 'ecole_rangee' => $seul ? $a->institution_id : null, 'noms' => [self::nommer($a), self::nommer($b)],
                // L'historique se lit sans le droit de voir un numéro privé.
                'choix' => $this->raconter($this->comparer->handle($a, $b)['lignes'], $choix)] + $this->ecrire($a, $b, $retenues);
            $a->forceFill(['page_version' => $a->page_version + 1])->save();
            $a->delete();
            if ($seul) {
                $a->institution->delete();
            }
            $b->refresh()->forceFill(['page_version' => $b->page_version + 1])->save();
            $note += ['empreintes' => SuiviDuLieu::empreintes($b->id), 'rangee' => SuiviDuLieu::empreintes($a->id), 'ecole' => $this->empreinteEcole($b->institution_id)];
            $this->noter($acteur, $b, self::FAIT, $motif, $note);
            $this->noter($acteur, $a, self::RANGEE, $motif, ['reste' => $b->id, 'noms' => $note['noms'], 'choix' => []]);
        }, 3);
    }

    public function annuler(User $acteur, string $reste, int $version, string $motif): void
    {
        $fait = $this->dernier($reste);
        abort_if($fait === null, 409);
        DB::transaction(function () use ($acteur, $reste, $version, $motif, $fait): void {
            [$acteur, $a, $b] = $this->verrouiller($acteur, $fait['note']['range'], $reste, rangee: true);
            abort_unless($b->page_version === $version && $this->dernier($reste)['decision'] === $fait['decision'], 409);
            $this->refuser($this->empechements($b, $fait));
            $note = $fait['note'];
            foreach (array_reverse($note['echanges']) as [$table, $colonne, $deA, $deB, $chezA, $chezB]) {
                $this->echanger($table, $colonne, $deB, $deA, $chezA, $chezB);
            }
            foreach ($note['deplacees'] as $table => $ids) {
                DB::table($table)->whereIn('id', $ids)->update(['campus_id' => $a->id]);
            }
            foreach ($note['champs'] as $table => $lignes) {
                foreach ($lignes as $id => $avant) {
                    DB::table($table)->where('id', $id)->update($avant);
                }
            }
            DB::table('campus_cycles')->whereIn('id', $note['crees'])->delete();
            DB::table('campus_aliases')->whereIn('id', $note['alias'])->delete();
            if ($note['ecole_rangee'] !== null) {
                Institution::withTrashed()->findOrFail($note['ecole_rangee'])->restore();
            }
            $a->forceFill(['page_version' => $a->page_version + 1])->restore();
            $b->refresh()->forceFill(['page_version' => $b->page_version + 1])->save();
            $this->noter($acteur, $b, self::ANNULE, $motif, ['noms' => $note['noms'], 'choix' => []]);
            $this->noter($acteur, $a, self::SORTIE, $motif, ['noms' => $note['noms'], 'choix' => []]);
        }, 3);
    }

    /**
     * La fusion que l'on peut encore vouloir annuler, et ce qui l'empêche.
     *
     * @return array{nom: string, le: Carbon, empechements: list<string>}|null
     */
    public function retour(Campus $site): ?array
    {
        $fait = $this->dernier($site->id);

        return $fait === null ? null : ['nom' => $fait['note']['noms'][0], 'le' => $fait['le'], 'empechements' => $this->empechements($site, $fait)];
    }

    /** La fiche qui reste, quand celle-ci a été rangée : une ancienne adresse d'administration y mène. */
    public static function suite(string $site): ?string
    {
        $vues = [];
        while (! in_array($site, $vues, true)) {
            $vues[] = $site;
            if (Campus::query()->whereKey($site)->exists()) {
                return count($vues) === 1 ? null : $site;
            }
            $ligne = DB::table('publication_decisions')->where('campus_id', $site)->orderByDesc('id')->first();
            $site = $ligne?->action === self::RANGEE ? (string) (self::ouvrir($ligne->private_snapshot)['reste'] ?? '') : '';
            if ($site === '') {
                return null;
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $choix */
    public function consequence(Campus $range, Campus $reste, array $choix, bool $prive): Consequence
    {
        $lignes = $this->comparer->handle($range, $reste, $prive)['lignes'];
        $gains = self::gains([$range->id, $reste->id]);
        $releves = SchoolReport::query()->where('campus_id', $range->id)->count();

        return new Consequence(
            'Ranger une fiche avec l’autre ?',
            '« '.self::nommer($reste).' » reste. « '.self::nommer($range).' » est rangée : elle quitte les listes, sans être effacée.',
            ['Fiche qui reste' => self::nommer($reste), 'Fiche rangée' => self::nommer($range)],
            'Confirmer la fusion',
            array_values(array_filter([
                ...$this->raconter($lignes, $choix),
                ...array_map(fn (array $une): string => 'Ajouté : '.$une['champ'].' · '.$une['range']['texte'].'.', array_values(array_filter($lignes, fn (array $une): bool => $une['etat'] === 'range' && $une['reste'] === null))),
                ...array_map(fn (array $une): string => 'Pas repris : '.$une['champ'].', '.$une['note'].'.', array_values(array_filter($lignes, fn (array $une): bool => $une['etat'] === 'laisse'))),
                $releves > 0 ? Enseignement::nombre($releves, 'relevé ou signalement suit', 'relevés ou signalements suivent').' la fiche qui reste.' : null,
                match (true) {
                    $range->public_number === null => null,
                    default => 'Le nº '.$range->public_number.' ne servira plus : son ancienne adresse mènera au nº '.$reste->public_number.', dès que cette page sera en ligne.',
                },
                $gains === [] ? 'Aucun gain ni versement ne bouge.' : self::direGains($gains).' La fusion n’y change rien : ouvre la paie des relais si le même travail a été compté deux fois.',
                'Rien ne paraît en ligne : la fiche qui reste est toujours un brouillon.',
                'Tu pourras l’annuler tant que rien de nouveau n’arrive sur la fiche qui reste.',
            ])),
        );
    }

    public function consequenceRetour(Campus $reste): Consequence
    {
        $nom = $this->dernier($reste->id)['note']['noms'][0] ?? '';

        return new Consequence(
            'Annuler cette fusion ?',
            '« '.$nom.' » redevient une fiche à part, avec ce qu’elle disait. Celle-ci retrouve ce qu’elle disait avant.',
            ['Fiche qui ressort' => $nom, 'Fiche ouverte' => self::nommer($reste)],
            'Confirmer le retour',
            ['Les relevés, les messages, les photos et les formations retournent d’où ils venaient.', 'Les gains et les versements des relais ne bougent pas.', 'Les deux gestes restent dans l’historique.'],
            renoncer: 'Garder la fusion',
        );
    }

    /**
     * Les gains des relevés de ces fiches, relus et jamais écrits.
     *
     * @param  list<string>  $sites
     * @return list<int>
     */
    public static function gains(array $sites): array
    {
        return array_values(RelayPayoutCredit::query()->actifs()->where('kind', 'releve')
            ->whereIn('source_id', SchoolReport::query()->whereIn('campus_id', $sites)->select('id'))->orderBy('id')->pluck('amount_xaf')->all());
    }

    /** @param list<int> $gains */
    public static function direGains(array $gains): string
    {
        return Enseignement::nombre(count($gains), 'gain est compté', 'gains sont comptés').' pour les relevés de ces fiches : '.implode(' et ', array_map(fn (int $montant): string => number_format($montant, 0, ',', ' ').' FCFA', $gains)).'.';
    }

    public static function nommer(Campus $site): string
    {
        return $site->institution->name.' · '.$site->nomEtVille().($site->public_number ? ', nº '.$site->public_number : '');
    }

    /**
     * Le même ordre que pour déplacer un lieu : le compte, les créations, les écoles, les lieux.
     *
     * @return array{User, Campus, Campus}
     */
    private function verrouiller(User $acteur, string $range, string $reste, bool $rangee = false): array
    {
        $acteur = User::query()->sharedLock()->findOrFail($acteur->id);
        abort_unless($acteur->peutEnInterne('decider') && $acteur->peutEnInterne('publier'), 403);
        ReconnaitreEcole::attendreSonTour();
        $ecoles = Campus::withTrashed()->whereKey([$range, $reste])->pluck('institution_id')->unique()->sort()->values()->all();
        $verrouillees = Institution::withTrashed()->whereKey($ecoles)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $lieux = Campus::withTrashed()->whereKey([$range, $reste])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($range !== $reste && $lieux->count() === 2, 404);
        [$a, $b] = [$lieux[$range], $lieux[$reste]];
        // Déjà rangée, ou déjà ressortie : le même geste ne rejoue pas.
        abort_unless($a->trashed() === $rangee && ! $b->trashed() && $verrouillees->has($a->institution_id) && $verrouillees->has($b->institution_id), 409);
        foreach ([$a, $b] as $lieu) {
            $lieu->setRelation('institution', $verrouillees[$lieu->institution_id]);
        }

        return [$acteur, $a, $b];
    }

    /**
     * @param  list<Ligne>  $lignes
     * @param  array<array-key, mixed>  $choix
     * @return list<Ligne> ce que la fiche rangée donne à l'autre
     */
    private function retenues(array $lignes, array $choix): array
    {
        $manquent = array_filter($lignes, fn (array $une): bool => $une['etat'] === 'choix' && ! in_array($choix[$une['cle']] ?? null, ['reste', 'range'], true));
        if ($manquent !== []) {
            throw ValidationException::withMessages(['fusion' => 'Choisis encore : '.implode(', ', array_column($manquent, 'champ')).'.']
                + array_fill_keys(array_map(fn (array $une): string => 'choix.'.$une['cle'], $manquent), 'Choisis ce qu’il faut garder.'));
        }

        return array_values(array_filter($lignes, fn (array $une): bool => $une['etat'] === 'range' || ($une['etat'] === 'choix' && $choix[$une['cle']] === 'range')));
    }

    /**
     * @param  list<Ligne>  $lignes
     * @param  array<array-key, mixed>  $choix
     * @return list<string>
     */
    private function raconter(array $lignes, array $choix): array
    {
        return array_values(array_map(function (array $une) use ($choix): string {
            [$garde, $ecarte] = ($choix[$une['cle']] ?? null) === 'range' ? [$une['range'], $une['reste']] : [$une['reste'], $une['range']];

            return $une['champ'].' : '.($garde['texte'] === $ecarte['texte'] ? 'ce que dit la fiche '.($garde === $une['range'] ? 'rangée' : 'qui reste').' est gardé.'
                : '« '.$garde['texte'].' » est gardé, « '.$ecarte['texte'].' » est écarté.');
        }, array_filter($lignes, fn (array $une): bool => $une['etat'] === 'choix')));
    }

    /**
     * @param  list<Ligne>  $retenues
     * @return array{champs: array<string, array<string, array<string, mixed>>>, deplacees: array<string, list<string>>, echanges: list<array{string, string, string, string, string, string}>, crees: list<string>, alias: list<string>}
     */
    private function ecrire(Campus $a, Campus $b, array $retenues): array
    {
        $note = ['champs' => [], 'deplacees' => [], 'echanges' => [], 'crees' => [], 'alias' => []];
        $changer = function (string $table, string $id, array $valeurs) use (&$note): void {
            $avant = (array) DB::table($table)->where('id', $id)->first(array_keys($valeurs));
            $note['champs'][$table][$id] = ($note['champs'][$table][$id] ?? []) + $avant;
            DB::table($table)->where('id', $id)->update($valeurs);
        };
        $faits = $b->facts ?? [];
        // Les niveaux d'abord : une formation ne se range que sous un niveau.
        foreach ($retenues as $une) {
            $quoi = $une['ecrire'];
            if (isset($quoi['valeurs'])) {
                $changer($quoi['table'], $quoi['table'] === 'campuses' ? $b->id : $b->institution_id, $quoi['valeurs']);
            } elseif (isset($quoi['fait'])) {
                $faits = [...array_values(array_filter($faits, fn (array $fait): bool => ContenuRubrique::cleEquipement($fait) !== $quoi['equipement'])), $quoi['fait']];
            } elseif (isset($quoi['cycle'])) {
                $niveau = DB::table('campus_cycles')->where('campus_id', $b->id)->where('cycle', $quoi['cycle'])->value('id');
                if ($niveau === null) {
                    $note['crees'][] = $this->creerNiveau($b, $quoi['cycle'], $quoi['retire']);
                } else {
                    $changer('campus_cycles', $niveau, ['retired_at' => $quoi['retire']]);
                }
            }
        }
        if ($faits !== ($b->facts ?? [])) {
            $changer('campuses', $b->id, ['facts' => json_encode($faits, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        }
        $venues = self::origines($a, $retenues);
        if ($venues !== []) {
            // Écrites comme le modèle les chiffre ; l'annulation rend le texte d'avant, à la lettre.
            $changer('campuses', $b->id, ['provenance_notes' => (new Campus)->forceFill(['provenance_notes' => [...($b->provenance_notes ?? []), ...$venues]])->getAttributes()['provenance_notes']]);
        }
        foreach ($retenues as $une) {
            if (! isset($une['ecrire']['echange'])) {
                continue;
            }
            [$table, $colonne, $deA, $deB] = $une['ecrire']['echange'];
            [$chezA, $chezB] = $colonne === 'institution_id' ? [$a->institution_id, $b->institution_id] : [$a->id, $b->id];
            if ($deB !== null) {
                // Celle qui n'est pas gardée prend la place de l'autre : rien n'est effacé.
                $this->echanger($table, $colonne, $deA, $deB, $chezA, $chezB);
                $note['echanges'][] = [$table, $colonne, $deA, $deB, $chezA, $chezB];

                continue;
            }
            if ($table === 'campus_programs' && DB::table($table)->where('campus_id', $b->id)->where('public_code', DB::table($table)->where('id', $deA)->value('public_code'))->exists()) {
                $changer($table, $deA, ['public_code' => Str::lower(Str::random(16))]);
            }
            if ($colonne === 'institution_id') {
                $changer($table, $deA, [$colonne => $chezB]);

                continue;
            }
            DB::table($table)->where('id', $deA)->update([$colonne => $chezB]);
            $note['deplacees'][$table][] = $deA;
        }
        foreach (self::SUIVENT as $table) {
            $ids = array_values(DB::table($table)->where('campus_id', $a->id)->orderBy('id')->pluck('id')->all());
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->update(['campus_id' => $b->id]);
                $note['deplacees'][$table] = $ids;
            }
        }
        foreach ($a->public_number === null ? [] : [(string) $a->public_number, $a->public_slug.'-'.$a->public_number] as $chemin) {
            $id = hash('sha256', $chemin);
            DB::table('campus_aliases')->insert(['id' => $id, 'kind' => 'numerotee', 'address_path' => $chemin, 'campus_id' => $b->id]);
            $note['alias'][] = $id;
        }

        return $note;
    }

    /**
     * D'où vient la fiche rangée, sous son nom et avec ce qui en est repris. Une note déjà venue d'une autre fiche passe telle quelle.
     *
     * La source et la date de la page qui reste ne changent pas : elles décident de ce que les familles lisent.
     *
     * @param  list<Ligne>  $retenues
     * @return list<array<string, mixed>>
     */
    private static function origines(Campus $a, array $retenues): array
    {
        $siennes = MotsDuDossier::notesPropres($a)->all();
        $repris = array_column($retenues, 'champ');
        if ($siennes === [] && ($repris !== [] || MotsDuDossier::origineNotee($a))) {
            $siennes = [array_filter(['origin' => $a->profile_source, 'source_date' => $a->profile_declared_on])];
        }

        return [
            ...array_values(array_filter($a->provenance_notes ?? [], fn (array $note): bool => isset($note['fiche']))),
            ...array_map(fn (array $note): array => $note + array_filter(['fiche_origine' => $a->origin]) + ['fiche' => self::nommer($a), 'repris' => $repris], $siennes),
        ];
    }

    private function creerNiveau(Campus $site, string $cycle, ?string $retire): string
    {
        $id = (string) Str::uuid7();
        DB::table('campus_cycles')->insert(['id' => $id, 'campus_id' => $site->id, 'cycle' => $cycle, 'retired_at' => $retire, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Deux lignes échangent leur place. La base n'en accepte jamais deux pareilles au même endroit, même un instant : l'une attend à part. */
    private function echanger(string $table, string $colonne, string $deA, string $deB, string $chezA, string $chezB): void
    {
        $attente = $table === 'campus_media' ? 'retired_at' : 'public_code';
        $avant = DB::table($table)->where('id', $deA)->value($attente);
        DB::table($table)->where('id', $deA)->update([$attente => $attente === 'retired_at' ? now() : Str::lower(Str::random(32))]);
        DB::table($table)->where('id', $deB)->update([$colonne => $chezA]);
        DB::table($table)->where('id', $deA)->update([$colonne => $chezB, $attente => $avant]);
    }

    /**
     * @param  array{decision: int, le: Carbon, version: int, note: Note}  $fait
     * @return list<string>
     */
    private function empechements(Campus $site, array $fait): array
    {
        $note = $fait['note'];
        $nouveau = [...SuiviDuLieu::nouveau($site->id, $note['empreintes']), ...array_map(fn (string $quoi): string => $quoi.' sur la fiche rangée', SuiviDuLieu::nouveau($note['range'], $note['rangee']))];
        if ($this->empreinteEcole($site->institution_id) !== $note['ecole']) {
            $nouveau[] = 'le nom ou une information de l’école a changé';
        }
        if ($nouveau === [] && $site->page_version !== $fait['version']) {
            $nouveau[] = 'la fiche a changé';
        }

        return [...($nouveau === [] ? [] : ['Depuis la fusion, '.implode(', ', $nouveau).'. Elle ne s’annule plus.']), ...$this->blocages->retourDeFusion($site)];
    }

    private function empreinteEcole(string $ecole): string
    {
        return hash('sha256', json_encode([DB::table('institutions')->where('id', $ecole)->first(['name', 'kind', 'acronym', 'founded_year', 'website_url', 'facebook_url', 'facebook_public']),
            DB::table('campus_media')->where('institution_id', $ecole)->orderBy('id')->get(['id', 'retired_at'])], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $note */
    private function noter(User $acteur, Campus $site, string $action, string $motif, array $note): void
    {
        DB::table('publication_decisions')->insert(['campus_id' => $site->id, 'actor_id' => $acteur->id, 'action' => $action, 'reason' => encrypt($motif),
            'private_snapshot' => encrypt($note), 'version' => $site->page_version, 'created_at' => now()]);
        activity('ecoles')->performedOn($site)->causedBy($acteur)->event($action)->withProperties(['version' => $site->page_version])
            ->log(['fusionner' => 'Fiche réunie avec une autre', 'annuler_fusion' => 'Fusion annulée', 'ranger_fusion' => 'Fiche rangée avec une autre', 'sortir_fusion' => 'Fiche ressortie'][$action]);
    }

    /** @return array{decision: int, le: Carbon, version: int, note: Note}|null */
    private function dernier(string $site): ?array
    {
        $ligne = DB::table('publication_decisions')->where('campus_id', $site)->orderByDesc('id')->first();
        $note = $ligne?->action === self::FAIT ? self::ouvrir($ligne->private_snapshot) : null;

        return $note === null ? null : ['decision' => (int) $ligne->id, 'le' => Carbon::parse($ligne->created_at), 'version' => (int) $ligne->version, 'note' => $note];
    }

    private static function ouvrir(string $chiffre): mixed
    {
        try {
            return decrypt($chiffre);
        } catch (DecryptException) {
            return null;
        }
    }

    /** @param list<string> $raisons */
    private function refuser(array $raisons): void
    {
        if ($raisons !== []) {
            throw ValidationException::withMessages(['fusion' => $raisons]);
        }
    }
}
