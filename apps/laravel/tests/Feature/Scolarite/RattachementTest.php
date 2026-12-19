<?php

use App\Actions\Mandats\QuitterEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Actions\Pages\ChangerPublication;
use App\Actions\Scolarite\InstruireRattachement;
use App\Enums\RoleEcole;
use App\Models\AcademicDocument;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\ArchiveGrant;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\StudentRecord;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\ServicesScolaires;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

function nouvelleInscription(array $remplacer = []): array
{
    return [...['reference' => 'ETU-001', 'alias' => 'Alex Fictif', 'annee' => now()->year.'-'.now()->addYear()->year, 'formation' => 'Lettres', 'groupe' => 'A',
        'debut' => now()->subMonth()->toDateString(), 'fin' => now()->addMonths(3)->toDateString(), 'fictif' => '1'], ...$remplacer];
}

function verifierLien(Enrollment $inscription, array $options = []): array
{
    return [...['inscription' => $inscription->id, 'methode' => 'dossier_appel', 'verification' => 1, 'geste' => 'accepter', 'revision' => 1], ...$options];
}

test('la scolarité est fermée par défaut même avec un lien, et ne peut pas être activée en production', function () {
    ['etudiant' => $etudiant,'lien' => $lien,'direction' => $direction,'site' => $site] = inscriptionFictive();
    expect(ServicesScolaires::actif())->toBeFalse();
    $this->actingAs($etudiant)->get(route('mon-compte'))->assertDontSee('Rejoindre une école')->assertDontSee($site->institution->name);
    $this->get(route('scolarite.demandes'))->assertNotFound();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    $this->actingAs($direction->user)->get(route('ecole.espace', $direction))->assertDontSee('Dossiers et inscriptions');
    $this->post(route('scolarite.inscrire', [$direction, $site]), nouvelleInscription())->assertNotFound();
    activerEssaiScolaire();
    expect(ServicesScolaires::actif())->toBeTrue();
    app()->instance('env', 'production');
    expect(ServicesScolaires::actif())->toBeFalse();
    $this->get(route('scolarite.gestion', [$direction, $site]))->assertNotFound();
});

test('deux homonymes, un dossier sans compte et un lien vérifié par année sans fuite vers l’annuaire', function () {
    activerEssaiScolaire();
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $dir = SchoolMembership::factory()->directeurDuSite($site)->create();
    $gestion = route('scolarite.gestion', [$dir, $site]);
    $this->actingAs($dir->user)->get(route('ecole.espace', $dir))->assertSee($gestion);
    $this->get($gestion)->assertOk()->assertSee('Préparer une inscription');
    $champs = nouvelleInscription();
    $this->post($gestion, $champs)->assertSessionHasNoErrors();
    $this->post($gestion, nouvelleInscription(['reference' => 'ETU-002']))->assertSessionHasNoErrors();
    $this->assertDatabaseCount('student_records', 2);
    $this->assertDatabaseCount('academic_groups', 1);
    $this->assertDatabaseCount('academic_links', 0);
    $inscription = Enrollment::orderBy('id')->firstOrFail();
    $autre = Enrollment::orderByDesc('id')->firstOrFail();
    $alice = User::factory()->create(['name' => 'Alex Fictif']);
    $alex = User::factory()->create(['name' => 'Alex Fictif']);
    $this->actingAs($alice)->get(route('scolarite.demandes'))->assertSee('Centre')->assertDontSee('ETU-001')->assertDontSee('ETU-002');
    $demande = ['site' => $site->id, 'annee' => $champs['annee'], 'reference' => 'ETU-001', 'fictif' => '1'];
    foreach ([1, 2] as $i) {
        $this->post(route('scolarite.demander'), $demande)->assertRedirect()->assertSessionHasNoErrors();
    }
    $lien = AcademicLink::sole();
    $espace = route('scolarite.etudiant', $lien);
    $this->get($espace)->assertNotFound();
    $this->actingAs($alex)->get(route('scolarite.demandes'))->assertDontSee($lien->reference);
    $this->post(route('scolarite.demander'), [...$demande, 'reference' => 'ETU-002'])->assertRedirect()->assertSessionHasNoErrors();
    $second = AcademicLink::where('user_id', $alex->id)->sole();
    $decision = route('scolarite.traiter', [$dir, $site, $lien]);
    $this->actingAs($dir->user)->get($gestion)->assertOk()->assertSee($alice->email);
    $this->post($decision, verifierLien($autre))->assertNotFound();
    $this->post($decision, verifierLien($inscription, ['verification' => null]))->assertSessionHasErrors('verification');
    $this->post($decision, verifierLien($inscription, ['methode' => 'matricule']))->assertSessionHasErrors('verification');
    $this->post($decision, verifierLien($inscription))->assertSessionHasNoErrors();
    $this->post($decision, verifierLien($inscription))->assertConflict();
    $this->post(route('scolarite.traiter', [$dir, $site, $second]), verifierLien($autre))->assertRedirect()->assertSessionHasNoErrors();
    $this->post(route('scolarite.valider', [$dir, $site, $inscription]), ['titre' => 'Attestation 001', 'texte' => 'Contenu confidentiel 001', 'fictif' => 1])->assertRedirect()->assertSessionHasNoErrors();
    $document = AcademicDocument::sole();
    $autreDoc = AcademicDocument::factory()->for($autre, 'inscription')->create(['title' => 'Document 002']);
    $this->actingAs($alice)->get(route('mon-compte'))->assertSee($site->institution->name);
    $this->get(route('ecole.choisir', $site->institution))->assertSee('Étudiant')->assertDontSee('Directeur');
    $this->get($espace)->assertSee('Attestation 001')->assertDontSee('Document 002')->assertDontSee($alex->email);
    $telecharger = route('scolarite.document', [$lien, $document]);
    $this->get($telecharger)->assertDownload('document-fictif.txt')->assertSee('Contenu confidentiel 001');
    $this->get(route('scolarite.document', [$lien, $autreDoc]))->assertNotFound();
    $this->get(route('scolarite.etudiant', $second))->assertNotFound();
    $this->get($gestion)->assertNotFound();
    $this->get(route('horaires.fiche', [$dir, $site]))->assertNotFound();
    $this->actingAs($alex)->get($telecharger)->assertNotFound();
    $this->get(route('scolarite.etudiant', $second))->assertSee('Document 002')->assertDontSee('Attestation 001');
    $this->get('/ecoles/les-palmiers-615932/')->assertDontSee('Alex Fictif')->assertDontSee('ETU-')->assertDontSee('Attestation');
    expect(Activity::where('log_name', 'scolarite')->get()->toJson())->not->toContain('ETU-001', 'Alex Fictif', 'Contenu confidentiel');
    expect(DB::table('academic_documents')->where('id', $document->id)->value('body'))->not->toContain('confidentiel');
    app(ChangerPublication::class)->handle(agentInterne('publication'), $site->id, $site->page_version, 'Retrait de la fiche', true);
    $this->get('/ecoles/les-palmiers-615932/')->assertNotFound();
    $this->actingAs($alice)->get($espace)->assertOk();
    $this->actingAs($dir->user)->get($gestion)->assertOk();
    $this->post(route('scolarite.clore', [$dir, $site, $inscription]), ['confirmation' => 1])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($alice)->get($espace)->assertNotFound();
    $this->get($telecharger)->assertNotFound();
    $this->actingAs($alex)->get(route('scolarite.etudiant', $second))->assertOk();
    $this->assertDatabaseCount('student_records', 2);
    $this->assertDatabaseCount('academic_documents', 2);
});
test('une demande et une invitation pour la même inscription sont rapprochées dans les deux ordres sans autovalidation', function (bool $inviteAvant) {
    activerEssaiScolaire();
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $inscription = Enrollment::factory()->for(AcademicGroup::factory()->for($site), 'groupe')->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $agent = $direction->user;
    $personne = User::factory()->create();
    $action = app(InstruireRattachement::class);
    $demande = fn () => $action->demander($personne, ['site' => $site->id, 'reference' => $inscription->dossier->reference, 'annee' => $inscription->school_year]);
    $inviter = fn () => $action->inviter($agent, $direction->id, $site->id, $inscription->id, ['email' => $personne->email, 'repondre_avant' => now()->addDays(3)->toDateString(), ...verifierLien($inscription)]);
    $a = $inviteAvant ? $inviter() : $demande();
    $b = $inviteAvant ? $demande() : $inviter();
    expect($a->id)->toBe($b->id)->and(AcademicLink::sole()->status)->toBe('invitation');
    $this->actingAs($personne)->get(route('scolarite.etudiant', $a))->assertNotFound();
    $this->get(route('scolarite.demandes'))->assertSee('Accepter le rattachement');
    $this->post(route('scolarite.repondre', $a), ['revision' => $b->refresh()->revision, 'geste' => 'accepter'])->assertSessionHasNoErrors();
    $this->get(route('scolarite.etudiant', $a))->assertOk();
    $this->assertDatabaseCount('academic_links', 1);
    $this->actingAs($agent)->post(route('scolarite.inviter', [$direction, $site, $inscription]), ['email' => $agent->email, 'repondre_avant' => now()->addDays(3)->toDateString(), ...verifierLien($inscription)])->assertForbidden();
})->with([true, false]);

test('des fonctions portant le même intitulé ne donnent ni le même geste ni le site voisin', function () {
    activerEssaiScolaire();
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $autre = Campus::factory()->for($site->institution)->create(['label' => 'Nord']);
    $fonction = SchoolFunction::factory()->create(['name' => 'Secrétariat', 'institution_id' => $site->institution_id, 'campus_id' => $site->id, 'permissions' => ['dossier.preparer']]);
    $poste = SchoolMembership::factory()->gestionnaire($site)->create(['role' => RoleEcole::Personnel, 'school_function_id' => $fonction->id]);
    $this->actingAs($poste->user)->get(route('scolarite.gestion', [$poste, $site]))->assertSee('Préparer une inscription')->assertDontSee('Demandes et rattachements');
    $this->post(route('scolarite.inscrire', [$poste, $autre]), nouvelleInscription())->assertNotFound();
    $this->post(route('scolarite.inscrire', [$poste, $site]), nouvelleInscription())->assertRedirect()->assertSessionHasNoErrors();
    $inscription = Enrollment::sole();
    $item = AcademicLink::factory()->for($site)->create(['reference' => 'ETU-001']);
    $url = route('scolarite.traiter', [$poste, $site, $item]);
    $this->post($url, verifierLien($inscription))->assertNotFound();
    $this->post(route('scolarite.valider', [$poste, $site, $inscription]), ['fictif' => '1', 'titre' => 'Fictif', 'texte' => 'Essai'])->assertNotFound();
    $fonction->forceFill(['permissions' => ['dossier.decider']])->save();
    $this->post($url, verifierLien($inscription))->assertSessionHasNoErrors();
    $this->post(route('scolarite.inscrire', [$poste, $site]), nouvelleInscription(['reference' => 'ETU-003']))->assertNotFound();
    $this->assertDatabaseCount('enrollments', 1);
});

test('la référence seule, une autre année et le silence ne donnent rien, les deux parties peuvent clore le dialogue', function () {
    activerEssaiScolaire();
    ['site' => $site,'direction' => $dir,'inscription' => $annee] = inscriptionFictive();
    $candidat = User::factory()->create();
    $champs = ['site' => $site->id, 'annee' => $annee->school_year, 'reference' => 'ERREUR', 'fictif' => '1'];
    $this->actingAs($candidat)->post(route('scolarite.demander'), $champs)->assertRedirect()->assertSessionHasNoErrors();
    $item = AcademicLink::where('user_id', $candidat->id)->sole();
    $url = route('scolarite.traiter', [$dir, $site, $item]);
    $this->actingAs($dir->user)->post($url, verifierLien($annee))->assertNotFound();
    $this->post($url, ['geste' => 'preciser', 'revision' => 1, 'message' => 'Vérifiez votre référence'])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($candidat)->get(route('scolarite.demandes'))->assertSee('Vérifiez votre référence');
    $this->post(route('scolarite.repondre', $item), ['geste' => 'repondre', 'revision' => 2, 'message' => 'Erreur, je vais refaire la demande'])->assertRedirect()->assertSessionHasNoErrors();
    $this->travel(3)->days();
    $this->get(route('scolarite.etudiant', $item))->assertNotFound();
    $this->actingAs($dir->user)->post($url, ['geste' => 'refuser', 'message' => 'Référence à revoir', 'revision' => 3])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($candidat)->post(route('scolarite.demander'), [...$champs, 'annee' => '2030-2031', 'reference' => $annee->dossier->reference])->assertRedirect()->assertSessionHasNoErrors();
    $autre = AcademicLink::where('user_id', $candidat->id)->where('status', 'demande')->sole();
    $this->actingAs($dir->user)->post(route('scolarite.traiter', [$dir, $site, $autre]), verifierLien($annee))->assertNotFound();
    $this->actingAs($candidat)->post(route('scolarite.repondre', $autre), ['geste' => 'retirer', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();
    $this->post(route('scolarite.demander'), [...$champs, 'reference' => $annee->dossier->reference])->assertRedirect()->assertSessionHasNoErrors();
    $nouvelle = AcademicLink::where('user_id', $candidat->id)->where('status', 'demande')->sole();
    $this->actingAs($dir->user)->post(route('scolarite.traiter', [$dir, $site, $nouvelle]), verifierLien($annee))->assertSessionHasErrors('inscription');
    $this->post(route('scolarite.demander'), $champs)->assertRedirect()->assertSessionHasNoErrors();
    $propre = AcademicLink::where('user_id', $dir->user_id)->sole();
    $this->post(route('scolarite.traiter', [$dir, $site, $propre]), verifierLien($annee))->assertForbidden();
});

test('clôture horaire et départ volontaire ferment les anciens liens sans toucher aux autres écoles ou au dossier', function () {
    activerEssaiScolaire();
    ['site' => $site,'inscription' => $annee,'lien' => $lien,'etudiant' => $personne] = inscriptionFictive();
    $autre = inscriptionFictive(Campus::factory()->create(), $personne);
    $document = AcademicDocument::factory()->for($annee, 'inscription')->create();
    $url = route('scolarite.document', [$lien, $document]);
    $this->actingAs($personne)->get($url)->assertOk();
    $action = app(QuitterEcole::class);
    $impact = $action->handle($personne, $site->institution_id, null);
    $this->get(route('acces.index'))->assertSee($site->institution->name);
    $this->get(route('acces.consequences', $site->institution))->assertSee('Le départ ne radie personne');
    $this->post(route('acces.quitter', $site->institution), ['confirmation' => 1, 'preuve' => $impact['preuve']])->assertRedirect()->assertSessionHasNoErrors();
    $this->get($url)->assertNotFound();
    expect($annee->refresh()->closed_at)->toBeNull()->and(StudentRecord::count())->toBe(2);
    $dest = route('scolarite.etudiant', $autre['lien']);
    $this->get($dest)->assertOk();
    $this->travelTo($autre['inscription']->ends_at);
    $this->get($dest)->assertNotFound();
    $this->get(route('ecole.choisir', $autre['site']->institution))->assertNotFound();
    $this->get(route('mon-compte'))->assertOk();
});

test('le départ du signataire annule ses invitations, y compris pendant une pause, sans retirer le lien accepté', function () {
    activerEssaiScolaire();
    ['site' => $site,'direction' => $dir,'lien' => $lien,'etudiant' => $eleve,'inscription' => $premiere] = inscriptionFictive();
    $annee = Enrollment::factory()->for($premiere->groupe, 'groupe')->create();
    $invite = User::factory()->create();
    $autre = app(InstruireRattachement::class)->inviter($dir->user, $dir->id, $site->id, $annee->id, ['email' => $invite->email, 'repondre_avant' => now()->addDays(3)->toDateString(), ...verifierLien($annee)]);
    config(['scolarite.fictif' => false]);
    app(RetirerMandat::class)->handle($dir, 'Départ fictif', $dir->user);
    activerEssaiScolaire();
    $this->actingAs($invite)->post(route('scolarite.repondre', $autre), ['geste' => 'accepter', 'revision' => 1])->assertConflict();
    expect($autre->fresh()->status)->toBe('retire');
    $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertOk();
});

test('la date limite de réponse est distincte de la fin de scolarité et une invitation échue ne bloque pas une nouvelle demande', function () {
    activerEssaiScolaire();
    ['site' => $site,'direction' => $dir,'inscription' => $premiere] = inscriptionFictive();
    $annee = Enrollment::factory()->for($premiere->groupe, 'groupe')->create();
    $eleve = User::factory()->create();
    $url = route('scolarite.inviter', [$dir, $site, $annee]);
    $champs = ['email' => $eleve->email, ...verifierLien($annee)];
    $this->actingAs($dir->user)->post($url, $champs)->assertSessionHasErrors('repondre_avant');
    $this->post($url, [...$champs, 'repondre_avant' => $annee->ends_at->copy()->addWeek()->toDateString()])->assertSessionHasErrors('repondre_avant');
    $limite = now('Africa/Brazzaville')->addDays(3)->startOfDay();
    $this->post($url, [...$champs, 'repondre_avant' => $limite->toDateString()])->assertSessionHasNoErrors();
    $lien = AcademicLink::where('user_id', $eleve->id)->sole();
    $this->actingAs($eleve)->get(route('scolarite.demandes'))->assertSee('Accepter le rattachement');
    $this->travelTo($limite->utc());
    $this->get(route('scolarite.demandes'))->assertSee('Invitation échue')->assertDontSee('Accepter le rattachement');
    $this->post(route('scolarite.repondre', $lien), ['geste' => 'accepter', 'revision' => 1])->assertConflict();
    $this->post(route('scolarite.demander'), ['site' => $site->id, 'annee' => $annee->school_year, 'reference' => $annee->dossier->reference, 'fictif' => '1'])->assertSessionHasNoErrors();
    expect($lien->fresh()->status)->toBe('retire')->and(AcademicLink::where('user_id', $eleve->id)->where('status', 'demande')->count())->toBe(1);
});

test('un départ complet pendant la pause des essais ne laisse aucun accès réapparaître à leur réactivation', function () {
    activerEssaiScolaire();
    ['site' => $site, 'etudiant' => $personne, 'lien' => $lien] = inscriptionFictive();
    SchoolMembership::factory()->gestionnaire($site)->for($personne)->create();
    config(['scolarite.fictif' => false]);
    $preuve = app(QuitterEcole::class)->handle($personne, $site->institution_id, null)['preuve'];
    $this->actingAs($personne)->get(route('acces.consequences', $site->institution))->assertDontSee($lien->reference);
    $this->post(route('acces.quitter', $site->institution), ['confirmation' => 1, 'preuve' => $preuve])->assertRedirect()->assertSessionHasNoErrors();
    activerEssaiScolaire();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    $this->get(route('mon-compte'))->assertDontSee($site->institution->name);
});

test('le départ ferme les quatre sortes d’accès scolaires, ne détaille que les essais ouverts et sa preuve couvre aussi ceux en pause', function () {
    activerEssaiScolaire('professeur', 'archives', 'famille');
    ['site' => $site, 'direction' => $direction, 'inscription' => $inscription, 'etudiant' => $personne, 'lien' => $lien] = inscriptionFictive();
    SchoolMembership::factory()->gestionnaire($site)->for($personne)->create();
    $groupe = $inscription->groupe;
    $cours = TeachingAssignment::factory()->for($groupe, 'groupe')->for($direction, 'mandat')->for($personne)->create(['subject' => 'Écriture secrète']);
    $ancien = AcademicLink::factory()->for($personne)->verifie(Enrollment::factory()->for($groupe, 'groupe')->create(['closed_at' => now()]), $direction)
        ->create(['status' => 'termine', 'revoked_at' => now()]);
    $archive = ArchiveGrant::factory()->create(['academic_link_id' => $ancien->id]);
    $famille = AcademicLink::factory()->for($personne)->verifie(Enrollment::factory()->for($groupe, 'groupe')->create(), $direction)->create(['kind' => 'famille']);
    $details = [$lien->reference, $cours->subject, $archive->document->title, $famille->reference];
    $consequences = route('acces.consequences', $site->institution);
    $quitter = route('acces.quitter', $site->institution);
    $this->actingAs($personne);

    config(['scolarite.fictif' => false]);
    $page = $this->get($consequences)->assertOk()->assertDontSee($details)->assertSee('Ils ne sont pas détaillés ici');
    $preuve = $page->viewData('preuve');
    config(['scolarite.fictif' => true, 'scolarite.professeur' => false, 'scolarite.archives' => false, 'scolarite.famille' => false]);
    $this->get($consequences)->assertSee($lien->reference)->assertDontSee(array_slice($details, 1))->assertSee('Ils ne sont pas détaillés ici');
    activerEssaiScolaire('professeur', 'archives', 'famille');
    $this->get($consequences)->assertSee($details)->assertDontSee('Ils ne sont pas détaillés ici');
    expect($this->get($consequences)->viewData('preuve'))->toBe($preuve);

    config(['scolarite.fictif' => false]);
    $nouveau = TeachingAssignment::factory()->for($groupe, 'groupe')->for($direction, 'mandat')->for($personne)->create(['subject' => 'Histoire']);
    $this->post($quitter, ['confirmation' => 1, 'preuve' => $preuve])->assertConflict();
    expect($nouveau->fresh()->revoked_at)->toBeNull()->and($lien->fresh()->status)->toBe('actif');
    $preuve = $this->get($consequences)->viewData('preuve');
    $this->post($quitter, ['confirmation' => 1, 'preuve' => $preuve])->assertRedirect()->assertSessionHasNoErrors();

    activerEssaiScolaire('professeur', 'archives', 'famille');
    expect($lien->fresh()->status)->toBe('retire')->and($famille->fresh()->status)->toBe('retire')
        ->and($cours->fresh()->revoked_at)->not->toBeNull()->and($nouveau->fresh()->revoked_at)->not->toBeNull()->and($archive->fresh()->revoked_at)->not->toBeNull();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    $this->get(route('enseignement.cours', $cours))->assertNotFound();
    $this->get(route('archives.document', $archive))->assertNotFound();
    $this->get(route('mon-compte'))->assertDontSee($site->institution->name);
});
