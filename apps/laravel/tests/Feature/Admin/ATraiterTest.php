<?php

use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusProgram;
use App\Models\CampusPublicationProposal;
use App\Models\CampusSectionProposal;
use App\Models\GovernanceCase;
use App\Models\PageProposal;
use App\Models\ProgramProposal;
use App\Models\PublicationAgreement;
use App\Models\PublicRequest;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * L'accueil de l'administration : ce qui attend NTanova, une demande par ligne, chacune une seule fois.
 */

/** Une école en ligne, avec un numéro que rien d'autre ne porte. */
function ecoleATraiter(array $champs = []): Campus
{
    static $numero = 730000;

    return Campus::factory()->publiee()->create($champs + ['public_number' => ++$numero, 'public_slug' => 'ecole-'.$numero, 'city' => 'Pointe-Noire', 'district' => 'Tié-Tié']);
}

/** Qui a décidé et publié, selon l'état demandé : la base refuse un état sans ses auteurs. */
function decisionsPour(string $etat): array
{
    $decidee = in_array($etat, ['acceptee', 'refusee', 'diffusee', 'publiee', 'echec', 'constatee'], true);
    $publiee = in_array($etat, ['diffusee', 'publiee', 'echec', 'constatee'], true);

    return ($decidee ? ['decided_by' => User::factory()->create()->id, 'decided_at' => now()] : [])
        + ($publiee ? ['published_by' => User::factory()->create()->id, 'published_at' => now()] : []);
}

function rubriqueATraiter(string $etat, array $champs = []): CampusSectionProposal
{
    $site = $champs['site'] ?? ecoleATraiter();
    unset($champs['site']);
    // « Confirmée » et ses voisines viennent de NTanova ; les autres, de l'école.
    $assistee = in_array($etat, ['a_confirmer', 'confirmee', 'sans_reponse'], true);
    $mandat = $assistee && $etat !== 'confirmee' ? null : SchoolMembership::factory()->directeurDuSite($site)->create();
    $item = new CampusSectionProposal;
    $item->forceFill($champs + [
        'campus_id' => $site->id, 'institution_id' => $site->institution_id, 'base_version' => 0, 'status' => $etat,
        'author_id' => $assistee ? User::factory()->create()->id : $mandat->user_id,
        'membership_id' => $mandat?->id, 'membership_revision' => $mandat ? 1 : null, 'confirmed_by' => $mandat?->user_id,
        'confirmation_due_at' => $assistee ? now()->addDays(20) : null,
        'section' => 'mot_direction', 'operation' => 'enregistrer',
        'payload' => ['avant' => null, 'apres' => ['statement_body' => 'Bienvenue chez nous.', 'statement_stated_on' => '2026-12-01']],
    ] + decisionsPour($etat))->save();

    return $item;
}

function retraitUrgent(string $etat = 'envoyee', array $champs = []): CampusSectionProposal
{
    return rubriqueATraiter($etat, $champs + ['section' => 'telephone', 'operation' => 'retirer', 'urgent' => true,
        'urgent_reason' => 'Numéro réattribué', 'payload' => ['numero' => '242060000000']]);
}

function formationATraiter(string $etat, array $champs = []): ProgramProposal
{
    $assistee = in_array($etat, ['a_confirmer', 'confirmee', 'sans_reponse'], true);
    $preparation = in_array($etat, ['preparee', 'contactee', 'recue'], true);
    if ($assistee || $preparation) {
        $champs += ['author_id' => User::factory()->create()->id];
    }
    $champs['campus_id'] ??= ecoleATraiter()->id;
    if ($etat === 'confirmee') {
        $mandat = SchoolMembership::factory()->directeurDuSite(Campus::findOrFail($champs['campus_id']))->create();
        $champs += ['membership_id' => $mandat->id, 'confirmed_by' => $mandat->user_id];
    }
    if (($assistee && $etat !== 'confirmee') || $preparation) {
        $champs += ['membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null];
    }

    return ProgramProposal::factory()->create($champs + ['status' => $etat,
        'confirmation_due_at' => $assistee ? now()->addDays(20) : null, 'missing' => $preparation ? 'offre' : null,
        // Une formation publiée existe ; une demande de NTanova garde sa preuve.
        'program_id' => in_array($etat, ['diffusee', 'echec', 'constatee'], true) ? CampusProgram::factory()->create()->id : null,
        'evidence' => $assistee || $preparation ? ['provenance' => null] : null, 'observed_at' => $etat === 'constatee' ? now() : null,
        'request_id' => (string) Str::uuid()] + decisionsPour($etat));
}

function horairesATraiter(string $etat): PageProposal
{
    $mandat = SchoolMembership::factory()->directeurDuSite(ecoleATraiter())->create();

    return PageProposal::factory()->create(['membership_id' => $mandat->id, 'status' => $etat]
        + array_intersect_key(decisionsPour($etat), ['decided_by' => 1, 'decided_at' => 1]));
}

function accordATraiter(string $etat, array $champs = []): PublicationAgreement
{
    $quand = array_filter([
        'verified_by' => in_array($etat, ['verifie', 'diffuse', 'echec', 'constate'], true) ? User::factory()->create()->id : null,
        'published_by' => in_array($etat, ['diffuse', 'echec', 'constate'], true) ? User::factory()->create()->id : null,
        'closed_by' => in_array($etat, ['refuse', 'retire', 'remplace'], true) ? User::factory()->create()->id : null,
    ]);
    foreach (array_keys($quand) as $cle) {
        $quand[str_replace('_by', '_at', $cle)] = now();
    }

    return PublicationAgreement::factory()->create($champs + ['campus_id' => $champs['campus_id'] ?? ecoleATraiter()->id, 'status' => $etat, 'observed_at' => $etat === 'constate' ? now() : null] + $quand);
}

/** Un accord dit de vive voix, noté par NTanova. */
function accordNoteATraiter(bool $compte): PublicationAgreement
{
    $site = ecoleATraiter();
    if ($compte) {
        SchoolMembership::factory()->directeurDuSite($site)->create();
    }

    return accordATraiter('verifie', ['campus_id' => $site->id, 'source' => 'ntanova', 'membership_id' => null, 'membership_revision' => null,
        'author_id' => User::factory()->create()->id, 'evidence' => ['fonction' => 'direction', 'canal' => 'appel', 'nom' => null, 'trace' => null]]);
}

function premiereATraiter(string $etat): CampusPublicationProposal
{
    $site = Campus::factory()->brouillon()->create(['city' => 'Dolisie']);
    $item = new CampusPublicationProposal;
    $item->forceFill(['campus_id' => $site->id, 'institution_id' => $site->institution_id, 'base_version' => 0, 'status' => $etat,
        'author_id' => User::factory()->create()->id, 'source_origin' => 'relais', 'source_label' => 'Relevé fictif', 'source_reference' => 'Référence fictive',
        'source_date' => '2026-12-01', 'scope_note' => 'Page complète', 'reason' => 'Première page', 'snapshot' => []] + decisionsPour($etat))->save();

    return $item;
}

function messageATraiter(string $nature, string $etat): PublicRequest
{
    return PublicRequest::factory()->create(['kind' => $nature, 'state' => $etat] + match ($etat) {
        'close' => ['opened_at' => now(), 'closed_at' => now(), 'decision' => 'traitee'],
        'indesirable' => ['spam_since' => now(), 'notice_due_at' => null],
        'recue' => [],
        default => ['opened_at' => now()],
    } + ($nature === 'retrait' ? ['reply_channel' => 'email', 'reply_state' => 'a_faire'] : []));
}

/** @return array{nombres: array<string,int>, lignes: list<string>} Ce que lit la personne : les filtres et leurs nombres, puis les lignes. */
function accueilLu(TestResponse $page): array
{
    $doc = HTMLDocument::createFromString($page->assertOk()->getContent(), LIBXML_NOERROR);
    $nombres = [];
    foreach ($doc->querySelectorAll('main [data-filtre]') as $filtre) {
        $nombres[$filtre->getAttribute('data-filtre')] = (int) $filtre->getAttribute('data-nombre');
    }

    return ['nombres' => $nombres, 'lignes' => array_map(fn ($ligne) => $ligne->getAttribute('data-demande'), iterator_to_array($doc->querySelectorAll('main [data-demande]')))];
}

/** Une demande de cette source, dans cet état : [clé de la ligne, demande]. */
function demandeDe(string $source, string $etat): array
{
    $item = match ($source) {
        'rubriques' => rubriqueATraiter($etat),
        'urgent' => retraitUrgent($etat),
        'formations' => formationATraiter($etat),
        'horaires' => horairesATraiter($etat),
        'accords' => match ($etat) {
            'note_sans_compte' => accordNoteATraiter(false),
            'note_avec_compte' => accordNoteATraiter(true),
            default => accordATraiter($etat),
        },
        'premiere' => premiereATraiter($etat),
        'releves' => SchoolReport::factory()->create(['status' => $etat, 'campus_id' => $etat === 'rattache' ? ecoleATraiter()->id : null]),
        'representation' => RepresentationRequest::factory()->create(['status' => $etat, 'campus_id' => ecoleATraiter()->id] + decisionsPour($etat)),
        'gouvernance' => GovernanceCase::factory()->create($etat === 'clos' ? ['closed_at' => now(), 'closed_by' => User::factory()->create()->id, 'decision' => 'Réglé'] : []),
        'assistance', 'acces', 'direction' => AccessCase::factory()->create(['queue' => $source, 'status' => $etat, 'answer' => $etat === 'repondue' ? 'depart' : null]
            + ($source === 'direction' ? ['campus_id' => ecoleATraiter()->id, 'topic' => 'depart'] : [])),
        'candidatures' => RelayApplication::factory()->create(['status' => $etat] + decisionsPour($etat === 'suspendue' ? 'acceptee' : $etat)),
        'contact', 'absente', 'erreur', 'retrait' => messageATraiter($source, $etat),
    };
    $cle = match ($source) {
        'urgent' => 'rubriques', 'contact', 'absente', 'erreur', 'retrait' => 'messages',
        // Une direction qui ne peut plus répondre : l'assistance reprend la demande.
        'direction' => 'assistance',
        default => $source,
    };

    return [$cle.'.'.$item->getKey(), $item];
}

test('chaque demande est dedans ou dehors, une seule fois, et sous un seul filtre', function (string $source, array $dedans, array $dehors) {
    $agent = agentInterne('fondateur');
    foreach ($dehors as $etat) {
        demandeDe($source, $etat);
    }
    expect(accueilLu(ouvrirEnInterne($agent, route('admin'))))->toBe([
        'nombres' => ['tout' => 0, 'relire' => 0, 'publier' => 0, 'verifier' => 0, 'messages' => 0], 'lignes' => [],
    ]);

    foreach ($dedans as $etat => $filtre) {
        [$cle] = demandeDe($source, $etat);
        $attendues[$filtre][] = $cle;
    }
    $lu = accueilLu(ouvrirEnInterne($agent, route('admin')));
    expect($lu['lignes'])->toEqualCanonicalizing(array_merge(...array_values($attendues)))
        ->and($lu['nombres']['tout'])->toBe(count($dedans))->toBe(array_sum($lu['nombres']) - $lu['nombres']['tout']);
    foreach (['relire', 'publier', 'verifier', 'messages'] as $filtre) {
        $seul = accueilLu(ouvrirEnInterne($agent, route('admin', ['filtre' => $filtre])));
        expect($seul['lignes'])->toEqualCanonicalizing($attendues[$filtre] ?? [])
            ->and($seul['nombres'])->toBe($lu['nombres'])->and($seul['nombres'][$filtre])->toBe(count($attendues[$filtre] ?? []));
    }
})->with([
    'les rubriques' => ['rubriques', ['envoyee' => 'relire', 'acceptee' => 'publier', 'confirmee' => 'publier', 'echec' => 'verifier'],
        ['precision', 'a_confirmer', 'sans_reponse', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les retraits urgents' => ['urgent', ['envoyee' => 'verifier', 'acceptee' => 'publier', 'echec' => 'verifier'],
        ['precision', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les formations' => ['formations', ['envoyee' => 'relire', 'acceptee' => 'publier', 'confirmee' => 'publier', 'echec' => 'verifier'],
        ['preparee', 'contactee', 'recue', 'precision', 'a_confirmer', 'sans_reponse', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les horaires' => ['horaires', ['envoyee' => 'relire', 'acceptee' => 'publier', 'echec' => 'verifier'],
        ['precision', 'refusee', 'retiree', 'diffusee', 'constatee', 'remplacee']],
    'les accords' => ['accords', ['soumis' => 'relire', 'verifie' => 'publier', 'note_sans_compte' => 'publier', 'echec' => 'verifier'],
        ['note_avec_compte', 'refuse', 'diffuse', 'constate', 'retire', 'remplace']],
    'les premières publications' => ['premiere', ['preparee' => 'relire', 'acceptee' => 'publier', 'echec' => 'verifier'],
        ['publiee', 'constatee', 'refusee', 'retiree', 'remplacee']],
    'les relevés' => ['releves', ['soumis' => 'relire', 'examen' => 'relire'], ['precision', 'refuse', 'retire', 'rattache']],
    'les demandes pour représenter une école' => ['representation', ['envoyee' => 'verifier'], ['precision', 'refusee', 'retiree']],
    'les désaccords sur une direction' => ['gouvernance', ['ouvert' => 'verifier'], ['clos']],
    'l’aide aux comptes' => ['assistance', ['ouverte' => 'verifier', 'transmise' => 'verifier'], ['repondue', 'retiree']],
    'l’aide transmise aux accès' => ['acces', ['transmise' => 'verifier'], ['repondue', 'retiree']],
    'l’aide qu’aucune direction ne peut donner' => ['direction', ['transmise' => 'verifier'], ['repondue', 'retiree']],
    'les candidatures' => ['candidatures', ['attente' => 'verifier'], ['acceptee', 'refusee', 'retiree', 'suspendue']],
    'les messages' => ['contact', ['recue' => 'messages', 'ouverte' => 'messages', 'en_attente' => 'messages'], ['close', 'indesirable']],
    'une école absente' => ['absente', ['recue' => 'messages'], ['indesirable']],
    'une erreur signalée' => ['erreur', ['recue' => 'messages'], ['indesirable']],
    'une demande de retrait' => ['retrait', ['recue' => 'verifier', 'ouverte' => 'verifier'], ['indesirable']],
]);

test('un site fermé ou retiré ne laisse aucune demande sur l’accueil', function () {
    foreach ([['private_status' => 'suspendu'], ['publication' => 'retiree', 'retired_at' => now()]] as $etat) {
        $site = ecoleATraiter();
        rubriqueATraiter('envoyee', ['site' => $site]);
        $mandat = SchoolMembership::query()->where('campus_id', $site->id)->sole();
        formationATraiter('envoyee', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
        accordATraiter('soumis', ['campus_id' => $site->id, 'membership_id' => $mandat->id]);
        DB::table('campuses')->where('id', $site->id)->update($etat);
    }
    expect(accueilLu(ouvrirEnInterne(agentInterne('fondateur'), route('admin')))['nombres']['tout'])->toBe(0);
});

test('chaque fonction interne voit seulement ce qu’elle peut ouvrir', function (string $role, array $attendues) {
    $toutes = [
        'rubrique à relire' => rubriqueATraiter('envoyee'), 'rubrique à publier' => rubriqueATraiter('acceptee'), 'rubrique en échec' => rubriqueATraiter('echec'),
        'retrait urgent' => retraitUrgent(), 'formation à relire' => formationATraiter('envoyee'), 'formation à publier' => formationATraiter('acceptee'),
        'horaires à relire' => horairesATraiter('envoyee'), 'horaires à publier' => horairesATraiter('acceptee'),
        'accord à relire' => accordATraiter('soumis'), 'accord à publier' => accordATraiter('verifie'),
        'première à relire' => premiereATraiter('preparee'), 'relevé' => SchoolReport::factory()->create(),
        'représentation' => RepresentationRequest::factory()->create(), 'désaccord' => GovernanceCase::factory()->create(),
        'candidature' => RelayApplication::factory()->create(), 'aide' => AccessCase::factory()->create(),
        'aide transmise' => AccessCase::factory()->create(['queue' => 'acces', 'status' => 'transmise']),
        'message' => messageATraiter('contact', 'recue'), 'message de retrait' => messageATraiter('retrait', 'recue'),
    ];
    $noms = [];
    foreach ($toutes as $nom => $item) {
        $noms[$item->getKey()] = $nom;
    }
    $agent = agentInterne($role);
    $lu = accueilLu(ouvrirEnInterne($agent, route('admin')));
    $vues = array_map(fn (string $cle): string => $noms[explode('.', $cle, 2)[1]], $lu['lignes']);

    expect($vues)->toEqualCanonicalizing($attendues === ['*'] ? array_keys($toutes) : $attendues)->and($lu['nombres']['tout'])->toBe(count($vues));

    // Chaque ligne s'ouvre : aucune ne mène à un refus.
    $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->getContent(), LIBXML_NOERROR);
    foreach ($doc->querySelectorAll('main a[href]') as $lien) {
        $adresse = $lien->getAttribute('href');
        if (str_starts_with($adresse, config('app.url'))) {
            ouvrirEnInterne($agent, $adresse)->assertOk();
        }
    }
})->with([
    'le fondateur' => ['fondateur', ['*']],
    'l’administrateur' => ['administrateur', ['*']],
    'le relecteur' => ['relecteur', ['rubrique à relire', 'rubrique en échec', 'retrait urgent', 'formation à relire', 'horaires à relire', 'première à relire']],
    'le décideur' => ['decideur', ['rubrique à relire', 'rubrique en échec', 'retrait urgent', 'formation à relire', 'horaires à relire', 'première à relire', 'accord à relire', 'relevé']],
    'la publication' => ['publication', ['rubrique à publier', 'rubrique en échec', 'formation à publier', 'horaires à publier', 'accord à publier']],
    'la gestion des accès' => ['gestionnaire_acces', ['représentation', 'désaccord', 'candidature', 'aide transmise']],
    'l’assistance' => ['assistance', ['aide']],
]);

test('les retraits passent en premier, puis les corrections, les relevés, les accès, les messages ; les plus anciens d’abord', function () {
    $creer = [
        'message' => fn () => messageATraiter('contact', 'recue'), 'candidature' => fn () => RelayApplication::factory()->create(), 'relevé' => fn () => SchoolReport::factory()->create(),
        'horaires' => fn () => horairesATraiter('envoyee'), 'rubrique' => fn () => rubriqueATraiter('acceptee'), 'accord' => fn () => accordATraiter('soumis'),
        'retrait d’une école' => fn () => retraitUrgent(), 'retrait d’un visiteur' => fn () => messageATraiter('retrait', 'recue'),
    ];
    $noms = [];
    foreach ($creer as $nom => $demande) {
        $this->travel(1)->hours();
        $noms[$demande()->getKey()] = $nom;
    }
    $lignes = accueilLu(ouvrirEnInterne(agentInterne('fondateur'), route('admin')))['lignes'];
    expect(array_map(fn (string $cle): string => $noms[explode('.', $cle, 2)[1]], $lignes))->toBe([
        'retrait d’une école', 'retrait d’un visiteur', 'horaires', 'rubrique', 'accord', 'relevé', 'candidature', 'message',
    ]);
});

test('« depuis quand » part du moment où la demande attend NTanova', function () {
    $this->travelTo('2026-12-01 10:00');
    $ecrite = rubriqueATraiter('a_confirmer');
    $releve = SchoolReport::factory()->create();
    $this->travelTo('2026-12-22 10:00');
    $mandat = SchoolMembership::factory()->directeurDuSite($ecrite->campus)->create();
    $ecrite->forceFill(['status' => 'confirmee', 'confirmed_by' => $mandat->user_id, 'membership_id' => $mandat->id, 'membership_revision' => 1])->save();
    // « Vérifier encore » ne remet pas l'attente à zéro : la personne attend depuis son envoi.
    $releve->forceFill(['status' => 'examen'])->save();
    $this->travelTo('2026-12-23 10:00');

    $doc = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('fondateur'), route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    expect($doc->querySelector('[data-demande="rubriques.'.$ecrite->id.'"]')->textContent)->toContain('Hier')
        ->and($doc->querySelector('[data-demande="releves.'.$releve->id.'"]')->textContent)->toContain('Il y a 22 jours');
});

test('la liste ne montre ni le contact d’un relevé, ni le texte d’un message, et n’ouvre rien', function () {
    $releve = SchoolReport::factory()->create(['school_name' => 'École Les Lauriers', 'evidence' => ['contactNom' => 'NOM-PRIVE', 'numeroEnseigne' => '242069999999', 'note' => 'NOTE-PRIVEE']]);
    $message = PublicRequest::factory()->create(['versions' => [1 => ['content' => ['origine' => 'direct', 'message' => 'TEXTE-PRIVE', 'nom' => 'NOM-DU-VISITEUR', 'reponse' => 'non'], 'received_at' => now()->toIso8601String(), 'late' => false]]]);
    $aide = AccessCase::factory()->create();
    $candidature = RelayApplication::factory()->create();
    $avant = DB::table('activity_log')->count();
    ouvrirEnInterne(agentInterne('fondateur'), route('admin'))->assertOk()->assertSee('École Les Lauriers')
        ->assertDontSee(['NOM-PRIVE', '242069999999', 'NOTE-PRIVEE', 'TEXTE-PRIVE', 'NOM-DU-VISITEUR', $aide->user->email, $candidature->user->email]);
    expect($message->refresh()->opened_at)->toBeNull()->and($message->state)->toBe('recue')->and(DB::table('activity_log')->count())->toBe($avant)->and($releve->refresh()->status)->toBe('soumis');
});

test('quand une autre personne doit décider, la ligne le dit et ne propose pas de décider', function () {
    $agent = agentInterne('administrateur');
    $site = ecoleATraiter();
    $sienne = rubriqueATraiter('envoyee', ['site' => $site, 'author_id' => $agent->id, 'membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null]);
    $candidature = RelayApplication::factory()->create(['user_id' => $agent->id]);
    $autre = rubriqueATraiter('envoyee');
    $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $ligne = fn (string $cle): string => $doc->querySelector('[data-demande="'.$cle.'"]')->textContent;
    expect($ligne('rubriques.'.$sienne->id))->toContain('Une autre personne doit décider')
        ->and($ligne('candidatures.'.$candidature->id))->toContain('Une autre personne doit décider')
        ->and($ligne('rubriques.'.$autre->id))->not->toContain('Une autre personne');
});

test('un seul rouge : le premier retrait de la liste entière, même sous un filtre', function () {
    $this->travelTo('2026-12-20 10:00');
    $premier = retraitUrgent();
    $this->travelTo('2026-12-21 10:00');
    $accepte = retraitUrgent('acceptee');
    messageATraiter('retrait', 'recue');
    $agent = agentInterne('fondateur');
    $rouges = function (array $filtre) use ($agent): array {
        $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin', $filtre))->assertOk()->getContent(), LIBXML_NOERROR);

        return array_map(fn ($l) => $l->getAttribute('data-demande'), iterator_to_array($doc->querySelectorAll('main [data-demande]:has(.pastille-urgent)')));
    };
    expect($rouges([]))->toBe(['rubriques.'.$premier->id])
        ->and($rouges(['filtre' => 'verifier']))->toBe(['rubriques.'.$premier->id])
        // Le premier retrait n'est pas sous ce filtre : celui-ci reste jaune.
        ->and($rouges(['filtre' => 'publier']))->toBe([])
        ->and(accueilLu(ouvrirEnInterne($agent, route('admin', ['filtre' => 'publier'])))['lignes'])->toBe(['rubriques.'.$accepte->id]);
});

test('cinq cents demandes : le nombre est juste, la suite s’ouvre, et la page ne coûte pas une requête de plus', function () {
    $modele = rubriqueATraiter('envoyee');
    $ajouter = function (int $nombre) use ($modele): void {
        $ligne = (array) DB::table('campus_section_proposals')->find($modele->id);
        $lignes = [];
        for ($i = 0; $i < $nombre; $i++) {
            $lignes[] = ['id' => (string) Str::uuid7(), 'updated_at' => now()->addMinutes($i + 1)] + $ligne;
        }
        foreach (array_chunk($lignes, 100) as $lot) {
            DB::table('campus_section_proposals')->insert($lot);
        }
    };
    $agent = agentInterne('fondateur');
    $ouvrir = function (array $adresse = []) use ($agent): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $page = ouvrirEnInterne($agent, route('admin', $adresse));
        $requetes = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$requetes, accueilLu($page), $page];
    };
    $ajouter(4);
    [$avecCinq, $cinq] = $ouvrir();
    $ajouter(495);
    [$avecCinqCents, $cinqCents, $page] = $ouvrir();

    expect($cinq['nombres']['tout'])->toBe(5)->and($cinqCents['nombres']['tout'])->toBe(500)->and($cinqCents['nombres']['relire'])->toBe(500)
        ->and(count($cinqCents['lignes']))->toBeLessThanOrEqual(25)->and($avecCinqCents)->toBe($avecCinq)->toBeLessThanOrEqual(30);
    $vues = $cinqCents['lignes'];
    $page->assertSee('page=2');
    [, $suite] = $ouvrir(['page' => 2, 'filtre' => 'relire']);
    expect($suite['lignes'])->not->toBeEmpty()->and(array_intersect($vues, $suite['lignes']))->toBe([]);
    [, $derniere] = $ouvrir(['page' => (int) ceil(500 / count($vues))]);
    expect($derniere['lignes'])->not->toBeEmpty();
});

test('rien à traiter : un vrai écran, et un filtre vide dit où regarder', function () {
    $agent = agentInterne('fondateur');
    ouvrirEnInterne($agent, route('admin'))->assertOk()->assertSeeText('Tout est à jour')->assertSee(route('admin.catalogue.index'));
    messageATraiter('contact', 'recue');
    ouvrirEnInterne($agent, route('admin', ['filtre' => 'publier']))->assertOk()->assertDontSeeText('Tout est à jour')->assertSeeText('Rien à publier');
    ouvrirEnInterne($agent, route('admin', ['filtre' => 'ailleurs']))->assertSessionHasErrors('filtre');
});

test('l’accueil ne garde que la journée : un titre comme au menu, moins de vingt liens hors de la liste', function () {
    foreach (range(1, 4) as $i) {
        rubriqueATraiter('envoyee');
        messageATraiter('contact', 'recue');
    }
    $doc = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('fondateur'), route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $hors = array_filter(iterator_to_array($doc->querySelectorAll('a[href]')), fn ($lien) => $lien->closest('[data-demande]') === null);
    expect(trim($doc->querySelector('main h1')->textContent))->toBe('À traiter')->and($doc->querySelectorAll('[data-demande]')->length)->toBe(8)->and(count($hors))->toBeLessThan(20);
});

test('« Chercher une école » ouvre le catalogue, seulement pour qui peut l’ouvrir', function () {
    $site = ecoleATraiter();
    $doc = HTMLDocument::createFromString(ouvrirEnInterne(agentInterne('decideur'), route('admin'))->assertOk()->getContent(), LIBXML_NOERROR);
    $recherche = $doc->querySelector('form[role="search"]');
    expect($recherche->getAttribute('action'))->toBe(route('admin.catalogue.index'))->and($recherche->querySelector('input[name="recherche"]'))->not->toBeNull();
    ouvrirEnInterne(agentInterne('decideur'), route('admin.catalogue.index', ['recherche' => $site->public_number]))->assertOk()->assertSeeText($site->institution->name);
    foreach (['relecteur', 'publication', 'gestionnaire_acces', 'assistance'] as $role) {
        ouvrirEnInterne(agentInterne($role), route('admin'))->assertOk()->assertDontSee('role="search"', false);
    }
});

test('ce qui manque aux écoles se retrouve dans le catalogue, un filtre par manque', function () {
    $complete = ecoleATraiter(['shifts' => ['matin'], 'latitude' => -4.8, 'longitude' => 11.8]);
    CampusCycle::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    CampusFee::factory()->create(['campus_id' => $complete->id, 'cycle' => 'primaire']);
    $vide = ecoleATraiter();
    // Le soir n'est écrit que dans un groupe, le prix que dans un accord ; un accord fini ne montre plus rien.
    $autrement = ecoleATraiter();
    CampusCycle::factory()->create(['campus_id' => $autrement->id, 'cycle' => 'autre_formation']);
    CampusProgram::factory()->create(['campus_id' => $autrement->id, 'sessions' => [['code' => 'G1', 'slots' => [['day' => 1, 'start' => '18:00', 'end' => '20:00']]]]]);
    accordATraiter('constate', ['campus_id' => $autrement->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => null]]);
    accordATraiter('constate', ['campus_id' => $vide->id, 'section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => '2020-01-01']]);
    $brouillon = Campus::factory()->brouillon()->create();
    $agent = agentInterne('decideur');
    $trouvees = function (string $liste) use ($agent): array {
        $doc = HTMLDocument::createFromString(ouvrirEnInterne($agent, route('admin.catalogue.index', ['liste' => $liste]))->assertOk()->getContent(), LIBXML_NOERROR);
        $ids = [];
        foreach ($doc->querySelectorAll('main article a') as $lien) {
            if (trim($lien->textContent) === 'Dossier complet') {
                $ids[] = Campus::query()->get()->first(fn (Campus $site): bool => route('admin.catalogue.site', $site) === $lien->getAttribute('href'))?->id;
            }
        }

        return $ids;
    };
    expect($trouvees('horaires'))->toBe([$vide->id])->and($trouvees('prix'))->toBe([$vide->id])
        ->and($trouvees('position'))->toEqualCanonicalizing([$vide->id, $autrement->id])
        ->and($trouvees('cycle'))->toContain($brouillon->id, $vide->id)->and($trouvees('confirmees'))->toBe([]);
    ouvrirEnInterne($agent, route('admin.catalogue.index', ['liste' => 'ailleurs']))->assertSessionHasErrors('liste');
});

test('un accord fini ou presque fini se lit en haut des accords', function () {
    $dans = fn (int $jours): string => now('Africa/Brazzaville')->addDays($jours)->toDateString();
    foreach ([-2, 10, 60] as $jours) {
        accordATraiter('constate', ['section' => 'frais', 'payload' => ['tarifs' => [], 'fin' => $dans($jours)]]);
    }
    foreach (['decideur', 'publication'] as $role) {
        ouvrirEnInterne(agentInterne($role), route('admin.accords'))->assertOk()->assertSeeText('À renouveler (2)')
            ->assertSeeTextInOrder(['la page ne le montre plus', 'finit le']);
    }
});
