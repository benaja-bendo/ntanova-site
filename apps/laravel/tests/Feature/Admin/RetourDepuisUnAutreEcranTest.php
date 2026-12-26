<?php

use App\Enums\Role;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusPublicationProposal;
use App\Models\GovernanceCase;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\User;
use App\Support\Demandes\Place;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;

/*
 * Une demande ouverte depuis « À traiter » se décide parfois sur un autre écran. Tant qu'elle attend, cet écran garde la place ;
 * dès qu'elle n'attend plus, la liste reprend au même filtre et au même endroit.
 */

require_once __DIR__.'/demandes.php';

function lue(TestResponse $reponse): HTMLDocument
{
    return HTMLDocument::createFromString($reponse->assertOk()->getContent(), LIBXML_NOERROR);
}

/** La page où mène une réponse. L'erreur ou la réussite s'y lit : la session ne se lit pas avant. */
function suivie(TestResponse $reponse): HTMLDocument
{
    return lue(test()->get($reponse->assertRedirect()->headers->get('Location')));
}

/** L'écran où mène le bouton principal de la demande : un lien, ou un geste. */
function ouvrirAilleurs(User $agent, array $adresse, string $bouton): HTMLDocument
{
    $page = accueil($agent, $adresse);
    $lien = $page->querySelector('main [data-principal] a');
    if ($lien === null) {
        return suivie(appuyer($agent, $page, $bouton));
    }
    expect(trim($lien->textContent))->toBe($bouton);

    return lue(ouvrirEnInterne($agent, $lien->getAttribute('href')));
}

function lienDeRetour(HTMLDocument $page): ?string
{
    return $page->querySelector('main .retour-a-traiter a')?->getAttribute('href');
}

/** Où est la personne : le filtre actif, la demande ouverte à côté de la liste, et si le téléphone montre la liste. */
function endroit(HTMLDocument $page): array
{
    return [$page->querySelector('[data-filtre][aria-current]')?->getAttribute('data-filtre'), ouverte($page), $page->querySelector('main .a-traiter')?->hasAttribute('data-choisie')];
}

function agentComplet(): User
{
    Role::Administrateur->preparer();

    return agentInterne('fondateur')->assignRole(Role::Administrateur->value);
}

/** Une page prête à paraître, préparée par le vrai écran. */
function premierePrete(User $agent): CampusPublicationProposal
{
    $site = Campus::factory()->brouillon()->create(['city' => 'Dolisie']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    test()->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.catalogue.publier.preparer', $site), [
        'source_origin' => 'relais', 'source_label' => 'Relevé accepté', 'scope_note' => 'Page du site', 'reason' => 'Première page',
    ])->assertSessionHasNoErrors();

    return CampusPublicationProposal::query()->where('campus_id', $site->id)->sole();
}

test('décider sur un autre écran ramène à la liste : même filtre, même endroit, et la phrase de réussite', function (
    string $source, string $etat, string $filtre, string $ouvrir, string $decider, array $champs, string $reussite, ?string $confirmer = null,
) {
    $agent = agentComplet();
    $creer = fn (): string => match ($source) {
        'premiere' => 'premiere.'.premierePrete($agent)->id,
        default => demandeDe($source, $etat)[0],
    };
    $avant = $creer();
    $this->travel(1)->hours();
    $cle = $creer();
    $this->travel(1)->hours();
    $apres = $creer();
    $this->travel(1)->hours();

    $ecran = ouvrirAilleurs($agent, ['filtre' => $filtre, 'demande' => $cle], $ouvrir);
    // Le chemin du retour se voit en haut, une seule fois, et revient sur la même ligne.
    $lien = lienDeRetour($ecran);
    expect($lien)->not->toBeNull()->toEndWith('#ligne-'.$cle)
        ->and(endroit(lue(ouvrirEnInterne($agent, $lien))))->toBe([$filtre, $cle, false])
        ->and(array_filter(iterator_to_array($ecran->querySelectorAll('main a')), fn ($a) => trim($a->textContent) === 'À traiter'))->toHaveCount(1);

    $this->travel(5)->seconds();
    $retour = appuyer($agent, $ecran, $decider, $champs);
    if ($confirmer !== null) {
        // Un accès se relit avant : la relecture garde le chemin du retour, et n'enregistre rien.
        $relecture = suivie($retour);
        expect(lienDeRetour($relecture))->toEndWith('#ligne-'.$cle);
        $retour = appuyer($agent, $relecture, $confirmer);
    }
    expect($retour->headers->get('Location'))->toEndWith('#ligne-'.$apres);
    $page = suivie($retour);
    expect(endroit($page))->toBe([$filtre, $apres, false])->and(texteDe($page))->toContain($reussite)
        // La demande suivante est déjà à l'écran : la phrase dit de laquelle elle parle, sauf si rien ne la nomme.
        ->and(preg_match('/C’était pour : .+\./u', texteDe($page)))->toBe(in_array($source, ['assistance', 'acces'], true) ? 0 : 1)
        ->and(accueilLu(ouvrirEnInterne($agent, route('admin', ['filtre' => $filtre])))['lignes'])->toBe([$avant, $apres]);
})->with([
    'un relevé' => ['releves', 'soumis', 'relire', 'Examiner le relevé', 'Refuser', ['message' => 'Cette école est déjà connue.'], 'Refus enregistré.'],
    'une représentation' => ['representation', 'envoyee', 'verifier', 'Voir la demande', 'Relire avant de refuser', ['message' => 'Cette fonction n’est pas confirmée.'], 'Demande refusée.', 'Confirmer le refus'],
    'un désaccord' => ['gouvernance', 'ouvert', 'verifier', 'Ouvrir le désaccord', 'Relire avant de clore', ['motif' => 'Les deux personnes sont d’accord.'], 'Désaccord clos.', 'Confirmer la fin du désaccord'],
    'une candidature' => ['candidatures', 'attente', 'verifier', 'Voir la candidature', 'Accepter la candidature', [], 'Candidature acceptée : la collecte lui est ouverte.'],
    'une aide' => ['assistance', 'ouverte', 'verifier', 'Ouvrir la demande', 'Répondre dans Mon compte', ['reponse' => 'confirmation'], 'Demande mise à jour.'],
    'un accès' => ['acces', 'transmise', 'verifier', 'Ouvrir la demande', 'Répondre dans Mon compte', ['reponse' => 'confirmation'], 'Demande mise à jour.'],
    'une première page' => ['premiere', '', 'relire', 'Relire la page', 'Publier cette page', ['confirmer' => '1'], 'Page mise en ligne'],
    'un accord noté' => ['accords', 'note_sans_compte', 'publier', 'Ouvrir cet accord', 'Publier', [], 'C’est publié.'],
    'un accord annulé' => ['accords', 'note_sans_compte', 'publier', 'Ouvrir cet accord', 'Annuler cet accord', [], 'Accord annulé.'],
]);

test('un message s’ouvre en un appui, reste ouvert le temps de ses gestes, puis rend la liste', function () {
    $agent = agentComplet();
    [$cle, $message] = demandeDe('contact', 'recue');
    $this->travel(1)->hours();
    [$suite] = demandeDe('contact', 'recue');
    $adresse = ['filtre' => 'messages', 'demande' => $cle];
    // Voir la demande dans la liste n'ouvre rien.
    accueil($agent, $adresse);
    expect($message->refresh()->opened_at)->toBeNull();

    $ecran = ouvrirAilleurs($agent, $adresse, 'Ouvrir le message');
    expect($message->refresh()->opened_at)->not->toBeNull()->and(texteDe($ecran))->toContain('Question fictive')->not->toContain('Ouvrir la demande');
    foreach (['Mettre en attente' => [], 'Reprendre le traitement' => [], 'Enregistrer la décision' => ['decision' => 'traitee']] as $geste => $champs) {
        $ecran = suivie(appuyer($agent, $ecran, $geste, $champs));
        expect($ecran->querySelector('main [data-filtre]'))->toBeNull()->and(texteDe($ecran))->toContain('Geste enregistré.')
            ->and(lienDeRetour($ecran))->toBe(route('admin', ['filtre' => 'messages', 'suite' => $cle]).'#ligne-'.$cle);
    }
    // Déjà ouvert : un simple lien.
    expect(accueil($agent, $adresse)->querySelector('main [data-principal] a'))->not->toBeNull();
    $page = suivie(appuyer($agent, $ecran, 'Clore la demande'));
    expect(endroit($page))->toBe(['messages', $suite, false])->and(texteDe($page))->toContain('Geste enregistré.');
});

test('une école absente garde la place jusqu’à la création de l’école, puis rend la liste', function () {
    $agent = agentComplet();
    [$cle, $message] = demandeDe('absente', 'recue');
    $message->forceFill(['versions' => [1 => ['content' => ['origine' => 'direct', 'nomEcole' => 'École Les Hirondelles', 'ville' => 'Oyo', 'repere' => 'Près du pont', 'reponse' => 'non'],
        'received_at' => now()->toIso8601String(), 'late' => false]]])->save();
    $ecran = suivie(appuyer($agent, ouvrirAilleurs($agent, ['filtre' => 'messages', 'demande' => $cle], 'Ouvrir le message'), 'Créer cette école'));
    expect(lienDeRetour($ecran))->toContain('filtre=messages')->and($ecran->querySelector('#nom')->getAttribute('value'))->toBe('École Les Hirondelles');
    $champs = ['nom' => 'École Les Hirondelles', 'ville' => 'Oyo'];
    $bouton = trim($ecran->querySelector('#ajouter > button:last-of-type')->textContent);
    $ecran = suivie(appuyer($agent, $ecran, $bouton, $champs));
    expect(texteDe($ecran))->toContain('Choisis le type d’école')->and(lienDeRetour($ecran))->toContain('filtre=messages')->and(Campus::query()->count())->toBe(0);
    $page = suivie(appuyer($agent, $ecran, $bouton, $champs + ['type' => 'privee']));
    expect($page->querySelector('main .tout-fait, main [data-filtre]'))->not->toBeNull()->and(texteDe($page))->toContain('Ce message est clos.')
        ->and($message->refresh()->campus_id)->not->toBeNull();
});

test('un geste intermédiaire, une erreur ou une version remplacée laissent sur l’écran, avec la place', function () {
    $agent = agentComplet();
    // Le transfert d'un relevé n'est pas une décision.
    [$cle] = demandeDe('releves', 'soumis');
    $ecran = ouvrirAilleurs($agent, ['filtre' => 'relire', 'demande' => $cle], 'Examiner le relevé');
    $ecran = suivie(appuyer($agent, $ecran, 'Refuser', ['message' => '']));
    expect($ecran->querySelector('main .erreur'))->not->toBeNull()->and(lienDeRetour($ecran))->toEndWith('#ligne-'.$cle);
    $ecran = suivie(appuyer($agent, $ecran, 'Signaler un transfert à examiner', ['message' => 'Nous vérifions.']));
    expect($ecran->querySelector('#decision'))->not->toBeNull()->and(lienDeRetour($ecran))->toEndWith('#ligne-'.$cle);
    // Chercher une autre école garde aussi la place.
    expect($ecran->querySelector('form[method="get"] input[name="place[demande]"]')?->getAttribute('value'))->toBe($cle);

    // Préparer autrement remplace la demande : la place suit la nouvelle.
    $premiere = premierePrete($agent);
    $ecran = ouvrirAilleurs($agent, ['demande' => 'premiere.'.$premiere->id], 'Relire la page');
    $ecran = suivie(appuyer($agent, $ecran, 'Préparer la publication', ['source_origin' => 'relais', 'source_label' => 'Relevé relu', 'scope_note' => 'Page du site', 'reason' => 'Première page']));
    $nouvelle = CampusPublicationProposal::query()->where('campus_id', $premiere->campus_id)->where('status', 'preparee')->sole();
    expect($nouvelle->id)->not->toBe($premiere->id)->and(texteDe($ecran))->toContain('Publication préparée.')->and(lienDeRetour($ecran))->toEndWith('#ligne-premiere.'.$nouvelle->id);

    // Corriger un accord noté aussi.
    $accord = accordNoteATraiter(false);
    $ecran = ouvrirAilleurs($agent, ['demande' => 'accords.'.$accord->id], 'Ouvrir cet accord');
    $ecran = suivie(appuyer($agent, $ecran, 'Enregistrer et voir l’aperçu', ['numero' => '+242 06 111 22 33', 'accord' => '1', 'accord_le' => now('Africa/Brazzaville')->toDateString(),
        'accord_qui' => 'directeur', 'accord_canal' => 'appel']));
    $nouveau = PublicationAgreement::query()->where('campus_id', $accord->campus_id)->where('status', 'verifie')->sole();
    expect($nouveau->id)->not->toBe($accord->id)->and(texteDe($ecran))->toContain('Accord noté.')->and(lienDeRetour($ecran))->toEndWith('#ligne-accords.'.$nouveau->id);
});

test('une page qui montre plusieurs demandes s’ouvre sur la bonne, même loin dans la liste', function () {
    $agent = agentComplet();
    $cles = [];
    for ($i = 0; $i < 23; $i++) {
        RelayApplication::factory()->create();
        $cles[] = demandeDe('representation', 'envoyee')[0];
        $this->travel(1)->minutes();
    }
    $premier = fn (HTMLDocument $page): string => $page->querySelector('main article.dossier')->textContent;
    $candidature = RelayApplication::query()->with('user')->orderBy('created_at')->orderBy('id')->first();
    $ecran = ouvrirAilleurs($agent, ['filtre' => 'verifier', 'demande' => 'candidatures.'.$candidature->id], 'Voir la candidature');
    expect($premier($ecran))->toContain($candidature->user->email)->and($ecran->querySelectorAll('main .dossier-vise')->length)->toBe(1);

    // La page de la liste n'est pas prise pour celle de l'écran.
    $ecran = ouvrirAilleurs($agent, ['filtre' => 'verifier', 'page' => 2, 'demande' => $cles[22]], 'Voir la demande');
    $email = RepresentationRequest::query()->with('user')->findOrFail(explode('.', $cles[22])[1])->user->email;
    expect($premier($ecran))->toContain($email)->and(lienDeRetour($ecran))->toBe(route('admin', ['filtre' => 'verifier', 'page' => 2, 'suite' => $cles[22]]).'#ligne-'.$cles[22]);

    // Une école peut avoir deux désaccords.
    $ancien = GovernanceCase::factory()->create(['reason' => 'Premier désaccord.']);
    $autre = GovernanceCase::factory()->create(['institution_id' => $ancien->institution_id, 'reason' => 'Second désaccord.',
        'campus_id' => Campus::factory()->create(['institution_id' => $ancien->institution_id])->id]);
    foreach ([$ancien, $autre] as $cas) {
        expect($premier(ouvrirAilleurs($agent, ['demande' => 'gouvernance.'.$cas->id], 'Ouvrir le désaccord')))->toContain($cas->reason);
    }
});

test('la place ne porte que des valeurs contrôlées, et les écrans ouverts par le menu gardent leur retour', function () {
    $agent = agentInterne('administrateur');
    [$cle, $item] = demandeDe('representation', 'envoyee');
    $ecran = route('admin.representation.index');
    $decider = function (array $place) use ($agent, $item): TestResponse {
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));

        return relireEtConfirmer(route('admin.representation.decider', [$item] + $place), ['geste' => 'refuser', 'revision' => $item->refresh()->revision, 'message' => 'Non confirmée.']);
    };
    $remettre = fn () => $item->refresh()->forceFill(['status' => 'envoyee', 'decided_by' => null, 'decided_at' => null])->save();

    foreach ([['demande' => 'https://ailleurs.test'], ['demande' => ['x']], 'https://ailleurs.test', ['filtre' => 'verifier']] as $faux) {
        expect(lienDeRetour(lue(ouvrirEnInterne($agent, $ecran.'?'.http_build_query(['place' => $faux])))))->toBeNull();
        $decider(['place' => $faux])->assertRedirect($ecran);
        $remettre();
    }
    $melange = ['place' => ['demande' => $cle, 'filtre' => '//ailleurs.test', 'suite' => 'javascript:alert(1)', 'page' => 'x', 'adresse' => 'https://ailleurs.test']];
    expect(lienDeRetour(lue(ouvrirEnInterne($agent, $ecran.'?'.http_build_query($melange)))))->toBe(route('admin', ['suite' => $cle]).'#ligne-'.$cle);
    $decider($melange)->assertRedirect(route('admin'));
    $remettre();

    // Par le menu : le retour habituel, et un lien qui porte le nom de la page.
    $page = lue(ouvrirEnInterne($agent, $ecran));
    expect(lienDeRetour($page))->toBeNull()->and($page->querySelector('main a[href="'.route('admin').'"]')->textContent)->toBe('À traiter');
    $this->travel(5)->seconds();
    $relecture = suivie(appuyer($agent, $page, 'Relire avant de refuser', ['message' => 'Non confirmée.']));
    appuyer($agent, $relecture, 'Confirmer le refus')->assertRedirect($ecran);
});

test('une demande décidée entre-temps ailleurs le dit dans la liste, et un double appui ne touche pas la suivante', function () {
    $agent = agentComplet();
    [$cle, $item] = demandeDe('candidatures', 'attente');
    $this->travel(1)->hours();
    $message = messageATraiter('retrait', 'recue');
    $ecran = ouvrirAilleurs($agent, ['filtre' => 'verifier', 'demande' => $cle], 'Voir la candidature');
    $item->forceFill(['status' => 'refusee', 'revision' => 2] + decisionsPour('refusee'))->save();
    $page = suivie(appuyer($agent, $ecran, 'Accepter la candidature'));
    expect(texteDe($page))->toContain('Rien d’autre n’a été enregistré')->and(endroit($page))->toBe(['verifier', 'messages.'.$message->id, false]);

    [$cle] = demandeDe('candidatures', 'attente');
    $ecran = ouvrirAilleurs($agent, ['filtre' => 'verifier', 'demande' => $cle], 'Voir la candidature');
    $this->freezeTime();
    $page = suivie(appuyer($agent, $ecran, 'Accepter la candidature'));
    $this->travel(400)->milliseconds();
    $page = suivie(appuyer($agent, $page, 'Ouvrir le message'));
    expect(texteDe($page))->toContain('Seul ton premier appui a compté')->and($message->refresh()->opened_at)->toBeNull();
    $this->travel(3)->seconds();
    expect(texteDe(suivie(appuyer($agent, $page, 'Ouvrir le message'))))->toContain('Question fictive');
});

test('un compte qui ne peut pas ouvrir un message garde un simple lien, jamais un bouton refusé', function () {
    [$cle] = demandeDe('contact', 'recue');
    $agent = agentInterne('fondateur');
    $page = accueil($agent, ['demande' => $cle]);
    ouvrirEnInterne($agent, $page->querySelector('main [data-principal] a')->getAttribute('href'))->assertOk();
    expect(PublicRequest::query()->whereNotNull('opened_at')->count())->toBe(0);
});

test('annuler dans le suivi d’un écran ouvert depuis un dossier garde le chemin du dossier', function (string $source, string $route) {
    $agent = agentComplet();
    $item = ecriteParNtanova($source, 'a_confirmer', ['author_id' => $agent->id]);
    $place = new Place(dossier: $item->campus_id);
    $ecran = lue(ouvrirEnInterne($agent, $place->sur(route($route, $source === 'rubriques' ? [$item->campus_id, $item->section] : $item->campus_id))));
    $dossier = route('admin.catalogue.site', $item->campus_id);
    expect(lienDeRetour($ecran))->toBe($dossier);
    $apres = suivie(appuyer($agent, $ecran, $source === 'rubriques' ? 'Annuler' : 'Confirmer le retrait de ma proposition'));
    expect($item->refresh()->status)->toBe('retiree')->and(lienDeRetour($apres))->toBe($dossier);
})->with([
    'une rubrique' => ['rubriques', 'admin.rubriques.site'],
    'une formation' => ['formations', 'admin.formations.site'],
]);
