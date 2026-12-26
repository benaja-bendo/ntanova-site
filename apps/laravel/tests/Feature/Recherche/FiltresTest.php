<?php

use App\Models\Campus;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\JeuRecherche;

beforeEach(function () {
    JeuRecherche::creer();
});

it('cumule les contraintes sur toutes les séances et isole les groupes complets et les horaires incertains', function () {
    $offre = CampusProgram::where('public_code', 'cours-700005-1')->firstOrFail();
    $creneau = fn (string $heure): array => ['day' => 3, 'start' => $heure, 'end' => '20:00'];
    $groupe = fn (string $code, array $slots): array => ['code' => $code, 'title' => ucfirst($code), 'slots' => $slots, 'full' => false, 'checked_on' => '2026-10-25'];
    $offre->sessions = [
        $groupe('inconnu', []),
        $groupe('trop-tot', [$creneau('18:30'), $creneau('17:30')]),
        $groupe('pile', [$creneau('18:00')]),
        [...$groupe('hier', [$creneau('19:00')]), 'ends_on' => now()->subDays(2)->toDateString()],
        [...$groupe('conversation', [$creneau('18:30')]), 'full' => true],
    ];
    $offre->save();
    $this->get('/ecoles/?q=anglais+apr%C3%A8s+18+h')->assertOk()->assertSeeText('1 résultat')
        ->assertSee('formation=cours-700005-1&amp;groupe=conversation', false)
        ->assertSeeText('Groupe complet')->assertSeeText('18 h 30')->assertDontSee('groupe=trop-tot')->assertDontSee('groupe=pile');
    $this->get('/ecoles/?q=anglais+a+partir+de+18h')->assertOk()
        ->assertSee('groupe=pile')->assertDontSee('groupe=conversation')->assertDontSee('Groupe complet');
    $this->get('/ecoles/?q=anglais+apres+18h30')->assertOk()->assertSee('Aucune page');
    $this->get('/ecoles/?q=anglais+apres+18%3A30')->assertOk()->assertSee('Aucune page');
});

it('garde la tranche mensuelle dans le cycle et la formation concernés, bornes comprises', function () {
    $site = Campus::where('public_number', 700006)->firstOrFail();
    $anglais = $site->programs()->where('title', 'Anglais débutants')->firstOrFail();
    $autre = $site->programs()->whereNot('id', $anglais->id)->firstOrFail();
    $tarif = fn ($programme, $prix, $periode = 'mois') => CampusFee::factory()->create(['campus_id' => $site->id, 'program_id' => $programme->id, 'minimum' => $prix, 'maximum' => $prix, 'period' => $periode]);
    $tarif($anglais, 15000);
    $tarif($anglais, 9000, 'annee');
    $tarif($autre, 12500);
    $this->get('/ecoles/?frais=0-15000&q=anglais')->assertOk()->assertSeeText('Aucune page');
    $this->get('/ecoles/?frais=15000-30000&q=anglais')->assertOk()->assertSeeText('1 résultat')->assertSee('Anglais débutants');
    $this->get('/ecoles/?frais=0-15000')->assertOk()->assertSeeText('1 résultat');
    $this->get('/ecoles/?frais=15000-30000')->assertOk()->assertSeeText('Aucune page');
    $second = CampusProgram::factory()->create(['campus_id' => $site->id, 'title' => 'Anglais intensif', 'schedules' => ['jour']]);
    $tarif($second, 35000);
    $this->get('/ecoles/?frais=30000-60000&q=anglais')->assertOk()->assertSeeText('1 résultat')->assertSee('Anglais intensif');
    $second->forceFill(['retired_at' => now()])->save();
    $this->get('/ecoles/?frais=30000-60000&q=anglais')->assertOk()->assertSeeText('Aucune page');
});

it('conserve les choix multiples et les lieux historiques', function () {
    foreach (['niveau=P&niveau=C', 'niveau%5B%5D=P&niveau%5B%5D=C', 'niveau=P,C', 'cycle=primaire,college'] as $filtre) {
        $this->get('/ecoles/?zone=congo/pointe-noire/tie-tie&'.$filtre)->assertOk()
            ->assertSeeText('3 résultats')->assertSee('niveau=P%2CC')->assertSee('Tourterelles')->assertSee('Cocotiers')
            ->assertDontSee('data-resultat="700004"', false);
    }
    $this->get('/ecoles/?q=700006')->assertOk()->assertSeeText('1 résultat')->assertSeeText('Manguiers');
    $this->get('/ecoles/?q=anglais&ou=ouenz%C3%A9&rythme=jour')->assertOk()->assertSeeText('Aucune page');
    $this->get('/ecoles/?ou=TIE-TIE&niveau=P')->assertOk()->assertSeeText('2 résultats')->assertSee('?classe=primaire');
});

it('pagine sans doublon avec une requête bornée et un ordre stable, sans site privé', function () {
    foreach (range(1, 18) as $numero) {
        Campus::factory()->publiee()->create(['public_slug' => 'test', 'public_number' => 800000 + $numero, 'city' => 'Ouesso']);
    }
    Campus::factory()->brouillon()->create(['public_slug' => 'prive', 'public_number' => 810001, 'city' => 'Hors liste']);
    DB::enableQueryLog();
    $un = $this->get('/ecoles/?ville=Ouesso&tri=nom')->assertOk()->assertSeeText('18 résultats')->assertSee('rel="next"', false)
        ->assertDontSee('Hors liste')->assertDontSee('810001')->assertSee('ville=Ouesso');
    // La dernière est une écriture : le compteur des recherches.
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual(9);
    $deux = $this->get('/ecoles/?ville=Ouesso&tri=nom&page=2')->assertOk()->assertSee('rel="prev"', false)->assertDontSee('rel="next"', false);
    preg_match_all('/data-resultat="(\d+)"/', $un->getContent().$deux->getContent(), $numeros);
    expect($numeros[1])->toHaveCount(18)->and(array_unique($numeros[1]))->toHaveCount(18);
    $this->get('/ecoles/?ville=Ouesso&tri=nom&page=3')->assertNotFound();
});

it('rejette une recherche invalide sans la propager aux liens', function (string $params) {
    $this->get('/ecoles/?'.$params)->assertStatus(400);
})->with(['q[]=anglais', 'q='.str_repeat('a', 101), 'niveau='.str_repeat('P,', 25), 'cadre=1,2,3', 'cadre=4,3,2,1', 'rayon=999', 'tri[]=nom', 'page=0']);
