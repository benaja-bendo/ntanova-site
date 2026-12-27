<?php

use App\Actions\Ecoles\BlocagesDeSite;
use App\Actions\Ecoles\DeplacerSite;
use App\Actions\Ecoles\SimulerOperationStructurelle;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Relais\GererPaieRelais;
use App\Enums\Role;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusFee;
use App\Models\CampusMedia;
use App\Models\Enrollment;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\PageConfirmation;
use App\Models\PublicRequest;
use App\Models\RelayMission;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../Admin/demandes.php';

/** @return array{Campus, Institution} Un lieu en ligne rangé dans la mauvaise école, et la bonne, sans compte ni l'une ni l'autre. */
function lieuMalRange(array $champs = []): array
{
    $site = ecoleATraiter(['label' => 'Site du marché'] + $champs);
    $site->institution->update(['name' => 'École du Départ', 'acronym' => 'ED']);

    return [$site->load('institution'), Institution::factory()->create(['name' => 'Institut de l’Arrivée', 'acronym' => 'IA'])];
}

function deplacer(Campus $site, Institution $arrivee, ?User $agent = null): void
{
    app(DeplacerSite::class)->handle($agent ?? agentInterne('administrateur'), $site->id, $arrivee->id, $site->fresh()->page_version, 'Le panneau dit l’autre nom');
}

/** Tout ce qui nomme une personne ou de l'argent, ligne par ligne : rien ne doit y bouger. */
function personnesEtArgent(): array
{
    return collect(['school_memberships', 'school_ownerships', 'school_invitations', 'school_functions', 'publication_agreements', 'page_confirmations', 'student_records', 'enrollments',
        'academic_groups', 'academic_links', 'relay_payout_credits', 'relay_payout_transfers'])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
}

/** Ce que la page en lecture seule dit du déplacement. */
function lireDeplacement(User $agent, Campus $site, Institution $arrivee): string
{
    $page = ouvrirEnInterne($agent, route('admin.catalogue.site', ['site' => $site, 'sim_operation' => 'transferer_site', 'sim_cible_ecole' => $arrivee->id]))->assertOk();

    return (string) preg_replace('/\s+/u', ' ', HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('#simulation-structurelle')->textContent);
}

test('un lieu change d’école en gardant son adresse, ses demandes closes et ses relevés, puis revient', function () {
    [$site, $arrivee] = lieuMalRange();
    $agent = agentInterne('administrateur');
    $cle = $site->registration_key;
    $relais = agentInterne('relais');
    $releve = SchoolReport::factory()->create(['campus_id' => $site->id, 'status' => 'rattache', 'origin' => 'relais', 'author_id' => $relais->id]);
    app(GererPaieRelais::class)->ajouterGain($agent, ['relay_id' => $relais->id, 'amount_xaf' => 1500, 'earned_on' => '2026-01-05', 'reason' => 'Relevé fictif']);
    // Une autre école, avec son compte, son accord et ses élèves : elle ne doit rien sentir.
    inscriptionFictive();
    accordATraiter('constate');
    CampusMedia::factory()->create(['campus_id' => $site->id]);
    $closes = [ecriteParNtanova('rubriques', 'refusee', ['site' => $site, 'section' => 'localisation']), tap(premiereATraiter('constatee'), fn ($page) => $page->forceFill($site->only(['institution_id']) + ['campus_id' => $site->id])->save())];
    $avant = personnesEtArgent();
    $adresse = $site->adressePublique().'/';
    $this->get($adresse)->assertOk()->assertSeeText('École du Départ');

    expect(app(BlocagesDeSite::class)->deplacement($site, $arrivee))->toBe([]);
    deplacer($site, $arrivee, $agent);
    $site->refresh();
    expect($site->institution_id)->toBe($arrivee->id)->and($site->adressePublique().'/')->toBe($adresse)
        ->and(personnesEtArgent())->toBe($avant)->and($releve->fresh()->campus_id)->toBe($site->id)
        ->and($closes[0]->fresh()->institution_id)->toBe($arrivee->id)->and($closes[1]->fresh()->institution_id)->toBe($arrivee->id);
    $this->get($adresse)->assertOk()->assertSeeText('Institut de l’Arrivée')->assertDontSeeText('École du Départ');
    // L'école vidée reste enregistrée.
    expect(Institution::query()->where('name', 'École du Départ')->sole()->campuses()->count())->toBe(0);

    app(DeplacerSite::class)->annuler($agent, $site->id, $site->page_version, 'C’était la bonne école');
    $site->refresh();
    expect($site->institution->name)->toBe('École du Départ')->and($site->registration_key)->toBe($cle)->and($closes[0]->fresh()->institution_id)->toBe($site->institution_id)
        ->and(personnesEtArgent())->toBe($avant)
        ->and(DB::table('publication_decisions')->where('campus_id', $site->id)->orderBy('id')->pluck('action')->all())->toBe(['deplacer', 'annuler_deplacement']);
    $this->get($adresse)->assertOk()->assertSeeText('École du Départ');
    // Revenu : il n'y a plus rien à annuler, et le même geste ne rejoue pas.
    expect(app(DeplacerSite::class)->retour($site))->toBeNull();
});

dataset('ce qui bloque', [
    'un compte retiré depuis longtemps' => [fn (Campus $s, Institution $a) => SchoolMembership::factory()->gestionnaire($s)->retire()->create(), 'Un compte est lié à ce lieu, ou l’a été'],
    'une invitation annulée' => [fn (Campus $s, Institution $a) => SchoolInvitation::factory()->gestionnaire($s)->annulee()->create(), 'Une invitation a été envoyée pour ce lieu'],
    'un promoteur de ce lieu' => [fn (Campus $s, Institution $a) => SchoolOwnership::factory()->create(['institution_id' => $s->institution_id, 'campus_id' => $s->id]), 'Un promoteur est lié à ce lieu'],
    'une fonction de l’équipe' => [fn (Campus $s, Institution $a) => SchoolFunction::factory()->create(['institution_id' => $s->institution_id, 'campus_id' => $s->id]), 'une fonction de son équipe'],
    'des horaires proposés par l’école' => [fn (Campus $s, Institution $a) => horairesSansCompte($s), 'a proposé des horaires'],
    'une question de famille' => [fn (Campus $s, Institution $a) => SchoolEnquiry::factory()->pourSite($s)->create(), 'Une famille a posé une question'],
    'un désaccord réglé sur ce lieu' => [fn (Campus $s, Institution $a) => GovernanceCase::factory()->create(['institution_id' => $s->institution_id])->forceFill(['campus_id' => $s->id, 'closed_at' => now(), 'closed_by' => User::factory()->create()->id, 'decision' => 'Réglé'])->save(), 'Un désaccord a porté sur ce lieu'],
    'un élève inscrit' => [fn (Campus $s, Institution $a) => Enrollment::factory()->for(AcademicGroup::factory()->for($s)->create(), 'groupe')->create(), 'Un élève est inscrit dans ce lieu'],
    'un groupe d’élèves vide' => [fn (Campus $s, Institution $a) => AcademicGroup::factory()->for($s)->create(), 'Une classe ou un groupe d’élèves existe'],
    'une demande de parent ou d’élève' => [fn (Campus $s, Institution $a) => AcademicLink::factory()->create(['campus_id' => $s->id]), 'a demandé à être relié à ce lieu'],
    'un désaccord dans l’école de départ' => [fn (Campus $s, Institution $a) => GovernanceCase::factory()->create(['institution_id' => $s->institution_id]), 'qui dirige « École du Départ »'],
    'un désaccord dans l’école d’arrivée' => [fn (Campus $s, Institution $a) => GovernanceCase::factory()->create(['institution_id' => $a->id]), 'qui dirige « Institut de l’Arrivée »'],
    'une direction de toute l’école de départ' => [fn (Campus $s, Institution $a) => SchoolMembership::factory()->directeurEtablissement($s->institution)->create(), 'couvre toute l’école « École du Départ »'],
    'une direction de toute l’école d’arrivée' => [fn (Campus $s, Institution $a) => SchoolMembership::factory()->directeurEtablissement($a)->create(), 'couvre toute l’école « Institut de l’Arrivée »'],
    'une invitation à diriger l’école d’arrivée' => [fn (Campus $s, Institution $a) => SchoolInvitation::factory()->directeurEtablissement($a)->create(), 'couvre toute l’école « Institut de l’Arrivée »'],
    'la direction du seul lieu d’arrivée' => [fn (Campus $s, Institution $a) => SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->create(['institution_id' => $a->id]))->create(), 'la direction du seul lieu parle pour toute l’école'],
    'la direction du lieu qui resterait seul' => [fn (Campus $s, Institution $a) => SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->create(['institution_id' => $s->institution_id]))->create(), 'sa direction parlerait alors pour toute l’école'],
    'une correction à relire' => [fn (Campus $s, Institution $a) => ecriteParNtanova('rubriques', 'envoyee', ['site' => $s]), 'Un changement attend encore'],
    'une correction à vérifier en ligne' => [fn (Campus $s, Institution $a) => ecriteParNtanova('rubriques', 'diffusee', ['site' => $s]), 'Un changement attend encore'],
    'un oui noté à la page' => [fn (Campus $s, Institution $a) => PageConfirmation::factory()->create(['campus_id' => $s->id, 'membership_id' => null, 'source' => 'ntanova', 'author_id' => User::factory()->create()->id, 'evidence' => ['trace' => 'Appel']]), 'a dit oui à cette page'],
    'un accord en ligne' => [fn (Campus $s, Institution $a) => accordNoteATraiter(false)->forceFill(['campus_id' => $s->id])->save(), 'aucun accord ne change d’école'],
    'un numéro avec accord' => [fn (Campus $s, Institution $a) => $s->forceFill(['public_phone' => '242060000000', 'public_phone_agreed_on' => '2026-10-01'])->save(), 'Le numéro public porte un accord'],
    'des prix avec accord' => [fn (Campus $s, Institution $a) => CampusFee::factory()->create(['campus_id' => CampusCycle::factory()->create(['campus_id' => $s->id, 'cycle' => 'primaire'])->campus_id, 'cycle' => 'primaire']), 'Des prix portent un accord'],
    'le mot de la direction' => [fn (Campus $s, Institution $a) => $s->forceFill(['statement_body' => 'Bienvenue.', 'statement_stated_on' => '2026-10-01'])->save(), 'le mot de la direction de l’école de départ'],
    'un mot retiré d’urgence, même clos' => [fn (Campus $s, Institution $a) => ecriteParNtanova('rubriques', 'constatee', ['site' => $s, 'operation' => 'retirer', 'urgent' => true, 'urgent_reason' => 'Demandé']), 'ce retrait protège toute l’école de départ'],
    'un logo retiré d’urgence, même clos' => [fn (Campus $s, Institution $a) => ecriteParNtanova('rubriques', 'constatee', ['site' => $s, 'section' => 'photos', 'operation' => 'retirer', 'urgent' => true, 'urgent_reason' => 'Demandé',
        'target_key' => CampusMedia::factory()->create(['campus_id' => null, 'institution_id' => $s->institution_id, 'kind' => 'logo', 'retired_at' => now()])->id]), 'ce retrait protège toute l’école de départ'],
    'une demande pour représenter le lieu' => [fn (Campus $s, Institution $a) => RepresentationRequest::factory()->create(['campus_id' => $s->id]), 'demande à représenter ce lieu'],
    'une demande d’aide ouverte' => [fn (Campus $s, Institution $a) => AccessCase::factory()->create(['campus_id' => $s->id, 'topic' => 'acces']), 'Une demande d’aide'],
    'le même lieu déjà dans l’école d’arrivée' => [fn (Campus $s, Institution $a) => Campus::factory()->create(['institution_id' => $a->id] + $s->only(['label', 'city', 'district'])), 'peut-être la même fiche en double'],
]);

function horairesSansCompte(Campus $site): void
{
    $item = horairesATraiter('refusee');
    DB::table('page_proposals')->where('id', $item->id)->update(['campus_id' => $site->id, 'institution_id' => $site->institution_id]);
}

function visiteConfiee(Campus $site): RelayMission
{
    return RelayMission::query()->forceCreate(['relay_id' => User::factory()->create()->id, 'campus_id' => $site->id, 'title' => 'Vérifier le lieu', 'city' => 'Pointe-Noire', 'instructions' => 'Aller voir',
        'amount_xaf' => 0, 'assigned_by' => User::factory()->create()->id, 'status' => 'ouverte']);
}

test('chaque blocage arrête le geste, et la simulation le dit avec la même phrase', function (Closure $poser, string $raison) {
    [$site, $arrivee] = lieuMalRange();
    $poser($site, $arrivee);
    $site->refresh()->load('institution');
    $raisons = app(BlocagesDeSite::class)->deplacement($site, $arrivee);
    expect(implode(' ', $raisons))->toContain($raison)
        ->and(app(SimulerOperationStructurelle::class)->simuler($site, 'transferer_site', $arrivee)['risques'])->toBe($raisons)
        ->and(fn () => deplacer($site, $arrivee))->toThrow(ValidationException::class)
        ->and($site->fresh()->institution_id)->toBe($site->institution_id)
        ->and(DB::table('publication_decisions')->where('action', 'deplacer')->exists())->toBeFalse();
})->with('ce qui bloque');

test('une ancienne visite de relais restée ouverte ne bloque pas : elle suit le lieu, telle quelle', function () {
    [$site, $arrivee] = lieuMalRange();
    $visite = visiteConfiee($site);
    app(GererPaieRelais::class)->ajouterGain($agent = agentInterne('administrateur'), ['relay_id' => $visite->relay_id, 'amount_xaf' => 1500, 'earned_on' => '2026-01-05', 'reason' => 'Relevé fictif']);
    [$ligne, $argent] = [DB::table('relay_missions')->get()->toJson(), personnesEtArgent()];
    $lu = app(SimulerOperationStructurelle::class)->simuler($site, 'transferer_site', $arrivee);
    expect(app(BlocagesDeSite::class)->deplacement($site, $arrivee))->toBe([])->and($lu['risques'])->toBe([])->and($lu['objets_touches']['missions_liees'])->toBe(1);
    deplacer($site, $arrivee, $agent);
    expect($site->fresh()->institution_id)->toBe($arrivee->id)->and(DB::table('relay_missions')->get()->toJson())->toBe($ligne)->and(personnesEtArgent())->toBe($argent);
    ouvrirEnInterne($agent, route('admin.relais.voir', $visite->relay_id))->assertOk();
});

test('une photo retirée d’urgence ne bloque que si l’école de départ garde un autre lieu', function () {
    [$site, $arrivee] = lieuMalRange();
    $photo = CampusMedia::factory()->create(['campus_id' => $site->id, 'kind' => 'gallery', 'retired_at' => now()]);
    ecriteParNtanova('rubriques', 'constatee', ['site' => $site, 'section' => 'photos', 'operation' => 'retirer', 'urgent' => true, 'urgent_reason' => 'Demandé', 'target_key' => $photo->id]);
    expect(app(BlocagesDeSite::class)->deplacement($site, $arrivee))->toBe([]);
    Campus::factory()->create(['institution_id' => $site->institution_id]);
    expect(app(BlocagesDeSite::class)->deplacement($site, $arrivee))->toHaveCount(1);
});

dataset('ce qui arrive après', [
    'un relevé' => [fn (Campus $s) => SchoolReport::factory()->create(['campus_id' => $s->id, 'status' => 'rattache']), 'un relevé ou un signalement est arrivé'],
    'un message' => [fn (Campus $s) => PublicRequest::factory()->create(['campus_id' => $s->id]), 'un message est arrivé'],
    'une photo' => [fn (Campus $s) => CampusMedia::factory()->create(['campus_id' => $s->id]), 'les photos ont changé'],
    'la page retirée' => [fn (Campus $s) => app(ChangerPublication::class)->handle(agentInterne('administrateur'), $s->id, $s->page_version, 'À revoir', true), null],
    'un compte' => [fn (Campus $s) => SchoolMembership::factory()->gestionnaire($s)->create(), 'Un compte est lié à ce lieu'],
    'un désaccord dans l’école retrouvée' => [fn (Campus $s, Institution $d) => GovernanceCase::factory()->create(['institution_id' => $d->id]), 'qui dirige « École du Départ »'],
    'un désaccord dans l’école quittée' => [fn (Campus $s) => GovernanceCase::factory()->create(['institution_id' => $s->institution_id]), 'qui dirige « Institut de l’Arrivée »'],
]);

test('le retour est refusé dès que quelque chose de nouveau est arrivé, et dit quoi', function (Closure $poser, ?string $raison) {
    [$site, $arrivee] = lieuMalRange();
    $depart = $site->institution;
    $agent = agentInterne('administrateur');
    deplacer($site, $arrivee, $agent);
    $site->refresh();
    expect(app(DeplacerSite::class)->retour($site)['empechements'])->toBe([]);
    $poser($site, $depart);
    $site->refresh()->load('institution');
    $retour = app(DeplacerSite::class)->retour($site);
    // Un autre geste sur la page a pris la suite : le déplacement n'est plus le dernier, il ne se propose même plus.
    expect($raison === null ? $retour : implode(' ', $retour['empechements']))->{$raison === null ? 'toBeNull' : 'toContain'}(...array_filter([$raison]));
    expect(fn () => app(DeplacerSite::class)->annuler($agent, $site->id, $site->page_version, 'Retour'))->toThrow($raison === null ? HttpException::class : ValidationException::class);
    expect($site->fresh()->institution_id)->toBe($arrivee->id);
})->with('ce qui arrive après');

test('le dossier dit les conséquences, la relecture les redit, puis le geste se fait et s’annule', function () {
    [$site, $arrivee] = lieuMalRange(['latitude' => -4.8, 'longitude' => 11.85]);
    Campus::factory()->publiee()->create(['institution_id' => $arrivee->id, 'label' => 'Site du port', 'public_number' => 739950, 'public_slug' => 'port', 'city' => 'Pointe-Noire', 'latitude' => -4.81, 'longitude' => 11.85, 'landmark' => 'Portail bleu']);
    // Décider et publier suffisent : cette personne n'a pas le droit de gérer les accès.
    $agent = agentInterne('decideur');
    $agent->assignRole(Role::Publication->preparer());
    expect($agent->peutEnInterne('acces'))->toBeFalse();
    expect(lireDeplacement($agent, $site, $arrivee))->toContain('Nom : École du Départ → Institut de l’Arrivée')->toContain('Sigle : ED → IA')->toContain('son adresse publique ne change pas')
        ->toContain('Site du port')->toContain('à 1,1 km de ce lieu')->toContain('Portail bleu')->toContain('Rien ne s’y oppose')->toContain('Relire avant de déplacer');

    $depuis = route('admin.catalogue.site', ['site' => $site, 'sim_operation' => 'transferer_site', 'sim_cible_ecole' => $arrivee->id]);
    $champs = ['formulaire' => 'deplacer', 'ecole' => $arrivee->id, 'version' => $site->page_version, 'motif' => 'Le panneau dit l’autre nom'];
    $this->from($depuis)->post(route('admin.catalogue.deplacer', $site), ['motif' => ''] + $champs)->assertSessionHasErrors(['motif' => 'Écris pourquoi.']);
    $lecture = $this->from($depuis)->post(route('admin.catalogue.deplacer', $site), $champs);
    $page = $this->get($lecture->headers->get('Location'))->assertOk()->assertSeeText('Déplacer ce lieu dans une autre école ?')->assertSeeText('quittera « École du Départ » et fera partie de « Institut de l’Arrivée »')
        ->assertSeeText('Sa page reste en ligne. Son adresse publique ne change pas')->assertSeeText('Sigle : « ED » → « IA ».')->assertSeeText('n’aura plus aucun lieu')->assertSeeText('Aucun compte, aucun accord et aucun élève ne change d’école.');
    expect($site->fresh()->institution_id)->not->toBe($arrivee->id);
    preg_match('/name="relecture" value="([^"]+)"/', $page->getContent(), $lu);
    $this->post(route('admin.catalogue.deplacer', $site), ['relecture' => $lu[1]])->assertRedirect(route('admin.catalogue.site', $site))->assertSessionHas('status', 'C’est fait. Ce lieu fait maintenant partie de « Institut de l’Arrivée ».');
    // Un second appui sur la même confirmation ne rejoue rien et ramène au dossier, pas à une page interdite.
    $this->post(route('admin.catalogue.deplacer', $site), ['relecture' => $lu[1]])->assertSessionHasErrors('relecture');
    $this->withSession(['relectures' => []])->post(route('admin.catalogue.deplacer', $site), ['relecture' => str_repeat('A', 24)])->assertRedirect(route('admin.catalogue.site', $site));
    expect($site->fresh()->institution_id)->toBe($arrivee->id)->and(DB::table('publication_decisions')->where('campus_id', $site->id)->count())->toBe(1);

    $dossier = ouvrirEnInterne($agent, route('admin.catalogue.site', $site))->assertOk()->assertSeeText('Annuler le déplacement')->assertSeeText('Ce lieu était dans « École du Départ »')
        ->assertSeeText('École du Départ → Institut de l’Arrivée')->assertSeeText('Lieu déplacé');
    expect($dossier->getContent())->toContain('Le panneau dit l’autre nom');
    relireEtConfirmer(route('admin.catalogue.deplacer.annuler', $site), ['formulaire' => 'annuler-deplacement', 'version' => $site->fresh()->page_version, 'motif' => 'Erreur de ma part'])->assertSessionHasNoErrors();
    expect($site->fresh()->institution->name)->toBe('École du Départ');
    ouvrirEnInterne($agent, route('admin.historique', ['site' => $site->id]))->assertOk()->assertSeeText('Déplacement annulé')->assertSeeText('Lieu déplacé');
});

test('une page qui a changé pendant la relecture arrête le geste', function () {
    [$site, $arrivee] = lieuMalRange();
    $this->actingAs($agent = agentInterne('administrateur'))->withSession(preuveDeSecondFacteur($agent));
    $this->post(route('admin.catalogue.deplacer', $site), ['ecole' => $arrivee->id, 'version' => $site->page_version + 1, 'motif' => 'Ancienne page'])->assertSessionHasErrors('demande');
    expect($site->fresh()->institution_id)->not->toBe($arrivee->id);
});

test('déplacé dans un onglet, le lieu se dit déjà déplacé dans l’autre, sans promettre ce qui avait été écrit', function (bool $ailleurs) {
    [$site, $arrivee] = lieuMalRange();
    $troisieme = Institution::factory()->create(['name' => 'Lycée du Troisième']);
    $this->actingAs($agent = agentInterne('administrateur'))->withSession(preuveDeSecondFacteur($agent));
    $url = route('admin.catalogue.deplacer', $site);
    $relire = fn (Institution $ecole): array => ['relecture' => basename((string) $this->from(route('admin.catalogue.site', $site))
        ->post($url, ['formulaire' => 'deplacer', 'ecole' => $ecole->id, 'version' => $site->page_version, 'motif' => 'Le panneau dit l’autre nom'])->headers->get('Location'))];
    $onglets = [$relire($arrivee), $relire($ailleurs ? $troisieme : $arrivee)];
    $this->post($url, $onglets[0])->assertSessionHasNoErrors();
    $this->followingRedirects()->post($url, $onglets[1])->assertOk()->assertSeeText('Ce lieu a déjà été déplacé : il fait maintenant partie de « Institut de l’Arrivée ».')
        ->assertDontSeeText('toujours là')->assertSeeText('Annuler le déplacement');
    expect($site->fresh()->institution_id)->toBe($arrivee->id)->and(DB::table('publication_decisions')->where('campus_id', $site->id)->count())->toBe(1);
})->with(['vers la même école' => false, 'vers une autre école' => true]);

test('sans décider et publier, le serveur refuse, même par l’adresse directe', function (string $role) {
    [$site, $arrivee] = lieuMalRange();
    $agent = $role === 'ecole' ? SchoolMembership::factory()->create()->user : agentInterne($role);
    $this->actingAs($agent)->withSession($role === 'ecole' ? [] : preuveDeSecondFacteur($agent));
    $champs = ['ecole' => $arrivee->id, 'version' => $site->page_version, 'motif' => 'Essai direct'];
    $this->post(route('admin.catalogue.deplacer', $site), $champs)->assertForbidden();
    $this->post(route('admin.catalogue.deplacer.annuler', $site), $champs)->assertForbidden();
    expect(fn () => app(DeplacerSite::class)->handle($agent, $site->id, $arrivee->id, $site->page_version, 'Essai direct'))->toThrow(HttpException::class)
        ->and($site->fresh()->institution_id)->not->toBe($arrivee->id);
    if ($role === 'decideur') {
        expect(lireDeplacement($agent, $site, $arrivee))->toContain('il faut aussi le droit de publier')->not->toContain('Relire avant de déplacer');
    }
})->with(['relecteur', 'decideur', 'publication', 'gestionnaire_acces', 'assistance', 'relais', 'ecole']);

test('les demandes closes suivent le lieu, les comptes le retiennent, et la règle se défait', function () {
    [$site, $arrivee] = lieuMalRange();
    $close = ecriteParNtanova('rubriques', 'refusee', ['site' => $site, 'section' => 'localisation']);
    $ranger = fn (Campus $lieu) => DB::table('campuses')->where('id', $lieu->id)->update(['institution_id' => $arrivee->id]);
    $migration = require database_path('migrations/2026_12_27_120000_let_closed_requests_follow_a_moved_campus.php');
    $migration->down();
    refuseParLaBase(fn () => $ranger($site));
    $migration->up();
    $ranger($site);
    expect($close->fresh()->institution_id)->toBe($arrivee->id);
    refuseParLaBase(fn () => $ranger(SchoolMembership::factory()->gestionnaire()->create()->campus));
    refuseParLaBase(fn () => $ranger(SchoolEnquiry::factory()->pourSite(ecoleATraiter())->create()->campus));
});

test('l’écran des directions mène au dossier d’un lieu mal rangé, pour qui peut le déplacer', function () {
    [$site] = lieuMalRange();
    ouvrirEnInterne(agentInterne('administrateur'), route('admin.gouvernance.voir', $site->institution_id))->assertSeeText('Ce lieu est à une autre école ?');
    ouvrirEnInterne(agentInterne('gestionnaire_acces'), route('admin.gouvernance.voir', $site->institution_id))->assertDontSeeText('Ce lieu est à une autre école ?');
});
