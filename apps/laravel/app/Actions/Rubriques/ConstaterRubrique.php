<?php

namespace App\Actions\Rubriques;

use App\Actions\Pages\VerifierAffichage;
use App\Models\Campus;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Support\Enseignement;
use App\Support\SitePublic;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Une rubrique se vérifie sur le contenu réellement rendu ou retiré, jamais sur une simple réponse correcte du serveur.
 *
 * @extends VerifierAffichage<CampusSectionProposal>
 */
final class ConstaterRubrique extends VerifierAffichage
{
    public function __construct(SitePublic $public, private ElementRubrique $element)
    {
        parent::__construct($public);
    }

    protected function encoreEnLigne(Model $item, Campus $site): bool
    {
        return $this->element->encoreEnLigne($item, $site);
    }

    protected function defaut(Model $item, Campus $site): ?string
    {
        $html = $this->public->fiche($site);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $fiche = $document->querySelector('main article[data-fiche]');
        if (! $fiche) {
            return 'Repère HTML data-fiche absent de la réponse servie.';
        }

        $numServi = $fiche->getAttribute('data-fiche');
        $verServie = (int) $fiche->getAttribute('data-version-page');
        if ($numServi !== (string) $site->public_number) {
            return 'Numéro de fiche servi inattendu ('.$numServi.').';
        }
        if ($verServie < $item->base_version + 1 || $verServie !== $site->page_version) {
            return 'Ancienne version de page servie (v'.$verServie.' au lieu de v'.$site->page_version.').';
        }

        $texte = Str::squish($fiche->textContent);
        $apres = $item->payload['apres'] ?? [];
        // Une autre demande a pu changer un champ voisin : la page montre la valeur en ligne, pas celle de l'envoi.
        $champ = fn (string $nom, ?string $enLigne): string => filled($apres[$nom] ?? null) ? (string) $enLigne : '';

        if ($item->operation === 'retirer') {
            return $this->verifierRetrait($texte, $html, $site, $item);
        }

        return match ($item->section) {
            'identite' => $this->verifierTextePresent($texte, $champ('name', $site->institution->name), 'Nom d’établissement absent.'),
            'localisation' => $this->verifierLocalisation($texte, $champ('city', $site->city), $champ('landmark', $site->landmark)),
            'enseignement' => $this->verifierEnseignement($texte, array_intersect($apres['cycles'] ?? [], $site->cycles()->actifs()->pluck('cycle')->all())),
            'equipements' => $this->verifierEquipements($texte, $apres['facts'] ?? [], $site->facts ?? []),
            'places_effectifs' => null,
            'mot_direction' => $this->verifierTextePresent($texte, $champ('statement_body', $site->statement_body), 'Mot de la direction absent.'),
            'admissions' => $this->verifierTextePresent($texte, (string) ($apres['school_year'] ?? ''), 'Année d’admission absente.'),
            'agrements' => $this->verifierTextePresent($texte, (string) ($apres['reference'] ?? ''), 'Référence administrative absente.'),
            'actualites' => $this->verifierTextePresent($texte, (string) ($apres['title'] ?? ''), 'Actualité absente.'),
            'photos' => $this->verifierPhoto($html, $item),
            default => null,
        };
    }

    private function verifierRetrait(string $texte, string $html, Campus $site, CampusSectionProposal $item): ?string
    {
        if ($item->section === 'telephone') {
            $numero = (string) ($item->payload['numero'] ?? '');
            if ($numero !== '' && (str_contains($html, $numero) || str_contains($html, '+'.$numero))) {
                return 'Le numéro retiré apparaît encore dans le HTML public.';
            }

            return null;
        }

        if ($item->section === 'photos') {
            $code = (string) ($item->payload['public_code'] ?? '');
            if ($code !== '') {
                if (str_contains($html, $code)) {
                    return 'La photo retirée est encore référencée dans le HTML public.';
                }
                $repMedia = $this->public->lire(route('annuaire.media', [$site->public_number, $code, 'apercu'], false));
                if ($repMedia->status() !== 404) {
                    return 'L’URL de la photo retirée répond encore HTTP '.$repMedia->status().'.';
                }
            }

            return null;
        }

        if ($item->section === 'mot_direction') {
            $ancien = (string) ($item->payload['avant']['statement_body'] ?? '');
            if ($ancien !== '' && str_contains($texte, Str::squish($ancien))) {
                return 'L’ancien mot de la direction est encore visible.';
            }

            return null;
        }

        if ($item->section === 'actualites') {
            $titre = (string) ($item->payload['avant']['title'] ?? '');
            if ($titre !== '' && str_contains($texte, Str::squish($titre))) {
                return 'L’actualité retirée est encore visible.';
            }

            return null;
        }

        return null;
    }

    private function verifierPhoto(string $html, CampusSectionProposal $item): ?string
    {
        $code = CampusMedia::query()->find($item->payload['media_id'] ?? null)?->public_code;

        return $code === null || str_contains($html, $code) ? null : 'La photo publiée est absente de la page.';
    }

    private function verifierTextePresent(string $texte, string $attendu, string $message): ?string
    {
        $propre = Str::squish($attendu);
        if ($propre === '') {
            return null;
        }

        return str_contains($texte, $propre) ? null : $message;
    }

    private function verifierLocalisation(string $texte, string $ville, string $repere): ?string
    {
        $ville = Str::squish($ville);
        if ($ville !== '' && ! str_contains($texte, $ville)) {
            return 'La ville attendue est absente de la page publique.';
        }
        $repere = Str::squish($repere);
        if ($repere !== '' && ! str_contains($texte, $repere)) {
            return 'Le repère de localisation attendu est absent de la page publique.';
        }

        return null;
    }

    /** @param array<int,string> $cycles
     */
    private function verifierEnseignement(string $texte, array $cycles): ?string
    {
        foreach ($cycles as $cycle) {
            $libelle = Enseignement::CYCLES[$cycle] ?? null;
            if ($libelle !== null && ! str_contains($texte, $libelle)) {
                return 'Le cycle « '.$libelle.' » est absent de la page publique.';
            }
        }

        return null;
    }

    /** @param list<array<string,mixed>> $demandes
     * @param  list<array<string,mixed>>  $enLigne
     */
    private function verifierEquipements(string $texte, array $demandes, array $enLigne): ?string
    {
        foreach ($enLigne as $fait) {
            if (in_array($fait['key'] ?? null, array_column($demandes, 'key'), true) && ($fait['value'] ?? '') !== 'non_precise' && filled($fait['label'] ?? null)) {
                if (! str_contains($texte, (string) $fait['label'])) {
                    return 'L’équipement « '.$fait['label'].' » est absent de la page publique.';
                }
            }
        }

        return null;
    }
}
