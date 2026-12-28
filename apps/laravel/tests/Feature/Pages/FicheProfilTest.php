<?php

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Models\PublicationAgreement;
use App\Models\User;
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
    expect($autre->querySelector('.choix-recu .grille'))->toBeNull()->and($textes($autre, '.choix-recu .renvoi-frais a'))->toBe(['Voir les autres tarifs de l’établissement']);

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
        ->and($textes($page, '#frais dd')[0])->toBe('0 FCFA par mois')->and(mb_strtolower($page->body->textContent))->not->toContain('gratuit');
});

it('sépare l’école, NTanova, l’erreur, le retrait et la direction', function () {
    $page = lireProfil(siteProfil());
    foreach (['/contact/fiche/812400/', '/contribuer/?type=erreur&ecole=812400', '/contribuer/?type=retrait&ecole=812400', '/ecoles/brazzaville/'] as $adresse) {
        expect($page->querySelector('.fiche-suite a[href^="'.$adresse.'"]'))->not->toBeNull($adresse);
    }
    $this->get('/contribuer/?type=retrait&ecole=812400&depuis=fiche')->assertOk()->assertSeeText('Institut fictif des Rives');
});

it('garde à chaque prix sa formation, son niveau et son année scolaire', function () use ($textes) {
    $site = siteProfil();
    $bachelor = CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'title' => 'Bachelor Web', 'public_code' => 'bachelor-web']);
    $tarif = ['campus_id' => $site->id, 'cycle' => 'superieur', 'program_id' => $bachelor->id, 'period' => 'mois', 'school_year' => '2026-2027', 'confirmed_on' => '2026-12-11'];
    CampusFee::factory()->create(['level_label' => '3e année', 'minimum' => 36000, 'maximum' => null, 'school_year' => null] + $tarif);
    CampusFee::factory()->create(['level_label' => '2e année', 'minimum' => 27000, 'maximum' => 30000, 'note' => 'Tenue non comprise.'] + $tarif);
    CampusFee::factory()->create(['level_label' => '1re année', 'minimum' => 0, 'maximum' => 0, 'registration' => 5000] + $tarif);
    CampusFee::factory()->create(['program_id' => null, 'level_label' => 'Licence 1', 'minimum' => 35000, 'maximum' => 35000] + $tarif);

    $page = lireProfil($site, '?formation=bachelor-web');
    expect($textes($page, '.choix-recu .grille-annee'))->toBe(['Année scolaire 2026-2027', 'Année scolaire à confirmer'])
        ->and($textes($page, '.choix-recu .grille dt'))->toBe(['1re année', 'Inscription', '2e année', 'Conditions', '3e année'])
        ->and($textes($page, '.choix-recu .grille dd'))->toBe(['0 FCFA par mois', '5 000 FCFA', 'De 27 000 FCFA à 30 000 FCFA par mois', 'Tenue non comprise.', 'À partir de 36 000 FCFA par mois'])
        ->and($textes($page, '#frais .grille-annee'))->toBe(['Année scolaire 2026-2027', 'Année scolaire à confirmer'])
        ->and($textes($page, '#frais dt'))->toBe(['Bachelor Web · 1re année', 'Inscription', 'Bachelor Web · 2e année', 'Conditions', 'Supérieur · Licence 1', 'Bachelor Web · 3e année'])
        // La seule année inconnue se demande ; les prix, eux, sont connus.
        ->and($textes($page, '#questions li'))->toContain('Pour quelle année scolaire ces frais sont-ils valables ?')
        ->and(implode($textes($page, '#questions li')))->not->toContain('Quels frais');
});

it('n’écrit pas deux fois le nom d’une formation déjà dans le libellé du tarif', function (string $libelle, string $lu) use ($textes) {
    $site = siteProfil();
    $droit = CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'title' => 'Droit', 'public_code' => 'droit']);
    CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'program_id' => $droit->id, 'level_label' => $libelle, 'school_year' => '2026-2027', 'period' => 'mois']);
    expect($textes(lireProfil($site), '#frais dt')[0])->toBe($lu);
})->with([['Droit', 'Droit'], ['Droit · 2e année', 'Droit · 2e année'], ['Droits de l’homme', 'Droit · Droits de l’homme'], ['2e année', 'Droit · 2e année']]);

it('dit quand le tarif du choix manque, sans prêter celui d’une autre offre', function () use ($textes) {
    $site = siteProfil(cycles: ['superieur', 'primaire', 'maternelle']);
    CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'title' => 'Licence 1', 'public_code' => 'licence-1', 'application_fee_xaf' => 5000, 'application_fee_confirmed_on' => '2026-12-11']);
    $site->forceFill(['show_openings_public' => true, 'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'disponibles', 'said_on' => '2026-12-12', 'expires_on' => '2099-06-30', 'source' => 'ecole']]])->save();
    $question = 'Quels frais faut-il prévoir pour « %s », et pour quelle période ?';

    // Rien de publié : la page n'invente pas « d'autres tarifs ».
    $vide = lireProfil($site, '?formation=licence-1');
    expect($vide->querySelector('.choix-recu a[href="#frais"], .choix-recu .renvoi-frais'))->toBeNull()->and($textes($vide, '#questions li'))->toContain(sprintf($question, 'Licence 1'));

    // Un libellé semblable, sans lien avec la formation, n'est pas son tarif. Les frais de dossier n'en sont pas un non plus.
    CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'superieur', 'level_label' => 'Licence 1', 'minimum' => 35000, 'maximum' => 35000, 'period' => 'mois']);
    $page = lireProfil($site, '?formation=licence-1');
    expect($page->querySelector('.choix-recu .grille'))->toBeNull()
        ->and($textes($page, '.choix-recu .renvoi-frais'))->toBe(['Frais de scolarité de cette formation à confirmer auprès de l’établissement. Voir les autres tarifs de l’établissement'])
        ->and($page->querySelector('.choix-recu')->textContent)->toContain('Frais de dossier')->not->toContain('35')
        ->and($textes($page, '#questions li'))->toContain(sprintf($question, 'Licence 1'));

    // Un tarif de tout le niveau se lit, sans devenir celui de la classe ; choisi, le niveau a le sien.
    CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire', 'level_label' => null, 'minimum' => 9000, 'maximum' => 9000, 'period' => 'mois']);
    CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire', 'level_label' => 'CP1', 'minimum' => 8000, 'maximum' => 8000, 'period' => 'mois']);
    $classe = lireProfil($site, '?classe=primaire-cm2');
    expect($textes($classe, '.choix-recu .renvoi-frais'))->toBe(['Un tarif est publié pour « Primaire », sans préciser la classe. Confirmez qu’il s’applique ici. Lire ce tarif'])
        ->and($classe->querySelector('.choix-recu .grille'))->toBeNull();
    expect($textes(lireProfil($site, '?classe=primaire'), '.choix-recu .grille dd'))->toBe(['9 000 FCFA par mois']);
    expect($textes(lireProfil($site, '?classe=maternelle'), '.choix-recu .renvoi-frais'))->toBe(['Frais de scolarité de ce niveau à confirmer auprès de l’établissement. Voir les autres tarifs de l’établissement']);
});

it('ne déclare pas un tarif absent quand la direction publie ses frais en lignes', function () use ($textes) {
    $site = siteProfil(cycles: ['primaire']);
    CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire', 'level_label' => 'CM2', 'minimum' => 99000, 'maximum' => 99000]);
    $ligne = ['cycle' => 'primaire', 'annee' => '2026-2027', 'classe' => 'CM2', 'mode' => 'exact', 'montant' => 12000, 'periode' => 'mois'];
    $relecteur = User::factory()->create()->id;
    PublicationAgreement::factory()->create(['campus_id' => $site->id, 'section' => 'frais', 'status' => 'diffuse', 'payload' => ['tarifs' => [$ligne]],
        'verified_at' => now(), 'verified_by' => $relecteur, 'published_at' => now(), 'published_by' => $relecteur]);

    $page = lireProfil($site, '?classe=primaire-cm2');
    expect($textes($page, '.choix-recu .renvoi-frais'))->toBe(['L’établissement publie ses frais dans une seule liste, plus bas sur cette page. Lire les frais publiés'])
        ->and($textes($page, '[data-rubrique=frais] p'))->toHaveCount(1)
        // L'ancienne grille ne revient pas à côté de l'accord.
        ->and($page->body->textContent)->not->toContain('99')->not->toContain('à confirmer auprès de l’établissement');
});

it('annonce les places de la classe choisie avant ses frais, jamais celles d’une autre', function () use ($textes) {
    $site = siteProfil(['label' => null], ['primaire', 'college', 'maternelle']);
    $autre = siteProfil(['public_number' => 812401, 'institution_id' => $site->institution_id, 'label' => 'Second campus'], ['primaire']);
    $place = fn (string $cycle, ?string $classe, string $etat, array $plus = []): array => $plus + ['cycle' => $cycle, 'level_label' => $classe, 'state' => $etat, 'said_on' => '2026-12-12', 'expires_on' => '2099-06-30', 'source' => 'ecole'];
    foreach ([$site, $autre] as $campus) {
        CampusFee::factory()->create(['campus_id' => $campus->id, 'cycle' => 'primaire', 'level_label' => 'CM2', 'minimum' => 10000, 'maximum' => 10000]);
    }
    $annoncer = fn (array $places, bool $montrer = true) => $site->forceFill(['show_openings_public' => $montrer, 'openings' => $places])->save();
    $lire = fn (Campus $campus, string $classe): array => $textes(lireProfil($campus, '?classe='.$classe), '.choix-recu .places-du-choix p');

    $annoncer([$place('primaire', 'CM 2', 'complet'), $place('primaire', 'CP1', 'peu', ['source' => 'administration', 'detail' => 'Le matin seulement']), $place('college', 'CP1', 'disponibles')]);
    $page = lireProfil($site, '?classe=primaire-cm2');
    expect($textes($page, '.places-du-choix p'))->toBe(['Places annoncées : Complet', 'D’après l’établissement, le 12 décembre 2026.'])
        ->and($page->querySelector('.places-du-choix ~ .grille'))->not->toBeNull()
        ->and($textes($page, '.choix-recu > p')[0])->toBe('Demandez si une place peut se libérer avant de vous déplacer.')
        ->and($textes($page, '#questions li')[0])->toBe('Une place peut-elle se libérer en « CM2 » ?');
    // Deux classes du même nom dans deux cycles gardent chacune la leur.
    expect($lire($site, 'primaire-cp1'))->toBe(['Places annoncées : Peu de places · Le matin seulement', 'D’après NTanova, le 12 décembre 2026.'])
        ->and($lire($site, 'college-cp1'))->toBe(['Places annoncées : Places disponibles', 'D’après l’établissement, le 12 décembre 2026.'])
        ->and($lire($autre, 'primaire-cm2'))->toBe([]);

    // Une annonce de tout le niveau garde son nom : elle ne devient pas celle de la classe.
    $annoncer([$place('primaire', null, 'complet')]);
    $niveau = lireProfil($site, '?classe=primaire-cm2');
    expect($textes($niveau, '.places-du-choix p')[0])->toBe('Places annoncées : Primaire · Complet')
        ->and($textes($niveau, '#questions li')[0])->toBe('Reste-t-il une place en « CM2 » cette année ?');

    // Masquée, expirée, datée de demain, ou simple effectif : la page n'en dit rien.
    $annoncer([$place('primaire', 'CM2', 'complet')], false);
    expect($lire($site, 'primaire-cm2'))->toBe([]);
    $annoncer([$place('primaire', 'CM2', 'complet', ['expires_on' => '2026-01-01']), $place('primaire', 'CM2', 'peu', ['said_on' => '2099-01-01'])]);
    $site->forceFill(['show_class_sizes_public' => true, 'class_sizes' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'band' => '50_et_plus', 'said_on' => '2026-12-12', 'source' => 'ecole']]])->save();
    expect($lire($site, 'primaire-cm2'))->toBe([])
        ->and($textes(lireProfil($site, '?classe=primaire-cm2'), '.choix-recu > p')[0])->toStartWith('Confirmez auprès de l’établissement que cette classe est ouverte');
});

it('ne demande que ce que la page ne dit pas déjà du groupe choisi', function () use ($textes) {
    $site = siteProfil(['show_openings_public' => true, 'openings' => [['cycle' => 'autre_formation', 'level_label' => 'Anglais', 'state' => 'complet', 'said_on' => '2026-12-12', 'expires_on' => '2099-06-30']]], ['autre_formation']);
    $creneaux = [['day' => 2, 'start' => '18:30', 'end' => '20:00']];
    CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais', 'schedules' => ['soir'], 'sessions' => [
        ['code' => 'soir', 'title' => 'Débutants du soir', 'slots' => $creneaux, 'full' => false], ['code' => 'complet', 'title' => 'Conversation', 'slots' => $creneaux, 'full' => true], ['code' => 'arevoir', 'title' => 'Examens', 'slots' => [], 'full' => false],
    ]]);
    CampusProgram::factory()->create(['campus_id' => $site->id, 'cycle' => 'autre_formation', 'title' => 'Espagnol', 'public_code' => 'espagnol', 'schedules' => ['weekend']]);
    $premiere = fn (string $choix): string => $textes(lireProfil($site, $choix), '#questions li')[0];

    expect($premiere('?formation=anglais&groupe=soir'))->toBe('Reste-t-il une place dans le groupe « Débutants du soir » ?')
        ->and($premiere('?formation=anglais&groupe=complet'))->toBe('Un autre groupe est-il prévu pour « Anglais » ?')
        ->and($premiere('?formation=anglais&groupe=arevoir'))->toBe('Quels sont les jours et les heures du groupe « Examens » ?')
        // Un rythme seul, « le week-end », ne donne pas les heures.
        ->and($premiere('?formation=espagnol'))->toBe('Quels sont les jours et les heures des cours pour « Espagnol » ?')
        // Les places par classe ne parlent pas des groupes d'une formation.
        ->and(lireProfil($site, '?formation=anglais&groupe=soir')->querySelector('.places-du-choix'))->toBeNull();
});
