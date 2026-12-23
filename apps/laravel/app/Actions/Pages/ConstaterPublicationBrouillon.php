<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\CampusPublicationProposal;
use App\Support\Enseignement;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Une première publication se vérifie sur la page entière, même quand elle n'emporte aucune rubrique proposée.
 *
 * @extends VerifierAffichage<CampusPublicationProposal>
 */
final class ConstaterPublicationBrouillon extends VerifierAffichage
{
    /** La fiche parue reste celle de cette publication tant qu'elle n'est pas retirée. */
    protected function encoreEnLigne(Model $item, Campus $site): bool
    {
        return true;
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
        $versionAttendue = max($item->base_version + 1, (int) ($item->snapshot['published_page_version'] ?? 0));

        if ($numServi !== (string) $site->public_number) {
            return 'Numéro de fiche servi inattendu ('.$numServi.').';
        }
        if ($verServie < $versionAttendue || $verServie !== $site->page_version) {
            return 'Ancienne version de page servie (v'.$verServie.' au lieu de v'.$site->page_version.').';
        }

        $texte = Str::squish($fiche->textContent);
        $snap = $item->snapshot ?? [];

        // Ce qui a changé depuis se vérifie avec la demande qui l'a changé.
        $nomAttendu = Str::squish($site->institution->name);
        if ($nomAttendu !== '' && ! str_contains($texte, $nomAttendu)) {
            return 'Le nom d’établissement attendu est absent de la page publique.';
        }

        $villeAttendue = Str::squish((string) ($site->city ?? ''));
        if ($villeAttendue !== '' && ! str_contains($texte, $villeAttendue)) {
            return 'La localité attendue est absente de la page publique.';
        }

        foreach (array_intersect($snap['cycles_candidats'] ?? [], $site->cycles()->actifs()->pluck('cycle')->all()) as $cycle) {
            $libelle = Enseignement::CYCLES[$cycle] ?? null;
            if ($libelle !== null && ! str_contains($texte, $libelle)) {
                return 'Le cycle « '.$libelle.' » retenu lors de la première publication est absent de la page publique.';
            }
        }

        $repereAttendu = Str::squish((string) ($snap['repere_candidat'] ?? ''));
        if ($repereAttendu !== '' && $repereAttendu === Str::squish((string) $site->landmark) && ($snap['cycles_candidats'] ?? []) === [] && ! str_contains($texte, $repereAttendu)) {
            return 'Le repère de localisation retenu est absent de la page publique.';
        }

        $refPrivee = Str::squish((string) ($item->source_reference ?? ''));
        if ($refPrivee !== '' && mb_strlen($refPrivee) >= 4 && str_contains($html, $refPrivee)) {
            return 'Fuite détectée : la référence privée de source apparaît dans le HTML public.';
        }

        return null;
    }
}
