<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Support\Enseignement;
use Dom\HTMLDocument;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Constat anonyme, rejouable et borné d'une première publication de brouillon sur la page publique.
 * Fonctionne même lorsque la première publication n'inclut aucune proposition de rubrique supplémentaire.
 */
final class ConstaterPublicationBrouillon
{
    public function handle(CampusPublicationProposal $proposition, string $origine): bool
    {
        $site = Campus::query()->publiques()->with('institution')->find($proposition->campus_id);
        if (! $site || ! in_array($proposition->status, CampusPublicationProposal::A_VERIFIER, true)) {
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
                [$conforme, $erreur] = $this->verifierHtml($reponse->body(), $site, $proposition);
            }
        } catch (ConnectionException $e) {
            $conforme = false;
            $erreur = 'Serveur public injoignable lors du constat : '.$e->getMessage();
        }

        return DB::transaction(function () use ($proposition, $site, $conforme, $erreur): bool {
            $actuel = Campus::query()->publiques()->lockForUpdate()->find($site->id);
            $item = CampusPublicationProposal::query()->lockForUpdate()->findOrFail($proposition->id);

            if (! $actuel
                || $actuel->page_version !== $site->page_version
                || ! in_array($item->status, CampusPublicationProposal::A_VERIFIER, true)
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
                $item->last_check_error = mb_substr($erreur ?: 'Contenu publié attendu absent de la page servie.', 0, 500);
            }
            $item->save();
            $item->tracer(null, $item->status);

            return $conforme;
        });
    }

    /**
     * @return array{0:bool,1:?string}
     */
    private function verifierHtml(string $html, Campus $site, CampusPublicationProposal $item): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $fiche = $document->querySelector('main article[data-fiche]');
        if (! $fiche) {
            return [false, 'Repère HTML data-fiche absent de la réponse servie.'];
        }

        $numServi = $fiche->getAttribute('data-fiche');
        $verServie = (int) $fiche->getAttribute('data-version-page');
        $versionAttendue = max($item->base_version + 1, (int) ($item->snapshot['published_page_version'] ?? 0));

        if ($numServi !== (string) $site->public_number) {
            return [false, 'Numéro de fiche servi inattendu ('.$numServi.').'];
        }
        if ($verServie < $versionAttendue || $verServie !== $site->page_version) {
            return [false, 'Ancienne version de page servie (v'.$verServie.' au lieu de v'.$site->page_version.').'];
        }

        $texte = Str::squish($fiche->textContent);
        $snap = $item->snapshot ?? [];

        $nomAttendu = Str::squish((string) ($snap['nom_etablissement'] ?? $site->institution->name));
        if ($nomAttendu !== '' && ! str_contains($texte, $nomAttendu)) {
            return [false, 'Le nom d’établissement attendu est absent de la page publique.'];
        }

        $villeAttendue = Str::squish((string) ($snap['ville_candidate'] ?? $site->city ?? ''));
        if ($villeAttendue !== '' && ! str_contains($texte, $villeAttendue)) {
            return [false, 'La localité attendue est absente de la page publique.'];
        }

        foreach ($snap['cycles_candidats'] ?? [] as $cycle) {
            $libelle = Enseignement::CYCLES[$cycle] ?? null;
            if ($libelle !== null && ! str_contains($texte, $libelle)) {
                return [false, 'Le cycle « '.$libelle.' » retenu lors de la première publication est absent de la page publique.'];
            }
        }

        $repereAttendu = Str::squish((string) ($snap['repere_candidat'] ?? ''));
        if ($repereAttendu !== '' && ($snap['cycles_candidats'] ?? []) === [] && ! str_contains($texte, $repereAttendu)) {
            return [false, 'Le repère de localisation retenu est absent de la page publique.'];
        }

        $refPrivee = Str::squish((string) ($item->source_reference ?? ''));
        if ($refPrivee !== '' && mb_strlen($refPrivee) >= 4 && str_contains($html, $refPrivee)) {
            return [false, 'Fuite détectée : la référence privée de source apparaît dans le HTML public.'];
        }

        return [true, null];
    }
}
