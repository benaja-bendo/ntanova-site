<?php

namespace App\Actions\Pilotage;

use App\Actions\Ecoles\VerifierRepresentationSite;
use App\Actions\Pages\NumeroPublic;
use App\Actions\Rubriques\ContenuRubrique;
use App\Enums\Publication;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Support\Demandes\Place;
use App\Support\Enseignement;
use App\Support\TelephoneCongo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Ce que voient les familles, rubrique par rubrique, et ce qui leur manque.
 * Les valeurs viennent de la page publique elle-même : ce qu'elle masque ne se lit pas ici non plus.
 */
final class RubriquesDuDossier
{
    /** Le manque, et le geste qui le comble : nom, bouton, rubrique, puis son mot court dans une liste. */
    public const MANQUES = [
        'horaires' => ['Les horaires', 'Ajouter les horaires', 'enseignement', 'horaires'],
        'prix' => ['Les prix', 'Ajouter les prix', 'frais', 'prix'],
        'contact' => ['Un numéro à appeler', 'Ajouter un numéro', 'telephone', 'numéro'],
        'photo' => ['Une photo de l’école', 'Ajouter une photo', 'photos', 'photo'],
    ];

    /** Prix et numéro ne paraissent qu'avec l'accord de l'école. */
    private const SOUS_ACCORD = ['frais', 'telephone'];

    /** Une rubrique qui va peut-être changer, selon qui doit agir. */
    private const ATTENTES = ['ecole' => 'Changement chez l’école', 'ntanova' => 'Changement en attente', 'accord' => 'Accord noté, en attente'];

    public function __construct(private ListesDuCatalogue $listes, private NumeroPublic $numero, private VerifierRepresentationSite $representation) {}

    /**
     * @param  array<string, mixed>  $publique
     * @param  list<string>  $gestes
     * @param  array<string, string>  $attentes
     * @return array<string, list<array{cle: string, titre: string, valeur: ?string, adresse: ?string, attente: ?string}>>
     */
    public function groupes(Campus $site, array $publique, array $gestes, Place $ici, array $attentes): array
    {
        $valeurs = $this->valeurs($site, $publique);
        // Le mot vient de la direction : sans compte, le dossier ne propose pas de l'écrire.
        if (blank($valeurs['Confiance et vie de l’école']['mot_direction']) && ! isset($attentes['mot_direction']) && ! $this->representation->aUnCompte($site)) {
            unset($valeurs['Confiance et vie de l’école']['mot_direction']);
        }

        return array_map(fn (array $rubriques): array => array_map(fn (string $cle, ?string $valeur): array => [
            'cle' => $cle, 'titre' => $this->titre($cle), 'valeur' => $valeur, 'adresse' => $this->adresse($site, $cle, $gestes, $ici), 'attente' => $attentes[$cle] ?? null,
        ], array_keys($rubriques), $rubriques), $valeurs);
    }

    /**
     * Ce que lisent les familles, dans l'ordre des quatre groupes ; rien quand la rubrique est vide.
     *
     * @param  array<string, mixed>  $publique
     * @return array<string, array<string, ?string>>
     */
    public function valeurs(Campus $site, array $publique): array
    {
        return [
            'Identité et lieu' => ['identite' => $this->identite($publique), 'localisation' => $this->lieu($site), 'photos' => $this->photos($publique)],
            'Offre et pédagogie' => [
                'enseignement' => $this->liste([...array_values($publique['cycles']), empty($site->shifts) ? null : PageProposal::libelle($site->shifts), ...array_intersect_key(ContenuRubrique::LANGUES, array_flip($site->teaching_languages ?? []))]),
                'formations' => $this->compte($publique['formations'], 'formation', 'formations'),
                'places_effectifs' => $this->compte($publique['capacites'], 'renseignement', 'renseignements'),
            ],
            'Inscriptions et contacts' => [
                'telephone' => TelephoneCongo::lisible($publique['telephone']) ?? $publique['telephone'],
                'frais' => $this->prix($publique),
                'admissions' => $this->liste($publique['inscriptions']->pluck('school_year')->all()),
            ],
            'Confiance et vie de l’école' => [
                'equipements' => $this->liste(array_column($publique['equipements'], 'nom')),
                'agrements' => $this->compte($publique['agrements'], 'référence', 'références'),
                'mot_direction' => filled($publique['mot']) ? '« '.Str::limit(Str::squish($publique['mot']), 90).' »' : null,
                'actualites' => $this->compte($publique['actualites'], 'actualité', 'actualités'),
            ],
        ];
    }

    /**
     * @param  list<string>  $gestes
     * @param  array<string, string>  $attentes
     * @return array<string, array{titre: string, bouton: string, adresse: ?string, accord: bool, attente: ?string}>
     */
    public function manques(Campus $site, array $gestes, Place $ici, array $attentes): array
    {
        return array_map(fn (array $dit): array => ['titre' => $dit[0], 'bouton' => $dit[1], 'accord' => in_array($dit[2], self::SOUS_ACCORD, true),
            'attente' => $attentes[$dit[2]] ?? null, 'adresse' => isset($attentes[$dit[2]]) ? null : $this->adresse($site, $dit[2], $gestes, $ici)], array_intersect_key(self::MANQUES, array_flip($this->absentsParSite(collect([$site]))[$site->id])));
    }

    /**
     * Ce qui manque aux familles, dans l'ordre où elles le cherchent : la même règle pour une liste, un dossier et l'école.
     * Une page retirée ne manque de rien. Le nombre de lectures ne dépend pas du nombre d'écoles.
     *
     * @param  Collection<int, Campus>  $sites
     * @return array<string, list<string>>
     */
    public function absentsParSite(Collection $sites): array
    {
        $ids = array_values($sites->map(fn (Campus $site): string => $site->id)->all());
        $manquent = $ids === [] ? [] : ['horaires' => $this->listes->parmi($ids, 'horaires'), 'prix' => $this->listes->parmi($ids, 'prix'),
            'contact' => $this->numero->absents($sites), 'photo' => $this->listes->parmi($ids, 'photo')];

        return $sites->mapWithKeys(fn (Campus $site): array => [$site->id => $site->publication === Publication::Retiree ? []
            : array_keys(array_filter($manquent, fn (array $concernees): bool => in_array($site->id, $concernees, true)))])->all();
    }

    /** @param list<string> $gestes */
    private function adresse(Campus $site, string $rubrique, array $gestes, Place $ici): ?string
    {
        $enLigne = $site->publication === Publication::Publiee && $site->public_number !== null;

        return match (true) {
            // Page retirée ou espace fermé : rien ne se corrige, donc rien ne s'ouvre.
            $site->publication === Publication::Retiree || $site->private_status !== 'ouvert' => null,
            in_array($rubrique, self::SOUS_ACCORD, true) => $enLigne && in_array('publier', $gestes, true) ? $ici->sur(route('admin.accords.site', [$site, $rubrique])) : null,
            ! in_array('relire', $gestes, true) => null,
            $rubrique === 'formations' => $ici->sur(route('admin.formations.site', $site)),
            default => $ici->sur(route('admin.rubriques.site', [$site, $rubrique])),
        };
    }

    public function titre(string $cle): string
    {
        return match ($cle) {
            'formations' => 'Formations et groupes de cours',
            'frais' => RubriquePublique::Frais->titre(),
            'telephone' => RubriquePublique::Telephone->titre(),
            default => CampusSectionProposal::RUBRIQUES[$cle],
        };
    }

    /** Les rubriques qui vont peut-être changer, et chez qui c'est : une lecture par sorte de demande.
     * @return array<string, string> */
    public function attentes(Campus $site): array
    {
        return array_map(fn (string $qui): string => self::ATTENTES[$qui], $this->suites($site));
    }

    /** Vrai quand l'école doit répondre, faux quand NTanova doit agir.
     * @return array<string, bool> */
    public function chezEcole(Campus $site): array
    {
        return array_map(fn (string $qui): bool => $qui === 'ecole', $this->suites($site));
    }

    /** @return array<string, key-of<self::ATTENTES>> */
    private function suites(Campus $site): array
    {
        $dit = [];
        $noter = function (string $cle, bool $chezEcole, string $sinon = 'ntanova') use (&$dit): void {
            // Ce qui attend NTanova passe devant : c'est ce que la personne peut faire avancer.
            if (($dit[$cle] ?? 'ecole') === 'ecole') {
                $dit[$cle] = $chezEcole ? 'ecole' : $sinon;
            }
        };
        foreach (CampusSectionProposal::query()->where('campus_id', $site->id)->whereIn('status', CampusSectionProposal::EN_COURS)
            ->select(['id', 'section', 'status', 'membership_id'])->selectRaw(CampusPublicationProposal::contient('campus_section_proposals.id', 'a_confirmer').' as lue_par_ecole')->get() as $item) {
            $noter($item->section, $item->status === 'a_confirmer' || $item->getAttribute('lue_par_ecole') || ($item->status === 'precision' && $item->membership_id !== null));
        }
        foreach (ProgramProposal::query()->where('campus_id', $site->id)->whereIn('status', [...ProgramProposal::EN_PREPARATION, ...ProgramProposal::EN_COURS])->get(['id', 'status', 'membership_id']) as $item) {
            $noter('formations', in_array($item->status, ['a_confirmer', 'contactee'], true) || ($item->status === 'precision' && $item->membership_id !== null));
        }
        foreach (PageProposal::query()->where('campus_id', $site->id)->whereIn('status', PageProposal::EN_COURS)->get(['id', 'status']) as $item) {
            $noter('enseignement', $item->status === 'precision');
        }
        foreach (PublicationAgreement::query()->where('campus_id', $site->id)->whereIn('status', PublicationAgreement::EN_ATTENTE)->get() as $item) {
            // Sans compte, personne ne confirmera l'accord noté : c'est à NTanova de le publier.
            $noter($item->section->value, $item->attendEcole() && $this->representation->aUnCompte($site), $item->attendEcole() ? 'accord' : 'ntanova');
        }

        return $dit;
    }

    /** @param array<string, mixed> $publique */
    private function identite(array $publique): ?string
    {
        return $this->liste([$publique['ecole']->acronym ? 'Sigle '.$publique['ecole']->acronym : null, $publique['type'] ? 'Statut : '.mb_strtolower($publique['type']) : null, $publique['siteWeb'] ? 'Site web' : null, $publique['facebook'] ? 'Facebook' : null]);
    }

    private function lieu(Campus $site): ?string
    {
        return $this->liste([rtrim((string) $site->landmark, ' .'), $site->latitude !== null && $site->longitude !== null ? 'Sur la carte' : 'Pas sur la carte']);
    }

    /** @param array<string, mixed> $publique */
    private function photos(array $publique): ?string
    {
        $photos = $publique['galerie']->count() + ($publique['couverture'] ? 1 : 0);

        return $this->liste([$photos ? Enseignement::nombre($photos, 'photo', 'photos') : null, $publique['logo'] ? 'Logo' : null]);
    }

    /** @param array<string, mixed> $publique */
    private function prix(array $publique): ?string
    {
        $lignes = $publique['rubriques']['frais']['lignes'] ?? [];

        return $this->compte([...$lignes, ...$publique['frais']], 'prix affiché', 'prix affichés');
    }

    /** @param iterable<mixed> $elements */
    private function compte(iterable $elements, string $un, string $plusieurs): ?string
    {
        $nombre = collect($elements)->count();

        return $nombre ? Enseignement::nombre($nombre, $un, $plusieurs) : null;
    }

    /** @param array<array-key, ?string> $mots */
    private function liste(array $mots): ?string
    {
        return implode(' · ', array_filter($mots)) ?: null;
    }
}
