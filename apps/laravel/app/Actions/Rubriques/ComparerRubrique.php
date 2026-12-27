<?php

namespace App\Actions\Rubriques;

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Support\AdressesEcole;
use App\Support\Enseignement;

/**
 * Ce qu'une demande de rubrique change sur la page, champ par champ et avec des mots : à lire avant de décider.
 * Lue par une école (un mandat est donné), la comparaison tait la preuve notée et les photos masquées.
 * Une demande pas encore enregistrée se compare aussi : c'est ce que l'école verra avant de confirmer.
 *
 * @phpstan-type Texte string|list<string>|array{image:string}|null
 */
final class ComparerRubrique
{
    public function __construct(private ElementRubrique $element) {}

    /** @return array{sens:string,titres:array{avant:string,apres:string,retrait:string,vide:string},lignes:list<array{champ:string,avant:Texte,apres:Texte}>,dates:array{avant:string,apres:string}|null,notes:list<string>} */
    public function handle(CampusSectionProposal $item, Campus $site, ?SchoolMembership $mandat = null): array
    {
        $ouverte = ! $item->exists || in_array($item->status, CampusSectionProposal::EN_COURS, true);
        $retrait = $item->operation === 'retirer';
        $actuel = $ouverte
            ? $this->element->valeur($site, $item->section, $item->operation, $item->target_key, $item->payload)
            : $item->payload[ElementRubrique::AVANT] ?? null;
        if ($retrait && ! array_filter($actuel ?? [])) {
            $actuel = $this->gardeAuRetrait($item);
        }
        $propose = $retrait ? [] : $this->propose($item, $site, $actuel);

        $avant = $actuel === null ? null : $this->champs($item, $site, $mandat, $actuel, 'avant');
        $apres = $this->champs($item, $site, $mandat, $propose, 'apres');
        $sens = match (true) {
            $retrait => 'retirer',
            $avant === null => 'inconnu',
            array_filter($avant) === [] => 'ajouter',
            default => 'changer',
        };

        return [
            'sens' => $sens,
            'titres' => self::titres($site, $ouverte, $sens),
            'lignes' => $this->lignes($sens, $avant ?? [], $apres),
            'dates' => $retrait ? null : $this->dates($item, $actuel ?? [], $propose),
            'notes' => $this->notes($item, $site, $ouverte),
        ];
    }

    /** La demande laisserait la page telle quelle. La date du jour, remplie d'avance dans ces deux rubriques, ne compte pas. */
    public function sansEffet(CampusSectionProposal $item, Campus $site): bool
    {
        ['lignes' => $lignes, 'dates' => $dates] = $this->handle($item, $site);

        return $lignes === [] && ($dates === null || in_array($item->section, ['enseignement', 'admissions'], true));
    }

    /**
     * Ce que la nouvelle demande change à celle qu'elle remplace : chaque champ, avec ce que disait l'ancienne.
     *
     * @return array<string,?string>
     */
    public function entreDemandes(CampusSectionProposal $ancienne, CampusSectionProposal $nouvelle): array
    {
        [$avant, $apres] = array_map(function (CampusSectionProposal $item): array {
            $dit = $item->operation === 'retirer' ? [] : $item->payload['apres'];
            if ($item->section !== 'equipements') {
                return $this->simples($dit);
            }
            $etats = [];
            $nom = fn (array $fait): string => ($fait['label'] ?? null) ?: (ContenuRubrique::EQUIPEMENTS[$fait['key'] ?? ''] ?? 'Équipement');
            foreach ($dit['facts'] as $fait) {
                $etats[$nom($fait)] = implode(' · ', array_filter([ElementRubrique::etatEquipement($fait), $fait['note'] ?? null]));
            }
            foreach ($dit['retires'] as $fait) {
                $etats[$nom($fait)] = 'Ne plus afficher';
            }

            return $etats;
        }, [$ancienne, $nouvelle]);
        $change = array_filter(array_keys($avant + $apres), fn (string $champ): bool => ($avant[$champ] ?? null) !== ($apres[$champ] ?? null));

        return array_combine($change, array_map(function (string $champ) use ($avant): ?string {
            $valeur = $avant[$champ] ?? null;

            return is_array($valeur) ? implode(' ; ', $valeur) : $valeur;
        }, $change));
    }

    /** Les mêmes mots pour les rubriques et les formations.
     * @return array{avant:string,apres:string,retrait:string,vide:string}
     */
    public static function titres(Campus $site, bool $ouverte, string $sens): array
    {
        return [
            'avant' => match (true) {
                ! $ouverte => 'Sur la page à l’envoi',
                $site->publication !== Publication::Publiee => 'Aujourd’hui dans le brouillon',
                default => 'Aujourd’hui sur la page',
            },
            'apres' => 'Proposé',
            'retrait' => $ouverte ? 'Ne figurera plus sur la page' : 'Retrait demandé',
            'vide' => match (true) {
                $sens === 'inconnu' => 'Ce qui était affiché n’a pas été gardé avec cette ancienne demande.',
                $ouverte => 'Pas encore affiché.',
                default => 'Rien n’était affiché.',
            },
        ];
    }

    /**
     * Ce que la publication écrira, rangé comme la valeur en ligne.
     *
     * @param  array<string,mixed>|null  $actuel
     * @return array<string,mixed>
     */
    private function propose(CampusSectionProposal $item, Campus $site, ?array $actuel): array
    {
        $apres = $item->payload['apres'] ?? [];
        if ($item->section === 'identite' && ! ($item->payload['touche_commun'] ?? false)) {
            return ['label' => $apres['label'] ?? null];
        }
        if ($item->section === 'localisation') {
            $avant = $actuel ?? $site->only(['latitude', 'longitude']);
            $deplacee = $avant['latitude'] != $apres['latitude'] || $avant['longitude'] != $apres['longitude'];
            if ($actuel !== null && ! array_key_exists('position_source', $actuel)) {
                unset($apres['position_source']);
            } elseif (! $deplacee && ($item->parEcole() || $apres['latitude'] === null)) {
                // Une position inchangée garde son origine : l'école ne la réécrit pas en corrigeant un repère.
                $apres['position_source'] = $actuel['position_source'] ?? null;
            }
        }
        if ($item->section === 'enseignement') {
            $source = $item->parEcole() ? 'ecole' : 'administration';
            $apres['dates'] = ($apres['teaching_languages'] ?? []) || ($apres['shifts'] ?? []) ? [['source' => $source, 'date' => $apres['declared_on']]] : [];
        }

        return match ($item->section) {
            'equipements' => ['lignes' => array_map(fn (array $fait): array => ContenuRubrique::avecOrigine($item, $fait), $apres['facts'] ?? [])],
            'places_effectifs' => array_replace($apres, array_map(fn (string $champ): array => ContenuRubrique::annoncesApres($item, $apres[$champ] ?? [], $actuel[$champ] ?? []),
                ['openings' => 'openings', 'class_sizes' => 'class_sizes'])),
            'admissions' => ['lignes' => [ContenuRubrique::avecOrigine($item, $apres)]],
            'agrements', 'actualites', 'photos' => ['lignes' => [$apres]],
            default => $apres,
        };
    }

    /** L'élément a déjà quitté la page, ou la demande est ancienne : elle dit elle-même ce qu'elle visait.
     * @return array<string,mixed>
     */
    private function gardeAuRetrait(CampusSectionProposal $item): array
    {
        return match ($item->section) {
            'mot_direction' => $item->payload['avant'] ?? [],
            'photos', 'telephone' => ['lignes' => [$item->target_key]],
            default => ['lignes' => array_filter([$item->payload['avant'] ?? null])],
        };
    }

    /**
     * Les champs d'une valeur, avec leur nom d'école et leur texte complet.
     *
     * @param  array<string,mixed>  $valeur
     * @return array<string,Texte>
     */
    private function champs(CampusSectionProposal $item, Campus $site, ?SchoolMembership $mandat, array $valeur, string $moment): array
    {
        $lignes = $valeur['lignes'] ?? [];

        return match ($item->section) {
            'equipements' => $this->equipements($lignes),
            'admissions' => $lignes === [] ? [] : $this->admission($lignes[0]),
            'agrements' => $this->plusieurs($lignes, $item, ContenuRubrique::cleAgrement(...), fn (array $a): array => $this->agrement($a, $mandat === null), 'reference'),
            'actualites' => $this->plusieurs($lignes, $item, ContenuRubrique::cleActualite(...), fn (array $p): array => $this->actualite($p, $site), 'title'),
            'photos' => $lignes === [] ? [] : $this->photo($item, $site, $mandat, $lignes[0], $moment),
            'telephone' => $lignes === [] ? [] : [
                'Numéro' => '+'.$lignes[0],
                'Numéro de l’enseigne' => ($item->payload['inclut_enseigne'] ?? false) ? '+'.$lignes[0] : null,
            ],
            default => $this->simples($valeur),
        };
    }

    /** @param array<string,mixed> $valeur
     * @return array<string,Texte>
     */
    private function simples(array $valeur): array
    {
        $champs = [];
        foreach (array_diff_key(ElementRubrique::LIBELLES, array_flip(['latitude', 'longitude', 'statement_stated_on'])) as $champ => $libelle) {
            if ($champ === 'position_source' && array_key_exists('latitude', $valeur)) {
                $champs['Position GPS'] = $valeur['latitude'] === null ? null : (float) $valeur['latitude'].', '.(float) $valeur['longitude'];
            }
            if (! array_key_exists($champ, $valeur)) {
                continue;
            }
            $lu = $valeur[$champ];
            $champs[$libelle] = match (true) {
                is_bool($lu) => $lu ? 'Oui' : 'Non',
                blank($lu) => null,
                in_array($champ, ['openings', 'class_sizes'], true) => array_map(
                    fn (string $t): string => $t.(($valeur['show_'.$champ.'_public'] ?? false) ? '' : ' · non affiché'), ElementRubrique::textesPlaces($champ, $lu)),
                default => ElementRubrique::texteChamp($champ, $lu),
            };
        }

        return $champs;
    }

    /** @param list<array<string,mixed>> $faits
     * @return array<string,string>
     */
    private function equipements(array $faits): array
    {
        $champs = [];
        foreach ($faits as $fait) {
            if (! $this->affichable($fait)) {
                continue;
            }
            $nom = ($fait['label'] ?? null) ?: (ContenuRubrique::EQUIPEMENTS[$fait['key'] ?? ''] ?? 'Équipement');
            $champs[$nom] = (isset($champs[$nom]) ? $champs[$nom].' ; ' : '')
                .implode(' · ', array_filter([ElementRubrique::etatEquipement($fait), $fait['note'] ?? null]));
        }

        return $champs;
    }

    /** La page publique tait l'absence constatée sur place, sauf pour la clôture : la comparaison aussi.
     * @param  array<string,mixed>  $fait
     */
    private function affichable(array $fait): bool
    {
        return in_array($fait['source'] ?? '', ['ecole', 'administration'], true)
            || (($fait['source'] ?? '') === 'terrain' && (($fait['key'] ?? '') === 'cloture' || ElementRubrique::etatEquipement($fait) !== 'Absent'));
    }

    /** @param array<string,mixed> $dossier
     * @return array<string,Texte>
     */
    private function admission(array $dossier): array
    {
        return [
            'Année scolaire' => $dossier['school_year'] ?? null,
            'Où déposer le dossier' => $dossier['where_to_apply'] ?? null,
            'Dépôt sur place uniquement' => ($dossier['on_site_only'] ?? false) ? 'Oui' : 'Non',
            'Pièces demandées' => ($dossier['documents'] ?? []) ?: null,
            'Calendrier' => ElementRubrique::textesEtapes($dossier['steps'] ?? []) ?: null,
        ];
    }

    /** @param array<string,mixed> $acte
     * @return array<string,?string>
     */
    private function agrement(array $acte, bool $interne): array
    {
        $formation = ($acte['program_id'] ?? null) ? CampusProgram::query()->find($acte['program_id'])->title ?? 'Une formation retirée' : null;

        return [
            'Type' => ($acte['custom_kind'] ?? null) ?: (ContenuRubrique::GENRES_AGREMENT[$acte['kind'] ?? ''] ?? 'Référence'),
            'Portée' => $formation ?? 'Tout l’établissement',
            'Référence' => $acte['reference'] ?? null,
            'Date du document' => Enseignement::date($acte['issued_on'] ?? null),
            'Autorité ou source' => $acte['source_label'] ?? null,
            'Lien' => $acte['source_url'] ?? null,
        ] + ($interne ? ['Preuve (privé)' => ContenuRubrique::PREUVES_AGREMENT[$acte['evidence'] ?? ''] ?? null] : []);
    }

    /** @param array<string,mixed> $article
     * @return array<string,Texte>
     */
    private function actualite(array $article, Campus $site): array
    {
        $media = filled($article['media_code'] ?? null)
            ? CampusMedia::query()->actifs()->where('campus_id', $site->id)->firstWhere('public_code', $article['media_code'])
            : null;

        return [
            'Genre' => ContenuRubrique::GENRES_ACTUALITE[$article['kind'] ?? ''] ?? null,
            'Titre' => $article['title'] ?? null,
            'Texte' => $article['body'] ?? null,
            'Date de publication' => Enseignement::date($article['published_on'] ?? null),
            'Signée' => ($article['provided_by_school'] ?? false) ? 'Établissement' : 'NTanova',
            'Photo' => $media ? $this->image($this->imagePublique($site, $media)) : null,
            'Légende de la photo' => $media ? $article['media_caption'] ?? null : null,
        ];
    }

    /**
     * Une référence ou une actualité peut en remplacer une autre et, plus rarement, en effacer une troisième.
     *
     * @param  list<array<string,mixed>>  $lignes
     * @param  callable(array<string,mixed>):string  $cle
     * @param  callable(array<string,mixed>):array<string,Texte>  $ecrire
     * @return array<string,Texte>
     */
    private function plusieurs(array $lignes, CampusSectionProposal $item, callable $cle, callable $ecrire, string $nom): array
    {
        if ($lignes === []) {
            return [];
        }
        usort($lignes, fn (array $a, array $b): int => ($cle($b) === $item->target_key) <=> ($cle($a) === $item->target_key));

        return $ecrire($lignes[0]) + (count($lignes) > 1 ? ['Aussi remplacé' => array_column(array_slice($lignes, 1), $nom)] : []);
    }

    /** @param string|array<string,mixed> $photo L'identifiant d'une photo en ligne, ou les champs de la photo proposée.
     * @return array<string,Texte>
     */
    private function photo(CampusSectionProposal $item, Campus $site, ?SchoolMembership $mandat, string|array $photo, string $moment): array
    {
        $media = is_string($photo) ? CampusMedia::query()->find($photo) : null;
        $champs = $media ? $media->only(['kind', 'subject', 'caption', 'alt_text']) : (array) $photo;

        return [
            'Image' => $moment === 'avant' ? $this->imageEnLigne($item, $site, $mandat, $media) : $this->imageProposee($item, $site, $mandat),
            'Légende' => $champs['caption'] ?? null,
            'Texte de remplacement' => $champs['alt_text'] ?? null,
            'Sujet de la vue' => ContenuRubrique::SUJETS_MEDIA[$champs['subject'] ?? ''] ?? null,
        ];
    }

    /** @return array{image:string}|string */
    private function imageEnLigne(CampusSectionProposal $item, Campus $site, ?SchoolMembership $mandat, ?CampusMedia $media): array|string
    {
        if ($media && $mandat && self::masquee($media)) {
            return 'Image masquée sur la page.';
        }

        return $this->image(match (true) {
            ! $media || $media->retired_at !== null => null,
            $item->exists => AdressesEcole::rubriqueApercu($site, $item, $mandat, 'avant'),
            default => $this->imagePublique($site, $media),
        });
    }

    /** @return array{image:string}|string */
    private function imageProposee(CampusSectionProposal $item, Campus $site, ?SchoolMembership $mandat): array|string
    {
        if (! $item->exists || in_array($item->status, CampusSectionProposal::EN_COURS, true)) {
            return $this->image($item->exists ? AdressesEcole::rubriqueApercu($site, $item, $mandat) : null);
        }
        $publiee = $item->published_at === null ? null : CampusMedia::query()->actifs()
            ->where(fn ($q) => $q->where('campus_id', $site->id)->orWhere('institution_id', $site->institution_id))
            // Une zone cachée depuis change l'image, pas la photo.
            ->firstWhere(isset($item->payload['media_id']) ? ['id' => $item->payload['media_id']]
                : ['sha256' => $item->payload['fichier_masque']['sha256'] ?? $item->payload['fichier']['sha256'] ?? null]);

        return $this->image($publiee ? $this->imagePublique($site, $publiee) : null);
    }

    /** @return array{image:string}|string */
    private function image(?string $adresse): array|string
    {
        return $adresse === null ? 'Image plus disponible ici.' : ['image' => $adresse];
    }

    private function imagePublique(Campus $site, CampusMedia $media): ?string
    {
        return $site->publication === Publication::Publiee && $site->public_number && ! self::masquee($media)
            ? route('annuaire.media', [$site->public_number, $media->public_code, 'apercu'])
            : null;
    }

    /** Un retrait urgent en cours masque déjà la photo sur la page publique. */
    public static function masquee(CampusMedia $media): bool
    {
        return CampusSectionProposal::query()->aSuivre()->where('section', 'photos')
            ->where('urgent', true)->where('target_key', $media->id)->exists();
    }

    /**
     * @param  array<string,Texte>  $avant
     * @param  array<string,Texte>  $apres
     * @return list<array{champ:string,avant:Texte,apres:Texte}>
     */
    private function lignes(string $sens, array $avant, array $apres): array
    {
        $lignes = [];
        foreach (array_keys($apres + $avant) as $champ) {
            $ligne = ['champ' => $champ, 'avant' => $avant[$champ] ?? null, 'apres' => $apres[$champ] ?? null];
            $garder = match ($sens) {
                'changer' => $ligne['avant'] !== $ligne['apres'],
                'retirer' => ! in_array($ligne['avant'], [null, 'Non'], true),
                default => ! in_array($ligne['apres'], [null, 'Non'], true),
            };
            if ($garder) {
                $lignes[] = $ligne;
            }
        }

        return $lignes;
    }

    /**
     * La date écrite sous le renseignement change aussi : elle se dit une fois, à la fin.
     *
     * @param  array<string,mixed>  $actuel
     * @param  array<string,mixed>  $propose
     * @return array{avant:string,apres:string}|null
     */
    private function dates(CampusSectionProposal $item, array $actuel, array $propose): ?array
    {
        $lire = function (array $valeur) use ($item): string {
            $dates = match ($item->section) {
                'enseignement' => $valeur['dates'] ?? [],
                'mot_direction' => [['source' => null, 'date' => $valeur['statement_stated_on'] ?? null]],
                'admissions' => array_map(fn (array $a): array => ['source' => $a['source'] ?? 'ecole', 'date' => $a['declared_on'] ?? null], $valeur['lignes'] ?? []),
                'equipements' => array_map(fn (array $f): array => ['source' => $f['source'] ?? null, 'date' => $f['observed_on'] ?? null],
                    array_filter($valeur['lignes'] ?? [], $this->affichable(...))),
                default => [],
            };

            return implode(' ; ', array_unique(array_map(
                fn (array $d): string => implode(', ', array_filter([Enseignement::date($d['date']), ElementRubrique::SOURCES[$d['source']] ?? null])),
                array_filter($dates, fn (array $d): bool => filled($d['date'])),
            )));
        };
        $dates = ['avant' => $lire($actuel), 'apres' => $lire($propose)];

        return $dates['avant'] === $dates['apres'] ? null : $dates;
    }

    /** @return list<string> */
    private function notes(CampusSectionProposal $item, Campus $site, bool $ouverte): array
    {
        $notes = [];
        if ($ouverte && $item->urgent) {
            $notes[] = 'Déjà masqué sur la page publique pendant la vérification.';
        }
        $mentions = array_map(fn (string $champ): string => ElementRubrique::LIBELLES[$champ], $item->payload['mentions_texte_libre'] ?? []);
        if ($mentions !== []) {
            $notes[] = 'Ce numéro reste écrit dans : '.implode(', ', $mentions).'.';
        }
        $caches = array_keys(array_filter(
            ['les places' => 'openings', 'les effectifs' => 'class_sizes'],
            fn (string $champ): bool => ($item->payload['apres'][$champ] ?? []) !== [] && ! ($item->payload['apres']['show_'.$champ.'_public'] ?? false),
        ));
        if ($caches !== []) {
            $notes[] = 'Les familles ne verront pas '.implode(', ni ', $caches).' : la case « Afficher » n’est pas cochée.';
        }
        if ($ouverte && $this->element->estCommun($item)) {
            $autres = Campus::query()->active()->where('institution_id', $site->institution_id)->whereKeyNot($site->id)
                ->orderBy('public_number')->get(explode(',', Campus::COLONNES_DU_NOM));
            $autres = $autres->map(fn (Campus $autre): string => $autre->nomEtVille($autres))->all();
            if ($autres !== []) {
                $notes[] = 'Vaut aussi pour : '.implode(' ; ', $autres).'.';
            }
        }

        return $notes;
    }
}
