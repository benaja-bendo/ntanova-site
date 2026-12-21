<?php

namespace App\Actions\Pages;

use App\Actions\Dialogue\DirectionJoignable;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Support\AdressesPubliques;
use App\Support\Enseignement;
use Illuminate\Support\Str;

final readonly class PresenterSite
{
    public function __construct(private ConfirmerFiche $confirmation, private DirectionJoignable $dialogue, private OffresPubliques $offres) {}

    /** @param array<string,string> $choix
     * @return array<string,mixed>
     */
    public function handle(Campus $site, array $choix): array
    {
        $ecole = $site->institution;
        $nom = $ecole->name;
        $lieu = implode(' · ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city])));
        $titre = implode(' — ', array_unique(array_filter([$nom, $site->label, $site->city])));
        $cheminPage = route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/';
        $canonique = AdressesPubliques::absolue($cheminPage);
        $public = $this->confirmation->presentation($site);
        $offres = $this->offres->handle($site, $choix, $public['classesAccord']);
        $mediasMasques = CampusSectionProposal::query()->aSuivre()
            ->where('institution_id', $site->institution_id)->where('section', 'photos')
            ->where('urgent', true)->pluck('target_key')->all();
        $telMasque = CampusSectionProposal::query()->aSuivre()
            ->where('campus_id', $site->id)->where('section', 'telephone')
            ->where('urgent', true)->exists();

        $logo = $ecole->media->reject(fn ($m) => in_array($m->id, $mediasMasques, true))->firstWhere('kind', 'logo');
        $mediasVisibles = $site->media->reject(fn ($m) => in_array($m->id, $mediasMasques, true));
        $couverture = $mediasVisibles->firstWhere('kind', 'cover') ?? $mediasVisibles->firstWhere('kind', 'signboard');
        $galerie = $mediasVisibles->where('kind', 'gallery');
        $accord = $telMasque ? null : ($public['rubriques']['telephone'] ?? null);
        $autorise = $telMasque ? null : ($accord['lignes'][0] ?? ($site->public_phone_agreed_on && $site->public_phone ? '+'.$site->public_phone : null));
        if ($telMasque) {
            unset($public['rubriques']['telephone']);
        }
        $telephone = $autorise ?? ($site->signboard_phone ? '+'.$site->signboard_phone : null);
        $sourceTelephone = $autorise
            ? 'Publication autorisée le '.Enseignement::date($accord['date'] ?? $site->public_phone_agreed_on).'.'
            : ($site->surveyed_at ? 'Numéro relevé sur l’enseigne, à confirmer.' : 'Numéro non confirmé par l’établissement · Source indiquée, enseigne.');
        $whatsapp = $autorise && $public['confirmation'] ? 'https://wa.me/'.ltrim($autorise, '+') : null;
        $joignable = $this->dialogue->handle($site);
        $position = $site->latitude !== null && $site->longitude !== null;
        $terrain = $position && $site->position_source === 'relais';
        $origine = match ($site->position_source) {
            'relais' => 'Position relevée sur place',
            'ecole' => 'Position donnée par l’établissement',
            'carte_en_ligne' => 'Position prise sur une carte en ligne',
            default => null,
        };
        $autres = Campus::query()->publiques()->where('institution_id', $site->institution_id)
            ->whereKeyNot($site->id)->orderBy('public_number')
            ->get(['label', 'public_number', 'public_slug', 'neighbourhood', 'district', 'city']);
        $donnees = array_filter([
            '@context' => 'https://schema.org', '@type' => 'EducationalOrganization',
            'name' => $nom, 'url' => $canonique,
            'address' => array_filter(['@type' => 'PostalAddress', 'addressCountry' => 'CG', 'addressLocality' => $site->city]),
            'geo' => $terrain ? ['@type' => 'GeoCoordinates', 'latitude' => $site->latitude, 'longitude' => $site->longitude] : null,
            'telephone' => $autorise,
        ]);
        $court = route('annuaire.numero', $site->public_number).'/'.($offres['selection'] ? '?'.$offres['selection'] : '');
        $intitules = implode(', ', $offres['formations']->take(3)->pluck('title')->all()) ?: implode(', ', $offres['cycles']);
        $resume = $site->curriculum_note ?: $intitules;
        $description = Str::limit($titre.'. '.($resume ? $resume.'. ' : '').($site->landmark ?: 'Consultez les renseignements sur ce site et préparez vos questions.'), 161);

        return [
            ...$public, ...$offres, ...compact('resume', 'joignable', 'logo', 'couverture', 'galerie', 'whatsapp', 'sourceTelephone', 'site', 'ecole', 'nom', 'lieu', 'titre', 'description', 'canonique', 'cheminPage', 'autres', 'donnees',
                'telephone', 'position', 'terrain', 'origine', 'court', 'choix'),
            'type' => Enseignement::TYPES[$ecole->kind] ?? null,
            'numero' => $site->public_number,
        ];
    }
}
