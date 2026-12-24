<?php

use App\Models\AccessCase;
use App\Models\Campus;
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
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Testing\TestResponse;

/* Une demande de chaque sorte, dans chaque état que la base accepte : pour l'accueil de l'administration. */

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
    // Un mandat vide, demandé exprès : NTanova l'a écrite, et l'école n'a peut-être pas de compte.
    $sansEcole = ($assistee && $etat !== 'confirmee') || (array_key_exists('membership_id', $champs) && $champs['membership_id'] === null);
    $mandat = $sansEcole ? null : SchoolMembership::factory()->directeurDuSite($site)->create();
    $item = new CampusSectionProposal;
    $item->forceFill($champs + [
        'campus_id' => $site->id, 'institution_id' => $site->institution_id, 'base_version' => 0, 'status' => $etat,
        'author_id' => $champs['author_id'] ?? ($assistee ? User::factory()->create()->id : $mandat->user_id),
        'membership_id' => $mandat?->id, 'membership_revision' => $mandat ? 1 : null, 'confirmed_by' => $mandat?->user_id,
        'confirmation_due_at' => $assistee ? now()->addDays(20) : null,
        'section' => 'mot_direction', 'operation' => 'enregistrer',
        'payload' => ['avant' => null, 'apres' => ['statement_body' => 'Bienvenue chez nous.', 'statement_stated_on' => '2026-12-01']],
    ] + decisionsPour($etat))->save();

    return $item;
}

function retraitUrgent(string $etat = 'envoyee', array $champs = []): CampusSectionProposal
{
    // Le numéro à retirer est bien celui de la page : sinon la demande serait déjà dépassée.
    $site = $champs['site'] ?? ecoleATraiter(['public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01']);

    return rubriqueATraiter($etat, ['site' => $site] + $champs + ['section' => 'telephone', 'operation' => 'retirer', 'target_key' => '242060000000', 'urgent' => true,
        'urgent_reason' => 'Numéro réattribué', 'payload' => ['numero' => '242060000000']]);
}

/** Ce que NTanova a noté d'une question, à cette étape. */
function questionDeNtanova(string $etat): array
{
    $contact = ['contact' => now()->subDay()->toDateString(), 'canal' => 'appel'];
    $reponse = ['recu' => now()->toDateString(), 'reponse' => 'La formation continue.'];

    return ['origine' => 'relecture', 'question' => 'Cette formation existe-t-elle encore ?'] + match ($etat) {
        'preparee' => [], 'contactee' => $contact, default => $contact + $reponse
    };
}

/** Une correction que NTanova a écrite seule, sans l'envoyer à l'école. */
function ecriteParNtanova(string $source, string $etat, array $champs = []): CampusSectionProposal|ProgramProposal
{
    $champs += ['author_id' => User::factory()->create()->id];
    $champs += ['membership_id' => null, 'membership_revision' => null, 'confirmed_by' => null];

    return $source === 'rubriques'
        ? rubriqueATraiter($etat, $champs + ['evidence' => ['provenance' => null]])
        : formationATraiter($etat, $champs + ['missing' => 'offre', 'evidence' => questionDeNtanova('recue')]);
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

    if ($preparation) {
        $champs += ['payload' => null, 'proposed_at' => null];
    }

    return ProgramProposal::factory()->create($champs + ['status' => $etat,
        'confirmation_due_at' => $assistee ? now()->addDays(20) : null, 'missing' => $preparation ? 'offre' : null,
        // Une formation publiée existe ; une demande de NTanova garde sa preuve.
        'program_id' => in_array($etat, ['diffusee', 'echec', 'constatee'], true) ? CampusProgram::factory()->create()->id : null,
        'evidence' => match (true) {
            $preparation => questionDeNtanova($etat), $assistee => ['provenance' => null], default => null
        }, 'observed_at' => $etat === 'constatee' ? now() : null,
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

/** Une demande de cette source, dans cet état : [clé de la ligne, demande]. */
function demandeDe(string $source, string $etat): array
{
    $item = match ($source) {
        'rubriques' => $etat === 'precision_interne' ? ecriteParNtanova($source, 'precision') : rubriqueATraiter($etat),
        'urgent' => retraitUrgent($etat),
        'formations' => $etat === 'precision_interne' ? ecriteParNtanova($source, 'precision') : formationATraiter($etat),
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
