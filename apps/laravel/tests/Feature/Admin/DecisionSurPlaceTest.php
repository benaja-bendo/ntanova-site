<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\PublicRequest;
use App\Models\User;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Depuis « À traiter », une demande s'ouvre et se décide sur place, puis la liste reprend au même endroit.
 */

require_once __DIR__.'/demandes.php';

function accueil(User $agent, array $adresse = []): HTMLDocument
{
    return HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin', $adresse))->assertOk()->getContent(), LIBXML_NOERROR);
}

/** Le formulaire d'un bouton, envoyé tel que la page le propose. */
function appuyer(User $agent, HTMLDocument $page, string $bouton, array $champs = []): TestResponse
{
    $trouve = null;
    foreach ($page->querySelectorAll('main form[method="post"] button') as $candidat) {
        $trouve ??= trim($candidat->textContent) === $bouton ? $candidat : null;
    }
    expect($trouve)->toBeInstanceOf(Element::class, "Le bouton « {$bouton} » manque");
    $formulaire = $trouve->closest('form');
    $envoi = $trouve->hasAttribute('name') ? [$trouve->getAttribute('name') => $trouve->getAttribute('value')] : [];
    foreach ($formulaire->querySelectorAll('input[type="hidden"]') as $champ) {
        $envoi[$champ->getAttribute('name')] = $champ->getAttribute('value');
    }

    return test()->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($formulaire->getAttribute('action'), $champs + $envoi);
}

/** La demande ouverte à côté de la liste. */
function ouverte(HTMLDocument $page): ?string
{
    return $page->querySelector('main [data-ouverte]')?->getAttribute('data-ouverte');
}

function texteDe(HTMLDocument $page): string
{
    return (string) preg_replace('/\s+/u', ' ', $page->querySelector('main')->textContent);
}

test('la première demande est ouverte d’office ; le téléphone garde la liste tant qu’aucune n’est choisie', function () {
    $premiere = rubriqueATraiter('envoyee');
    $this->travel(1)->hours();
    $seconde = rubriqueATraiter('envoyee');
    $agent = agentInterne('administrateur');
    $page = accueil($agent);
    expect(ouverte($page))->toBe('rubriques.'.$premiere->id)->and($page->querySelector('main .a-traiter')->hasAttribute('data-choisie'))->toBeFalse()
        ->and($page->querySelectorAll('main a.action, main button:not(.secondaire, [value=refuser], [value=retirer])')->length)->toBe(1);
    $page = accueil($agent, ['demande' => 'rubriques.'.$seconde->id]);
    expect(ouverte($page))->toBe('rubriques.'.$seconde->id)->and($page->querySelector('main .a-traiter')->hasAttribute('data-choisie'))->toBeTrue()
        ->and(texteDe($page))->toContain('Retour à la liste');
});

test('chaque sorte de demande s’ouvre sur place, ou dit où elle se décide, sans rien ouvrir de privé', function () {
    $agent = agentInterne('fondateur');
    foreach ([
        'rubriques' => 'envoyee', 'urgent' => 'envoyee', 'formations' => 'envoyee', 'horaires' => 'envoyee', 'accords' => 'soumis', 'premiere' => 'preparee',
        'releves' => 'soumis', 'representation' => 'envoyee', 'gouvernance' => 'ouvert', 'assistance' => 'ouverte', 'acces' => 'transmise',
        'candidatures' => 'attente', 'contact' => 'recue', 'retrait' => 'recue',
    ] as $source => $etat) {
        [$cle] = demandeDe($source, $etat);
        $page = accueil($agent, ['demande' => $cle]);
        expect(ouverte($page))->toBe($cle, $source)
            ->and($page->querySelectorAll('main [data-ouverte] a.action, main [data-ouverte] button:not(.secondaire, [value=refuser], [value=retirer])')->length)->toBe(1, $source);
        if (($lien = $page->querySelector('main [data-ouverte] a.action')) !== null) {
            ouvrirEnInterne($agent, $lien->getAttribute('href'))->assertOk();
        }
    }
    foreach (['rubriques' => 'echec', 'accords' => 'echec'] as $source => $etat) {
        [$cle] = demandeDe($source, $etat);
        expect(texteDe(accueil($agent, ['demande' => $cle])))->toContain('Ouvrir l’historique');
    }
    $avant = PublicRequest::query()->whereNotNull('opened_at')->count();
    [$cle] = demandeDe('contact', 'recue');
    accueil($agent, ['demande' => $cle]);
    expect(PublicRequest::query()->whereNotNull('opened_at')->count())->toBe($avant);
});

test('approuver laisse la demande ouverte pour la publier, puis la suivante s’ouvre avec le même filtre', function (string $source, string $approuver, string $publier) {
    [$cle, $item] = demandeDe($source, 'envoyee');
    $this->travel(1)->hours();
    $suivante = rubriqueATraiter('envoyee');
    $agent = agentInterne('fondateur');
    $retour = appuyer($agent, accueil($agent, ['filtre' => 'relire', 'demande' => $cle]), $approuver)->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('acceptee')->and($retour->headers->get('Location'))->toStartWith(route('admin'))->toContain('filtre=relire');
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->assertSeeText('Il reste à publier')->getContent(), LIBXML_NOERROR);
    expect(ouverte($page))->toBe($cle);

    $this->travel(5)->seconds();
    $retour = appuyer($agent, $page, $publier)->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee');
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->assertSeeText('La page publique se vérifie toute seule')->getContent(), LIBXML_NOERROR);
    expect(ouverte($page))->toBe('rubriques.'.$suivante->id)->and($page->querySelector('main .a-traiter')->hasAttribute('data-choisie'))->toBeFalse()
        ->and($page->querySelector('[data-filtre][aria-current]')->getAttribute('data-filtre'))->toBe('relire');
})->with([
    'une rubrique' => ['rubriques', 'Approuver', 'Publier sur la page publique'],
    'des horaires' => ['horaires', 'Approuver cette version', 'Publier les horaires'],
]);

test('qui ne peut pas publier passe à la demande suivante', function () {
    $premiere = rubriqueATraiter('envoyee');
    $this->travel(1)->hours();
    $seconde = rubriqueATraiter('envoyee');
    $this->travel(1)->hours();
    $troisieme = rubriqueATraiter('envoyee');
    $agent = agentInterne('decideur');
    $retour = appuyer($agent, accueil($agent, ['demande' => 'rubriques.'.$seconde->id]), 'Approuver')->assertSessionHasNoErrors();
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->assertSeeText('Une personne habilitée doit encore le publier')->getContent(), LIBXML_NOERROR);
    // Au même endroit : la troisième, pas la première.
    expect(ouverte($page))->toBe('rubriques.'.$troisieme->id)->and($premiere->refresh()->status)->toBe('envoyee');
});

test('un second appui trop rapproché ne publie pas la demande, et n’approuve pas la suivante', function (string $role, string $second) {
    $premiere = rubriqueATraiter('envoyee');
    $this->travel(1)->hours();
    $seconde = rubriqueATraiter('envoyee');
    $agent = agentInterne($role);
    $this->freezeTime();
    $retour = appuyer($agent, accueil($agent), 'Approuver')->assertSessionHasNoErrors();
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    $this->travel(400)->milliseconds();
    // L'erreur se lit sur la page : la lire d'abord en session la viderait ici.
    $refus = appuyer($agent, $page, $second)->assertRedirect();
    expect($premiere->refresh()->status)->toBe('acceptee')->and($seconde->refresh()->status)->toBe('envoyee');
    // Le premier geste a compté : les deux phrases se lisent.
    $page = HTMLDocument::createFromString($this->get($refus->headers->get('Location'))->assertOk()->assertSeeText('Seul ton premier appui a compté')->assertSeeText('Accepté, pas encore en ligne')->getContent(), LIBXML_NOERROR);

    $this->travel(3)->seconds();
    appuyer($agent, $page, $second)->assertSessionHasNoErrors();
    expect([$premiere->refresh()->status, $seconde->refresh()->status])->toBe($role === 'fondateur' ? ['diffusee', 'envoyee'] : ['acceptee', 'acceptee']);
})->with(['le bouton qui publie' => ['fondateur', 'Publier sur la page publique'], 'la demande suivante' => ['decideur', 'Approuver']]);

test('sur un réseau lent, le délai part de la page affichée, pas de la décision', function () {
    $item = rubriqueATraiter('envoyee');
    $agent = agentInterne('fondateur');
    $this->freezeTime();
    $retour = appuyer($agent, accueil($agent), 'Approuver')->assertSessionHasNoErrors();
    $this->travel(8)->seconds();
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    $this->travel(400)->milliseconds();
    $refus = appuyer($agent, $page, 'Publier sur la page publique')->assertRedirect();
    expect($item->refresh()->status)->toBe('acceptee');
    // Relire la page après le refus ne relance pas le délai : la personne n'est jamais bloquée.
    $page = HTMLDocument::createFromString($this->get($refus->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    $this->travel(1200)->milliseconds();
    appuyer($agent, $page, 'Publier sur la page publique')->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee');
});

test('un motif refusé garde le texte tapé, la demande ouverte et un seul rouge : l’erreur', function (string $source, string $bouton) {
    [$cle, $item] = demandeDe($source, 'envoyee');
    $agent = agentInterne('fondateur');
    $long = str_repeat('Trop long. ', 60);
    $retour = appuyer($agent, accueil($agent, ['filtre' => 'verifier', 'demande' => $cle]), $bouton, ['message' => $long, 'geste' => 'refuser'])->assertRedirect();
    expect($item->refresh()->status)->toBe('envoyee')->and($retour->headers->get('Location'))->toContain('filtre=verifier', 'demande='.$cle);
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect(ouverte($page))->toBe($cle)->and($page->querySelector('main')->innerHTML)->toContain('Trop long. Trop long.')
        ->and($page->querySelector('main > .erreur[role="alert"]'))->not->toBeNull()->and($page->querySelectorAll('main .pastille-urgent, main .ligne-rond-rouge')->length)->toBe(0);
})->with(['une rubrique' => ['rubriques', 'Refuser'], 'un retrait' => ['urgent', 'Refuser'], 'une formation' => ['formations', 'Refuser avec ce motif'], 'des horaires' => ['horaires', 'Refuser']]);

test('une demande décidée entre-temps par un collègue le dit, et la suite s’ouvre', function (string $source, string $bouton) {
    [$cle, $item] = demandeDe($source, $source === 'accords' ? 'soumis' : 'envoyee');
    $this->travel(1)->hours();
    $reste = rubriqueATraiter('envoyee');
    $agent = agentInterne('fondateur');
    $page = accueil($agent);
    expect(ouverte($page))->toBe($cle);
    $item->forceFill(['status' => $source === 'accords' ? 'refuse' : 'refusee', 'revision' => 2]
        + ($source === 'accords' ? ['closed_by' => User::factory()->create()->id, 'closed_at' => now()] : decisionsPour('refusee')))->save();
    $retour = appuyer($agent, $page, $bouton)->assertRedirect();
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->assertSeeText('Rien d’autre n’a été enregistré')->getContent(), LIBXML_NOERROR);
    expect(ouverte($page))->toBe('rubriques.'.$reste->id);
    // Un ancien lien vers cette demande ne rend pas une page vide.
    expect(texteDe(accueil($agent, ['demande' => $cle])))->toContain('Cette demande n’attend plus ta décision');
})->with(['une rubrique' => ['rubriques', 'Approuver'], 'des horaires' => ['horaires', 'Approuver cette version'], 'un accord' => ['accords', 'Valider la vérification']]);

test('la dernière demande d’un filtre laisse un vrai écran, avec le message de réussite', function () {
    rubriqueATraiter('envoyee');
    messageATraiter('contact', 'recue');
    $agent = agentInterne('decideur');
    $retour = appuyer($agent, accueil($agent, ['filtre' => 'relire']), 'Refuser', ['message' => 'Ce texte ne parle pas de l’école.'])->assertSessionHasNoErrors();
    $page = $this->get($retour->headers->get('Location'))->assertOk()->assertSeeText('Proposition refusée')->assertSeeText('Tout est à jour');
    expect(ouverte(HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)))->toBeNull();
});

test('le retour ne suit jamais une adresse envoyée, et les autres pages gardent le leur', function () {
    $item = rubriqueATraiter('envoyee');
    $agent = agentInterne('decideur');
    $envoyer = fn (array $suite) => $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post(route('admin.rubriques.agir', [$item->campus, $item] + $suite), ['geste' => 'preciser', 'revision' => $item->refresh()->revision, 'message' => 'Quel jour ?']);
    $envoyer(['retour' => 'https://ailleurs.test/'])->assertRedirect(route('admin.rubriques.site', [$item->campus, $item->section]));
    $item->forceFill(['status' => 'envoyee'])->save();
    $retour = $envoyer(['retour' => 'a-traiter', 'filtre' => '//ailleurs.test', 'demande' => 'https://ailleurs.test', 'suite' => 'javascript:alert(1)', 'page' => 'x']);
    $retour->assertRedirect(route('admin'));
});

test('au téléphone, le seul rouge suit le premier retrait quand il s’ouvre', function () {
    [$premier] = demandeDe('retrait', 'recue');
    $this->travel(1)->hours();
    [$second] = demandeDe('urgent', 'envoyee');
    $agent = agentInterne('fondateur');
    $rouges = fn (HTMLDocument $page, string $zone): int => $page->querySelectorAll("main {$zone} .pastille-urgent")->length;
    expect($rouges(accueil($agent), '.file'))->toBe(1)->and($rouges(accueil($agent), '[data-ouverte]'))->toBe(0)
        ->and($rouges(accueil($agent, ['demande' => $premier]), '[data-ouverte]'))->toBe(1)
        ->and($rouges(accueil($agent, ['demande' => $second]), '[data-ouverte]'))->toBe(0);
});

test('quand une autre personne doit décider, la demande s’ouvre sans bouton de décision', function () {
    $agent = agentInterne('administrateur');
    $sienne = rubriqueATraiter('envoyee', ['author_id' => $agent->id, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null]);
    $page = accueil($agent, ['demande' => 'rubriques.'.$sienne->id]);
    expect(texteDe($page))->toContain('Une autre personne doit décider')->not->toContain('Approuver')->not->toContain('Refuser');
});

test('l’annuaire en bas de page : chaque nombre est celui de la liste qu’il ouvre', function () {
    $pleine = ecoleATraiter(['shifts' => ['matin']]);
    CampusCycle::factory()->create(['campus_id' => $pleine->id, 'cycle' => 'primaire']);
    CampusFee::factory()->create(['campus_id' => $pleine->id, 'cycle' => 'primaire']);
    ecoleATraiter();
    ecoleATraiter(['shifts' => ['soir']]);
    Campus::factory()->brouillon()->create();
    $agent = agentInterne('decideur');
    $page = accueil($agent);
    $lus = [];
    foreach ($page->querySelectorAll('main .reperes a') as $repere) {
        $nombre = (int) $repere->querySelector('strong')->textContent;
        ouvrirEnInterne($agent, $repere->getAttribute('href'))->assertOk()->assertSeeText('Sites du catalogue ('.$nombre.')');
        $lus[] = $nombre;
    }
    expect($lus)->toBe([3, 0, 1, 2])->and(texteDe($page))->toContain('1 école n’a aucun horaire', '2 n’ont aucun prix');
    expect(accueil(agentInterne('assistance'))->querySelector('main .reperes'))->toBeNull();
});

test('décider sur place ne coûte pas une requête de plus quand la file s’allonge', function () {
    $agent = agentInterne('fondateur');
    $mesurer = function () use ($agent): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        accueil($agent);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $modele = rubriqueATraiter('envoyee');
    $ajouter = function (int $nombre) use ($modele): void {
        $ligne = (array) DB::table('campus_section_proposals')->find($modele->id);
        foreach (array_chunk(range(1, $nombre), 100) as $lot) {
            DB::table('campus_section_proposals')->insert(array_map(fn (int $i): array => ['id' => (string) Str::uuid7(), 'updated_at' => now()->addMinutes($i)] + $ligne, $lot));
        }
    };
    $ajouter(4);
    $cinq = $mesurer();
    $ajouter(495);
    expect($mesurer())->toBe($cinq)->toBeLessThanOrEqual(40);
});
