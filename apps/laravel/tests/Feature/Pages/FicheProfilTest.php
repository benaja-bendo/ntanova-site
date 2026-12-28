<?php

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\Institution;
use Dom\HTMLDocument;

require_once __DIR__.'/../Admin/demandes.php';

/** @param array<string,mixed> $champs */
function siteProfil(array $champs = [], array $cycles = ['superieur']): Campus
{
    $site = Campus::factory()->for(Institution::factory()->create(['name' => 'Institut fictif des Rives', 'acronym' => null, 'website_url' => null]))->publiee()->create($champs + [
        'public_number' => 812400, 'public_slug' => 'rives', 'label' => 'Campus de Moungali', 'city' => 'Brazzaville', 'district' => 'Moungali',
        'neighbourhood' => null, 'signboard_phone' => null, 'landmark' => null, 'latitude' => null, 'longitude' => null,
    ]);
    foreach ($cycles as $cycle) {
        $site->cycles()->create(['cycle' => $cycle]);
    }

    return $site;
}

function photoDe(Campus $site, string $genre, array $champs = []): CampusMedia
{
    return CampusMedia::factory()->create($champs + ['kind' => $genre]
        + ($genre === 'logo' ? ['campus_id' => null, 'institution_id' => $site->institution_id] : ['campus_id' => $site->id]));
}

function lireProfil(Campus $site, string $choix = ''): HTMLDocument
{
    return HTMLDocument::createFromString(test()->get($site->adressePublique().'/'.$choix)->assertOk()->getContent(), LIBXML_NOERROR);
}

$textes = fn (HTMLDocument $page, string $motif): array => array_map(fn ($e): string => str($e->textContent)->squish()->value(), iterator_to_array($page->querySelectorAll($motif)));

it('montre la couverture une seule fois, compte juste et n’ouvre jamais une photo d’un autre campus', function () use ($textes) {
    $site = siteProfil();
    $autre = siteProfil(['public_number' => 812401, 'institution_id' => $site->institution_id, 'label' => 'Campus de Tié-Tié']);
    $ailleurs = photoDe($autre, 'gallery', ['caption' => 'Ailleurs']);
    $couverture = photoDe($site, 'cover', ['source' => 'terrain', 'taken_at' => '2026-12-05', 'caption' => 'La façade']);
    $seule = lireProfil($site);
    expect($textes($seule, '.photos-nombre'))->toBe(['Agrandir'])->and($seule->querySelector('#photos, .sections a[href="#photos"]'))->toBeNull();

    $cour = photoDe($site, 'gallery', ['caption' => 'La cour', 'source' => 'ecole']);
    photoDe($site, 'gallery', ['source' => 'assistee']);
    $page = lireProfil($site);
    expect($textes($page, '.photos-nombre'))->toBe(['3 photos'])
        ->and($page->querySelectorAll('.galerie [data-photo]')->length)->toBe(2)
        ->and($page->querySelectorAll('[data-photo][href*="'.$couverture->public_code.'"]')->length)->toBe(1)
        ->and($page->querySelector('.photo-couverture a')->getAttribute('data-legende'))->toBe('La façade · Photo prise sur place le 5 décembre 2026')
        ->and($page->querySelector('.galerie a')->getAttribute('data-legende'))->toBe('La cour · Photo fournie par l’établissement')
        // Une provenance que la base ne connaît pas ne s'invente pas.
        ->and($page->querySelectorAll('.galerie a')->item(1)->getAttribute('data-legende'))->toBe('')
        ->and($page->saveHtml())->not->toContain($ailleurs->public_code);

    // Un retrait urgent change le décompte et l'aperçu de partage dans la même lecture.
    foreach ([$cour, $couverture] as $photo) {
        ecriteParNtanova('rubriques', 'envoyee', ['site' => $site, 'section' => 'photos', 'operation' => 'retirer', 'urgent' => true, 'urgent_reason' => 'Demandé', 'target_key' => $photo->id]);
    }
    $apres = lireProfil($site);
    expect($apres->querySelector('.photo-couverture'))->toBeNull()->and($apres->querySelectorAll('[data-photo]')->length)->toBe(1)
        ->and($apres->querySelector('meta[property="og:image"]')->getAttribute('content'))->toContain('/partage/ecoles/')
        ->and($apres->saveHtml())->not->toContain($cour->public_code)->not->toContain($couverture->public_code);
    foreach (['grand', 'apercu', 'vignette'] as $taille) {
        $this->get(route('annuaire.media', [812400, $couverture->public_code, $taille]))->assertNotFound();
    }
    $this->get(route('partage.photo', [812400, $couverture->public_code]))->assertNotFound();
});

it('ne laisse ni cadre, ni lien, ni faux emblème quand il n’y a aucune image', function () {
    $page = lireProfil(siteProfil());
    expect($page->querySelector('.logo-fiche, .photo-couverture, .illustree, .visionneuse, #photos, .rond-ecole'))->toBeNull();
    foreach ($page->querySelectorAll('.sections a') as $lien) {
        expect($page->querySelector($lien->getAttribute('href')))->not->toBeNull($lien->getAttribute('href'));
    }
});

it('rappelle l’école, le campus et le choix, avec les frais de ce choix seulement', function () use ($textes) {
    $site = siteProfil();
    [$droit, $reseaux] = array_map(fn ($code) => CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'title' => ucfirst($code), 'public_code' => $code]), ['droit', 'reseaux']);
    $tarif = ['campus_id' => $site->id, 'cycle' => 'superieur', 'period' => 'mois', 'school_year' => '2026-2027'];
    CampusFee::factory()->create($tarif + ['program_id' => $droit->id, 'minimum' => 35000, 'maximum' => 35000, 'registration' => 50000]);
    photoDe($site, 'cover');

    $page = lireProfil($site, '?formation=droit');
    expect($textes($page, 'h1'))->toBe(['Institut fictif des Rives'])->and($textes($page, '.campus'))->toBe(['Campus de Moungali'])
        ->and($textes($page, '.choix-recu h2'))->toBe(['Droit'])->and($page->querySelector('.compacte'))->not->toBeNull()
        ->and($page->querySelector('.photo-couverture'))->toBeNull()
        ->and($textes($page, '.choix-recu .grille dt'))->toBe(['Scolarité', 'Inscription'])
        ->and($textes($page, '.choix-recu .grille dd'))->toBe(['35 000 FCFA par mois', '50 000 FCFA']);
    // L'autre formation n'a pas de tarif : rien ne lui est prêté.
    $autre = lireProfil($site, '?formation=reseaux');
    expect($autre->querySelector('.choix-recu .grille'))->toBeNull()->and($textes($autre, '.choix-recu > .lien-icone'))->toBe(['Lire les frais publiés']);

    $reseaux->forceFill(['retired_at' => now()])->save();
    $retiree = lireProfil($site, '?formation=reseaux');
    expect($retiree->querySelector('.choix-recu'))->toBeNull()->and($textes($retiree, '[role=status].alerte a'))->toBe(['Voir ce que l’établissement propose aujourd’hui'])
        ->and($retiree->querySelector('#lien-partage')->getAttribute('value'))->toEndWith('/ecoles/812400/');
    expect(lireProfil($site, '?formation=droit')->querySelector('#lien-partage')->getAttribute('value'))->toEndWith('/ecoles/812400/?formation=droit');
});

it('filtre par diplôme seulement quand la liste est longue, et la laisse entière sans JavaScript', function () use ($textes) {
    $site = siteProfil();
    $ajouter = fn (int $n, string $diplome) => CampusProgram::factory()->count($n)->sequence(fn ($s) => ['title' => ucfirst($diplome).' '.$s->index])
        ->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'diploma' => $diplome, 'source' => 'ecole', 'details_declared_on' => '2026-12-10']);
    $ajouter(6, 'licence');
    $ajouter(2, 'master');
    expect(lireProfil($site)->querySelector('.filtre-diplomes, .filtre-cours, .formations-suite'))->toBeNull();
    $ajouter(3, 'bachelor');
    $page = lireProfil($site);
    expect($textes($page, '.filtre-diplomes button'))->toEqualCanonicalizing(['Toutes 11', 'Licence 6', 'Master 2', 'Bachelor 3'])
        ->and($page->querySelectorAll('[data-formation]')->length)->toBe(11)->and($page->querySelector('.formations [hidden]'))->toBeNull()
        // La même provenance ne se répète pas onze fois.
        ->and(substr_count($page->querySelector('#cours')->textContent, 'D’après l’établissement, le 10 décembre 2026'))->toBe(1);
});

it('distingue le relevé, le repère approximatif, le secteur et le lieu inconnu', function (array $champs, string $phrase, bool $trajet, bool $carte) {
    $site = siteProfil($champs);
    $lieu = lireProfil($site)->querySelector('#lieu');
    expect($lieu->textContent)->toContain($phrase)
        ->and($lieu->querySelector('a[href*="google.com/maps"]') !== null)->toBe($trajet)
        ->and($lieu->querySelector('a[href*="vue=carte"]') !== null)->toBe($carte);
})->with([
    'relevé sur place' => [['latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'relais'], 'Position relevée sur place', true, true],
    'repère approximatif' => [['latitude' => -4.25, 'longitude' => 15.28, 'position_source' => 'carte_en_ligne'], 'Repère approximatif', false, true],
    'secteur seul' => [[], 'Seul le secteur est connu', false, false],
    'lieu inconnu' => [['city' => null, 'district' => null], 'Lieu à préciser', false, false],
]);

it('range les classes et les frais dans l’ordre de la scolarité, poste par poste', function () use ($textes) {
    $site = siteProfil(cycles: ['maternelle', 'primaire']);
    foreach ([['primaire', 'CM2'], ['primaire', 'CP1'], ['maternelle', null]] as [$cycle, $classe]) {
        CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => $cycle, 'level_label' => $classe, 'minimum' => 0, 'maximum' => 0, 'period' => 'mois', 'school_year' => '2026-2027']);
    }
    $page = lireProfil($site);
    expect($textes($page, '#frais dt'))->toBe(['Maternelle', 'Primaire · CP1', 'Primaire · CM2'])->and($textes($page, '.classes a'))->toBe(['CP1', 'CM2'])
        // Zéro déclaré reste un montant : la page n'en tire pas une promesse.
        ->and($textes($page, '#frais dd')[0])->toBe('0 FCFA par mois')->and(mb_strtolower($page->textContent))->not->toContain('gratuit');
});

it('sépare l’école, NTanova, l’erreur, le retrait et la direction', function () {
    $page = lireProfil(siteProfil());
    foreach (['/contact/fiche/812400/', '/contribuer/?type=erreur&ecole=812400', '/contribuer/?type=retrait&ecole=812400', '/ecoles/brazzaville/'] as $adresse) {
        expect($page->querySelector('.fiche-suite a[href^="'.$adresse.'"]'))->not->toBeNull($adresse);
    }
    $this->get('/contribuer/?type=retrait&ecole=812400&depuis=fiche')->assertOk()->assertSeeText('Institut fictif des Rives');
});
