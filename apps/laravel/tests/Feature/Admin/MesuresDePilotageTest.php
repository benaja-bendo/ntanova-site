<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\GovernanceCase;
use App\Models\SchoolEnquiry;
use App\Models\SchoolEnquiryMessage;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\Demandes\Place;
use Dom\HTMLDocument;

require_once __DIR__.'/demandes.php';

beforeEach(fn () => $this->travelTo('2026-12-23 08:00'));

/** Le texte d'une mesure, espaces réduits, ou rien si la personne ne la voit pas. */
function mesure(HTMLDocument $page, string $nom): ?string
{
    $bloc = $page->querySelector('main [data-mesure="'.$nom.'"]');

    return $bloc === null ? null : trim((string) preg_replace('/\s+/u', ' ', $bloc->textContent));
}

/** La liste ouverte par le lien d'une mesure. */
function listeDeLaMesure(User $agent, HTMLDocument $page, string $nom, int $rang = 0): string
{
    $lien = $page->querySelectorAll('main [data-mesure="'.$nom.'"] a')->item($rang);

    return (string) preg_replace('/\s+/u', ' ', HTMLDocument::createFromString(ouvrirEnInterne($agent, $lien->getAttribute('href'))->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('main')->textContent);
}

function releveAccepte(string $quand, string $geste, array $champs = []): SchoolReport
{
    $releve = SchoolReport::factory()->create($champs + ['origin' => 'relais', 'status' => 'rattache', 'campus_id' => ecoleATraiter()->id]);
    test()->travelTo($quand);
    activity('ecoles')->causedBy(User::factory()->create())->performedOn($releve)->event($geste)->log('Examen du signalement');
    test()->travelTo('2026-12-23 08:00');

    return $releve;
}

test('pages utiles : des horaires et un prix, comptés par page en ligne ; les autres sont la liste à compléter', function () {
    $avecUnPrix = function (Campus $site): void {
        CampusCycle::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire']);
        CampusFee::factory()->create(['campus_id' => $site->id, 'cycle' => 'primaire']);
    };
    $utile = ecoleATraiter(['shifts' => ['matin']]);
    $avecUnPrix($utile);
    $parAccord = ecoleATraiter(['shifts' => ['soir']]);
    accordATraiter('constate', ['campus_id' => $parAccord->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => null]]);
    ecoleATraiter(['shifts' => ['matin']]);
    $avecUnPrix(ecoleATraiter());
    ecoleATraiter();
    // Ni un brouillon ni une page retirée ne sont en ligne.
    Campus::factory()->brouillon()->create(['shifts' => ['matin']]);
    Campus::factory()->retiree()->create();
    $agent = agentInterne('decideur');
    $page = accueil($agent);
    expect(mesure($page, 'utiles'))->toContain('2 sur 5 pages en ligne', 'Compléter les 3 autres')
        ->and(listeDeLaMesure($agent, $page, 'utiles'))->toContain('2 lieux', 'Pages en ligne avec des horaires et un prix')
        ->and(listeDeLaMesure($agent, $page, 'utiles', 1))->toContain('3 lieux', 'Pages en ligne sans horaires ou sans prix');
});

test('questions : une question compte une fois, au jour de son envoi à Brazzaville, et la liste ne montre que des écoles', function () {
    $lente = ecoleATraiter();
    $question = fn (string $jour, array $champs = []) => SchoolEnquiry::factory()->pourSite($lente)->create(['consented_at' => $jour] + $champs);
    $mandat = SchoolMembership::factory()->directeurDuSite($lente)->create();
    $lue = fn (string $jour): array => ['answered_at' => $jour, 'answer' => 'Oui.', 'answer_membership_id' => $mandat->id];
    // Le 17 décembre commence à 23 h, la veille, en temps universel.
    $repondue = $question('2026-12-16 23:30', $lue('2026-12-18'));
    foreach (['visiteur', 'ecole'] as $cote) {
        $repondue->messages()->forceCreate(['sender_side' => $cote, 'sender_user_id' => $repondue->user_id, 'body' => 'Une précision', 'membership_id' => $cote === 'ecole' ? $mandat->id : null]);
    }
    $question('2026-12-22');
    $question('2026-12-22', ['withdrawn_at' => now()]);
    $question('2026-12-16 22:30', $lue('2026-12-22'));
    $question('2026-12-11');
    $question('2026-12-09 22:30');
    $agent = agentInterne('decideur');
    $page = accueil($agent);
    expect(mesure($page, 'questions'))->toContain('1 répondue sur 2 reçues', 'depuis le 17 décembre 2026', 'Les 7 jours d’avant : 1 sur 2', '1 école doit encore répondre');
    $liste = listeDeLaMesure($agent, $page, 'questions');
    expect($liste)->toContain('1 lieu', $lente->institution->name)->not->toContain('cours du soir')->not->toContain($repondue->auteur->name);
});

test('une famille qui écrit de nouveau attend l’école : l’administration, sa liste et l’école disent la même chose', function () {
    $site = ecoleATraiter();
    $mandat = SchoolMembership::factory()->directeurDuSite($site)->create();
    $question = SchoolEnquiry::factory()->pourSite($site)->create(['consented_at' => '2026-12-22']);
    $agent = agentInterne('decideur');
    $attend = function (bool $oui, string $repondues) use ($agent, $mandat, $site): void {
        $page = accueil($agent);
        $liste = (string) preg_replace('/\s+/u', ' ', HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.catalogue.index', ['liste' => 'questions']))->assertOk()->getContent(), LIBXML_NOERROR)->querySelector('main')->textContent);
        $ecole = test()->actingAs($mandat->user)->get('/mon-ecole/'.$site->public_number)->assertOk();
        expect([str_contains((string) mesure($page, 'questions'), '1 école doit encore répondre'), str_contains($liste, $site->institution->name), str_contains($ecole->getContent(), 'Une question attend votre réponse')])
            ->toBe([$oui, $oui, $oui])
            // Une question compte une fois, quel que soit le nombre de messages.
            ->and(mesure($page, 'questions'))->toContain($repondues.' sur 1 reçue');
    };
    $ecrire = fn (string $cote, string $quand) => (new SchoolEnquiryMessage)->forceFill(['enquiry_id' => $question->id, 'sender_side' => $cote, 'body' => 'Et le samedi ?', 'created_at' => $quand,
        'sender_user_id' => $cote === 'ecole' ? $mandat->user_id : $question->user_id, 'membership_id' => $cote === 'ecole' ? $mandat->id : null])->save();

    $attend(true, '0 répondue');
    $question->forceFill(['answer' => 'Oui.', 'answered_at' => '2026-12-22 09:00', 'answer_membership_id' => $mandat->id])->save();
    $attend(false, '1 répondue');
    foreach (['10', '12', '14'] as $heure) {
        $ecrire('visiteur', '2026-12-22 '.$heure.':00');
        $attend(true, '1 répondue');
        // Signalée, close ou retirée, elle n'attend plus.
        foreach ([['abuse_reported_at' => now(), 'abuse_reason' => 'Injures', 'abuse_reported_by' => $mandat->user_id, 'closed_at' => now()], ['closed_at' => now()]] as $fin) {
            $question->forceFill($fin)->save();
            $attend(false, '1 répondue');
            $question->forceFill(array_fill_keys(array_keys($fin), null))->save();
        }
        // La dernière réponse atteint le nombre maximal de messages : plus personne n'attend.
        $ecrire('ecole', '2026-12-22 '.$heure.':30');
        $attend(false, '1 répondue');
    }
    expect($question->refresh()->nombreSuivis())->toBe(SchoolEnquiry::MAX_SUIVIS);
    $question->messages()->where('created_at', '2026-12-22 14:30')->delete();
    $attend(true, '1 répondue');
    $question->forceFill(['withdrawn_at' => now()])->save();
    expect(mesure(accueil($agent), 'questions'))->not->toContain('doit encore répondre');
});

test('relevés acceptés : seulement ceux du terrain, un nouveau lieu séparé d’une fiche déjà connue', function () {
    $nouveau = releveAccepte('2026-12-16 23:30', 'creer', ['school_name' => 'École Un']);
    releveAccepte('2026-12-20', 'ajouter', ['school_name' => 'École Deux']);
    releveAccepte('2026-12-22', 'rattacher', ['school_name' => 'École Trois']);
    releveAccepte('2026-12-16 22:30', 'creer', ['school_name' => 'École d’avant']);
    releveAccepte('2026-12-01', 'creer', ['school_name' => 'École ancienne']);
    releveAccepte('2026-12-22', 'creer', ['school_name' => 'École signalée', 'origin' => 'particulier']);
    SchoolReport::factory()->create(['origin' => 'relais', 'status' => 'soumis', 'school_name' => 'École reçue']);
    // Un geste de plus sur le même relevé ne le compte pas deux fois.
    activity('ecoles')->performedOn($nouveau)->event('examen')->log('Examen du signalement');
    $agent = agentInterne('decideur');
    $page = accueil($agent);
    expect(mesure($page, 'releves'))->toContain('3 relevés de terrain', '2 nouveaux lieux, 1 fiche déjà connue', 'Les 7 jours d’avant : 1.');
    $liste = listeDeLaMesure($agent, $page, 'releves');
    expect($liste)->toContain('3 relevés depuis le 17 décembre 2026', 'École Un', 'École Deux', 'École Trois')
        ->not->toContain('École d’avant')->not->toContain('École ancienne')->not->toContain('École signalée')->not->toContain('École reçue');
});

test('travail en retard : plus de 7 jours d’attente, sans ce qui est mis en attente ni retenu par un désaccord', function () {
    foreach (['École A' => 6, 'École B' => 8, 'École C' => 15] as $nom => $jours) {
        SchoolReport::factory()->create(['school_name' => $nom, 'created_at' => now()->subDays($jours)]);
    }
    messageATraiter('contact', 'en_attente')->forceFill(['received_at' => now()->subDays(20)])->save();
    $retenue = rubriqueATraiter('envoyee', ['created_at' => now()->subDays(20)]);
    GovernanceCase::factory()->create(['institution_id' => $retenue->institution_id, 'campus_id' => null]);
    $agent = agentInterne('fondateur');
    $page = accueil($agent);
    expect(mesure($page, 'retard'))->toContain('2 sur 5 demandes', 'plus de 7 jours', '1 devenue en retard cette semaine.');
    $liste = accueil($agent, ['filtre' => 'retard']);
    expect($liste->querySelectorAll('main [data-demande]')->length)->toBe(2)
        ->and(texteDe($liste))->toContain('École B', 'École C', 'Voir toute la liste')->not->toContain('École A')
        // Une décision prise depuis cette liste y ramène.
        ->and(Place::lire(['filtre' => 'retard'])->filtre)->toBe('retard')->and(Place::lire(['filtre' => 'ailleurs'])->filtre)->toBeNull();
    SchoolReport::query()->where('school_name', 'École B')->delete();
    expect(mesure(accueil($agent), 'retard'))->toContain('Aucune n’est devenue en retard cette semaine.');
    SchoolReport::query()->delete();
    expect(texteDe(accueil($agent, ['filtre' => 'retard'])))->toContain('Aucune demande en retard')
        ->and(mesure(accueil($agent), 'retard'))->toStartWith('Travail en retard 0 sur');
});

test('chacun ne voit que les mesures dont il peut ouvrir la liste', function (string $role, array $attendues) {
    $agent = agentInterne($role);
    $page = accueil($agent);
    $vues = array_values(array_filter(['utiles', 'questions', 'retard', 'releves'], fn (string $nom): bool => mesure($page, $nom) !== null));
    expect($vues)->toBe($attendues);
    foreach ([route('admin.catalogue.index', ['liste' => 'questions']), route('admin.signalements.index', ['liste' => 'acceptes'])] as $adresse) {
        ouvrirEnInterne($agent, $adresse)->assertStatus(count($attendues) === 4 ? 200 : 403);
    }
})->with([
    'fondateur' => ['fondateur', ['utiles', 'questions', 'retard', 'releves']], 'décideur' => ['decideur', ['utiles', 'questions', 'retard', 'releves']],
    'relecteur' => ['relecteur', ['retard']], 'publication' => ['publication', ['retard']], 'accès' => ['gestionnaire_acces', ['retard']], 'assistance' => ['assistance', ['retard']],
]);

test('un compte sans fonction interne ne lit aucune mesure', function () {
    $this->actingAs(User::factory()->create())->get(route('admin'))->assertForbidden();
});
