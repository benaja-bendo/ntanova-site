<?php

namespace App\Actions\Formations;

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\CampusPublicationProposal;
use App\Support\Enseignement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Construit la version à relire sans jamais accepter de numéro de site, de tarif ou de code public saisi. */
final class ContenuFormation
{
    /** Les noms lus à l'écran, repris tels quels dans les erreurs. */
    public const NOMS = [
        'cycle' => '« Niveau de la formation »', 'titre' => '« Nom de la formation »', 'diplome' => '« Diplôme »', 'serie' => '« Série »', 'domaine' => '« Domaine »', 'duree' => '« Durée »', 'unite' => '« Unité »',
        'rythmes' => '« Quand ont lieu les cours ? »', 'rythmes.*' => '« Quand ont lieu les cours ? »', 'admission' => '« Niveau d’admission »', 'selection' => '« Mode de sélection »',
        'emetteur' => '« Organisme qui délivre le diplôme »', 'groupe' => '« Nom du groupe »', 'etat' => '« Places »', 'debut' => '« Date de début »', 'fin' => '« Date de fin »',
        'seances.*.jour' => '« Quels jours »', 'seances.*.debut' => '« De »', 'seances.*.fin' => '« À »', 'date' => '« Date du renseignement »', 'motif' => '« Pourquoi »',
        'source_origin' => '« Origine »', 'source_reference' => '« Référence »',
        'manque' => '« Quel renseignement manque ? »', 'origine' => '« D’où vient la demande ? »', 'question' => '« Question à poser à l’établissement »', 'suivi' => '« Quand reprendre contact ? »',
    ];

    private const CHAMPS = ['cycle', 'title', 'diploma', 'track', 'domain', 'domain_name', 'duration', 'duration_unit',
        'schedules', 'sessions', 'admission_level', 'selection', 'diploma_issuer', 'details_declared_on', 'public_code'];

    /** Ce que la page publique retient de chaque origine : dit par l'école, vu sur place, ou recherché par NTanova. */
    private const SOURCES = ['relais' => 'terrain', 'fondateur' => 'administration', 'signalement' => 'administration', 'institutionnel' => 'administration'];

    public static function jour(): string
    {
        return now('Africa/Brazzaville')->toDateString();
    }

    /** @return array<string,string> */
    public static function domaines(?CampusProgram $formation): array
    {
        $domaines = DB::table('education_domains')->orderBy('name')->pluck('name', 'slug')->all();
        if ($formation?->domain && $formation->domain_name) {
            $domaines[$formation->domain] ??= $formation->domain_name;
        }

        return $domaines;
    }

    /** @return array<string,mixed>|null */
    public static function groupe(?CampusProgram $formation, ?string $code): ?array
    {
        if ($code === null) {
            return null;
        }
        $groupe = collect($formation?->sessions)->first(fn ($g) => $g['code'] === $code);
        abort_unless($groupe !== null, 404);

        return $groupe;
    }

    /** @return array<string,mixed> */
    public static function edition(?CampusProgram $formation): array
    {
        if (! $formation) {
            return [];
        }

        return collect(self::CHAMPS)->mapWithKeys(fn (string $champ) => [$champ => $formation->getAttribute($champ)])->all();
    }

    /**
     * La source que le fondateur note avant de publier seul : d'où, quand, et une référence gardée en privé.
     *
     * @param  array<string,mixed>  $champs
     * @return array{source_origin:string,source_reference:string,source_date:string}
     */
    public function provenance(array $champs): array
    {
        $source = Validator::make($champs, [
            'source_origin' => ['required', Rule::in(array_keys(CampusPublicationProposal::ORIGINES))],
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::jour()],
            'source_reference' => 'required|string|min:3|max:400',
        ], [
            'source_origin.*' => 'Il manque l’origine de ce renseignement.',
            'date.required' => 'Il manque la date de ce renseignement.',
            'date.before_or_equal' => 'La date du renseignement ne peut pas être dans le futur.',
            'source_reference.*' => 'Il manque une référence pour retrouver cette source, par exemple « Appel avec le responsable ».',
        ], self::NOMS)->validate();

        return ['source_origin' => $source['source_origin'], 'source_reference' => Str::squish($source['source_reference']), 'source_date' => $source['date']];
    }

    /** @param array<string,mixed>|null $provenance */
    public static function source(?array $provenance): string
    {
        return self::SOURCES[$provenance['source_origin'] ?? ''] ?? 'assistee';
    }

    /**
     * @param  array<string,mixed>  $champs
     * @param  array<string,mixed>|null  $provenance  Quand le fondateur publie seul, un groupe garde sa propre origine.
     * @return array<string,mixed>
     */
    public function preparer(Campus $site, string $operation, ?CampusProgram $formation, ?string $code, array $champs, ?array $provenance = null): array
    {
        $source = Validator::make($champs, [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.self::jour()],
            'revoir' => ['nullable', 'date_format:Y-m-d', 'after:'.self::jour()],
            'prix' => 'prohibited', 'application_fee_xaf' => 'prohibited', 'public_code' => 'prohibited',
        ], [
            'prix.prohibited' => 'Un tarif ne se publie pas ici : il demande l’accord daté de l’école.',
            'application_fee_xaf.prohibited' => 'Un tarif ne se publie pas ici : il demande l’accord daté de l’école.',
            'date.required' => 'Il manque la date à laquelle l’établissement a donné ce renseignement.',
            'date.before_or_equal' => 'La date du renseignement ne peut pas être dans le futur.',
            'revoir.date_format' => 'La date de prochaine vérification n’a pas la forme attendue.',
            'revoir.after' => 'La prochaine vérification doit venir après aujourd’hui.',
        ], self::NOMS)->validate();

        $avant = self::edition($formation);
        $apres = $avant;
        $motif = null;
        $groupe = self::groupe($formation, $code);
        if (in_array($operation, ['retirer', 'retirer_groupe'], true)) {
            $motif = Validator::make($champs, ['motif' => 'required|string|max:400'], ['motif.required' => 'Il manque la raison du retrait.'], self::NOMS)->validate()['motif'];
            if ($groupe) {
                $apres['sessions'] = array_values(array_filter($avant['sessions'], fn ($g) => $g['code'] !== $code));
            } else {
                $apres = [];
            }
        } elseif (in_array($operation, ['creer', 'corriger'], true)) {
            $apres = $this->formation($site, $formation, $champs);
            if ($avant && Arr::except($avant, 'details_declared_on') === Arr::except($apres, 'details_declared_on')) {
                throw ValidationException::withMessages(['titre' => 'Ces renseignements figurent déjà sur la page.']);
            }
        } else {
            $nouveau = $this->session($champs, $code) + ($provenance === null ? [] : ['source' => self::source($provenance)]);
            if ($groupe) {
                $apres['sessions'] = array_map(fn ($g) => $g['code'] === $code ? $nouveau : $g, $avant['sessions']);
            } else {
                $apres['sessions'][] = $nouveau;
            }
        }

        return ['avant' => $avant, 'apres' => $apres, 'motif' => $motif, 'date' => $source['date'], 'revoir' => $source['revoir'] ?? null];
    }

    /** @param array<string,mixed> $champs
     * @return array<string,mixed>
     */
    private function formation(Campus $site, ?CampusProgram $formation, array $champs): array
    {
        $domaines = self::domaines($formation);
        $cycles = $site->cycles()->actifs()->pluck('cycle')->all();
        $champs = Validator::make($champs, [
            'cycle' => ['required', Rule::in($cycles)],
            'titre' => 'required|string|max:160',
            'diplome' => ['nullable', Rule::in(array_keys(Enseignement::DIPLOMES))],
            'serie' => 'nullable|string|max:20',
            'domaine' => ['nullable', Rule::in(array_keys($domaines))],
            'duree' => ['nullable', 'required_with:unite', 'numeric', 'decimal:0,2', 'between:0.01,9999.99'],
            'unite' => 'nullable|required_with:duree|in:mois,annee',
            'rythmes' => 'nullable|array|list|max:5',
            'rythmes.*' => ['string', 'distinct:strict', Rule::in(array_keys(Enseignement::RYTHMES))],
            'admission' => 'nullable|string|max:80',
            'selection' => ['nullable', Rule::in(array_keys(Enseignement::SELECTION))],
            'emetteur' => 'nullable|string|max:120',
            'date' => 'required|string',
        ], [
            'cycle.required' => 'Il manque le niveau de la formation.',
            'cycle.in' => 'Ce niveau n’est pas proposé sur ce site.',
            'titre.required' => 'Il manque le nom de la formation.',
            'duree.required_with' => 'Il manque la durée : le nombre de mois ou d’années.',
            'unite.required_with' => 'Il manque l’unité de la durée : mois ou années.',
        ], self::NOMS)->validate();
        $apres = [
            'cycle' => $champs['cycle'], 'title' => Str::squish($champs['titre']), 'diploma' => $champs['diplome'] ?? null,
            'track' => $champs['serie'] ?? null, 'domain' => $champs['domaine'] ?? null, 'domain_name' => $domaines[$champs['domaine'] ?? ''] ?? null,
            'duration' => isset($champs['duree']) ? (float) $champs['duree'] : null, 'duration_unit' => $champs['unite'] ?? null,
            'schedules' => array_values(array_intersect(array_keys(Enseignement::RYTHMES), $champs['rythmes'] ?? [])),
            'sessions' => $formation->sessions ?? [], 'admission_level' => $champs['admission'] ?? null, 'selection' => $champs['selection'] ?? null,
            'diploma_issuer' => $champs['emetteur'] ?? null,
            'details_declared_on' => $formation?->application_fee_xaf !== null ? $formation->details_declared_on : $champs['date'],
            'public_code' => $formation->public_code ?? Str::lower(Str::random(16)),
        ];
        if ($formation) {
            $this->verifierFrais($formation, $apres);
        }

        return $apres;
    }

    /**
     * Pose sur la formation ce qui a été relu. La page dit « d'après… » à côté de la date :
     * l'origine ne change qu'avec elle, jamais pour un simple groupe.
     *
     * @param  array<string,mixed>  $contenu
     */
    public static function poser(CampusProgram $formation, string $operation, array $contenu, string $source): CampusProgram
    {
        $formation->fill($contenu['apres']);
        $dit = $contenu['apres']['details_declared_on'] ?? null;
        if (in_array($operation, ['creer', 'corriger'], true) && $dit !== null && $dit === ($contenu['date'] ?? null)) {
            $formation->source = $source;
        }

        return $formation;
    }

    /** @param array<string,mixed> $apres */
    public function verifierDoublon(Campus $site, array $apres): void
    {
        if (self::homonymes($site, $apres)->where('diploma', $apres['diploma'])->exists()) {
            throw ValidationException::withMessages(['titre' => 'Une formation avec ce nom, ce niveau et ce diplôme existe déjà au catalogue de ce site.']);
        }
    }

    /**
     * Même nom et même niveau, mais un seul des deux diplômes est connu : sans doute la même formation.
     *
     * @param  array<string,mixed>  $apres
     * @return Collection<int,CampusProgram>
     */
    public static function proches(Campus $site, array $apres): Collection
    {
        return self::homonymes($site, $apres)->whereNull('diploma', not: $apres['diploma'] === null)->orderBy('id')->get();
    }

    /** @param array<string,mixed> $apres
     * @return HasMany<CampusProgram,Campus>
     */
    private static function homonymes(Campus $site, array $apres): HasMany
    {
        return $site->programs()->actifs()->where('cycle', $apres['cycle'])->whereRaw('lower(title) = lower(?)', [$apres['title']]);
    }

    /** Une ancienne grille conserve sa référence au cycle, même après son retrait.
     * @param  array<string,mixed>  $apres
     */
    public function verifierFrais(CampusProgram $formation, array $apres): void
    {
        $frais = CampusFee::query()->where('program_id', $formation->id);
        $sensibles = ['cycle', 'title', 'duration', 'duration_unit', 'diploma', 'track', 'admission_level', 'selection', 'diploma_issuer'];
        if (isset($apres['duration'])) {
            $apres['duration'] = (float) $apres['duration'];
        }
        $modifie = Arr::only(self::edition($formation), $sensibles) !== Arr::only($apres, $sensibles);
        if (($formation->cycle !== $apres['cycle'] && $frais->exists())
            || ($modifie && ($formation->application_fee_xaf !== null || $frais->whereNull('retired_at')->exists()))) {
            throw ValidationException::withMessages(['titre' => 'Cette formation a un tarif lié : elle ne se corrige pas ainsi. Il faut la retirer, proposer la nouvelle, puis confirmer ses frais.']);
        }
    }

    /**
     * « Mardi et jeudi, de 18 h à 20 h » devient une séance par jour. Ce qui manque se dit ici, près des heures ; tout le reste
     * est contrôlé par session(), comme pour des séances écrites une à une.
     *
     * @param  list<array<mixed>>  $plages
     * @return list<array{jour:string,debut:string,fin:string}>
     */
    public static function seances(array $plages): array
    {
        $seances = $erreurs = [];
        foreach ($plages as $i => $plage) {
            $jours = array_filter((array) ($plage['jours'] ?? []), is_string(...));
            [$debut, $fin] = array_map(fn (string $champ): string => is_string($plage[$champ] ?? null) ? $plage[$champ] : '', ['debut', 'fin']);
            if ($jours === [] && $debut === '' && $fin === '') {
                continue;
            }
            $juste = fn (string $heure): bool => preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $heure) === 1;
            $erreur = match (true) {
                $jours === [] => ['jours', 'Il manque au moins un jour.'],
                $debut === '' && $fin === '' => ['fin', 'Il manque l’heure de début et l’heure de fin.'],
                ! $juste($debut) => ['fin', 'Il manque l’heure de début.'],
                ! $juste($fin) => ['fin', 'Il manque l’heure de fin.'],
                $fin <= $debut => ['fin', 'La fin ('.Enseignement::heure($fin).') doit venir après le début ('.Enseignement::heure($debut).').'],
                default => null,
            };
            if ($erreur !== null) {
                $erreurs["plages.$i.$erreur[0]"] = $erreur[1];
            }
            foreach ($jours as $jour) {
                $seances[] = compact('jour', 'debut', 'fin');
            }
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages($erreurs);
        }

        return $seances;
    }

    /** @param array<string,mixed> $champs
     * @return array<string,mixed>
     */
    private function session(array $champs, ?string $code): array
    {
        $donnees = Validator::make($champs, [
            'groupe' => 'required|string|max:100', 'etat' => 'required|in:inconnu,complet',
            'debut' => 'nullable|date_format:Y-m-d', 'fin' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.self::jour()],
            'seances' => 'nullable|array|list|max:21',
            'seances.*' => 'array:jour,debut,fin',
            'seances.*.jour' => 'nullable|integer|between:1,7',
            'seances.*.debut' => 'nullable|date_format:H:i', 'seances.*.fin' => 'nullable|date_format:H:i',
            'date' => 'required|string',
        ], [
            'groupe.required' => 'Il manque le nom du groupe.',
            'fin.after_or_equal' => 'Cette date de fin est déjà passée. Un groupe terminé se retire de la page.',
            'seances.*.jour.between' => 'Il manque un jour de la semaine.',
        ], self::NOMS)->validate();
        if (isset($donnees['debut'],$donnees['fin']) && $donnees['debut'] > $donnees['fin']) {
            throw ValidationException::withMessages(['fin' => 'La fin du groupe doit suivre sa date de début.']);
        }
        $creneaux = [];
        foreach ($donnees['seances'] ?? [] as $i => $ligne) {
            if (! array_filter($ligne, fn ($v) => filled($v))) {
                continue;
            }
            if (! isset($ligne['jour'],$ligne['debut'],$ligne['fin']) || $ligne['fin'] <= $ligne['debut']) {
                throw ValidationException::withMessages(["seances.$i" => 'Pour chaque cours, il faut un jour, une heure de début et une heure de fin plus tardive.']);
            }
            $jour = (int) $ligne['jour'];
            foreach ($creneaux as $precedent) {
                if ($precedent['day'] === $jour && $ligne['debut'] < $precedent['end'] && $ligne['fin'] > $precedent['start']) {
                    throw ValidationException::withMessages(["seances.$i" => 'Deux cours se chevauchent le même jour.']);
                }
            }
            $creneaux[] = ['day' => $jour, 'start' => $ligne['debut'], 'end' => $ligne['fin']];
        }
        usort($creneaux, fn ($a, $b) => [$a['day'], $a['start']] <=> [$b['day'], $b['start']]);

        return [
            'code' => $code ?? Str::lower(Str::random(16)), 'title' => Str::squish($donnees['groupe']),
            'starts_on' => $donnees['debut'] ?? null, 'ends_on' => $donnees['fin'] ?? null, 'slots' => $creneaux,
            'checked_on' => $donnees['date'], 'full' => $donnees['etat'] === 'complet',
        ];
    }
}
