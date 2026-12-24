<?php

use App\Actions\Ecoles\SimulerOperationStructurelle;
use App\Actions\Pilotage\DemandesATraiter;
use App\Actions\Rubriques\ContenuRubrique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayMission;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\Place;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/demandes.php';

uses(RefreshDatabase::class);

function dossier(User $agent, Campus $site, array $adresse = []): HTMLDocument
{
    return HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.catalogue.site', ['site' => $site] + $adresse))->assertOk()->getContent(), LIBXML_NOERROR);
}

/** @return list<string> Les demandes que montre une page, dans l'ordre. */
function demandesLues(HTMLDocument $page): array
{
    return array_map(fn ($ligne) => $ligne->getAttribute('data-demande'), iterator_to_array($page->querySelectorAll('main [data-demande]')));
}

/** Ce que dit l'en-tête : le nom, le lieu, l'état de la page et le compte de l'école. */
function enTete(HTMLDocument $page): string
{
    return (string) preg_replace('/\s+/u', ' ', $page->querySelector('main .tete-dossier')->textContent);
}

/** @return list<string> Les boutons pleins de la page, hors gestes repliés : il n'en faut jamais deux. */
function boutonsPleins(HTMLDocument $page): array
{
    $pleins = [];
    foreach ($page->querySelectorAll('main a.action, main button') as $bouton) {
        $second = $bouton->classList->contains('secondaire') || in_array($bouton->getAttribute('value'), ['refuser', 'retirer'], true);
        if (! $second && $bouton->closest('details') === null) {
            $pleins[] = trim($bouton->textContent);
        }
    }

    return $pleins;
}

/** Le site d'une demande, s'il en a un. */
function siteDe(object $item): ?Campus
{
    return $item instanceof GovernanceCase
        ? Campus::query()->where('institution_id', $item->institution_id)->first()
        : Campus::query()->find($item->campus_id ?? null);
}

/* ---- Les mêmes demandes que l'accueil ---- */

dataset('sources et états', function () {
    foreach ([
        'rubriques' => ['envoyee', 'acceptee', 'confirmee', 'echec', 'precision', 'precision_interne', 'a_confirmer', 'refusee', 'diffusee', 'constatee'],
        'urgent' => ['envoyee', 'acceptee'],
        'formations' => ['envoyee', 'acceptee', 'confirmee', 'echec', 'precision', 'precision_interne', 'a_confirmer', 'preparee', 'contactee', 'recue', 'refusee'],
        'horaires' => ['envoyee', 'acceptee', 'echec', 'precision', 'refusee'],
        'accords' => ['soumis', 'verifie', 'echec', 'note_sans_compte', 'note_avec_compte', 'constate', 'refuse'],
        'premiere' => ['preparee', 'acceptee', 'echec'],
        'representation' => ['envoyee', 'precision'],
        'assistance' => ['ouverte'],
        'direction' => ['ouverte'],
        'gouvernance' => ['ouvert', 'clos'],
    ] as $source => $etats) {
        foreach ($etats as $etat) {
            yield "$source, $etat" => [$source, $etat];
        }
    }
});

test('le dossier et l’accueil montrent les mêmes demandes, à chaque personne', function (string $source, string $etat) {
    [$cle, $item] = demandeDe($source, $etat);
    if ($source === 'gouvernance') {
        Campus::factory()->publiee()->create(['institution_id' => $item->institution_id, 'public_number' => 739001, 'public_slug' => 'desaccord']);
    }
    // Une autre école attend aussi : elle ne doit jamais paraître ici.
    [$ailleurs] = demandeDe('rubriques', 'envoyee');
    $site = siteDe($item);
    foreach (['decideur', 'administrateur', 'fondateur'] as $role) {
        $agent = agentInterne($role);
        $attendu = in_array($cle, demandesLues(accueil($agent)), true);
        $lues = $site ? demandesLues(dossier($agent, $site)) : [];
        expect($lues)->not->toContain($ailleurs)
            ->and($lues)->toBe($attendu && $site ? [$cle] : [], "$role : l’accueil et le dossier se contredisent");
    }
})->with('sources et états');

test('un message rattaché à une école se lit dans son dossier, pour qui peut le lire', function () {
    $site = ecoleATraiter();
    $message = PublicRequest::factory()->create(['kind' => 'erreur', 'state' => 'recue', 'campus_id' => $site->id]);
    expect(demandesLues(dossier(agentInterne('administrateur'), $site)))->toBe(['messages.'.$message->id])
        ->and(demandesLues(dossier(agentInterne('decideur'), $site)))->toBe([]);
});

/* ---- En cinq secondes ---- */

test('l’en-tête dit où en est la page et si l’école a un compte', function () {
    $agent = agentInterne('fondateur');
    $site = ecoleATraiter();
    expect(enTete(dossier($agent, $site)))->toContain($site->institution->name)->toContain('nº '.$site->public_number)
        ->toContain('Page en ligne')->toContain('L’école n’a pas de compte');

    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    expect(enTete(dossier($agent, $site)))->toContain('L’école a un compte')->not->toContain($mandat->user->name);

    $brouillon = Campus::factory()->brouillon()->create(['city' => 'Dolisie']);
    expect(enTete($page = dossier($agent, $brouillon)))->toContain('Page pas encore en ligne')->toContain('Dolisie')
        ->and(texteDe($page))->not->toContain('Voir la page publique');

    $site->forceFill(['publication' => 'retiree', 'retired_at' => now()])->save();
    expect(enTete($page = dossier($agent, $site)))->toContain('Page retirée')->and(texteDe($page))->not->toContain('Voir la page publique');
});

test('un seul bouton plein, et il change avec l’état de l’école', function () {
    $agent = agentInterne('fondateur');
    $sansCompte = ecoleATraiter();
    $avecCompte = ecoleATraiter();
    SchoolMembership::factory()->directeurDuSite($avecCompte)->create();
    $brouillon = Campus::factory()->brouillon()->create(['city' => 'Dolisie']);
    $retiree = ecoleATraiter(['publication' => 'retiree', 'retired_at' => now()]);

    expect(boutonsPleins($page = dossier($agent, $sansCompte)))->toBe(['Ajouter les horaires'])
        ->and(texteDe($page))->toContain('Rien n’attend ta décision ici')->toContain('tu complètes toi-même')
        ->and(boutonsPleins($page = dossier($agent, $avecCompte)))->toBe(['Préparer une correction'])
        ->and(texteDe($page))->toContain('l’école la confirme avant toute publication')
        ->and(boutonsPleins(dossier($agent, $brouillon)))->toBe(['Préparer la première publication'])
        ->and(boutonsPleins($page = dossier($agent, $retiree)))->toBe([])
        ->and(texteDe($page))->toContain('les familles ne voient plus')->toContain('Ce que contenait la page')
        ->and($page->querySelectorAll('[data-rubrique] a, [data-manque]')->length)->toBe(0);
});

test('quand personne ne peut agir ici, le dossier dit qui doit agir', function () {
    $site = ecoleATraiter();
    rubriqueATraiter('envoyee', ['site' => $site, 'author_id' => ($auteur = agentInterne('decideur'))->id, 'membership_id' => null]);
    $page = dossier($auteur, $site);
    expect(boutonsPleins($page))->toBe([])->and(texteDe($page))->toContain('Une autre personne doit décider.');

    // Un désaccord ouvert bloque tout : la raison, pas un bouton refusé.
    $bloquee = ecoleATraiter();
    GovernanceCase::factory()->create(['institution_id' => $bloquee->institution_id]);
    $page = dossier(agentInterne('decideur'), $bloquee);
    expect(boutonsPleins($page))->toBe([])->and(texteDe($page))->toContain('Un litige est ouvert sur cette école');
});

/* ---- Ce qui attend l'école elle-même ---- */

test('ce qui attend l’école se lit à part, avec ce que NTanova attend d’elle', function () {
    $site = ecoleATraiter();
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    rubriqueATraiter('a_confirmer', ['site' => $site]);
    $question = formationATraiter('precision', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
    $accord = accordATraiter('verifie', ['campus_id' => $site->id, 'source' => 'ntanova', 'membership_id' => null, 'membership_revision' => null,
        'author_id' => User::factory()->create()->id, 'evidence' => ['fonction' => 'direction', 'canal' => 'appel', 'nom' => null, 'trace' => null]]);
    demandeDe('rubriques', 'a_confirmer');
    expect($accord)->toBeInstanceOf(PublicationAgreement::class)->and($question->status)->toBe('precision');

    foreach (['fondateur', 'decideur'] as $role) {
        $page = dossier(agentInterne($role), $site);
        $bloc = (string) preg_replace('/\s+/u', ' ', $page->querySelector('[data-chez-ecole]')->textContent);
        expect(demandesLues($page))->toBe([])
            ->and(substr_count($bloc, 'À confirmer par l’école'))->toBe(1)
            ->and($bloc)->toContain('Mot de la direction')->toContain('Précision demandée')
            // Un accord noté par NTanova attend l'école, ou le fondateur : le dossier dit les deux.
            ->toContain('L’école doit le confirmer, ou le fondateur le publier.');
    }
});

test('un refus récent de l’école se lit dans son dossier, avec sa raison', function () {
    $item = rubriqueATraiter('refusee', ['author_id' => User::factory()->create()->id, 'confirmation_due_at' => now()->addDays(3), 'dialogue' => [['geste' => 'refuser', 'texte' => 'Le mot est ancien.', 'le' => now()->toIso8601String()]]]);
    expect(texteDe(dossier(agentInterne('decideur'), $item->campus)))->toContain('Le mot est ancien.')
        ->and(texteDe(dossier(agentInterne('decideur'), ecoleATraiter())))->not->toContain('Le mot est ancien.');
});

/* ---- D'où l'on vient ---- */

test('le dossier ramène à la même ligne de « À traiter », ou à la recherche en cours', function () {
    $agent = agentInterne('fondateur');
    $premiere = rubriqueATraiter('envoyee', ['created_at' => now()->subDays(3)]);
    $deuxieme = rubriqueATraiter('envoyee', ['created_at' => now()->subDays(2)]);
    $accueil = accueil($agent, ['filtre' => 'relire', 'demande' => 'rubriques.'.$deuxieme->id]);
    $lien = null;
    foreach ($accueil->querySelectorAll('main a') as $a) {
        $lien = trim($a->textContent) === 'Ouvrir le dossier' ? $a->getAttribute('href') : $lien;
    }
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, $lien)->assertOk()->getContent(), LIBXML_NOERROR);
    $retour = $page->querySelector('.retour-a-traiter a');
    expect(trim($retour->textContent))->toBe('À traiter')
        ->and($retour->getAttribute('href'))->toBe(route('admin', ['filtre' => 'relire', 'suite' => 'rubriques.'.$deuxieme->id]).'#ligne-rubriques.'.$deuxieme->id);

    $liste = ouvrirEnInterne($agent, route('admin.catalogue.index', ['recherche' => (string) $premiere->campus->public_number, 'statut' => 'publiee']))->assertOk();
    $doc = HTMLDocument::createFromString($liste->getContent(), LIBXML_NOERROR);
    foreach ($doc->querySelectorAll('main article a') as $a) {
        $lien = trim($a->textContent) === 'Dossier complet' ? $a->getAttribute('href') : $lien;
    }
    $retour = HTMLDocument::createFromString(ouvrirEnInterne($agent, $lien)->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('.retour-a-traiter a');
    expect(trim($retour->textContent))->toBe('Écoles')
        ->and($retour->getAttribute('href'))->toBe(route('admin.catalogue.index', ['recherche' => (string) $premiere->campus->public_number, 'statut' => 'publiee']));

    // Ouvert par une adresse directe, ou avec une origine inventée : la liste des écoles, jamais une adresse reçue.
    $page = dossier($agent, $premiere->campus, ['ecoles' => ['recherche' => ['x'], 'liste' => 'https://ailleurs.test', 'page' => '-4'], 'place' => 'https://ailleurs.test']);
    expect($page->querySelector('.retour-a-traiter a')->getAttribute('href'))->toBe(route('admin.catalogue.index'));
});

test('le nombre de lectures ne dépend ni des formations ni des demandes', function () {
    $agent = agentInterne('fondateur');
    $compter = function (Campus $site) use ($agent): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        dossier($agent, $site);

        return count(DB::getQueryLog());
    };
    $peu = ecoleATraiter();
    $proposer = function (Campus $site, int $nombre): void {
        rubriqueATraiter('envoyee', ['site' => $site]);
        $mandat = SchoolMembership::query()->where('campus_id', $site->id)->sole();
        $premiere = formationATraiter('envoyee', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
        foreach (range(2, $nombre) as $rang) {
            formationATraiter($rang % 2 ? 'envoyee' : 'acceptee', ['campus_id' => $site->id, 'membership_id' => $mandat->id, 'payload' => $premiere->payload]);
        }
    };
    $proposer($peu, 2);
    $beaucoup = ecoleATraiter();
    CampusCycle::factory()->create(['campus_id' => $beaucoup->id, 'cycle' => 'superieur']);
    CampusProgram::factory()->count(82)->create(['campus_id' => $beaucoup->id, 'cycle' => 'superieur']);
    $proposer($beaucoup, 12);
    $compter($peu);
    expect($compter($beaucoup))->toBeLessThanOrEqual($compter($peu) + 2);
    expect(DemandesATraiter::PAR_PAGE)->toBeGreaterThan(12);
});

/* ---- Décider sans quitter le dossier ---- */

/** La page où mène une réponse : on doit y lire la phrase de réussite, une seule fois. */
function apres(TestResponse $retour, ?string $phrase = null): HTMLDocument
{
    $page = test()->get($retour->assertRedirect()->headers->get('Location'))->assertOk();
    $phrase === null ?: $page->assertSeeText($phrase);

    return HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
}

/** L'adresse d'une page du dossier, sans son origine. */
function resteAuDossier(TestResponse $retour, Campus $site): bool
{
    return str_starts_with((string) $retour->headers->get('Location'), route('admin.catalogue.site', $site));
}

test('approuver puis publier se font dans le dossier, et la demande suivante de cette école s’ouvre', function () {
    $agent = agentInterne('fondateur');
    $premiere = rubriqueATraiter('envoyee', ['created_at' => now()->subDays(3)]);
    $site = $premiere->campus;
    $mandat = SchoolMembership::query()->where('campus_id', $site->id)->sole();
    rubriqueATraiter('envoyee', ['created_at' => now()->subDays(2)]);
    $seconde = formationATraiter('envoyee', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
    $origine = ['place' => ['filtre' => 'relire', 'demande' => 'rubriques.'.$premiere->id, 'suite' => 'formations.'.$seconde->id]];

    $retour = appuyer($agent, dossier($agent, $site, $origine), 'Approuver')->assertSessionHasNoErrors();
    expect(resteAuDossier($retour, $site))->toBeTrue();
    $page = apres($retour, 'Il reste à publier');
    expect(ouverte($page))->toBe('rubriques.'.$premiere->id);

    // Un second appui, trop tôt, ne publie pas : la demande reste à relire.
    $retour = appuyer($agent, $page, 'Publier sur la page publique', ['confirmer' => '1']);
    expect($premiere->refresh()->status)->toBe('acceptee')->and(resteAuDossier($retour, $site))->toBeTrue();
    $page = apres($retour, 'Seul ton premier appui a compté');

    $this->travel(5)->seconds();
    $retour = appuyer($agent, $page, 'Publier sur la page publique')->assertSessionHasNoErrors();
    expect($premiere->refresh()->status)->toBe('diffusee')->and(resteAuDossier($retour, $site))->toBeTrue();
    $page = apres($retour, 'La page publique se vérifie toute seule');
    // La suivante est celle de cette école, pas celle de l'accueil ; l'école est déjà en haut, la phrase ne la répète pas.
    expect(ouverte($page))->toBe('formations.'.$seconde->id)->and(texteDe($page))->not->toContain('C’était pour')
        // Le chemin vers « À traiter » mène à la demande qui a pris la place de celle qu'on vient de finir.
        ->and($page->querySelector('.retour-a-traiter a')->getAttribute('href'))->toContain('filtre=relire')->toEndWith('#ligne-formations.'.$seconde->id);

    $this->travel(5)->seconds();
    $page = apres(appuyer($agent, $page, 'Refuser avec ce motif', ['message' => 'Cette formation n’existe plus.'])->assertSessionHasNoErrors());
    expect(ouverte($page))->toBeNull()->and(texteDe($page))->toContain('Rien n’attend ta décision ici');
});

test('un motif oublié ou une demande changée entre-temps gardent la demande ouverte dans le dossier', function () {
    $agent = agentInterne('decideur');
    $item = rubriqueATraiter('envoyee');
    $site = $item->campus;
    $retour = appuyer($agent, $page = dossier($agent, $site), 'Refuser', ['message' => '']);
    expect(resteAuDossier($retour, $site))->toBeTrue()->and(ouverte($rendue = apres($retour)))->toBe('rubriques.'.$item->id)
        ->and($rendue->querySelector('main [aria-invalid]'))->not->toBeNull()->and($item->refresh()->status)->toBe('envoyee');

    $item->forceFill(['revision' => 2])->save();
    $retour = appuyer($agent, $page, 'Refuser', ['message' => 'Déjà dit.']);
    expect(resteAuDossier($retour, $site))->toBeTrue()->and($item->refresh()->status)->toBe('envoyee');
    apres($retour, 'Rien d’autre n’a été enregistré');

    // Traitée par quelqu'un d'autre : le dossier le dit, au lieu d'ouvrir une page vide.
    $item->forceFill(['status' => 'refusee'] + decisionsPour('refusee'))->save();
    expect(texteDe(dossier($agent, $site, ['demande' => 'rubriques.'.$item->id])))->toContain('Cette demande n’attend plus ta décision');
});

test('une demande d’une autre école ne s’ouvre jamais dans ce dossier', function () {
    $agent = agentInterne('fondateur');
    $ici = rubriqueATraiter('envoyee');
    $ailleurs = rubriqueATraiter('envoyee');
    expect(ouverte(dossier($agent, $ici->campus, ['demande' => 'rubriques.'.$ailleurs->id])))->toBe('rubriques.'.$ici->id)
        ->and(ouverte(dossier($agent, $ici->campus, ['suite' => 'rubriques.'.$ailleurs->id])))->toBe('rubriques.'.$ici->id);
});

test('une correction préparée depuis le dossier s’y relit et s’y publie', function () {
    $agent = agentInterne('fondateur');
    $site = ecoleATraiter();
    $ici = new Place(dossier: $site->id);
    $ecran = ouvrirEnInterne($agent, $ici->sur(route('admin.rubriques.site', [$site, 'equipements'])))->assertOk();
    $page = HTMLDocument::createFromString($ecran->getContent(), LIBXML_NOERROR);
    expect(trim($page->querySelector('.retour-a-traiter a')->textContent))->toBe('Dossier de l’école')
        ->and($page->querySelector('.retour-a-traiter a')->getAttribute('href'))->toBe(route('admin.catalogue.site', $site));

    $formulaire = $page->querySelector('form[action*="/enregistrer"]')->getAttribute('action');
    $saisie = ['observed_on' => now('Africa/Brazzaville')->toDateString(), 'equipements' => ['bibliotheque' => ['value' => 'present']]];
    // Une erreur garde la saisie et le chemin du retour.
    $retour = $this->post($formulaire, ['observed_on' => ''] + $saisie)->assertSessionHasErrors();
    expect($retour->headers->get('Location'))->toContain('dossier')->toContain('/equipements');

    $retour = $this->post($formulaire, $saisie)->assertSessionHasNoErrors();
    $item = CampusSectionProposal::query()->where('campus_id', $site->id)->sole();
    expect(resteAuDossier($retour, $site))->toBeTrue()->and(ouverte($page = apres($retour)))->toBe('rubriques.'.$item->id);

    $this->travel(5)->seconds();
    $retour = appuyer($agent, $page, 'Publier cette correction', ['motif' => 'Appel reçu', 'confirmer' => '1'])->assertSessionHasNoErrors();
    expect(resteAuDossier($retour, $site))->toBeTrue()->and($item->refresh()->status)->toBe('diffusee')->and(ouverte(apres($retour)))->toBeNull();

    // Ouvert par le menu, rien ne change : on reste sur la rubrique.
    $retour = $this->post(route('admin.rubriques.enregistrer', [$site, 'equipements']), ['equipements' => ['bibliotheque' => ['value' => 'absent']]] + $saisie)->assertSessionHasNoErrors();
    expect($retour->headers->get('Location'))->toStartWith(route('admin.rubriques.site', [$site, 'equipements']))->not->toContain('dossier');
});

test('une école en brouillon se publie depuis son dossier, et l’on y revient', function () {
    $agent = agentInterne('fondateur');
    $site = premiereATraiter('preparee', ['author_id' => $agent->id])->campus;
    $lien = dossier($agent, $site)->querySelector('main [data-ouverte] a.action')?->getAttribute('href');
    expect($lien)->toContain('dossier');
    $ecran = ouvrirEnInterne($agent, $lien)->assertOk();
    expect(HTMLDocument::createFromString($ecran->getContent(), LIBXML_NOERROR)->querySelector('.retour-a-traiter a')->getAttribute('href'))->toContain(route('admin.catalogue.site', $site));
});

/* ---- Ce que voient les familles, et ce qui reste privé ---- */

function bloc(HTMLDocument $page, string $nom): string
{
    return trim((string) preg_replace('/\s+/u', ' ', $page->querySelector("main [data-bloc=\"{$nom}\"]")?->textContent ?? ''));
}

test('les rubriques se lisent en quatre groupes, avec ce que les familles voient et ce qui change', function () {
    $site = ecoleATraiter(['shifts' => ['soir'], 'landmark' => 'Derrière le marché', 'public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01']);
    CampusCycle::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire']);
    CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire']);
    rubriqueATraiter('envoyee', ['site' => $site]);
    $page = dossier($agent = agentInterne('fondateur'), $site);
    $titres = array_map(fn ($h) => trim($h->textContent), iterator_to_array($page->querySelectorAll('[data-bloc="familles"] h3')));
    expect($titres)->toBe(['Identité et lieu', 'Offre et pédagogie', 'Inscriptions et contacts', 'Confiance et vie de l’école'])
        ->and($page->querySelectorAll('[data-bloc="familles"] [data-rubrique]')->length)->toBe(13)
        ->and(bloc($page, 'familles'))->toContain('Derrière le marché')->toContain('Primaire')->toContain('Le soir')->toContain('+242060000000')->toContain('Rien pour l’instant');
    $mot = $page->querySelector('[data-rubrique="mot_direction"]');
    expect($mot->textContent)->toContain('Changement en attente')
        ->and(substr_count(bloc($page, 'familles'), 'Changement en attente'))->toBe(1);
    // Chaque rubrique s'ouvre, et ramène ici.
    foreach ($page->querySelectorAll('[data-rubrique] a') as $lien) {
        $ecran = HTMLDocument::createFromString(ouvrirEnInterne($agent, $lien->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR);
        expect($ecran->querySelector('.retour-a-traiter a')?->getAttribute('href'))->toBe(route('admin.catalogue.site', $site), $lien->getAttribute('href'));
    }
    // Un droit absent ne laisse pas un lien refusé.
    $page = dossier($decideur = agentInterne('decideur'), $site);
    foreach ($page->querySelectorAll('.dossier-ecole a, [data-bloc="prive"] a') as $lien) {
        if (str_starts_with($lien->getAttribute('href'), route('admin'))) {
            ouvrirEnInterne($decideur, $lien->getAttribute('href'))->assertOk();
        }
    }
});

test('ce qui manque aux familles suit les mêmes règles que les listes d’écoles', function () {
    $agent = agentInterne('fondateur');
    $vide = ecoleATraiter();
    $manques = fn (Campus $site): array => array_map(fn ($li) => $li->getAttribute('data-manque'), iterator_to_array(dossier($agent, $site)->querySelectorAll('[data-manque]')));
    expect($manques($vide))->toBe(['horaires', 'prix', 'contact', 'photo']);

    $complete = ecoleATraiter(['shifts' => ['matin'], 'public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01']);
    CampusCycle::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    CampusFee::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    expect($manques($complete))->toBe(['photo']);

    // Les horaires n'existent que dans un groupe ; un accord fini ne montre plus de prix.
    $autrement = ecoleATraiter();
    CampusCycle::factory()->create(['campus_id' => $autrement->id, 'cycle' => 'autre_formation']);
    CampusProgram::factory()->create(['campus_id' => $autrement->id, 'sessions' => [['code' => 'G1', 'slots' => [['day' => 1, 'start' => '18:00', 'end' => '20:00']]]]]);
    accordATraiter('constate', ['campus_id' => $autrement->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => '2020-01-01']]);
    expect($manques($autrement))->toBe(['prix', 'contact', 'photo']);

    // Sans compte, le bouton plein ajoute le premier manque ; la page complète propose une correction.
    expect(boutonsPleins(dossier($agent, $vide)))->toBe(['Ajouter les horaires'])->and(boutonsPleins(dossier($agent, $complete)))->toBe(['Ajouter une photo']);
});

test('« Ma page » ouverte depuis le dossier garde le chemin du retour, rubrique par rubrique', function () {
    $agent = agentInterne('fondateur');
    $dossier = route('admin.catalogue.site', $site = ecoleATraiter());
    $pli = array_find(iterator_to_array(dossier($agent, $site)->querySelectorAll('.pli-dossier a')), fn ($a): bool => str_contains($a->textContent, 'Masquer d’urgence'));
    $page = HTMLDocument::createFromString(ouvrirEnInterne($agent, $pli->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($page->querySelector('.retour-a-traiter a')?->getAttribute('href'))->toBe($dossier);
    foreach (['mot_direction', 'telephone', 'formations'] as $cle) {
        $lien = array_find(iterator_to_array($page->querySelectorAll('main a')), fn ($a): bool => str_contains($a->getAttribute('href'), $cle));
        $ecran = HTMLDocument::createFromString(ouvrirEnInterne($agent, $lien->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR);
        expect($ecran->querySelector('.retour-a-traiter a')?->getAttribute('href'))->toBe($dossier, $cle);
    }
});

test('un manque déjà proposé ne se propose pas une deuxième fois', function () {
    $site = ecoleATraiter();
    rubriqueATraiter('envoyee', ['site' => $site, 'section' => 'enseignement']);
    $ligne = dossier(agentInterne('fondateur'), $site)->querySelector('[data-manque="horaires"]');
    expect($ligne?->textContent)->toContain('Changement en attente')->and($ligne->querySelector('a'))->toBeNull();
});

test('le privé reste dans son bloc, et se dit privé', function () {
    $site = ecoleATraiter(['signboard_phone' => '242068887766', 'public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01', 'latitude' => -4.8, 'longitude' => 11.8, 'position_source' => 'carte_en_ligne',
        'provenance_notes' => [['origin' => 'signalement', 'source_label' => 'Appel reçu', 'source_reference' => 'NT-REF', 'source_date' => '2026-12-01', 'saisi_le' => '2026-12-02']]]);
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $page = dossier(agentInterne('administrateur'), $site);
    $prive = bloc($page, 'prive');
    expect($prive)->toContain('visible par NTanova seulement')->toContain($mandat->user->name)->toContain('+242068887766')
        ->toContain('Position prise sur une carte en ligne')->toContain('Signalement vérifié d’un visiteur')->toContain('Appel reçu')->toContain('NT-REF');
    $page->querySelector('[data-bloc="prive"]')->remove();
    expect(texteDe($page))->not->toContain($mandat->user->name)->not->toContain('242068887766')->not->toContain('NT-REF');

    // Qui n'a pas ce droit sait qu'un compte existe, sans nom ni numéro.
    $page = dossier(agentInterne('decideur'), $site);
    expect(texteDe($page))->toContain('Directeur')->not->toContain($mandat->user->name)->not->toContain('242068887766');
});

test('aucun mot technique ni accent manquant, dans tous les états', function () {
    $agent = agentInterne('fondateur');
    $bruts = ['a_verifier', 'publiee', 'retiree', 'carte_en_ligne', 'declaration_ecole', 'administration', 'admin ', 'field', 'terminee', 'annulee', 'ouverte ·',
        '[info]', '[utile]', '[bloquant]', 'PostgreSQL', 'public_number', 'alias publics', 'titres globaux', 'demandes representation', 'Non géolocalisé (publiable'];
    $lire = function (Campus $site, array $adresse = []) use ($agent, $bruts): string {
        $page = dossier($agent, $site, $adresse);
        $textes = $page->querySelector('main')->textContent;
        foreach ($bruts as $brut) {
            expect($textes)->not->toContain($brut);
        }
        // Aucun code avec un tiret bas, aucune valeur entre crochets, sauf dans une saisie.
        expect(preg_match_all('/\b[a-z]+_[a-z_]+\b|\[[a-z_]+\]/u', $textes, $vus))->toBe(0, implode(', ', $vus[0] ?? []));

        return $textes;
    };
    foreach (['brouillon', 'publiee', 'retiree'] as $etat) {
        foreach (['ouvert', 'suspendu', 'a_verifier'] as $prive) {
            $lire(ecoleATraiter(['publication' => $etat, 'private_status' => $prive] + ($etat === 'retiree' ? ['retired_at' => now()] : [])));
        }
    }
    foreach ([null, 'administration', 'admin', 'relais', 'field', 'school', 'import', 'inconnu_demain'] as $origine) {
        $lire(ecoleATraiter(['origin' => $origine, 'profile_source' => $origine]));
    }
    foreach ([...array_keys(CampusPublicationProposal::ORIGINES), 'autre_source_documentee', null] as $origine) {
        $lire(ecoleATraiter(['profile_source' => $origine, 'provenance_notes' => [['origin' => $origine, 'source_date' => '2026-12-01', 'saisi_le' => '2026-12-02']]]));
    }
    foreach ([...array_keys(ContenuRubrique::SOURCES_POSITION), 'autre_carte'] as $source) {
        $lire(ecoleATraiter(['latitude' => -4.8, 'longitude' => 11.8, 'position_source' => $source]));
    }
    $site = ecoleATraiter();
    foreach (array_keys(RelayMission::ETATS) as $etat) {
        RelayMission::query()->forceCreate(['relay_id' => User::factory()->create()->id, 'campus_id' => $site->id, 'title' => 'Vérifier le lieu', 'city' => 'Pointe-Noire', 'instructions' => 'Aller voir', 'amount_xaf' => 0, 'assigned_by' => $agent->id,
            'status' => $etat, 'closed_at' => $etat === 'ouverte' ? null : now(), 'closed_by' => $etat === 'ouverte' ? null : $agent->id]);
    }
    foreach (array_keys(SchoolReport::SOURCES) as $origine) {
        SchoolReport::factory()->create(['origin' => $origine, 'status' => 'rattache', 'campus_id' => $site->id]);
    }
    expect($lire($site))->toContain('Terminée (validée)')->toContain('Annulée');
    $autre = ecoleATraiter();
    foreach (array_keys(SimulerOperationStructurelle::OPERATIONS) as $operation) {
        expect($lire($site, ['sim_operation' => $operation, 'sim_cible_ecole' => $autre->institution_id, 'sim_cible_site' => $autre->id]))->toContain('Simulation seule — aucune donnée modifiée');
    }
});

test('aucun état d’une demande ne laisse un mot technique dans le dossier', function (string $source, string $etat) {
    [, $item] = demandeDe($source, $etat);
    if ($site = siteDe($item)) {
        $textes = dossier(agentInterne('fondateur'), $site)->querySelector('main')->textContent;
        expect(preg_match_all('/\b[a-z]+_[a-z_]+\b|\[[a-z_]+\]/u', $textes, $vus))->toBe(0, implode(', ', $vus[0] ?? []));
    } else {
        // Une aide de compte ou un désaccord n'est pas rattaché à un site : aucun dossier à lire.
        expect($source)->toBeIn(['gouvernance', 'assistance']);
    }
})->with('sources et états');

test('l’historique et les gestes rares restent repliés, et mènent au bon endroit', function () {
    $item = rubriqueATraiter('refusee');
    $agent = agentInterne('fondateur');
    $page = dossier($agent, $item->campus);
    $plis = [];
    foreach ($page->querySelectorAll('main > details') as $pli) {
        $plis[] = trim($pli->querySelector('summary')->textContent);
        expect($pli->hasAttribute('open'))->toBeFalse();
    }
    expect($plis)->toHaveCount(2)->and($plis[0])->toStartWith('Historique')->and($plis[1])->toStartWith('Gestes rares');
    $liens = array_map(fn ($a) => $a->getAttribute('href'), iterator_to_array($page->querySelectorAll('main > details a')));
    expect($liens)->toContain(route('admin.historique', ['site' => $item->campus_id]))->toContain(route('admin.publication.index'));
    foreach ($liens as $lien) {
        ouvrirEnInterne($agent, $lien)->assertOk();
    }
    // Une simulation demandée s'ouvre sur son résultat, sans perdre d'où l'on vient.
    $page = dossier($agent, $item->campus, ['sim_operation' => 'scinder_etablissement', 'ecoles' => ['recherche' => 'Palmiers']]);
    expect($page->querySelector('#simulation-structurelle')->closest('details')->hasAttribute('open'))->toBeTrue()
        ->and($page->querySelector('#simulation-structurelle form input[name="ecoles[recherche]"]')?->getAttribute('value'))->toBe('Palmiers');
});
