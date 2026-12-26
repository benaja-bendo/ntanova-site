<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\PublicRequest;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/*
 * Depuis « À traiter », une demande s'ouvre et se décide sur place, puis la liste reprend au même endroit.
 */

require_once __DIR__.'/demandes.php';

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

test('approuver ne change pas la place d’une demande, et sa publication ouvre celle qui prend sa place', function (string $source, string $etat, string $approuver, string $publier, ?string $filtre) {
    foreach (range(0, 2) as $i) {
        $cles[] = demandeDe($source, $etat)[0];
        $this->travel(1)->hours();
    }
    $agent = agentInterne('fondateur');
    $lignes = fn (): array => accueilLu(ouvrirEnInterne($agent, route('admin')))['lignes'];
    $retour = appuyer($agent, accueil($agent, ['filtre' => $filtre, 'demande' => $cles[1]]), $approuver)->assertSessionHasNoErrors();
    $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($lignes())->toBe($cles)->and(ouverte($page))->toBe($cles[1]);

    $this->travel(5)->seconds();
    $retour = appuyer($agent, $page, $publier)->assertSessionHasNoErrors();
    expect($retour->headers->get('Location'))->toEndWith('#ligne-'.$cles[2])->and($lignes())->toBe([$cles[0], $cles[2]]);
})->with([
    'une rubrique' => ['rubriques', 'envoyee', 'Approuver', 'Publier sur la page publique'],
    'une formation' => ['formations', 'envoyee', 'Accepter la proposition', 'Publier sur la page publique'],
    'des horaires' => ['horaires', 'envoyee', 'Approuver cette version', 'Publier les horaires'],
    'un accord' => ['accords', 'soumis', 'Valider la vérification', 'Publier cette version'],
])->with(['toute la liste' => [null], 'sous « À relire »' => ['relire']]);

test('décider de la dernière demande d’une page ouvre la première de la page suivante, qui prend sa place', function () {
    $modele = (array) DB::table('campus_section_proposals')->find(rubriqueATraiter('envoyee')->id);
    foreach (range(1, 20) as $i) {
        $cles[$i] = (string) Str::uuid7();
        DB::table('campus_section_proposals')->insert(['id' => $cles[$i], 'created_at' => now()->addMinutes($i)] + $modele);
    }
    $agent = agentInterne('decideur');
    $retour = appuyer($agent, accueil($agent, ['demande' => 'rubriques.'.$cles[19]]), 'Refuser', ['message' => 'Déjà dit.'])->assertSessionHasNoErrors();
    expect(ouverte(HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR)))->toBe('rubriques.'.$cles[20]);
    $this->travel(5)->seconds();
    // La toute dernière n'a pas de suivante : la liste reprend juste avant.
    $retour = appuyer($agent, accueil($agent, ['demande' => 'rubriques.'.$cles[20]]), 'Refuser', ['message' => 'Déjà dit.'])->assertSessionHasNoErrors();
    expect($retour->headers->get('Location'))->toEndWith('#ligne-rubriques.'.$cles[18]);
});

test('la phrase de réussite dit pour qui, une fois la demande suivante ouverte', function () {
    $item = rubriqueATraiter('envoyee');
    $agent = agentInterne('decideur');
    $retour = appuyer($agent, accueil($agent), 'Refuser', ['message' => 'Déjà dit.']);
    $this->get($retour->headers->get('Location'))->assertSeeText('Proposition refusée. La page publique ne change pas. C’était pour : '.$item->campus->institution->name.'.');
});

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

test('appuyer encore et encore au même endroit ne publie jamais, sur place comme sur l’écran ouvert par le menu', function (string $source, string $approuver, string $publier, ?string $ecran) {
    [$cle, $item] = demandeDe($source, 'envoyee');
    $agent = agentInterne('fondateur');
    $page = $ecran === null ? accueil($agent, ['demande' => $cle])
        : HTMLDocument::createFromString(ouvrirEnInterne($agent, route($ecran, array_filter([$source === 'horaires' ? null : $item->campus_id, $item->section])))->assertOk()->getContent(), LIBXML_NOERROR);
    $this->freezeTime();
    $reponse = appuyer($agent, $page, $approuver)->assertSessionHasNoErrors();
    foreach (range(1, 6) as $appui) {
        $page = HTMLDocument::createFromString($this->get($reponse->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
        // Le bouton est là, et la page sait qu'il doit attendre.
        expect($page->getElementById('publier-'.$item->id)?->getAttribute('data-attente'))->toBe('3000', "appui {$appui}");
        $this->travel(1)->seconds();
        $reponse = appuyer($agent, $page, $publier)->assertRedirect();
        expect($item->refresh()->status)->toBe('acceptee', "appui {$appui}");
    }
    $page = HTMLDocument::createFromString($this->get($reponse->headers->get('Location'))->assertOk()->assertSeeText('Seul ton premier appui a compté')->getContent(), LIBXML_NOERROR);

    // Qui a relu publie en un seul appui, sans rien confirmer de plus.
    $this->travel(3)->seconds();
    appuyer($agent, $page, $publier)->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee');
})->with([
    'rubrique, à traiter' => ['rubriques', 'Approuver', 'Publier sur la page publique', null],
    'rubrique, son écran' => ['rubriques', 'Approuver', 'Publier sur la page publique', 'admin.rubriques.site'],
    'formation, à traiter' => ['formations', 'Accepter la proposition', 'Publier sur la page publique', null],
    'formation, son écran' => ['formations', 'Accepter la proposition', 'Publier sur la page publique', 'admin.formations.site'],
    'horaires, à traiter' => ['horaires', 'Approuver cette version', 'Publier les horaires', null],
    'horaires, leur écran' => ['horaires', 'Approuver cette version', 'Publier les horaires', 'admin.relecture'],
]);

test('une demande déjà acceptée se publie sans attendre', function () {
    [$cle, $item] = demandeDe('rubriques', 'acceptee');
    $agent = agentInterne('fondateur');
    $page = accueil($agent, ['demande' => $cle]);
    expect($page->getElementById('publier-'.$item->id)?->hasAttribute('data-attente'))->toBeFalse();
    appuyer($agent, $page, 'Publier sur la page publique')->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee');
});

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
    // Relire la page ne relance pas le délai : seul un appui trop tôt le relance, et la personne n'est jamais bloquée.
    $this->get($refus->headers->get('Location'))->assertOk();
    $this->travel(2)->seconds();
    $page = HTMLDocument::createFromString($this->get($refus->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
    $this->travel(1)->seconds();
    appuyer($agent, $page, 'Publier sur la page publique')->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee');
});

test('un nouveau numéro se compare à celui que la page montre aujourd’hui, et dit d’où vient l’ancien', function (array $page, array $attendu) {
    [$cle, $item] = demandeDe('accords', 'soumis');
    $item->forceFill(['section' => 'telephone', 'payload' => ['numero' => '242060000099']]);
    $item->fingerprint = $item->empreinte();
    $item->save();
    $item->campus->forceFill($page + ['public_phone' => null, 'public_phone_agreed_on' => null, 'signboard_phone' => null])->save();
    $comparaison = accueil(agentInterne('fondateur'), ['demande' => $cle])->querySelector('.demande-ouverte .comparaison');
    $texte = (string) preg_replace('/\s+/u', ' ', (string) $comparaison?->textContent);
    expect($texte)->toContain('+242 06 000 00 99');
    foreach ($attendu as $phrase) {
        expect($texte)->toContain($phrase);
    }
})->with([
    'ancien site' => [['public_phone' => '242060000031', 'public_phone_agreed_on' => '2026-10-02'], ['Aujourd’hui sur la page', '+242 06 000 00 31', 'Publication autorisée le 2 octobre 2026.', 'Après la publication']],
    'enseigne' => [['signboard_phone' => '242060000032', 'surveyed_at' => '2026-10-02'], ['+242 06 000 00 32', 'Numéro relevé sur l’enseigne']],
    'aucun numéro' => [[], ['Pas encore affiché.']],
]);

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

test('un motif ou une question refusés se corrigent dans leur champ, qui porte la faute avec son nom d’écran', function (string $texte, string $raison) {
    $agent = agentInterne('fondateur');
    foreach ([
        ['rubriques', 'envoyee', 'Refuser', 'message', 'Motif du refus'], ['rubriques', 'envoyee', 'Demander une précision', 'message', 'Ta question'],
        ['urgent', 'envoyee', 'Refuser', 'message', 'Motif du refus'],
        ['formations', 'envoyee', 'Refuser avec ce motif', 'message', 'Motif du refus'], ['formations', 'envoyee', 'Demander une précision', 'message', 'Ta question'],
        ['horaires', 'envoyee', 'Refuser', 'message', 'Motif du refus'], ['horaires', 'envoyee', 'Demander une précision', 'message', 'Ta question'],
        ['accords', 'soumis', 'Refuser', 'motif', 'Motif destiné à l’école'],
    ] as [$source, $etat, $bouton, $nom, $libelle]) {
        [$cle, $item] = demandeDe($source, $etat);
        $retour = appuyer($agent, accueil($agent, ['demande' => $cle]), $bouton, [$nom => $texte])->assertRedirect();
        $page = HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->assertOk()->getContent(), LIBXML_NOERROR);
        $champs = $page->querySelectorAll('main [aria-invalid]');
        expect($champs->length)->toBe(1, $source.' '.$bouton)->and($item->refresh()->status)->toBe($etat);
        $champ = $champs->item(0);
        $faute = $page->querySelector('#'.$champ->getAttribute('aria-describedby'))->textContent;
        expect($champ->localName)->toBe('textarea')->and($champ->hasAttribute('autofocus'))->toBeTrue()->and($page->querySelectorAll('[autofocus]')->length)->toBe(1)
            ->and($page->querySelector('label[for="'.$champ->getAttribute('id').'"]')->textContent)->toBe($libelle)
            ->and($faute)->toContain('« '.$libelle.' »', $raison)->not->toContain('champ message')->and(trim($champ->textContent))->toBe(trim($texte));
    }
})->with(['vide' => ['', 'est vide'], 'des espaces' => ["  \n ", 'est vide'], 'trop long' => [str_repeat('Trop long. ', 60), 'est trop long']]);

test('un retour à la ligne compte pour un seul caractère, comme à l’écran', function () {
    $item = rubriqueATraiter('envoyee');
    $agent = agentInterne('fondateur');
    appuyer($agent, accueil($agent), 'Refuser', ['message' => str_repeat("Non.\r\n", 99).'Non.'])->assertSessionHasNoErrors();
    expect($item->refresh()->dialogue[0]['texte'])->toBe(str_repeat("Non.\n", 99).'Non.');
});

test('une demande ouverte reçoit le clavier, et la suivante après une décision', function () {
    foreach ([0, 1] as $i) {
        $items[] = rubriqueATraiter('envoyee');
        $this->travel(1)->hours();
    }
    $agent = agentInterne('decideur');
    $vises = fn (HTMLDocument $page): array => [$page->querySelector('[autofocus]')?->localName, $page->querySelector('main [data-reprise]') !== null];
    expect($vises(accueil($agent)))->toBe([null, false])->and($vises($page = accueil($agent, ['demande' => 'rubriques.'.$items[0]->id])))->toBe(['h2', false]);
    $retour = appuyer($agent, $page, 'Approuver');
    expect($vises(HTMLDocument::createFromString($this->get($retour->headers->get('Location'))->getContent(), LIBXML_NOERROR)))->toBe([null, true]);
});

test('un retrait urgent préparé par NTanova porte le mot de son filtre, et un seul rouge', function () {
    $agent = agentInterne('administrateur');
    $item = retraitUrgent('envoyee', ['author_id' => $agent->id, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null]);
    $page = accueil($agent, ['demande' => 'rubriques.'.$item->id]);
    $demande = $page->querySelector('main [data-ouverte]');
    expect($demande->textContent)->toContain('À vérifier', 'Une autre personne doit décider')->not->toContain('À relire')
        ->and($demande->querySelectorAll('.pastille-urgent, .erreur, button[value=refuser], button[value=retirer]')->length)->toBe(1);
});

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
        ouvrirEnInterne($agent, $repere->getAttribute('href'))->assertOk()->assertSeeText($nombre.($nombre > 1 ? ' écoles' : ' école'));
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
            DB::table('campus_section_proposals')->insert(array_map(fn (int $i): array => ['id' => (string) Str::uuid7(), 'created_at' => now()->addMinutes($i)] + $ligne, $lot));
        }
    };
    $ajouter(4);
    $cinq = $mesurer();
    $ajouter(495);
    expect($mesurer())->toBe($cinq)->toBeLessThanOrEqual(40);
});
