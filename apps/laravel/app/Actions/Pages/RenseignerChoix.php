<?php

namespace App\Actions\Pages;

use App\Models\CampusFee;
use App\Models\CampusProgram;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Ce que la page sait du choix de la famille : ses places, ses frais, et ce qu'il reste à demander.
 * Rien n'est repris d'une autre classe, d'une autre formation ni d'un nom qui se ressemble.
 */
final class RenseignerChoix
{
    /**
     * @param  array<string,mixed>  $offres  ce que donne OffresPubliques
     * @param  string  $code  la classe ou le niveau demandé, « primaire-cm2 » ou « primaire »
     * @param  bool  $accordFrais  la direction publie ses frais en lignes : l'ancienne grille ne se montre plus
     * @return array{placesDuChoix:list<array<string,mixed>>,consigne:?string,fraisDuChoix:list<array<string,mixed>>,renvoiFrais:?array{phrase:?string,lien:string},questions:list<string>}
     */
    public static function lire(array $offres, string $code, bool $accordFrais): array
    {
        $formation = $offres['detail'];
        $classe = $formation || $offres['indisponible'] || blank($offres['classe']) ? null : $offres['classe'];
        $code = $classe === null ? '' : $code;
        $places = self::places($offres['capacites'], $code);
        $frais = self::frais($offres['frais'], $formation, $code);

        return [
            'placesDuChoix' => $places,
            'consigne' => $classe === null ? null : self::consigne($places, $code),
            'fraisDuChoix' => FraisPublics::grille($accordFrais ? $frais->take(0) : $frais, $offres['formations'], true),
            'renvoiFrais' => self::renvoiFrais($offres['frais'], $frais, $formation, $code, $accordFrais),
            'questions' => [
                ...match (true) {
                    $formation !== null => self::surLesGroupes($formation, $offres['groupe'], $offres['sessions'][$formation->public_code]),
                    $classe !== null => self::surLaClasse($classe, $code, $places),
                    default => [
                        ...(! $offres['cycles'] || $offres['formations']->isEmpty() ? ['Quelles classes sont proposées sur ce site cette année ?'] : []),
                        'Quels sont les jours et les heures des cours ?',
                    ],
                },
                ...self::surLesFrais($formation->title ?? $classe, $accordFrais || $offres['frais']->isNotEmpty(), $accordFrais ? $frais->take(0) : $frais),
                'Quand peut-on s’inscrire et quels documents faut-il apporter ?',
            ],
        ];
    }

    /** Les annonces de la classe ; à défaut, celles de tout son niveau, qui gardent alors leur nom. Un effectif n'est pas une place.
     * @param  list<array<string,mixed>>  $capacites
     * @return list<array<string,mixed>>
     */
    private static function places(array $capacites, string $code): array
    {
        // Une annonce de places a une date de fin ; un effectif n'en a pas.
        $annonces = collect($capacites)->whereNotNull('fin')
            ->groupBy(fn (array $annonce): string => RenseignementsPublics::codeClasse($annonce['cycle'], $annonce['classe']));
        $exactes = $annonces->has($code);

        return array_values(collect($annonces->get($exactes ? $code : Str::before($code, '-')))
            ->map(fn (array $annonce): array => ['exacte' => $exactes, 'complet' => $annonce['etat'] === RenseignementsPublics::PLACES['complet']] + $annonce)->all());
    }

    /** @param list<array<string,mixed>> $places */
    private static function consigne(array $places, string $code): string
    {
        return match (true) {
            self::complete($places) => 'Demandez si une place peut se libérer avant de vous déplacer.',
            $places !== [] => 'Confirmez la place et les conditions d’inscription avant de vous déplacer.',
            str_contains($code, '-') => 'Confirmez auprès de l’établissement que cette classe est ouverte cette année ainsi que les conditions d’inscription.',
            default => 'Demandez à l’établissement les classes ouvertes et les conditions d’entrée.',
        };
    }

    /** @param list<array<string,mixed>> $places */
    private static function complete(array $places): bool
    {
        return $places !== [] && collect($places)->every(fn (array $annonce): bool => $annonce['exacte'] && $annonce['complet']);
    }

    /** Le lien avec une formation est celui de la base, jamais un libellé semblable.
     * @param  Collection<int,CampusFee>  $frais
     * @return Collection<int,CampusFee>
     */
    private static function frais(Collection $frais, ?CampusProgram $formation, string $code): Collection
    {
        return $frais->filter(fn (CampusFee $tarif): bool => $formation
            ? $tarif->program_id === $formation->id
            : $code !== '' && $tarif->program_id === null && RenseignementsPublics::codeClasse($tarif->cycle, $tarif->level_label) === $code);
    }

    /**
     * Quand aucun prix n'appartient avec certitude au choix : dire pourquoi, puis où lire les autres.
     *
     * @param  Collection<int,CampusFee>  $tous
     * @param  Collection<int,CampusFee>  $siens
     * @return ?array{phrase:?string,lien:string}
     */
    private static function renvoiFrais(Collection $tous, Collection $siens, ?CampusProgram $formation, string $code, bool $accord): ?array
    {
        if ($accord) {
            return ['phrase' => 'L’établissement publie ses frais dans une seule liste, plus bas sur cette page.', 'lien' => 'Lire les frais publiés'];
        }
        if ($siens->isNotEmpty() || $tous->isEmpty()) {
            return null;
        }
        [$cycle, $precise] = [Str::before($code, '-'), str_contains($code, '-')];
        $duNiveau = $formation ? $tous->take(0) : $tous->whereNull('program_id')->where('cycle', $cycle);

        return match (true) {
            ! $precise && $duNiveau->isNotEmpty() => ['phrase' => null, 'lien' => 'Consulter les frais par classe'],
            $precise && $duNiveau->contains(fn (CampusFee $tarif): bool => RenseignementsPublics::codeClasse($cycle, $tarif->level_label) === $cycle) => [
                'phrase' => 'Un tarif est publié pour « '.FraisPublics::CYCLES[$cycle].' », sans préciser la classe. Confirmez qu’il s’applique ici.', 'lien' => 'Lire ce tarif',
            ],
            default => [
                'phrase' => 'Frais de scolarité de '.($formation ? 'cette formation' : ($precise ? 'cette classe' : 'ce niveau')).' à confirmer auprès de l’établissement.',
                'lien' => 'Voir les autres tarifs de l’établissement',
            ],
        };
    }

    /** Des créneaux affichés ne se redemandent pas ; un simple rythme, si.
     * @param  ?array<string,mixed>  $groupe
     * @param  Collection<array-key,array<string,mixed>>  $groupes
     * @return list<string>
     */
    private static function surLesGroupes(CampusProgram $formation, ?array $groupe, Collection $groupes): array
    {
        $lus = $groupe ? collect([$groupe]) : $groupes;
        $horaires = $lus->isNotEmpty() && $lus->every(fn (array $g): bool => filled($g['slots'] ?? null));

        return array_values(array_filter([
            $horaires ? null : 'Quels sont les jours et les heures '.($groupe ? 'du groupe « '.$groupe['title'].' »' : 'des cours pour « '.$formation->title.' »').' ?',
            match (true) {
                $lus->isEmpty() => null,
                $lus->every(fn (array $g): bool => (bool) ($g['full'] ?? false)) => 'Un autre groupe est-il prévu pour « '.$formation->title.' » ?',
                $groupe !== null => 'Reste-t-il une place dans le groupe « '.$groupe['title'].' » ?',
                default => 'Dans quel groupe reste-t-il une place pour « '.$formation->title.' » ?',
            },
        ]));
    }

    /** @param list<array<string,mixed>> $places
     * @return list<string>
     */
    private static function surLaClasse(string $classe, string $code, array $places): array
    {
        return [
            match (true) {
                self::complete($places) => 'Une place peut-elle se libérer en « '.$classe.' » ?',
                str_contains($code, '-') => 'Reste-t-il une place en « '.$classe.' » cette année ?',
                default => 'Quelles classes sont ouvertes au niveau « '.$classe.' » cette année ?',
            },
            'Quels sont les jours et les heures des cours pour « '.$classe.' » ?',
        ];
    }

    /** @param Collection<int,CampusFee> $siens
     * @return list<string>
     */
    private static function surLesFrais(?string $choix, bool $publies, Collection $siens): array
    {
        return match (true) {
            $choix === null => $publies ? [] : ['Quels frais faut-il prévoir, et pour quelle période ?'],
            $siens->isEmpty() => ['Quels frais faut-il prévoir pour « '.$choix.' », et pour quelle période ?'],
            $siens->contains(fn (CampusFee $tarif): bool => blank($tarif->school_year)) => ['Pour quelle année scolaire ces frais sont-ils valables ?'],
            default => [],
        };
    }
}
