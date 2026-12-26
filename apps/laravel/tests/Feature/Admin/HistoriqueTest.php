<?php

use App\Actions\Pages\ChangerPublication;
use App\Actions\Pilotage\LireHistorique;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/demandes.php';

/* L'historique dit qui a changé quoi, quand et pourquoi, à qui a le droit de le lire. */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setDate(2026, 12, 20)->setTime(10, 0));
    $this->fondateur = agentInterne('fondateur');
    $this->voir = fn (array $filtres = [], ?User $agent = null): TestResponse => ouvrirEnInterne($agent ?? $this->fondateur, route('admin.historique', $filtres))->assertOk();
    $this->chercher = function (array $champs, ?User $agent = null): TestResponse {
        $agent ??= $this->fondateur;

        return $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->from(route('admin.historique'))->post(route('admin.historique.chercher'), $champs);
    };
});

test('chaque ligne dit qui, quoi, quand et pourquoi, en phrases', function () {
    $item = rubriqueATraiter('refusee');
    User::query()->findOrFail($item->author_id)->forceFill(['name' => 'Mireille Fictive'])->save();
    User::query()->findOrFail($item->decided_by)->forceFill(['name' => 'Paul Interne'])->save();
    $item->forceFill(['dialogue' => [['geste' => 'refuser', 'texte' => 'Ce texte cite un élève.', 'le' => '2026-12-20']]])->save();
    ($this->voir)()->assertSeeTextInOrder(['1 changement', 'Le 20 décembre 2026 à 10 h 00', 'Mot de la direction', 'Refusée', $item->campus->institution->name,
        'Mireille Fictive (école) a proposé ce changement. Paul Interne (NTanova) a refusé.', 'Pourquoi : Ce texte cite un élève.'])
        ->assertDontSeeText('Événement')->assertDontSeeText('Circuit')->assertDontSeeText('Décideur');
    // Le dossier de l'école dit la même chose.
    ouvrirEnInterne($this->fondateur, route('admin.catalogue.site', $item->campus))->assertOk()
        ->assertSeeText('Mireille Fictive (école) a proposé ce changement. Paul Interne (NTanova) a refusé.')->assertSeeText('Pourquoi : Ce texte cite un élève.');
});

test('un accord annulé sans raison le dit, au lieu de se taire', function () {
    $accord = accordNoteATraiter(false);
    DB::table('publication_agreements')->where('id', $accord->id)->update(['status' => 'retire', 'closed_by' => $this->fondateur->id, 'closed_at' => now(), 'published_at' => null, 'answer' => null]);
    ($this->voir)()->assertSeeText('a annulé l’accord')->assertSeeText('Aucune raison n’a été écrite.')->assertDontSeeText('Pourquoi :');
});

test('une demande annulée nomme la personne qui l’a annulée', function () {
    $item = rubriqueATraiter('retiree');
    $personne = User::factory()->create(['name' => 'Sonia Fictive']);
    activity('rubriques')->performedOn($item)->event('annuler')->causedBy($personne)->log('Suivi des rubriques de la page');
    ($this->voir)()->assertSeeText('Sonia Fictive (école) a annulé cette demande.');
});

test('une raison ne se lit qu’avec le droit qui ouvre son écran, un nom qu’avec celui des contacts', function () {
    $item = accordATraiter('retire', ['answer' => 'La directrice a changé d’avis', 'published_at' => now(), 'published_by' => User::factory()->create()->id]);
    User::query()->findOrFail($item->closed_by)->forceFill(['name' => 'Paul Interne'])->save();
    $dossier = route('admin.catalogue.site', $item->campus);
    ($this->voir)()->assertSeeText('Paul Interne (NTanova) a retiré l’accord.')->assertSeeText('Pourquoi : La directrice a changé d’avis');
    ouvrirEnInterne($this->fondateur, $dossier)->assertSeeText('Pourquoi : La directrice a changé d’avis');
    $sansNom = fn (TestResponse $page): TestResponse => $page->assertOk()->assertSeeText('a retiré l’accord.')->assertDontSeeText('Paul Interne');
    $sansNom(($this->voir)([], agentInterne('publication')))->assertSeeText('La directrice a changé d’avis')->assertDontSee($dossier);
    $sansNom(($this->voir)([], agentInterne('relecteur')))->assertDontSeeText('La directrice a changé d’avis');
    $sansNom(ouvrirEnInterne(agentInterne('decideur'), $dossier))->assertDontSeeText('La directrice a changé d’avis');
});

test('un état trouve aussi les accords, qui l’écrivent autrement dans la base', function (string $filtre, string $etat) {
    accordATraiter($etat);
    ($this->voir)(['statut' => $filtre])->assertSeeText('1 changement');
    // Un ancien lien qui porte le mot de la base mène au même endroit.
    ($this->voir)(['statut' => $etat])->assertSeeText('1 changement');
    ($this->voir)(['statut' => 'precision'])->assertSeeText('Aucun changement');
})->with([['retiree', 'retire'], ['refusee', 'refuse'], ['remplacee', 'remplace'], ['envoyee', 'soumis'], ['acceptee', 'verifie']]);

test('on cherche une personne sans que son nom ni son adresse passent dans l’adresse de la page', function () {
    $item = rubriqueATraiter('envoyee');
    User::query()->findOrFail($item->author_id)->forceFill(['name' => 'Mireille Fictive', 'email' => 'mireille@exemple.test'])->save();
    $autre = rubriqueATraiter('envoyee');
    foreach (['mireille@exemple.test', 'fictive MIREILLE'] as $texte) {
        $adresse = ($this->chercher)(['personne' => $texte])->assertRedirect()->headers->get('Location');
        expect(mb_strtolower(urldecode($adresse)))->not->toContain('mireille');
        $this->get($adresse)->assertOk()->assertSeeText('1 changement')->assertSeeText($item->campus->institution->name)->assertDontSeeText($autre->campus->institution->name);
    }
    // Qui ne voit pas les noms ne peut pas les deviner en cherchant.
    $relecteur = agentInterne('relecteur');
    $this->get(($this->chercher)(['personne' => 'mireille@exemple.test'], $relecteur)->headers->get('Location'))->assertSeeText('2 changements')->assertDontSee('name="personne"', false);
});

test('l’adresse e-mail ne se cherche qu’avec le droit de gérer les accès ; sans lui, le nom seul', function () {
    $item = rubriqueATraiter('envoyee');
    User::query()->findOrFail($item->author_id)->forceFill(['name' => 'Mireille Fictive', 'email' => 'mimi@exemple.test'])->save();
    $trouver = fn (string $personne, User $lecteur): int => app(LireHistorique::class)->handle(['personne' => $personne, 'site' => '', 'ecole' => '', 'circuit' => '', 'statut' => '', 'urgent' => false, 'origine' => '', 'depuis' => '', 'jusqua' => ''], $lecteur)->total();
    $relecteur = agentInterne('relecteur');
    expect($trouver('mimi@exemple.test', $this->fondateur))->toBe(1)->and($trouver('mimi@exemple.test', $relecteur))->toBe(0)
        ->and($trouver('@', $relecteur))->toBe(0)->and($trouver('fictive MIREILLE', $relecteur))->toBe(1);
});

test('l’école se cherche par son nom, et les dates sont celles qui s’affichent, à l’heure de Brazzaville', function () {
    $item = rubriqueATraiter('envoyee', ['site' => ecoleATraiter(['city' => 'Ouesso'])]);
    $item->campus->institution->update(['name' => 'Les Palmiers fictifs']);
    rubriqueATraiter('envoyee');
    $this->get(($this->chercher)(['ecole' => 'palmiers ouesso'])->headers->get('Location'))->assertSeeText('1 changement')->assertSeeText('Les Palmiers fictifs');
    // Demandé le 1er décembre, décidé le 5 à 0 h 30 au Congo : encore le 4 pour la base.
    DB::table('campus_section_proposals')->where('id', $item->id)->update(['created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-04 23:30:00']);
    ($this->voir)(['depuis' => '2026-12-05', 'jusqua' => '2026-12-05'])->assertSeeText('1 changement')->assertSeeText('Le 5 décembre 2026 à 0 h 30');
    ($this->voir)(['depuis' => '2026-12-01', 'jusqua' => '2026-12-04'])->assertSeeText('Aucun changement');
    ($this->chercher)(['depuis' => '2026-12-05', 'jusqua' => '2026-12-01'])->assertSessionHasErrors(['jusqua' => 'La fin est avant le début. Change une des deux dates.']);
});

test('le retrait de la page entière se lit aussi, avec sa raison pour qui publie', function () {
    $site = ecoleATraiter();
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    app(ChangerPublication::class)->handle($this->fondateur, $site->id, $site->page_version, 'École fermée depuis juin', true);
    foreach ([[], ['site' => $site->id], ['circuit' => 'premiere']] as $filtres) {
        ($this->voir)($filtres)->assertSeeText('Page entière')->assertSeeText($this->fondateur->name.' (NTanova) a retiré la page.')->assertSeeText('Pourquoi : École fermée depuis juin');
    }
    ($this->voir)([], agentInterne('relecteur'))->assertSeeText('NTanova a retiré la page.')->assertDontSeeText('École fermée depuis juin');
});

test('le nombre de lectures ne dépend pas du nombre de lignes', function () {
    $compter = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->voir)();

        return count(DB::getQueryLog());
    };
    $ajouter = function (int $fois): void {
        foreach (range(1, $fois) as $rang) {
            rubriqueATraiter('refusee');
            accordATraiter('retire');
            formationATraiter('envoyee');
        }
    };
    $ajouter(1);
    $peu = $compter();
    $ajouter(6);
    expect($compter())->toBeLessThanOrEqual($peu);
});
