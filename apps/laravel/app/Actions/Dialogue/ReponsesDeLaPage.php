<?php

namespace App\Actions\Dialogue;

use App\Actions\Pages\FraisPublics;
use App\Actions\Pages\OffresPubliques;
use App\Actions\Pages\PresenterSite;
use App\Actions\Rubriques\ElementRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\PageProposal;
use App\Models\SchoolEnquiry;
use Illuminate\Support\Str;

/**
 * Des réponses toutes prêtes selon le motif, tirées de ce que la page publique dit déjà. Rien de privé,
 * rien d'envoyé seul : l'école les pose dans sa réponse, puis la relit.
 */
final readonly class ReponsesDeLaPage
{
    private const MAXIMUM = 4;

    public function __construct(private PresenterSite $presenter) {}

    /** @return list<array{libelle:string,texte:string}> */
    public function handle(Campus $site, SchoolEnquiry $question): array
    {
        $publique = $this->presenter->handle($site, []);
        $reponses = match ($question->topic) {
            'frais' => $this->frais($publique, $question),
            'horaires' => $this->groupes($publique, $question) ?: $this->horairesDuSite($site),
            'formation' => [...$this->formations($publique, $question), ...$this->groupes($publique, $question)],
            'inscription' => $this->inscriptions($publique),
            'acces' => filled($site->landmark) ? [['libelle' => 'Notre repère', 'texte' => 'Pour nous trouver : '.rtrim((string) $site->landmark, ' .').'.']] : [],
            default => [],
        };

        return array_slice($reponses, 0, self::MAXIMUM);
    }

    /**
     * @param  array<string,mixed>  $publique
     * @return list<array{libelle:string,texte:string}>
     */
    private function frais(array $publique, SchoolEnquiry $question): array
    {
        // Une grille autorisée remplace les anciens prix, comme sur la page.
        if (isset($publique['rubriques']['frais'])) {
            return array_map(function (string $ligne): array {
                $texte = RubriquePublique::Frais->affichage($ligne);

                return ['libelle' => Str::limit($texte, 56), 'texte' => $texte];
            }, array_values($publique['rubriques']['frais']['lignes']));
        }
        $titres = $publique['formations']->pluck('title', 'id');
        $tarifs = $publique['frais']->toBase();
        $demandes = $question->program_id ? $tarifs->where('program_id', $question->program_id) : collect();

        return $this->liste(($demandes->isNotEmpty() ? $demandes : $tarifs)->map(function (CampusFee $tarif) use ($titres): array {
            $nom = $titres->get($tarif->program_id ?? '') ?? $tarif->level_label ?? FraisPublics::CYCLES[$tarif->cycle];
            $prix = FraisPublics::prix($tarif->ligne());

            return ['libelle' => $nom.' · '.$prix[0], 'texte' => $nom.' : '.implode(' · ', $prix).'.'];
        })->all());
    }

    /**
     * @param  array<string,mixed>  $publique
     * @return list<array{libelle:string,texte:string}>
     */
    private function groupes(array $publique, SchoolEnquiry $question): array
    {
        $programmes = $publique['formations']->toBase();
        if ($question->program_id && $programmes->contains('id', $question->program_id)) {
            $programmes = $programmes->where('id', $question->program_id);
        }
        $reponses = [];
        foreach ($programmes as $programme) {
            /** @var CampusProgram $programme */
            $groupes = OffresPubliques::groupes($programme);
            if ($question->group_code && $groupes->has($question->group_code)) {
                $groupes = $groupes->only([$question->group_code]);
            }
            foreach ($groupes as $groupe) {
                $horaire = ResoudreContexteQuestion::resumeSession($groupe);
                if ($horaire === '') {
                    continue;
                }
                $nom = implode(' · ', array_filter([$programme->title, $groupe['title'] ?? null]));
                $reponses[] = ['libelle' => $nom.' · '.$horaire, 'texte' => $nom.' : '.$horaire.(empty($groupe['full']) ? '.' : ' (complet).')];
            }
        }

        return $reponses;
    }

    /**
     * @param  array<string,mixed>  $publique
     * @return list<array{libelle:string,texte:string}>
     */
    private function formations(array $publique, SchoolEnquiry $question): array
    {
        $titres = $publique['formations']->pluck('title');

        return $question->program_id || $titres->isEmpty() ? []
            : [['libelle' => 'La liste de nos formations', 'texte' => 'Nous proposons : '.$titres->implode(', ').'.']];
    }

    /** @return list<array{libelle:string,texte:string}> */
    private function horairesDuSite(Campus $site): array
    {
        return $site->shifts ? [['libelle' => 'Nos horaires', 'texte' => 'Les cours ont lieu : '.PageProposal::libelle($site->shifts).'.']] : [];
    }

    /**
     * @param  array<string,mixed>  $publique
     * @return list<array{libelle:string,texte:string}>
     */
    private function inscriptions(array $publique): array
    {
        return $this->liste($publique['inscriptions']->toBase()->map(function (array $dossier): ?array {
            $details = array_filter([$dossier['where_to_apply'] ?? null, ...ElementRubrique::textesEtapes($dossier['steps'] ?? [])]);
            if ($details === []) {
                return null;
            }
            $annee = 'Inscription '.($dossier['school_year'] ?? '');

            return ['libelle' => trim($annee), 'texte' => trim($annee).' : '.implode('. ', array_map(fn (string $d): string => rtrim($d, ' .'), $details)).'.'];
        })->filter()->all());
    }

    /**
     * @param  array<array-key, array{libelle:string,texte:string}>  $reponses
     * @return list<array{libelle:string,texte:string}>
     */
    private function liste(array $reponses): array
    {
        return array_values($reponses);
    }
}
