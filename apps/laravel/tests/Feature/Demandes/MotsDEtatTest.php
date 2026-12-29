<?php

use App\Actions\Rubriques\ContenuRubrique;
use App\Actions\Rubriques\ProposerRubrique;
use App\Actions\Rubriques\PublierRubrique;
use App\Actions\Rubriques\SuivreRubrique;
use App\Enums\RubriquePublique;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use Dom\HTMLDocument;

/*
 * Un état, un mot pour l'école et un mot pour NTanova, les mêmes sur tous les écrans et pour toutes les demandes.
 */

/** Un lecteur d'écran passe de titre en titre : aucun niveau ne manque entre deux. */
function titresSansSaut(string $html, string $ecran): void
{
    $avant = 0;
    foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('main :is(h1, h2, h3, h4)') as $titre) {
        $niveau = (int) substr($titre->localName, 1);
        expect($niveau)->toBeLessThanOrEqual($avant + 1, $ecran.' : « '.trim($titre->textContent).' »');
        $avant = $niveau;
    }
}

test('chaque sorte de demande dit le même état avec le même mot', function (string $etat, string $ecole, string $administration) {
    foreach ([CampusSectionProposal::class, ProgramProposal::class, PageProposal::class] as $modele) {
        $item = (new $modele)->forceFill(['status' => $etat]);
        expect($item->etat(true))->toBe($ecole)->and($item->etat())->toBe($administration);
    }
})->with([
    'pas encore relue' => ['envoyee', 'Envoyée à NTanova', 'À relire'],
    'question posée' => ['precision', 'Précision demandée', 'Précision demandée'],
    'pas encore en ligne' => ['acceptee', 'Acceptée, bientôt en ligne', 'À publier'],
    'refusée' => ['refusee', 'Refusée', 'Refusée'],
    'retirée' => ['retiree', 'Demande retirée', 'Demande retirée'],
    'dépassée' => ['remplacee', 'Remplacée ou retirée', 'Version remplacée ou retirée'],
]);

test('l’accord et la première publication suivent les mêmes mots', function () {
    $accord = fn (string $etat): PublicationAgreement => (new PublicationAgreement)->forceFill(['status' => $etat, 'section' => RubriquePublique::Telephone, 'payload' => []]);
    expect($accord('soumis')->etat(true))->toBe('Envoyé à NTanova')->and($accord('soumis')->etat())->toBe('À relire')
        ->and($accord('verifie')->etat(true))->toBe('Accepté, bientôt en ligne')->and($accord('verifie')->etat())->toBe('À publier');
    $page = fn (string $etat): string => (new CampusPublicationProposal)->forceFill(['status' => $etat])->etat();
    expect($page('preparee'))->toBe('À relire')->and($page('acceptee'))->toBe('À publier');
});

test('un retrait accepté n’annonce jamais « bientôt en ligne »', function () {
    foreach ([[CampusSectionProposal::class, 'retirer'], [ProgramProposal::class, 'retirer_groupe']] as [$modele, $operation]) {
        $item = (new $modele)->forceFill(['status' => 'acceptee', 'operation' => $operation]);
        expect($item->etat(true))->toBe('Acceptée, bientôt retirée')->and($item->etat())->toBe('À publier');
    }
});

test('publiée mais pas encore vérifiée : l’école ne lit jamais « En ligne », NTanova lit « À vérifier »', function (string $operation) {
    $this->travelTo('2026-12-23 13:02:10');
    foreach ([0, 2] as $essais) {
        $item = (new CampusSectionProposal)->forceFill(['status' => 'diffusee', 'operation' => $operation, 'check_attempts' => $essais]);
        expect($item->etat(true))->not->toContain('En ligne')->not->toContain('14 h')->toEndWith('votre page se met à jour')->and($item->etat())->toStartWith('À vérifier, ')->toContain('à 14 h 05');
    }
})->with(['enregistrer', 'retirer']);

test('aucun état en base ne s’affiche avec son nom technique', function () {
    $etats = [
        CampusSectionProposal::class => ['a_confirmer', 'confirmee', 'sans_reponse', 'echec', 'constatee'],
        ProgramProposal::class => ['preparee', 'contactee', 'recue', 'a_confirmer', 'confirmee', 'sans_reponse', 'echec', 'constatee'],
        PageProposal::class => ['diffusee', 'echec', 'constatee'],
        CampusPublicationProposal::class => ['publiee', 'echec', 'constatee', 'refusee', 'retiree', 'remplacee'],
        PublicationAgreement::class => ['diffuse', 'echec', 'constate', 'refuse', 'retire', 'remplace'],
    ];
    foreach ($etats as $modele => $liste) {
        foreach ($liste as $etat) {
            foreach ([true, false] as $ecole) {
                $mot = (new $modele)->forceFill(['status' => $etat] + ($modele === PublicationAgreement::class ? ['payload' => []] : []))->etat($ecole);
                expect($mot)->toMatch('/^[A-ZÀÉ][^_]+$/u')->not->toBe($etat);
            }
        }
    }
});

test('la même demande porte le même mot sur chaque écran, de l’envoi à la publication', function () {
    // En milieu de journée : tard le soir, le prochain contrôle tombe demain et la phrase dit « le … à ».
    $this->travelTo(now('Africa/Brazzaville')->setTime(12, 0));
    $site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'centre', 'public_number' => 610090, 'shifts' => ['matin']]);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $agent = agentInterne();
    $mot = app(ProposerRubrique::class)->enregistrer($direction->user, $site->id, 'mot_direction', $direction->id, ['statement_body' => 'Bienvenue.', 'statement_stated_on' => ContenuRubrique::jour()]);
    PageProposal::factory()->create(['campus_id' => $site->id, 'author_id' => $direction->user_id, 'membership_id' => $direction->id, 'status' => 'envoyee']);
    CampusCycle::factory()->for($site)->create(['cycle' => 'primaire']);
    $formation = ProgramProposal::factory()->create(['campus_id' => $site->id, 'author_id' => $direction->user_id, 'membership_id' => $direction->id,
        'program_id' => null, 'status' => 'envoyee']);
    $numero = $site->public_number;
    $voir = function (string $ecole, string $administration, array $jamais) use ($agent, $direction, $site, $numero): void {
        $this->flushSession();
        foreach ([route('ecole.page.hub', $numero), route('ecole.page.rubrique', [$numero, 'mot-de-la-direction']), route('ecole.page.formations', $numero),
            route('ecole.page.historique', $numero), route('horaires.fiche', [$direction, $site])] as $ecran) {
            $page = $this->actingAs($direction->user)->get($ecran)->assertOk()->assertSeeText($ecole)->assertDontSeeText($administration);
            titresSansSaut($page->getContent(), $ecran);
            foreach (['En cours de vérification', 'En attente de relecture', 'en attente de mise en ligne', ...$jamais] as $ancien) {
                $this->get($ecran)->assertDontSeeText($ancien);
            }
        }
        foreach ([route('admin.rubriques.site', [$site, 'mot_direction']), route('admin.rubriques.index'), route('admin.formations.site', $site),
            route('admin.formations.index'), route('admin.rubriques.ma-page', $site), route('admin.historique'), route('admin.relecture')] as $ecran) {
            $page = $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get($ecran)->assertOk()->assertSeeText($administration);
            titresSansSaut($page->getContent(), $ecran);
            foreach (['Envoyée à NTanova', 'En cours de vérification', 'En attente de relecture', 'en attente de mise en ligne', ...$jamais] as $ancien) {
                $page->assertDontSeeText($ancien);
            }
        }
    };
    $voir('Envoyée à NTanova', 'À relire', []);

    app(SuivreRubrique::class)->agir($agent, $site->id, $mot->id, null, ['geste' => 'approuver', 'revision' => 1]);
    foreach ([PageProposal::query(), ProgramProposal::query()->whereKey($formation)] as $demandes) {
        $demandes->update(['status' => 'acceptee', 'decided_by' => $agent->id, 'decided_at' => now()]);
    }
    $voir('Acceptée, bientôt en ligne', 'À publier', []);

    app(PublierRubrique::class)->handle($agent, $site->id, $mot->id, 2);
    $this->flushSession();
    $this->actingAs($direction->user)->get(route('ecole.page.rubrique', [$numero, 'mot-de-la-direction']))->assertSeeText('Publié, votre page se met à jour')->assertDontSeeText('En ligne');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.rubriques.site', [$site, 'mot_direction']))->assertSeeText('À vérifier, contrôle à');
});

test('les demandes de l’école s’appellent « Vos demandes » partout', function () {
    $site = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'centre', 'public_number' => 610090]);
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    app(ProposerRubrique::class)->enregistrer($direction->user, $site->id, 'mot_direction', $direction->id, ['statement_body' => 'Bienvenue.', 'statement_stated_on' => ContenuRubrique::jour()]);
    foreach (['ecole.page.hub' => [], 'ecole.page.rubrique' => ['mot-de-la-direction'], 'ecole.page.formations' => [], 'ecole.page.apercu' => []] as $route => $suite) {
        $this->actingAs($direction->user)->get(route($route, [$site->public_number, ...$suite]))->assertOk()->assertSeeText('Vos demandes');
    }
    $this->get(route('horaires.fiche', [$direction, $site]))->assertOk()->assertSeeText('Vos demandes');
});
