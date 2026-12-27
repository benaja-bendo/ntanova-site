<?php

namespace App\Actions\Pages;

use App\Actions\Gouvernance\DesaccordOuvert;
use App\Actions\Pilotage\RubriquesDuDossier;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Support\Enseignement;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * « Ma page », rubrique par rubrique : ce que lisent les familles, depuis quand, et si un changement attend.
 * Une rubrique vide dit à quoi elle sert, sans rien compter.
 *
 * @phpstan-type Demande CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement
 * @phpstan-type Pastille array{ton:string, libelle:string}
 */
final class LignesDeMaPage
{
    public const ICONES = ['Identité et lieu' => 'lieu', 'Offre et pédagogie' => 'ecole', 'Inscriptions et contacts' => 'telephone', 'Confiance et vie de l’école' => 'coche'];

    private const UTILITE = [
        'identite' => 'Le nom et le statut disent aux familles à qui elles s’adressent.',
        'localisation' => 'Un repère connu aide les familles à trouver l’entrée.',
        'photos' => 'Une photo aide les familles à reconnaître l’école.',
        'enseignement' => 'Les classes et les horaires disent si l’école convient à l’enfant.',
        'formations' => 'Le nom de chaque formation aide à trouver la bonne.',
        'places_effectifs' => 'Dire les places qui restent évite un déplacement pour rien.',
        'telephone' => 'Un numéro permet aux familles d’appeler l’école.',
        'frais' => 'Un prix affiché aide les familles à préparer leur budget.',
        'admissions' => 'Les dates et les papiers à fournir aident à préparer l’inscription.',
        'equipements' => 'Eau, toilettes, clôture : les parents savent ce que l’enfant trouve sur place.',
        'agrements' => 'Une référence officielle permet aux familles de vérifier l’école.',
        'mot_direction' => 'Quelques phrases de la direction présentent l’école aux parents.',
        'actualites' => 'Une rentrée, une fête, un concours : les familles voient vivre l’école.',
    ];

    public function __construct(private RubriquesDuDossier $rubriques, private PresenterSite $presenter) {}

    /**
     * @param  Collection<int, Demande>  $enCours  Ce qui attend encore, sans ce que l'école doit confirmer.
     * @param  Collection<int, Demande>  $publiees
     * @param  list<string>  $aConfirmer  Les rubriques où l'école a une réponse à donner.
     * @param  list<array{rubrique:string, motif:string}>  $refusees  Un par refus encore à lire.
     * @param  array<string, array{url:?string, qui:?string}>  $gestes  Sans entrée, la rubrique ne se montre pas.
     * @return array<string, list<array{cle:string, titre:string, valeur:?string, utilite:string, date:?string, etats:list<Pastille>, motif:?string, url:?string, qui:?string}>>
     */
    public function pour(Campus $site, bool $desaccord, bool $ecole, bool $estPubliee, Collection $enCours, Collection $publiees, array $aConfirmer, array $refusees, array $gestes): array
    {
        $publique = $this->presenter->handle($site, []);
        $valeurs = $this->valeurs($site, $publique);
        $enCours = $enCours->groupBy(self::rubrique(...));
        $publiees = $publiees->groupBy(self::rubrique(...));
        // Ce que l'école a donné sans le montrer n'est pas « à ajouter ».
        $cache = $valeurs['Offre et pédagogie']['places_effectifs'] === null
            && ((filled($site->openings) && ! $site->show_openings_public) || (filled($site->class_sizes) && ! $site->show_class_sizes_public)) ? 'places_effectifs' : null;
        $refus = array_map(fn (array $motifs): array => array_column($motifs, 'motif'), collect($refusees)->groupBy('rubrique')->toArray());

        return array_filter(array_map(fn (array $rubriques): array => array_values(array_filter(array_map(function (string $cle, ?string $valeur) use ($site, $publique, $ecole, $estPubliee, $enCours, $publiees, $aConfirmer, $refus, $gestes, $cache, $desaccord): ?array {
            if (! isset($gestes[$cle])) {
                return null;
            }
            $deja = $publiees->get($cle, new Collection);

            return [
                'cle' => $cle, 'titre' => $this->rubriques->titre($cle), 'valeur' => $valeur, 'utilite' => $cle === $cache ? 'Non affichés publiquement' : self::UTILITE[$cle],
                'date' => $valeur === null ? null : $this->date($site, $publique, $cle, $deja),
                'etats' => $this->etats($valeur !== null, $cle === $cache, $ecole, $estPubliee, $enCours->get($cle, new Collection), $deja, in_array($cle, $aConfirmer, true), count($refus[$cle] ?? []), $desaccord),
                // L'école lit ses refus dans « Vos demandes » ; NTanova les relit ici.
                'motif' => $ecole ? null : (implode(' ', array_filter($refus[$cle] ?? [])) ?: null),
            ] + $gestes[$cle];
        }, array_keys($rubriques), $rubriques))), $valeurs));
    }

    /** Vrai quand « Ma page » montre cette rubrique vide : on y ajoute, on n'y corrige rien. */
    public function estVide(Campus $site, string $cle): bool
    {
        return array_merge(...array_values($this->valeurs($site, $this->presenter->handle($site, []))))[$cle] === null;
    }

    /**
     * @param  array<string, mixed>  $publique
     * @return array<string, array<string, ?string>>
     */
    private function valeurs(Campus $site, array $publique): array
    {
        $valeurs = $this->rubriques->valeurs($site, $publique);
        // Ici, le nom et la ville se lisent aussi ; « Pas sur la carte » tout seul n'apprend rien à personne.
        $valeurs['Identité et lieu']['identite'] = implode(' · ', array_filter([$site->institution->name, $site->label, $valeurs['Identité et lieu']['identite']]));
        $valeurs['Identité et lieu']['localisation'] = filled($site->landmark) || $site->latitude !== null
            ? implode(' · ', array_filter([implode(', ', array_unique(array_filter([$site->neighbourhood ?? $site->district, $site->city]))), $valeurs['Identité et lieu']['localisation']])) : null;
        // Un centre n'a pas de « cycle » : « Autre formation » se lirait comme un horaire.
        $valeurs['Offre et pédagogie']['enseignement'] = implode(' · ', array_diff(explode(' · ', (string) $valeurs['Offre et pédagogie']['enseignement']), [Enseignement::CYCLES['autre_formation'], ''])) ?: null;
        // « 2 renseignements » ne dit rien : la ligne nomme les classes.
        $valeurs['Offre et pédagogie']['places_effectifs'] = implode(', ', array_unique(array_column($publique['capacites'], 'classe'))) ?: null;

        return $valeurs;
    }

    /** @param Demande $item */
    public static function rubrique(CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): string
    {
        return match (true) {
            $item instanceof ProgramProposal => 'formations',
            $item instanceof PageProposal => 'enseignement',
            $item instanceof PublicationAgreement => $item->section->value,
            default => $item->section,
        };
    }

    /**
     * Ce que la personne peut faire passe d'abord, puis ce qui attend NTanova, puis ce qui est sur la page.
     *
     * @param  Collection<int, Demande>  $enCours
     * @param  Collection<int, Demande>  $publiees
     * @return list<Pastille>
     */
    private function etats(bool $rempli, bool $cache, bool $ecole, bool $estPubliee, Collection $enCours, Collection $publiees, bool $aConfirmer, int $refus, bool $desaccord): array
    {
        $dit = [];
        $nombre = $enCours->count();
        if ($aConfirmer) {
            $dit[] = ['ton' => 'attente', 'libelle' => $ecole ? 'À confirmer' : 'À confirmer par l’école'];
        } elseif ($nombre > 0) {
            $dit[] = ['ton' => 'attente', 'libelle' => match (true) {
                ! $ecole => Enseignement::nombre($nombre, 'demande en cours', 'demandes en cours'),
                $enCours->contains('status', 'precision') => 'NTanova attend votre réponse',
                // Le même mot que dans « Vos demandes », plus bas.
                $nombre === 1 => DesaccordOuvert::etatPourEcole($enCours->first(), $desaccord),
                default => $nombre.' changements attendent NTanova',
            }];
        }
        if ($refus > 0) {
            $dit[] = ['ton' => 'urgent', 'libelle' => $refus === 1 ? 'Demande refusée' : $refus.' demandes refusées'];
        }
        if ($dit !== []) {
            return $dit;
        }
        // Une demande publiée dit elle-même si les familles la voient ; celle qui coince passe devant. Un retrait constaté ne décrit pas ce qui reste.
        $derniere = $publiees->reject(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): bool => $item->estRetrait() && $item->estEnLigne())
            ->sortByDesc(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): array => [$item->attendControle(), $item->check_attempts, $item->observed_at?->getTimestamp()])->first();
        if ($derniere && ($rempli || $derniere->attendControle())) {
            return [['ton' => $derniere->pastille($ecole), 'libelle' => $derniere->etat($ecole)]];
        }

        return [match (true) {
            $cache => ['ton' => 'incomplet', 'libelle' => 'Pas sur la page'],
            ! $rempli => ['ton' => 'incomplet', 'libelle' => $ecole ? 'À ajouter' : 'À compléter'],
            $estPubliee => ['ton' => 'publie', 'libelle' => 'En ligne'],
            default => ['ton' => 'incomplet', 'libelle' => 'Brouillon (non publié)'],
        }];
    }

    /**
     * Le jour où la page a changé ; à défaut, celui du renseignement lui-même.
     *
     * @param  array<string, mixed>  $publique
     * @param  Collection<int, Demande>  $publiees
     */
    private function date(Campus $site, array $publique, string $cle, Collection $publiees): ?string
    {
        $changee = $publiees->max(fn (CampusSectionProposal|ProgramProposal|PageProposal|PublicationAgreement $item): ?string => $item->published_at?->copy()->timezone('Africa/Brazzaville')->toDateString());
        $jours = array_filter(Arr::flatten(match ($cle) {
            'localisation' => [$site->located_at],
            'identite' => [$site->profile_declared_on],
            'enseignement' => [$site->shifts_declared_on, $site->languages_declared_on],
            'formations' => $publique['formations']->pluck('details_declared_on')->all(),
            'telephone' => [$publique['rubriques']['telephone']['date'] ?? $site->public_phone_agreed_on],
            'frais' => [$publique['rubriques']['frais']['date'] ?? null, $publique['frais']->pluck('confirmed_on')->all()],
            'equipements' => array_column($publique['equipements'], 'date'),
            'places_effectifs' => collect($publique['capacites'])->pluck('date')->all(),
            'admissions' => $publique['inscriptions']->pluck('declared_on')->all(),
            'mot_direction' => [$site->statement_stated_on],
            'actualites' => $publique['actualites']->pluck('published_on')->all(),
            default => [],
        }));
        $dite = $jours === [] ? null : max(array_map(fn (mixed $jour): string => Carbon::parse($jour)->toDateString(), $jours));

        return match (true) {
            $changee !== null && $changee >= ($dite ?? '') => 'Mise à jour le '.Enseignement::date($changee),
            $dite !== null => 'Renseigné le '.Enseignement::date($dite),
            $cle === 'photos' && ($prise = $site->media->max('taken_at')) !== null => 'Prise le '.Enseignement::date($prise),
            // Sans date propre, la visite du relais dit quand le nom et les classes ont été lus.
            in_array($cle, ['identite', 'enseignement'], true) && $site->surveyed_at !== null => 'Vu sur place le '.Enseignement::date($site->surveyed_at),
            default => null,
        };
    }
}
