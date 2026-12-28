<?php

use App\Actions\Identite\FermerCompte;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Models\AcademicDocument;
use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\AccessCase;
use App\Models\Campus;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Notifications\CompteFerme;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** Un courrier comme la file le garde : l'adresse est dans un objet sérialisé, lui-même dans du JSON. */
function courrierEnEchec(string $adresse): int
{
    return DB::table('failed_jobs')->insertGetId(['uuid' => fake()->uuid(), 'connection' => 'database', 'queue' => 'default', 'exception' => 'Boîte pleine',
        'payload' => json_encode(['data' => ['command' => serialize((new AnonymousNotifiable)->route('mail', $adresse))]])]);
}

beforeEach(function () {
    Notification::fake();
    $this->fermer = fn (User $qui, array $champs = []) => $this->actingAs($qui)->post(route('mon-compte.fermer.confirmer'), $champs + ['mot_de_passe' => 'password', 'confirmation' => 1]);
});

test('une personne lit ce qui part et ce qui reste, ferme son compte, et son autre appareil n’ouvre plus rien', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 640210, 'public_slug' => 'les-manguiers']);
    $mandat = SchoolMembership::factory()->gestionnaire($site)->create();
    $compte = $mandat->user;
    $question = SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $compte->id]);
    $this->actingAs($compte)->get(route('mon-compte.profil'))->assertSee(route('mon-compte.fermer'), false);
    $this->get(route('mon-compte.fermer'))->assertOk()->assertSeeText('Ce qui s’arrête tout de suite')->assertSeeText('Ce qui est effacé après 30 jours')
        ->assertSeeText('Ce qui reste')->assertSeeText('Une copie dans nos sauvegardes')->assertSeeText('Si vous changez d’avis');

    ($this->fermer)($compte, ['mot_de_passe' => 'faux'])->assertSessionHasErrors('mot_de_passe');
    ($this->fermer)($compte, ['confirmation' => 0])->assertSessionHasErrors('confirmation');
    // L'erreur se lit une fois, sous sa case, et pas aussi en tête de la page.
    $page = $this->from(route('mon-compte.fermer'))->followingRedirects()->post(route('mon-compte.fermer.confirmer'), ['mot_de_passe' => 'password']);
    expect(substr_count($page->getContent(), 'Cochez la case pour confirmer.'))->toBe(1);
    expect($compte->refresh()->closed_at)->toBeNull()->and($mandat->refresh()->status)->toBe(StatutMandat::Actif);

    ($this->fermer)($compte)->assertRedirect(route('compte.ferme'));
    ($this->fermer)($compte->refresh())->assertRedirect(route('compte.ferme'));
    expect($compte->refresh()->closed_at)->not->toBeNull()->and($mandat->refresh()->status)->toBe(StatutMandat::Retire)->and($question->refresh()->closed_at)->not->toBeNull();
    Notification::assertSentOnDemandTimes(CompteFerme::class, 1);

    // L'ordinateur resté connecté : même compte, autre session, chaque adresse demandée directement.
    $this->flushSession();
    $this->actingAs(User::findOrFail($compte->id));
    foreach ([route('mon-compte'), route('mon-compte.espaces'), route('dialogue.index'), route('ecole.espace', $mandat), route('mon-compte.fermer')] as $adresse) {
        $this->get($adresse)->assertRedirect(route('compte.ferme'));
    }
    $this->getJson(route('mon-compte'))->assertForbidden();
    $this->post(route('dialogue.envoyer', $site->public_number), ['sujet' => 'frais', 'question' => 'Encore ?'])->assertRedirect(route('compte.ferme'));
    expect(SchoolEnquiry::query()->count())->toBe(1);
    $this->get(route('compte.ferme'))->assertOk()->assertSeeText('Rouvrir mon compte')->assertDontSeeText('Mes demandes');
});

test('avant trente jours la personne rouvre son compte, sans retrouver d’elle-même ses accès aux écoles', function () {
    $mandat = SchoolMembership::factory()->gestionnaire(Campus::factory()->create())->create();
    $compte = $mandat->user;
    [$nom, $adresse] = [$compte->name, $compte->email];
    ($this->fermer)($compte);
    $this->travel(29)->days();
    $this->artisan('donnees:purger')->assertSuccessful();
    $this->post(route('logout'));
    $this->post(route('login'), ['email' => $adresse, 'password' => 'password']);
    $this->assertAuthenticatedAs($compte);
    $this->get(route('mon-compte'))->assertRedirect(route('compte.ferme'));
    $this->post(route('compte.rouvrir'))->assertRedirect(route('mon-compte'));
    $this->get(route('mon-compte'))->assertOk()->assertSee($nom);
    $this->get(route('ecole.espace', $mandat))->assertNotFound();
    $this->travel(5)->days();
    $this->artisan('donnees:purger');
    expect($compte->refresh()->only('name', 'email', 'erased_at'))->toBe(['name' => $nom, 'email' => $adresse, 'erased_at' => null]);
});

test('après trente jours le nom et l’adresse sont partis, la décision et sa date restent', function () {
    $site = Campus::factory()->create();
    SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $partant = SchoolMembership::factory()->directeurDuSite($site)->create()->user;
    $equipier = SchoolMembership::factory()->gestionnaire($site)->create(['granted_by' => $partant->id]);
    $recue = SchoolInvitation::factory()->gestionnaire(Campus::factory()->create())->acceptee($partant)->create();
    DB::table('failed_jobs')->insert(['uuid' => fake()->uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => json_encode(['a' => $partant->email]), 'exception' => 'Boîte pleine']);
    [$nom, $adresse, $accorde] = [$partant->name, $partant->email, $equipier->granted_at];
    ($this->fermer)($partant)->assertRedirect(route('compte.ferme'));
    $this->travel(FermerCompte::JOURS)->days();
    $this->artisan('donnees:purger')->assertSuccessful();
    $efface = $partant->refresh()->erased_at;
    $this->artisan('donnees:purger')->assertSuccessful();

    expect($partant->refresh()->name)->toBe('Compte fermé')->and($partant->email)->not->toContain($adresse)->and($partant->password)->toBeNull()
        ->and($partant->erased_at->equalTo($efface))->toBeTrue()
        ->and($equipier->refresh()->granted_by)->toBe($partant->id)->and($equipier->granted_at->equalTo($accorde))->toBeTrue()
        ->and($equipier->status)->toBe(StatutMandat::Actif)->and($recue->refresh()->email)->not->toBe($adresse);
    foreach (['users', 'school_invitations', 'activity_log', 'sessions', 'password_reset_tokens', 'failed_jobs'] as $table) {
        $reste = DB::table($table)->get()->toJson(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        expect($reste)->not->toContain($adresse)->and($reste)->not->toContain($nom);
    }
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.utilisateurs.index'))->assertDontSee($adresse)->assertDontSee($nom);
    $this->get(route('admin.utilisateurs.voir', $partant))->assertOk()->assertSeeText('Compte fermé par la personne')->assertDontSee($adresse)->assertDontSee($nom);
    $this->post(route('logout'));
    $this->post(route('login'), ['email' => $adresse, 'password' => 'password']);
    $this->assertGuest();
    // L'adresse redevient libre : la personne peut revenir avec un compte neuf.
    expect(User::factory()->create(['email' => $adresse])->exists)->toBeTrue();
});

test('la seule direction d’une école choisit d’abord qui prend la suite, même par une adresse directe', function () {
    $site = Campus::factory()->publiee()->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $this->actingAs($direction->user)->get(route('mon-compte.fermer'))->assertOk()->assertSeeText('Qui prend la suite')->assertSeeText($site->institution->name)
        ->assertSeeText('Demander mon remplacement')->assertDontSee('name="mot_de_passe"', false);
    ($this->fermer)($direction->user)->assertRedirect(route('mon-compte.fermer'));
    expect($direction->user->refresh()->closed_at)->toBeNull()->and($direction->refresh()->status)->toBe(StatutMandat::Actif);
    $this->post(route('aide.ouvrir'), ['motif' => 'depart', 'mandat' => $direction->id, 'accord' => 'on'])->assertSessionHasNoErrors();

    SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $this->get(route('mon-compte.fermer'))->assertDontSeeText('Qui prend la suite');
    ($this->fermer)($direction->user)->assertRedirect(route('compte.ferme'));
    expect(SchoolMembership::query()->open()->where('institution_id', $site->institution_id)->count())->toBe(1);
});

test('un relais et l’équipe NTanova règlent leur travail avant de fermer', function (string $role, string $phrase) {
    $personne = agentInterne($role);
    $this->actingAs($personne)->get(route('mon-compte.fermer'))->assertOk()->assertSeeText($phrase)->assertDontSee('name="mot_de_passe"', false);
    ($this->fermer)($personne)->assertRedirect(route('mon-compte.fermer'));
    expect($personne->refresh()->closed_at)->toBeNull();
})->with([['relais', 'vos relevés et vos paiements'], ['assistance', 'l’équipe NTanova']]);

test('le relais qui veut partir arrive sur une demande suivie, déjà choisie, et la retrouve dans son compte', function () {
    $relais = agentInterne('relais');
    $demander = route('aide.index', ['motif' => 'fermeture']);
    $this->actingAs($relais)->get(route('mon-compte.fermer'))->assertOk()->assertSee($demander, false)->assertSeeText('Demander la fermeture de mon compte')
        ->assertDontSeeText('Écrire à NTanova');
    $this->get($demander)->assertOk()->assertSee('<option value="fermeture" selected>', false);
    $this->get(route('aide.index'))->assertDontSee(' selected>', false);
    $this->post(route('aide.ouvrir'), ['motif' => 'fermeture', 'accord' => 'on'])->assertSessionHasNoErrors();
    expect(AccessCase::query()->sole())->topic->toBe('fermeture')->user_id->toBe($relais->id);
});

test('un compte qui se connecte avec Google ferme sans mot de passe, et personne ne ferme celui d’un autre', function () {
    $compte = User::factory()->create(['password' => null, 'google_subject' => 'google-fictif']);
    $autre = User::factory()->create();
    $this->post(route('mon-compte.fermer.confirmer'), ['confirmation' => 1])->assertRedirect(route('login'));
    $this->actingAs($compte)->get(route('mon-compte.fermer'))->assertDontSee('name="mot_de_passe"', false);
    $this->post(route('mon-compte.fermer.confirmer'), ['confirmation' => 1, 'compte' => $autre->id])->assertRedirect(route('compte.ferme'));
    expect($autre->refresh()->closed_at)->toBeNull();
    $this->actingAs($autre)->get(route('compte.ferme'))->assertRedirect(route('mon-compte'));
});

test('l’effacement attend la dernière seconde du trentième jour, et ne touche que le compte échu', function () {
    $this->freezeSecond();
    [$parti, $revenu, $plusTard, $ouvert] = User::factory()->count(4)->create()->all();
    ($this->fermer)($parti);
    ($this->fermer)($revenu);
    $echeance = now()->addDays(FermerCompte::JOURS);
    $this->travel(1)->seconds();
    ($this->fermer)($plusTard);
    $lire = fn (User $qui) => (array) DB::table('users')->find($qui->id);
    $avant = array_map($lire, [$parti, $plusTard, $ouvert]);

    // Une seconde avant : rien n'est parti, et la personne peut encore revenir.
    $this->travelTo($echeance->copy()->subSecond());
    $this->artisan('donnees:purger')->assertSuccessful();
    expect(array_map($lire, [$parti, $plusTard, $ouvert]))->toBe($avant);
    $this->actingAs($revenu->refresh())->post(route('compte.rouvrir'))->assertRedirect(route('mon-compte'));
    $rouvert = $lire($revenu);

    $this->travelTo($echeance);
    $this->artisan('donnees:purger')->assertSuccessful();
    expect($parti->refresh())->name->toBe(FermerCompte::NOM_EFFACE)->erased_at->not->toBeNull()
        ->and(array_map($lire, [$plusTard, $ouvert]))->toBe([$avant[1], $avant[2]])->and($lire($revenu))->toBe($rouvert);
    // Plus de retour possible, même depuis une page restée ouverte.
    $this->actingAs($parti)->post(route('compte.rouvrir'))->assertConflict();
});

test('un élève et un parent qui partent ne retirent rien au dossier de l’école', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien] = inscriptionFictive();
    $prof = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->create(['permissions' => ['saisir', 'publier']]);
    AcademicResult::factory()->for($prof, 'auteur')->for($annee, 'inscription')->publie()->create(['score' => '14']);
    AcademicDocument::factory()->for($annee, 'inscription')->create();
    $famille = AcademicLink::factory()->verifie($annee, $dir)->create(['kind' => 'famille']);
    $dossier = fn () => array_map(fn (string $table) => DB::table($table)->orderBy('id')->get()->toJson(), ['student_records', 'enrollments', 'academic_results', 'academic_documents']);
    $avant = $dossier();
    foreach ([$eleve, $famille->user] as $partant) {
        ($this->fermer)($partant)->assertRedirect(route('compte.ferme'));
    }
    $this->travel(FermerCompte::JOURS)->days();
    $this->artisan('donnees:purger')->assertSuccessful();
    expect($dossier())->toBe($avant)->and($eleve->refresh()->name)->toBe(FermerCompte::NOM_EFFACE)
        ->and(AcademicLink::query()->whereKey([$lien->id, $famille->id])->whereIn('status', AcademicLink::OUVERTS)->exists())->toBeFalse();
    $this->actingAs($dir->user)->get(route('scolarite.gestion', [$dir, $site]))->assertOk()->assertSee($annee->dossier->alias);
});

test('aucune invitation ne garde l’adresse effacée : échue, elle part avec le compte ; encore valable, au passage qui suit sa fin', function () {
    $site = Campus::factory()->publiee()->create();
    [$partant, $autre] = User::factory()->count(2)->create()->all();
    $adresse = $partant->email;
    // Acceptée sous une adresse que la personne a changée depuis.
    $acceptee = SchoolInvitation::factory()->gestionnaire(Campus::factory()->create())->acceptee($partant)->create(['email' => 'avant@essai.test']);
    ($this->fermer)($partant)->assertRedirect(route('compte.ferme'));
    $echeance = now()->addDays(FermerCompte::JOURS);
    $inviter = fn (Campus $ou, array $champs) => SchoolInvitation::factory()->gestionnaire($ou)->create($champs + ['email' => $adresse]);
    $hier = $echeance->copy()->subDay();
    $demain = $echeance->copy()->addDay();
    // Personne n'a marqué ces trois-là « expirées ». Les deux premières visent le même lieu.
    $echues = [$inviter($site, ['expires_at' => $hier]), $inviter($site, ['expires_at' => $hier, 'email' => 'ancienne@essai.test', 'recipient_id' => $partant->id])];
    $voisine = $inviter($site, ['expires_at' => $hier, 'email' => $autre->email, 'recipient_id' => $autre->id]);
    $valables = [$inviter(Campus::factory()->create(), ['expires_at' => $demain, 'recipient_id' => $partant->id]), $inviter(Campus::factory()->create(), ['expires_at' => $demain])];
    $emails = fn (array $invitations) => array_map(fn (SchoolInvitation $une) => $une->refresh()->email, $invitations);

    $this->travelTo($echeance);
    $this->artisan('donnees:purger')->assertSuccessful();
    $sansNom = $partant->refresh()->email;
    expect($sansNom)->not->toBe($adresse)->and($emails([...$echues, $acceptee]))->toBe([$sansNom, $sansNom, $sansNom])
        ->and($echues[0]->status)->toBe(StatutInvitation::Expiree)->and($emails($valables))->toBe([$adresse, $adresse])
        ->and($valables[0]->status)->toBe(StatutInvitation::EnAttente);

    // Le compte est déjà effacé : le passage suivant retrouve quand même ces invitations, et le courrier resté en échec.
    courrierEnEchec($adresse);
    $this->travelTo($demain);
    $this->artisan('donnees:purger')->assertSuccessful();
    expect($emails($valables))->toBe([$sansNom, $sansNom])->and($emails([$voisine]))->toBe([$autre->email])
        ->and(DB::table('school_invitations')->get()->toJson(JSON_UNESCAPED_SLASHES))->not->toContain($adresse)->not->toContain('@essai.test')
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

test('un courrier en échec n’est effacé que pour l’adresse entière, jamais pour une adresse qui la contient', function () {
    $partant = User::factory()->create(['email' => 'ana@essai.test']);
    $gardes = array_map(courrierEnEchec(...), ['mariana@essai.test', 'lou.ana@essai.test', 'lou+ana@essai.test', 'ana@essai.test.cg', 'ana@essai.tests', 'éana@essai.test']);
    courrierEnEchec('ana@essai.test');
    courrierEnEchec('Ana@Essai.test');
    courrierEnEchec("Écrire à\nana@essai.test.");
    ($this->fermer)($partant)->assertRedirect(route('compte.ferme'));
    $this->travel(FermerCompte::JOURS)->days();
    $this->artisan('donnees:purger')->assertSuccessful();
    expect(DB::table('failed_jobs')->orderBy('id')->pluck('id')->all())->toBe($gardes);
});
