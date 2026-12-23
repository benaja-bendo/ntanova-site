<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\PageProposal;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Database\Eloquent\Model;

/** @extends VerifierAffichage<PageProposal> */
final class ConstaterHoraires extends VerifierAffichage
{
    protected function encoreEnLigne(Model $item, Campus $site): bool
    {
        return PageProposal::ranger($site->shifts) === $item->shifts;
    }

    protected function defaut(Model $item, Campus $site): ?string
    {
        return $this->conforme($this->public->fiche($site), $site) ? null : 'Les horaires servis ne sont pas ceux qui ont été publiés.';
    }

    private function conforme(string $html, Campus $site): bool
    {
        if (blank($html)) {
            return false;
        }
        $page = new DOMDocument;
        if (! $page->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return false;
        }
        $zones = (new DOMXPath($page))->query('//main//*[@data-horaires-servis and not(ancestor-or-self::*[@hidden or @aria-hidden="true"])]');
        if (! $zones || $zones->length !== 1) {
            return false;
        }
        $zone = $zones->item(0);

        return $zone instanceof DOMElement && $zone->tagName === 'p'
            && $zone->getAttribute('data-numero') === (string) $site->public_number
            && $zone->getAttribute('data-version') === (string) $site->page_version
            && $zone->getAttribute('data-horaires-servis') === implode(' ', $site->shifts)
            && trim($zone->textContent) === PageProposal::libelle($site->shifts);
    }
}
