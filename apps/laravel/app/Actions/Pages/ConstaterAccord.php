<?php

namespace App\Actions\Pages;

use App\Models\Campus;
use App\Models\PublicationAgreement;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class ConstaterAccord
{
    public function handle(PublicationAgreement $accord, string $origine): bool
    {
        $site = Campus::query()->publiques()->find($accord->campus_id);
        if (! $site || ! $accord->intact() || $accord->expire()) {
            return false;
        }
        $url = $origine.route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
        try {
            $reponse = Http::withoutRedirecting()->timeout(4)->withHeaders(['Cache-Control' => 'no-cache'])->get($url);
            $conforme = $reponse->ok() && $this->conforme($reponse->body(), $site, $accord);
        } catch (ConnectionException) {
            $conforme = false;
        }

        return DB::transaction(function () use ($accord, $site, $conforme): bool {
            $actuel = Campus::query()->publiques()->lockForUpdate()->find($site->id);
            $item = PublicationAgreement::query()->lockForUpdate()->findOrFail($accord->id);
            if (! $actuel || $actuel->public_number !== $site->public_number || $actuel->public_slug !== $site->public_slug ||
                ! in_array($item->status, ['diffuse', 'echec'], true) || $item->revision !== $accord->revision ||
                $item->fingerprint !== $accord->fingerprint || ! $item->intact() || $item->expire()) {
                return false;
            }
            $item->observed_at = $conforme ? now() : null;
            $item->status = $conforme ? 'constate' : 'echec';
            $item->revision++;
            $item->save();
            $item->tracer(null, $item->status);

            return $conforme;
        });
    }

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

        return $lignes === $accord->lignes();
    }
}
