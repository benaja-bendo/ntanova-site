<?php

namespace App\Http\Controllers;

use App\Actions\Recherche\LieuxPublics;
use App\Models\Campus;
use App\Support\AdressesPubliques;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use XMLWriter;

final class ReferencementController extends Controller
{
    /** Les noms que l’adresse ne suffit pas à dire. */
    private const NOMS = ['/orienter/domaines/' => 'Domaines d’études', '/orienter/pour-un-enfant/' => 'Trouver une école pour un enfant',
        '/orienter/apres-le-bac/' => 'Étudier après le bac', '/orienter/me-former/' => 'Se former'];

    private const PAGES = ['/', '/ecoles/', '/orienter/', '/orienter/domaines/', '/orienter/pour-un-enfant/', '/orienter/apres-le-bac/', '/orienter/me-former/', '/villes/', '/pour-les-ecoles/', '/a-propos/', '/donnees/', '/methode/', '/confidentialite/', '/mentions-legales/'];

    public function robots(): Response
    {
        return $this->texte(view('robots', ['ouvert' => AdressesPubliques::indexable(), 'plan' => AdressesPubliques::absolue('sitemap.xml')])->render());
    }

    public function securite(): Response
    {
        $adresse = config('contributions.courriel');
        $contact = filter_var($adresse, FILTER_VALIDATE_EMAIL) ? 'mailto:'.$adresse : AdressesPubliques::absolue('mentions-legales/');
        $fin = now('UTC')->addDays(364)->startOfDay()->toIso8601ZuluString();

        return $this->texte("Contact: $contact\nExpires: $fin\nPreferred-Languages: fr, en\nCanonical: ".AdressesPubliques::absolue('.well-known/security.txt')."\n");
    }

    public function plan(LieuxPublics $localites): Response
    {
        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNS(null, 'urlset', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        if (AdressesPubliques::indexable()) {
            foreach ($this->pages($localites) as $chemin => $nom) {
                $xml->startElement('url');
                $xml->writeElement('loc', AdressesPubliques::absolue($chemin));
                $xml->endElement();
            }
        }
        $xml->endElement();
        $xml->endDocument();

        return response($xml->outputMemory(), 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    public function reperes(LieuxPublics $localites): Response
    {
        $texte = "# NTanova\n\n> Annuaire des écoles et formations en République du Congo (Congo-Brazzaville). La couverture est partielle. Vérifiez les dates et contactez l’établissement avant de vous déplacer.\n\n";
        if (AdressesPubliques::indexable()) {
            foreach ($this->pages($localites) as $chemin => $nom) {
                $libelle = Str::squish(str_replace(['[', ']', '<', '>', '\\'], ' ', $nom));
                $texte .= '- ['.$libelle.']('.AdressesPubliques::absolue($chemin).")\n";
            }
        }

        return $this->texte($texte);
    }

    /** @return iterable<string,string> */
    private function pages(LieuxPublics $localites): iterable
    {
        $fixes = self::PAGES;
        if (config('contributions.ouvertes')) {
            array_push($fixes, '/contact/', '/contribuer/');
        }
        foreach ($fixes as $page) {
            yield $page => self::NOMS[$page] ?? (Str::ucfirst(str_replace('-', ' ', trim($page, '/'))) ?: 'Accueil');
        }
        foreach ($localites->tous() as $lieu) {
            if ($lieu['total'] > 0) {
                yield '/ecoles/'.$lieu['chemin'].'/' => $lieu['nom'];
            }
        }
        foreach (Campus::query()->publiques()->join('institutions as ecole', 'campuses.institution_id', '=', 'ecole.id')
            ->orderBy('public_number')->select(['public_slug', 'public_number', 'ecole.name as nom', 'city', 'label'])->cursor() as $site) {
            yield '/ecoles/'.$site->public_slug.'-'.$site->public_number.'/' => implode(' · ', array_filter([$site->getAttribute('nom'), $site->label, $site->city]));
        }
    }

    private function texte(string $texte): Response
    {
        return response($texte, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
