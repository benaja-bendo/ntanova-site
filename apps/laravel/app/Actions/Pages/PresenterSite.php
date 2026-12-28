<?php

namespace App\Actions\Pages;

use App\Actions\Dialogue\DirectionJoignable;
use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\CampusSectionProposal;
use App\Support\AdressesPubliques;
use App\Support\Enseignement;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final readonly class PresenterSite
{
    /** Les façons de joindre l'école, de la meilleure à la dernière : la première qui existe est la seule action pleine. */
    public const ACTIONS = [
        'telephone' => 'Appeler', 'question' => 'Poser une question à l’école', 'site_web' => 'Voir le site web',
        'repere' => 'Voir le repère', 'carte' => 'Voir sur la carte', 'prevenir' => 'Prévenir NTanova',
    ];

    /** Vrai dans tous les cas : jamais eu d'accord, numéro masqué ou retiré. */
    public const SANS_CONTACT = 'Aucun numéro de cette école n’est publié sur NTanova.';

    public function __construct(private ConfirmerFiche $confirmation, private DirectionJoignable $dialogue, private OffresPubliques $offres, private NumeroEnseigne $enseigne, private NumeroPublic $numero) {}

    /** @param array<string,string> $choix
     * @return array<string,mixed>
     */
    public function handle(Campus $site, array $choix): array
    {
        $ecole = $site->institution;
        $nom = $ecole->name;
        $lieu = implode(' · ', array_unique(array_filter([$site->neighbourhood, $site->district, $site->city])));
        $titre = implode(' — ', array_unique(array_filter([$nom, $site->label, $site->city])));
        $cheminPage = $site->public_number && $site->public_slug
            ? route('annuaire.fiche', [$site->public_slug, $site->public_number], false).'/'
            : '/ecoles/';
        $canonique = AdressesPubliques::absolue($cheminPage);
        $public = $this->confirmation->presentation($site);
        $offres = $this->offres->handle($site, $choix, $public['classesAccord']);
        $mediasMasques = CampusSectionProposal::query()->aSuivre()
            ->where('institution_id', $site->institution_id)->where('section', 'photos')
            ->where('urgent', true)->pluck('target_key')->all();
        $retraits = $this->enseigne->retraits($site);

        $logo = $ecole->media->reject(fn ($m) => in_array($m->id, $mediasMasques, true))->firstWhere('kind', 'logo');
        $mediasVisibles = $site->media->reject(fn ($m) => in_array($m->id, $mediasMasques, true));
        $codesVisibles = $mediasVisibles->pluck('public_code')->all();
        $couverture = $mediasVisibles->firstWhere('kind', 'cover') ?? $mediasVisibles->firstWhere('kind', 'signboard');
        $galerie = $mediasVisibles->where('kind', 'gallery');

        // Retirer aussi tout média urgent/retiré des liens attachés aux actualités
        if (isset($offres['actualites'])) {
            $offres['actualites'] = $offres['actualites']->map(function (array $article) use ($codesVisibles): array {
                if (! empty($article['media_code']) && ! in_array($article['media_code'], $codesVisibles, true)) {
                    $article['media_code'] = null;
                    $article['media_caption'] = null;
                }

                return $article;
            });
        }

        // D3 : une urgence téléphonique masque immédiatement la même valeur normalisée sur toutes les sources du site
        // (accord, public_phone ET signboard_phone), sans masquer un autre numéro donné par l'école ni étendre à d'autres sites.
        // Le numéro de l'enseigne, que l'école n'a pas relu, ne prend jamais la place : voir NumeroEnseigne.
        // Pour une fin ordinaire d'accord, A3 conserve le repli sur l'enseigne avec sa provenance et sans WhatsApp.
        $accordBrut = $public['rubriques']['telephone'] ?? null;
        $numAccord = $accordBrut['lignes'][0] ?? null;
        if ($numAccord !== null && $this->numero->bloque($numAccord, $retraits)) {
            $accord = null;
            unset($public['rubriques']['telephone']);
        } else {
            $accord = $accordBrut;
        }

        ['autorise' => $autorise, 'enseigne' => $enseigne] = $this->numero->choisir($site, $accord['lignes'][0] ?? null, $retraits);
        $telephone = $autorise ?? $enseigne;
        $sourceTelephone = $autorise
            ? 'Publication autorisée le '.Enseignement::date($accord['date'] ?? $site->public_phone_agreed_on).'.'
            : ($site->surveyed_at ? 'Numéro relevé sur l’enseigne, à confirmer.' : 'Numéro non confirmé par l’établissement. Il vient de l’enseigne.');
        $whatsapp = $autorise && $public['niveau']->tenue() ? 'https://wa.me/'.ltrim($autorise, '+') : null;
        $joignable = $this->dialogue->handle($site);
        $position = $site->latitude !== null && $site->longitude !== null;
        $terrain = $position && $site->position_source === 'relais';
        $origine = match ($site->position_source) {
            'relais' => 'Position relevée sur place',
            'ecole' => 'Position donnée par l’établissement',
            'carte_en_ligne' => 'Position prise sur une carte en ligne',
            default => null,
        };
        $siteWeb = $this->lienExterne($ecole->website_url);
        $facebook = $ecole->facebook_public ? $this->lienExterne($ecole->facebook_url) : null;
        $premiereAction = match (true) {
            $telephone !== null => 'telephone',
            $joignable => 'question',
            $siteWeb !== null => 'site_web',
            filled($site->landmark) => 'repere',
            $position => 'carte',
            default => 'prevenir',
        };
        $sansContact = $telephone === null && ! $joignable && $siteWeb === null;
        // Le choix de la famille, en codes publics seulement : il suit jusqu'aux formulaires.
        $choixPublic = match (true) {
            $offres['detail'] !== null => array_filter(['formation' => $offres['detail']->public_code, 'groupe' => $choix['groupe'] ?? null]),
            filled($offres['classe']) && ! empty($choix['classe']) => ['classe' => $choix['classe']],
            default => [],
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
        $court = $site->public_number
            ? route('annuaire.numero', $site->public_number).'/'.($offres['selection'] ? '?'.$offres['selection'] : '')
            : '';
        $intitules = implode(', ', $offres['formations']->take(3)->pluck('title')->all()) ?: implode(', ', $offres['cycles']);
        $resume = $site->curriculum_note ?: $this->resumer($offres['formations']);
        $grille = FraisPublics::grille($offres['frais'], $offres['formations']);
        // Les frais du choix, seulement s'ils portent sur lui : le tarif d'une autre formation ne le remplace jamais.
        $fraisDuChoix = FraisPublics::grille(match (true) {
            isset($public['rubriques']['frais']) => $offres['frais']->take(0),
            $offres['detail'] !== null => $offres['frais']->where('program_id', $offres['detail']->id),
            filled($offres['classe']) => $offres['frais']->whereNull('program_id')->where('level_label', $offres['classe'])
                ->filter(fn (CampusFee $tarif): bool => str_starts_with($choix['classe'] ?? '', $tarif->cycle.'-')),
            default => $offres['frais']->take(0),
        }, $offres['formations']);
        $description = Str::limit($titre.'. '.($site->curriculum_note || $intitules ? ($site->curriculum_note ?: $intitules).'. ' : '').($site->landmark ?: 'Consultez les renseignements sur ce site et préparez vos questions.'), 161);

        return [
            ...$public, ...$offres, ...compact('resume', 'grille', 'fraisDuChoix', 'joignable', 'logo', 'couverture', 'galerie', 'whatsapp', 'sourceTelephone', 'site', 'ecole', 'nom', 'lieu', 'titre', 'description', 'canonique', 'cheminPage', 'autres', 'donnees',
                'telephone', 'position', 'terrain', 'origine', 'court', 'choix', 'siteWeb', 'facebook', 'premiereAction', 'sansContact', 'choixPublic'),
            'type' => Enseignement::TYPES[$ecole->kind] ?? null,
            'numero' => $site->public_number,
        ];
    }

    /** Trois intitulés se lisent ; trente se comptent.
     * @param  Collection<int,CampusProgram>  $formations */
    private function resumer(Collection $formations): string
    {
        if ($formations->count() <= 3) {
            return $formations->pluck('title')->implode(', ');
        }
        $diplomes = array_intersect_key(Enseignement::DIPLOMES, $formations->toBase()->whereNotNull('diploma')->keyBy('diploma')->forget('autre')->all());

        return $formations->count().' formations'.($diplomes && count($diplomes) <= 3 ? ' · '.implode(', ', $diplomes) : '');
    }

    private function lienExterne(?string $adresse): ?string
    {
        return filter_var($adresse, FILTER_VALIDATE_URL) && Str::startsWith((string) $adresse, ['https://', 'http://']) ? $adresse : null;
    }
}
