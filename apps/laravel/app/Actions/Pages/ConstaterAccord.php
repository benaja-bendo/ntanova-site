<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\PublicationAgreement;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Model;

/** @extends VerifierAffichage<PublicationAgreement> */
final class ConstaterAccord extends VerifierAffichage
{
    /** Une nouvelle édition clôt la précédente en paraissant : un accord ouvert est toujours celui de la page. */
    protected function encoreEnLigne(Model $item, Campus $site): bool
    {
        return $item->closed_at === null;
    }

    protected function defaut(Model $item, Campus $site): ?string
    {
        return $this->conforme($this->public->fiche($site), $site, $item) ? null : 'La rubrique servie n’est pas celle de l’accord publié.';
    }

    /** Seule une personne clôt un accord : le contrôle n'y touche pas. */
    protected function remplacer(Model $item): void {}

    private function conforme(string $html, Campus $site, PublicationAgreement $accord): bool
    {
        $page = new DOMDocument;
        if (blank($html) || ! $page->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return false;
        }
        $zones = (new DOMXPath($page))->query('//main//section[@data-rubrique="'.$accord->section->value.'" and not(ancestor-or-self::*[@hidden or @aria-hidden="true"])]');
        if (! $zones) {
            return false;
        }
        $zone = $zones->item(0);
        if (! $zone instanceof DOMElement || $zones->length !== 1 || $zone->getAttribute('data-numero') !== (string) $site->public_number ||
            $zone->getAttribute('data-edition') !== (string) $accord->edition) {
            return false;
        }
        $lignes = [];
        foreach ($zone->childNodes as $enfant) {
            if (! $enfant instanceof DOMElement && blank($enfant->textContent)) {
                continue;
            }
            if (! $enfant instanceof DOMElement || $enfant->tagName !== 'p' || $enfant->hasAttribute('hidden') ||
                $enfant->hasAttribute('style') || $enfant->getAttribute('aria-hidden') === 'true' || $enfant->childElementCount) {
                return false;
            }
            $lignes[] = trim($enfant->textContent);
        }

        return $lignes === array_map($accord->section->affichage(...), $accord->lignes());
    }
}
