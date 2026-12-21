<?php

use App\Actions\Editorial\Orienter;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Support\AdressesPubliques;
use Illuminate\Support\Facades\DB;

it('laisse lire tous les parcours et les domaines sans script, ni liste vide, ni session', function () {
    $reponse = $this->get('/orienter/')->assertOk()->assertCookieMissing(config('session.cookie'))
        ->assertSeeText(['CP1', 'Bac technique', 'BET', 'BTS', 'Journal officiel', 'Mibeko', 'Six', 'Je ne sais pas'])
        ->assertDontSee(['?domaine=', '?rythme=', '?niveau=']);
    foreach (['o-situation', 'o-parcours', 'o-activites', 'o-domaines', 'o-faq'] as $ancre) {
        $reponse->assertSee('id="'.$ancre.'"', false);
    }
    expect(substr_count($reponse->getContent(), 'src="/dessins/domaine-'))->toBe(10);
    expect(substr_count($reponse->getContent(), ' data-question hidden'))->toBe(6);
    $domaines = collect(config('orientation.groupes'))->pluck(2)->flatten();
    expect($domaines->unique())->toHaveCount($domaines->count());
    foreach (config('orientation.activites') as $activite) {
        expect(array_diff(array_keys($activite['pistes']), $domaines->all()))->toBe([]);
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
        ->assertSee(AdressesPubliques::annuaire(['domaine' => 'gestion,comptabilite-finance']))
        ->assertSee(['?niveau=M%2CP', '?rythme=soir', '?rythme=weekend'])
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
    $this->get('/orienter/')->assertOk()->assertDontSee(['Formation privée', '?domaine=', '?rythme=']);
});
