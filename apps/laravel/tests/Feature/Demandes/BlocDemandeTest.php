<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Models\Campus;
use App\Models\CampusSectionProposal;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Support\Demandes\Demande;
use App\Support\Demandes\Geste;
use Illuminate\Support\Facades\DB;

/*
 * Une demande se lit partout dans le même ordre : ce que c'est, son état, l'école, ce qui change, depuis quand, d'où ça vient, puis un seul bouton principal.
 */

/** @return array{principaux:list<string>,adresses:list<string>} Les boutons qui se voient comme la suite normale, demande par demande. */
function gestesDeLaDemande(string $html, string $id): array
{
    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $chemin = new DOMXPath($page);
    $bloc = '//article[@id="demande-'.$id.'"]';
    expect($chemin->query($bloc)->length)->toBe(1);
    $principal = $bloc.'//*[(self::button or self::a) and not(ancestor::details) and not(ancestor::*[@data-masques])]'
        .'[(self::button and not(contains(concat(" ",@class," ")," secondaire ")) and not(@value="retirer" or @value="refuser")) or contains(concat(" ",@class," ")," action ")]';
    $boutons = iterator_to_array($chemin->query($principal));

    return [
        'principaux' => array_map(fn (DOMNode $b): string => trim(preg_replace('/\s+/u', ' ', $b->textContent)), $boutons),
        'adresses' => array_map(fn (DOMNode $f): string => $f->nodeValue, iterator_to_array($chemin->query($bloc.'//form/@action'))),
    ];
}

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_slug' => 'centre', 'public_number' => 610090]);
    $this->site->institution->update(['name' => 'Centre fictif des Palmiers']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->agent = agentInterne();
    $this->interne = fn () => $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
    $this->mot = fn (): CampusSectionProposal => app(ProposerRubrique::class)->enregistrer($this->direction->user, $this->site->id, 'mot_direction',
        $this->direction->id, ['statement_body' => 'Bienvenue à tous.', 'statement_stated_on' => ContenuRubrique::jour()]);
});

test('le bloc se rend avec des données déjà prêtes, sans une seule requête', function () {
    $demande = new Demande(
        id: 'essai', titre: 'Mot de la direction', etat: 'À relire', pastille: 'pastille-attente', depuis: 'Reçue le 21 décembre 2026', origine: 'Proposée par l’établissement',
        ecole: 'Centre fictif', lieu: 'Moungali, Brazzaville', prive: 'Appel de la directrice',
        comparaison: ['sens' => 'changer', 'titres' => ['avant' => 'Aujourd’hui', 'apres' => 'Proposé'], 'lignes' => [['champ' => 'Repère', 'avant' => 'Portail vert', 'apres' => 'Portail bleu']], 'dates' => null, 'notes' => []],
        principal: new Geste('Approuver', '/agir', ['geste' => 'approuver', 'revision' => 3]),
    );
    DB::enableQueryLog();
    $this->blade('<x-ui.demande :demande="$demande"><p>Autres réponses</p></x-ui.demande>', compact('demande'))
        ->assertSeeTextInOrder(['Mot de la direction', 'À relire', 'Centre fictif', 'Moungali, Brazzaville', 'Portail vert', 'Portail bleu', 'Reçue le 21 décembre 2026', 'Proposée par l’établissement',
            'Gardé en privé : Appel de la directrice', 'Approuver', 'Autres réponses'])
        ->assertSee('name="revision" value="3"', false)->assertSee('action="/agir"', false);
    expect(DB::getQueryLog())->toBe([]);
});

test('une demande sans geste possible n’a aucun bouton principal, et une demande close se replie', function () {
    $demande = new Demande(id: 'close', titre: 'Horaires', etat: 'Refusée', pastille: 'pastille-urgent', depuis: 'Reçue le 21 décembre 2026', origine: 'Proposée par l’établissement', ouverte: false,
        comparaison: ['sens' => 'changer', 'titres' => ['avant' => 'Avant', 'apres' => 'Proposé'], 'lignes' => [], 'dates' => null, 'notes' => []]);
    $html = (string) $this->blade('<x-ui.demande :demande="$demande"/>', compact('demande'))->assertSeeText('Lire cette demande en entier');
    expect(gestesDeLaDemande($html, 'close'))->toBe(['principaux' => [], 'adresses' => []]);
});

test('sur le suivi d’une rubrique, chaque état propose un seul bouton principal, aux mêmes adresses', function () {
    $item = ($this->mot)();
    $lire = function (bool $file = false) use ($item): array {
        $page = ($this->interne)()->get($file ? route('admin.rubriques.index') : route('admin.rubriques.site', [$this->site, 'mot_direction']))->assertOk()
            ->assertSeeTextInOrder(['Mot de la direction', 'Bienvenue à tous.', 'Reçue le', 'Proposée par l’établissement']);

        return gestesDeLaDemande($page->getContent(), $item->id);
    };
    $agir = route('admin.rubriques.agir', [$this->site, $item]);
    expect($lire())->toBe(['principaux' => ['Approuver'], 'adresses' => [$agir, $agir, $agir]])->and($lire(true)['principaux'])->toBe(['Approuver']);

    app(SuivreRubrique::class)->agir($this->agent, $this->site->id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);
    $publier = route('admin.rubriques.publier', [$this->site, $item]);
    expect($lire()['principaux'])->toBe(['Publier sur la page publique'])->and($lire()['adresses'][0])->toBe($publier);
    ($this->interne)()->get(route('admin.rubriques.site', [$this->site, 'mot_direction']))->assertSee('id="publier-'.$item->id.'"', false)->assertSee('id="suivi"', false);

    $item->fresh()->forceFill(['status' => 'precision', 'dialogue' => [['geste' => 'preciser', 'texte' => 'Depuis quand ?']]])->save();
    expect($lire()['principaux'])->toBe([]);
    $page = $this->flushSession()->actingAs($this->direction->user)->get(route('ecole.page.rubrique', [$this->site->public_number, 'mot-de-la-direction']))->assertOk()
        ->assertSeeText('Depuis quand ?')->assertDontSeeText('Gardé en privé');
    expect(gestesDeLaDemande($page->getContent(), $item->id)['principaux'])->toBe(['Répondre']);
});

test('sur le suivi des formations, chaque état propose un seul bouton principal', function () {
    $item = ProgramProposal::factory()->create(['campus_id' => $this->site->id, 'author_id' => $this->direction->user_id, 'membership_id' => $this->direction->id,
        'status' => 'envoyee']);
    $lire = fn (): array => gestesDeLaDemande(($this->interne)()->get(route('admin.formations.site', $this->site))->assertOk()->getContent(), $item->id);
    expect($lire()['principaux'])->toBe(['Accepter la proposition'])->and(array_unique($lire()['adresses']))->toBe([route('admin.formations.agir', [$this->site, $item])]);
    $item->forceFill(['status' => 'acceptee', 'decided_by' => $this->agent->id, 'decided_at' => now()])->save();
    expect($lire()['principaux'])->toBe(['Publier sur la page publique'])->and($lire()['adresses'][0])->toBe(route('admin.formations.publier', [$this->site, $item]));
});

test('une personne qui peut relire sans décider ni publier ne voit aucun de ces boutons', function () {
    $item = ($this->mot)();
    $formation = ProgramProposal::factory()->create(['campus_id' => $this->site->id, 'author_id' => $this->direction->user_id, 'membership_id' => $this->direction->id, 'status' => 'envoyee']);
    $relecteur = agentInterne('relecteur');
    $lire = fn (string $page, string $id): array => gestesDeLaDemande($this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur))->get($page)->assertOk()
        ->assertDontSeeText('Approuver')->assertDontSeeText('Refuser')->assertDontSeeText('Publier sur la page publique')->getContent(), $id)['principaux'];
    $rubrique = route('admin.rubriques.site', [$this->site, 'mot_direction']);
    $formations = route('admin.formations.site', $this->site);
    expect($lire($rubrique, $item->id))->toBe([])->and($lire($formations, $formation->id))->toBe([]);

    foreach ([$item, $formation] as $demande) {
        $demande->forceFill(['status' => 'acceptee', 'decided_by' => $this->agent->id, 'decided_at' => now()])->save();
    }
    expect($lire($rubrique, $item->id))->toBe([])->and($lire($formations, $formation->id))->toBe([]);
});
