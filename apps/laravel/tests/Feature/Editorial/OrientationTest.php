<?php

use App\Actions\Editorial\Orienter;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Support\AdressesPubliques;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/** Une fiche publiée dans une ville, avec ses cycles et ses formations [domaine, titre, diplôme, rythmes]. */
function ecoleDOrientation(int $numero, string $ville, array $cycles = ['superieur'], array $formations = []): Campus
{
    $site = Campus::factory()->publiee()->create(['public_number' => $numero, 'public_slug' => 'orientation-'.$numero, 'city' => $ville]);
    foreach ($cycles as $cycle) {
        $site->cycles()->create(['cycle' => $cycle]);
    }
    foreach ($formations as [$domaine, $titre, $diplome, $rythmes]) {
        $site->programs()->create(['cycle' => $cycles[0], 'domain' => $domaine, 'title' => $titre, 'diploma' => $diplome, 'schedules' => $rythmes]);
    }

    return $site;
}

/** Les liens d’une page qui annoncent un nombre de sites : adresse => nombre. */
function nombresAnnonces(string $html): array
{
    $annonces = [];
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('a[href*="/ecoles/?"]') as $lien) {
        if (preg_match('/(\d+)\s+sites?\b/u', $lien->textContent, $nombre)) {
            $annonces[$lien->getAttribute('href')] = (int) $nombre[1];
        }
    }

    return $annonces;
}

it('laisse lire tous les parcours et les domaines sans script, ni liste vide, ni session', function () {
    $reponse = $this->get('/orienter/')->assertOk()->assertCookieMissing(config('session.cookie'))
        ->assertSeeText(['CP1', 'Bac technique', 'BET', 'BTS', 'Journal officiel', 'Mibeko', 'six questions', 'Je ne sais pas'])
        ->assertDontSee(['?domaine=', '?rythme=', '?niveau=']);
    foreach (['o-situation', 'o-parcours', 'o-activites', 'o-domaines', 'o-faq'] as $ancre) {
        $reponse->assertSee('id="'.$ancre.'"', false);
    }
    expect(substr_count($reponse->getContent(), ' data-question hidden'))->toBe(6);
    $domaines = collect(config('orientation.groupes'))->pluck(1)->flatten();
    expect($domaines->unique())->toHaveCount($domaines->count())
        ->and($domaines->sort()->values()->all())->toBe(collect(config('orientation.domaines'))->keys()->sort()->values()->all());
    foreach (config('orientation.activites') as $activite) {
        expect(array_diff($activite['pistes'], $domaines->all()))->toBe([]);
        // Le choix direct et les six questions mènent aux mêmes pages, sans script pour la première voie.
        foreach ($activite['pistes'] as $domaine) {
            expect(substr_count($reponse->getContent(), 'href="'.route('orienter.domaine', $domaine).'/"'))->toBeGreaterThanOrEqual(2);
        }
    }
    $liste = $this->get('/orienter/domaines/')->assertOk()->assertCookieMissing(config('session.cookie'));
    foreach ($domaines as $domaine) {
        $liste->assertSee('href="'.route('orienter.domaine', $domaine).'/"', false);
    }
});

it('compte chaque site une fois dans son groupe et son profil, en deux requêtes', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'test', 'public_number' => 812361]);
    foreach (['maternelle', 'primaire', 'superieur'] as $cycle) {
        CampusCycle::factory()->create(['campus_id' => $site->id, 'cycle' => $cycle]);
    }
    foreach (['comptabilite-finance', 'gestion', 'gestion'] as $numero => $slug) {
        CampusProgram::factory()->create([
            'campus_id' => $site->id, 'cycle' => 'superieur', 'domain' => $slug,
            'domain_name' => 'Domaine fictif '.$numero, 'title' => 'Cours fictif '.$numero,
            'schedules' => ['soir', 'weekend'],
        ]);
    }

    DB::enableQueryLog();
    $donnees = app(Orienter::class)->handle();
    $nombre = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect($nombre)->toBe(2);
    expect($donnees['niveaux']['M,P'])->toBe(1);
    expect($donnees['rythmes'])->toBe(['soir' => 1, 'weekend' => 1]);
    expect($donnees['groupes'][3]['compte'])->toBe('3 formations · 1 site');
    expect($donnees['activites'][5]['pistes']['gestion']['compte'])->toBe('2 formations · 1 site');
    $this->get('/orienter/')->assertOk()->assertSeeText('Domaine fictif 1')
        ->assertSee(['?niveau=M%2CP', '?rythme=soir', '?rythme=weekend']);
    $this->get('/orienter/domaines/')->assertOk()
        ->assertSee(AdressesPubliques::annuaire(['domaine' => 'gestion,comptabilite-finance']))
        ->assertDontSee('?domaine=droit');
});

it('écarte les écoles sans publication et les cycles ou formations retirés', function () {
    foreach (['brouillon', 'retiree', 'supprimee', 'cycle', 'formation', 'institution'] as $i => $etat) {
        $site = Campus::factory()->publiee()->create(['public_number' => 812390 + $i, 'public_slug' => 'test']);
        CampusCycle::factory()->create(['campus_id' => $site->id, 'retired_at' => $etat === 'cycle' ? now() : null]);
        CampusProgram::factory()->create(['campus_id' => $site->id, 'domain' => 'informatique', 'title' => 'Formation privée', 'retired_at' => $etat === 'formation' ? now() : null]);
        if ($etat === 'brouillon') {
            $site->update(['publication' => 'brouillon']);
        }
        if ($etat === 'retiree') {
            $site->update(['publication' => 'retiree', 'retired_at' => now()]);
        }
        if ($etat === 'supprimee') {
            $site->delete();
        }
        if ($etat === 'institution') {
            $site->institution()->delete();
        }
    }
    foreach (['/orienter/', '/orienter/domaines/', '/orienter/domaines/informatique/', '/orienter/me-former/', '/orienter/apres-le-bac/'] as $page) {
        $this->get($page)->assertOk()->assertDontSee(['Formation privée', '?domaine=', '?rythme=', '?diplome=']);
    }
});

it('annonce partout le nombre de sites que montre la liste ouverte, et ne propose aucun choix vide', function () {
    // Deux cours sur un même site, deux sites d’une même école, une formation hors de la ville.
    $premier = ecoleDOrientation(813001, 'Brazzaville', ['superieur'], [
        ['gestion', 'BTS Gestion fictif', 'bts', ['soir']], ['gestion', 'Licence Gestion fictive', 'licence', ['jour']],
        ['informatique', 'Licence Informatique fictive', 'licence', ['weekend']],
    ]);
    $second = ecoleDOrientation(813002, 'Pointe-Noire', ['superieur'], [['gestion', 'Master Gestion fictif', 'master', ['weekend']]]);
    $second->update(['institution_id' => $premier->institution_id]);
    ecoleDOrientation(813003, 'Nkayi', ['autre_formation'], [['lettres-langues', 'Cours d’anglais fictif', null, ['soir']]]);
    ecoleDOrientation(813004, 'Nkayi', ['maternelle', 'primaire']);
    ecoleDOrientation(813005, 'Nkayi', ['technique']);

    $vus = 0;
    foreach (['/orienter/', '/orienter/domaines/', '/orienter/domaines/gestion/', '/orienter/pour-un-enfant/', '/orienter/apres-le-bac/', '/orienter/me-former/'] as $page) {
        foreach (nombresAnnonces($this->get($page)->assertOk()->getContent()) as $adresse => $nombre) {
            expect($nombre)->toBeGreaterThan(0);
            $chemin = parse_url($adresse, PHP_URL_PATH).'?'.parse_url($adresse, PHP_URL_QUERY);
            $this->get($chemin)->assertOk()->assertSeeText($nombre.($nombre > 1 ? ' résultats' : ' résultat'));
            $vus++;
        }
    }
    expect($vus)->toBeGreaterThan(15);
    $this->get('/orienter/apres-le-bac/')->assertSee('?diplome=bts', false)->assertDontSee('?diplome=bachelor', false);
});

it('dit où suivre un domaine, ville par ville, et comment en sortir quand la demande n’aboutit pas', function () {
    ecoleDOrientation(813011, 'Brazzaville', ['superieur'], [['gestion', 'BTS Gestion fictif', 'bts', []], ['comptabilite-finance', 'BTS Comptabilité fictif', 'bts', []]]);
    ecoleDOrientation(813012, 'Pointe-Noire', ['superieur'], [['gestion', 'Master Gestion fictif', 'master', []]]);
    ecoleDOrientation(813013, 'Nkayi', ['primaire']);

    $this->get('/orienter/domaines/gestion/')->assertOk()->assertCookieMissing(config('session.cookie'))
        ->assertSeeText(['Où souhaitez-vous apprendre', 'Tous les lieux', 'Brazzaville', 'Pointe-Noire', 'BTS Gestion fictif', 'Master Gestion fictif', 'ranger et suivre', 'Autre piste'])
        ->assertDontSeeText('BTS Comptabilité fictif')
        // Aucun détour par une ville sans offre : les destinations et leur nombre suffisent.
        ->assertSeeText('Aucune autre ville n’a de formation en gestion publiée pour le moment')
        ->assertDontSeeText(['pas dans la liste', 'Nkayi'])->assertDontSee('<select', false);

    $this->get('/orienter/domaines/gestion/?ville=nkayi')->assertOk()
        ->assertSeeText(['Aucune formation en gestion publiée à Nkayi pour le moment', 'Voir les formations en gestion dans toutes les villes', 'Signaler une école'])
        ->assertDontSeeText('D’autres pistes publiées');
    // Une ville qui a des formations mène à la liste filtrée ; un texte inconnu n’est jamais répété.
    $this->get('/orienter/domaines/gestion/?ville=Brazzaville')->assertRedirect(AdressesPubliques::annuaire(['domaine' => 'gestion', 'ville' => 'Brazzaville']));
    $this->get('/orienter/domaines/gestion/?ville=Appelez+ce+numero')->assertOk()->assertDontSeeText('Appelez ce numero');
    $this->get('/orienter/domaines/gestion/?ville[]=a')->assertStatus(400);

    $this->get('/orienter/domaines/btp/')->assertOk()
        ->assertSeeText(['Aucune formation en bâtiment et travaux publics publiée', 'D’autres pistes publiées', 'Gestion', 'Signaler une école'])
        ->assertDontSee('?domaine=btp', false);
    $this->get('/orienter/domaines/inconnu/')->assertNotFound();
    $this->get('/orienter/domaines/autre/')->assertNotFound();
});

it('propose en lien direct les idées de l’accueil qu’aucune activité ne couvre, sans domaine inventé', function () {
    $idees = config('orientation.idees');
    expect(array_diff(array_keys($idees), array_keys(config('orientation.domaines'))))->toBe([]);
    $couverts = collect(config('orientation.activites'))->pluck('pistes')->flatten();

    $page = HTMLDocument::createFromString($this->get('/orienter/')->assertOk()->getContent(), LIBXML_NOERROR);
    $directs = array_map(fn ($lien) => $lien->getAttribute('href'), iterator_to_array($page->querySelectorAll('#o-activites .or-directs a')));
    expect($directs)->toBe(collect($idees)->keys()->diff($couverts)->map(fn ($slug) => route('orienter.domaine', $slug).'/')->values()->all())
        ->and($directs)->toHaveCount(3);
});

it('distingue une panne d’un domaine sans offre', function () {
    DB::statement('alter table campus_programs rename to campus_programs_absente');

    $this->get('/orienter/domaines/gestion/')->assertStatus(503)
        ->assertSeeText(['Gestion', 'ne peuvent pas être affichées', 'Réessayer'])
        ->assertDontSeeText('Aucune formation');
});

it('ouvre le soir et le week-end depuis « Je travaille », un seul rythme ou aucun', function (array $rythmes) {
    ecoleDOrientation(813021, 'Brazzaville', ['autre_formation'], [['informatique', 'Cours fictif', null, $rythmes]]);

    $page = HTMLDocument::createFromString($this->get('/orienter/')->assertOk()->getContent(), LIBXML_NOERROR);
    $etapes = $page->querySelector('#o-situation');
    foreach (['soir', 'weekend'] as $rythme) {
        expect($etapes->querySelectorAll('a[href$="?rythme='.$rythme.'"]'))->toHaveCount(in_array($rythme, $rythmes, true) ? 1 : 0);
    }
    expect(str_contains($etapes->textContent, 'Je travaille'))->toBe((bool) array_intersect($rythmes, ['soir', 'weekend']));
})->with([[['soir', 'weekend']], [['soir']], [['weekend']], [['jour']]]);
