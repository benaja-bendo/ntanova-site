<?php

use App\Enums\MesureTrafic;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/* Le trafic se lit en une phrase. Il compte des pages vues, jamais des personnes, et ne conclut rien de trois visites. */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->compter = function (int $ilYA, int $vues, MesureTrafic $quoi = MesureTrafic::VisiteAccueil, ?Campus $site = null): void {
        DB::table('public_traffic_daily')->insert(['day' => now('Africa/Brazzaville')->subDays($ilYA)->toDateString(), 'event_type' => $quoi->value,
            'campus_id' => $site?->id, 'scope_key' => $site->id ?? '', 'hits' => $vues, 'updated_at' => now()]);
    };
    $this->ecran = fn (int $periode = 30): TestResponse => ouvrirEnInterne(agentInterne(), route('admin.trafic.index', ['periode' => $periode]))->assertOk()
        ->assertDontSeeText('personne')->assertDontSeeText('visiteur')->assertDontSeeText('agrégé');
});

test('la première phrase dit si ça monte, en jours entiers et avec la période', function (int $avant, int $apres, string $phrase, string $detail) {
    foreach (range(1, 30) as $jour) {
        ($this->compter)($jour, $apres);
        ($this->compter)($jour + 30, $avant);
    }
    ($this->compter)(61, 1);
    ($this->compter)(0, 7);
    ($this->ecran)()->assertSeeTextInOrder([str_replace('_', "\u{A0}", $phrase), str_replace('_', "\u{A0}", $detail), 'Aujourd’hui, pour l’instant : 7 pages vues.', 'Pages vues par jour'])->assertSee('<polyline', false);
})->with([
    'ça monte' => [40, 52, 'Ça monte : 1_560 pages vues, contre 1_200 les 30 jours d’avant.', '30_% de plus.'],
    'ça baisse' => [50, 40, 'Ça baisse : 1_200 pages vues, contre 1_500 les 30 jours d’avant.', '20_% de moins.'],
    'pareil' => [50, 51, 'Ça ne bouge presque pas : 1_530 pages vues, contre 1_500 les 30 jours d’avant.', ''],
    'plus du triple' => [2, 80, 'Ça monte : 2_400 pages vues, contre 60 les 30 jours d’avant.', 'C’est plus du triple.'],
]);

test('une période presque vide ne montre ni courbe ni pourcentage', function () {
    ($this->ecran)()->assertSeeText('Aucune page vue sur ces 30 jours.')->assertDontSee('<polyline', false);
    ($this->compter)(3, 2);
    ($this->compter)(70, 1);
    ($this->ecran)()->assertSeeText('2 pages vues.')->assertSeeText('Les 30 jours d’avant : aucune. C’est trop peu pour dire si ça monte.')
        ->assertSeeText('Trop peu de jours pour dessiner une courbe.')->assertDontSee('<polyline', false)->assertDontSeeText('%');
});

test('un comptage trop récent ne se compare pas à des jours jamais comptés', function () {
    foreach (range(1, 40) as $jour) {
        ($this->compter)($jour, 20);
    }
    ($this->ecran)()->assertSeeText('Le comptage a commencé le')->assertSeeText('il manque encore les 30 jours d’avant pour dire si ça monte.')->assertDontSeeText('Ça monte :');
    ($this->ecran)(7)->assertSeeText('Ça ne bouge presque pas');
});

test('les pages les plus vues mêlent les écoles et les autres pages, chacune avec son unité', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 715060, 'public_slug' => 'phare']);
    $site->institution->update(['name' => 'École du Phare']);
    ($this->compter)(1, 9, MesureTrafic::VisiteFiche, $site);
    ($this->compter)(2, 1);
    ($this->compter)(2, 4, MesureTrafic::ClicContact, $site);
    ($this->ecran)()->assertSeeTextInOrder(['10 pages vues', 'Les pages les plus vues', 'École du Phare', '9 pages vues', 'Accueil', '1 page vue', '4 appuis']);
});

test('les recherches se comptent avec les mots de l’annuaire, jamais avec le texte tapé', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 715061, 'public_slug' => 'langues', 'city' => 'Dolisie', 'district' => null]);
    CampusCycle::factory()->for($site)->create(['cycle' => 'autre_formation']);
    CampusProgram::factory()->for($site)->create(['title' => 'Anglais']);
    $chercher = fn (string $requete): TestResponse => $this->get('/ecoles/?'.$requete)->assertOk();
    $chercher('q=anglais&ou=Dolisie');
    $chercher('q=ANGLAIS&ou=dolisie');
    $chercher('q=soudure');
    $chercher('q=Zorglub+0600000099');
    $chercher('q=soudure+Zorglub');
    $chercher('niveau=L');
    // La carte, une page suivante et un robot ne cherchent rien de plus.
    $chercher('q=anglais&vue=carte');
    $this->withHeader('User-Agent', 'Googlebot/2.1')->get('/ecoles/?q=anglais')->assertOk();

    $lignes = DB::table('public_search_daily')->orderBy('words')->get();
    expect($lignes->map(fn (object $l): array => [$l->words, $l->other_words, $l->found, $l->hits])->all())->toEqualCanonicalizing([
        ['anglais · Dolisie', false, true, 2], ['soudure', false, false, 1], ['', true, false, 1], ['soudure', true, false, 1], ['Lycée', false, false, 1],
    ])->and(json_encode($lignes))->not->toContain('orglub')->not->toContain('0600000099');

    $this->travel(1)->days();
    ($this->ecran)(7)->assertSeeTextInOrder(['Recherches sans aucune école', 'Des mots que l’annuaire ne connaît pas', '1 fois', 'soudure', 'soudure · et d’autres mots', 'Recherches les plus fréquentes', 'anglais · Dolisie', '2 fois']);
});
