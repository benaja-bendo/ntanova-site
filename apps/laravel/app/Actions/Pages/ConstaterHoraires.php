<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\PageProposal;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ConstaterHoraires
{
    public function handle(PageProposal $proposition, string $origine): bool
    {
        $site = Campus::query()->publiques()->find($proposition->campus_id);
        // Une page plus récente convient : seuls comptent les horaires attendus, à la version servie aujourd'hui.
        if (! $site || $site->page_version <= $proposition->base_version || PageProposal::ranger($site->shifts) !== $proposition->shifts) {
            return false;
        }
        $url = $origine.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
        try {
            $reponse = Http::withoutRedirecting()->timeout(4)->withHeaders(['Cache-Control' => 'no-cache'])->get($url);
            $conforme = $reponse->ok() && $this->conforme($reponse->body(), $site);
        } catch (ConnectionException) {
            $conforme = false;
        }

        // L'attente HTTP est hors transaction. Un retrait ou une nouvelle version l'emporte.
        return DB::transaction(function () use ($proposition, $site, $conforme): bool {
            $aJour = Campus::query()->publiques()->lockForUpdate()->find($site->id);
            $item = PageProposal::query()->lockForUpdate()->findOrFail($proposition->id);
            if (! $aJour || $aJour->page_version !== $site->page_version || $aJour->shifts !== $site->shifts
                || ! in_array($item->status, ['diffusee', 'echec'], true) || $item->revision !== $proposition->revision) {
                return false;
            }
            $item->status = $conforme ? 'constatee' : 'echec';
            $item->save();
            activity('page')->performedOn($item)->causedByAnonymous()->event($item->status)
                ->withProperties(['version' => $site->page_version])->log('Constat de la page');

            return $conforme;
        });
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
