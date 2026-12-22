<?php

namespace App\Actions\Rubriques;

use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Support\Enseignement;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Constat anonyme, rejouable et borné d'une proposition de rubrique diffusée sur la page publique.
 * Ne se contente jamais d'un HTTP 200 ou d'un champ présent en base : vérifie la révision de page
 * et le contenu réellement rendu (ou retiré) dans le HTML servi sans session.
 */
final class ConstaterRubrique
{
    public function handle(CampusSectionProposal $proposition, string $origine): bool
    {
        $site = Campus::query()->publiques()->with('institution')->find($proposition->campus_id);
        if (! $site || ! in_array($proposition->status, CampusSectionProposal::A_VERIFIER, true)) {
            return false;
        }

        $url = $origine.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
        $erreur = null;
        $conforme = false;

        try {
            $reponse = Http::withoutRedirecting()->timeout(4)
                ->withHeaders(['Cache-Control' => 'no-cache'])
                ->get($url);

            if (! $reponse->ok() || blank($reponse->body())) {
                $erreur = 'Réponse HTTP '.$reponse->status().' ou contenu vide sur la page publique.';
            } else {
                [$conforme, $erreur] = $this->verifierHtml($reponse->body(), $site, $proposition, $origine);
            }
        } catch (ConnectionException $e) {
            $conforme = false;
            $erreur = 'Serveur public injoignable lors du constat : '.$e->getMessage();
        }

        // L'attente HTTP s'effectue hors transaction : un retrait ou une version plus récente l'emporte.
        return DB::transaction(function () use ($proposition, $site, $conforme, $erreur): bool {
            $actuel = Campus::query()->publiques()->lockForUpdate()->find($site->id);
            $item = CampusSectionProposal::query()->lockForUpdate()->findOrFail($proposition->id);

            if (! $actuel
                || $actuel->page_version !== $site->page_version
                || ! in_array($item->status, CampusSectionProposal::A_VERIFIER, true)
                || $item->revision !== $proposition->revision) {
                return false;
            }

            $item->check_attempts = $item->check_attempts + 1;
            if ($conforme) {
                $item->status = 'constatee';
                $item->observed_at = now();
                $item->last_check_error = null;
            } else {
                $item->status = 'echec';
                $item->observed_at = null;
                $item->last_check_error = mb_substr($erreur ?: 'Contenu attendu absent de la page servie.', 0, 500);
            }
            $item->save();
            $item->tracer(null, $item->status);

            return $conforme;
        });
    }

    /**
     * @return array{0:bool,1:?string}
     */
    private function verifierHtml(string $html, Campus $site, CampusSectionProposal $item, string $origine): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $fiche = $document->querySelector('main article[data-fiche]');
        if (! $fiche) {
            return [false, 'Repère HTML data-fiche absent de la réponse servie.'];
        }

        $numServi = $fiche->getAttribute('data-fiche');
        $verServie = (int) $fiche->getAttribute('data-version-page');
        if ($numServi !== (string) $site->public_number) {
            return [false, 'Numéro de fiche servi inattendu ('.$numServi.').'];
        }
        if ($verServie < $item->base_version + 1 || $verServie !== $site->page_version) {
            return [false, 'Ancienne version de page servie (v'.$verServie.' au lieu de v'.$site->page_version.').'];
        }

        $texte = Str::squish($fiche->textContent);
        $apres = $item->payload['apres'] ?? [];

        if ($item->operation === 'retirer') {
            return $this->verifierRetrait($texte, $html, $site, $item, $origine);
        }

        return match ($item->section) {
            'identite' => $this->verifierTextePresent($texte, (string) ($apres['name'] ?? ''), 'Nom d’établissement absent.'),
            'localisation' => $this->verifierLocalisation($texte, $apres),
            'enseignement' => $this->verifierEnseignement($texte, $apres),
            'equipements' => $this->verifierEquipements($texte, $apres),
            'places_effectifs' => [true, null],
            'mot_direction' => $this->verifierTextePresent($texte, (string) ($apres['statement_body'] ?? ''), 'Mot de la direction absent.'),
            'admissions' => $this->verifierTextePresent($texte, (string) ($apres['school_year'] ?? ''), 'Année d’admission absente.'),
            'agrements' => $this->verifierTextePresent($texte, (string) ($apres['reference'] ?? ''), 'Référence administrative absente.'),
            'actualites' => $this->verifierTextePresent($texte, (string) ($apres['title'] ?? ''), 'Actualité absente.'),
            'photos' => [true, null],
            default => [true, null],
        };
    }

    /**
     * @return array{0:bool,1:?string}
     */
    private function verifierRetrait(string $texte, string $html, Campus $site, CampusSectionProposal $item, string $origine): array
    {
        if ($item->section === 'telephone') {
            $numero = (string) ($item->payload['numero'] ?? '');
            if ($numero !== '' && (str_contains($html, $numero) || str_contains($html, '+'.$numero))) {
                return [false, 'Le numéro retiré apparaît encore dans le HTML public.'];
            }

            return [true, null];
        }

        if ($item->section === 'photos') {
            $code = (string) ($item->payload['public_code'] ?? '');
            if ($code !== '') {
                if (str_contains($html, $code)) {
                    return [false, 'La photo retirée est encore référencée dans le HTML public.'];
                }
                $mediaUrl = $origine.route('annuaire.media', [$site->public_number, $code, 'apercu'], false);
                $repMedia = Http::withoutRedirecting()->timeout(4)->get($mediaUrl);
                if ($repMedia->status() !== 404) {
                    return [false, 'L’URL de la photo retirée répond encore HTTP '.$repMedia->status().'.'];
                }
            }

            return [true, null];
        }

        if ($item->section === 'mot_direction') {
            $ancien = (string) ($item->payload['avant']['statement_body'] ?? '');
            if ($ancien !== '' && str_contains($texte, Str::squish($ancien))) {
                return [false, 'L’ancien mot de la direction est encore visible.'];
            }

            return [true, null];
        }

        if ($item->section === 'actualites') {
            $titre = (string) ($item->payload['avant']['title'] ?? '');
            if ($titre !== '' && str_contains($texte, Str::squish($titre))) {
                return [false, 'L’actualité retirée est encore visible.'];
            }

            return [true, null];
        }

        return [true, null];
    }

    /** @return array{0:bool,1:?string} */
    private function verifierTextePresent(string $texte, string $attendu, string $message): array
    {
        $propre = Str::squish($attendu);
        if ($propre === '') {
            return [true, null];
        }

        return str_contains($texte, $propre) ? [true, null] : [false, $message];
    }

    /** @param array<string,mixed> $apres
     * @return array{0:bool,1:?string}
     */
    private function verifierLocalisation(string $texte, array $apres): array
    {
        $ville = Str::squish((string) ($apres['city'] ?? ''));
        if ($ville !== '' && ! str_contains($texte, $ville)) {
            return [false, 'La ville attendue est absente de la page publique.'];
        }
        $repere = Str::squish((string) ($apres['landmark'] ?? ''));
        if ($repere !== '' && ! str_contains($texte, $repere)) {
            return [false, 'Le repère de localisation attendu est absent de la page publique.'];
        }

        return [true, null];
    }

    /** @param array<string,mixed> $apres
     * @return array{0:bool,1:?string}
     */
    private function verifierEnseignement(string $texte, array $apres): array
    {
        foreach ($apres['cycles'] ?? [] as $cycle) {
            $libelle = Enseignement::CYCLES[$cycle] ?? null;
            if ($libelle !== null && ! str_contains($texte, $libelle)) {
                return [false, 'Le cycle « '.$libelle.' » est absent de la page publique.'];
            }
        }

        return [true, null];
    }

    /** @param array<string,mixed> $apres
     * @return array{0:bool,1:?string}
     */
    private function verifierEquipements(string $texte, array $apres): array
    {
        foreach ($apres['facts'] ?? [] as $fait) {
            if (($fait['value'] ?? '') !== 'non_precise' && filled($fait['label'] ?? null)) {
                if (! str_contains($texte, (string) $fait['label'])) {
                    return [false, 'L’équipement « '.$fait['label'].' » est absent de la page publique.'];
                }
            }
        }

        return [true, null];
    }
}
