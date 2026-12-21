<?php

use App\Actions\Mandats\QuitterEcole;
use App\Actions\Scolarite\GererInscription;
use App\Enums\RoleEcole;
use App\Models\AcademicDocument;
use App\Models\AcademicLink;
use App\Models\ArchiveCorrection;
use App\Models\ArchiveGrant;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\DatesScolaires;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

function autorisationFictive(int $jours = 8): array
{
    return ['confirmation' => '1', 'fin' => now('Africa/Brazzaville')->addDays($jours)->toDateString()];
}

test('la clôture termine l’espace étudiant courant, le cours et l’autre établissement restent indépendants', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $annee,'lien' => $lien,'etudiant' => $eleve] = inscriptionFictive();
    $autre = inscriptionFictive(Campus::factory()->create(), $eleve);
    $cours = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->for($eleve)->create();
    $doc = AcademicDocument::factory()->for($annee, 'inscription')->create(['title' => 'Relevé de première année', 'body' => 'Contenu confidentiel initial']);
    $prive = AcademicDocument::factory()->for($annee, 'inscription')->create(['title' => 'Deuxième document']);
    $pret = route('archives.accorder', [$dir, $site, $lien, $doc]);
    $gestion = route('archives.gestion', [$dir, $site]);
    $ancien = route('scolarite.document', [$lien, $doc]);
    $archives = route('archives.voir', $site->institution);
    $choix = route('ecole.choisir', $site->institution);
    $this->actingAs($eleve)->get($ancien)->assertOk();
    $this->get(route('archives.suivi'))->assertNotFound();
    $this->actingAs($dir->user)->get($gestion)->assertNotFound();
    $this->post($pret, autorisationFictive())->assertNotFound();
    activerEssaiScolaire('archives');
    $this->get($gestion)->assertOk()->assertDontSee($eleve->email);
    $this->post($pret, autorisationFictive())->assertNotFound();
    $this->post(route('scolarite.clore', [$dir, $site, $annee]), ['confirmation' => 1])->assertSessionHasNoErrors();
    $this->actingAs($eleve)->get($ancien)->assertNotFound();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    $this->get($archives)->assertNotFound();
    $this->get($choix)->assertRedirect(route('enseignement.cours', $cours));
    $this->get(route('enseignement.cours', $cours))->assertSee('Professeur')->assertDontSee('Ancien étudiant');
    $this->get(route('enseignement.cours', $cours))->assertOk();
    $this->get(route('scolarite.etudiant', $autre['lien']))->assertOk();
    $this->actingAs($dir->user)->get(route('ecole.page.espace', $site->public_number))->assertSee($gestion);
    $this->get($gestion)->assertSee($eleve->email)->assertSee($doc->title)->assertDontSee($doc->body);
    $this->post($pret, ['confirmation' => 1])->assertSessionHasErrors('fin');
    $this->post($pret, autorisationFictive(0))->assertSessionHasErrors('fin');
    foreach ([1, 2] as $i) {
        $this->post($pret, autorisationFictive())->assertRedirect()->assertSessionHasNoErrors();
    }
    $this->post($pret, autorisationFictive(10))->assertSessionHasErrors('fin');
    $acces = ArchiveGrant::sole();
    $fichier = route('archives.document', $acces);
    $this->actingAs($eleve)->get($choix)->assertSee('Ancien étudiant')->assertSee($archives);
    $this->get($archives)->assertOk()->assertSee($doc->title)->assertDontSee($prive->title)->assertDontSee($annee->groupe->label);
    $this->get($fichier)->assertOk()->assertSee($doc->body)->assertHeader('content-type', 'text/plain; charset=UTF-8');
    $this->get(route('archives.document', $prive->id))->assertNotFound();
    $this->get($ancien)->assertNotFound();
    $this->actingAs(User::factory()->create())->get($fichier)->assertNotFound();
    $this->post(route('archives.demander', $acces), ['motif' => 'Autre compte'])->assertNotFound();
    $this->actingAs($dir->user)->get($fichier)->assertNotFound();
    $this->post(route('archives.retirer', [$dir, $site, $acces]), ['confirmation' => 'on'])->assertSessionHasNoErrors();
    $this->actingAs($eleve)->get($fichier)->assertNotFound();
    $this->get($archives)->assertNotFound();
    $this->get(route('enseignement.cours', $cours))->assertOk();
    expect($annee->fresh()->closed_at)->not->toBeNull()->and($doc->fresh()->withdrawn_at)->toBeNull()->and(AcademicDocument::count())->toBe(2);
});

test('la date ferme l’inscription puis l’archive à la seconde prévue et la nouvelle année ne ressuscite aucun lien', function () {
    activerEssaiScolaire('archives');
    ['site' => $site,'direction' => $dir,'inscription' => $annee,'lien' => $lien,'etudiant' => $eleve] = inscriptionFictive();
    $nord = Campus::factory()->for($site->institution)->create(['label' => 'Nord']);
    $autre = SchoolMembership::factory()->directeurDuSite($nord)->create();
    $doc = AcademicDocument::factory()->for($annee, 'inscription')->create();
    $url = route('scolarite.document', [$lien, $doc]);
    $this->actingAs($eleve)->get($url)->assertOk();
    $this->travelTo($annee->fresh()->ends_at);
    $this->get($url)->assertNotFound();
    $this->actingAs($dir->user)->post(route('archives.accorder', [$dir, $site, $lien, $doc]), autorisationFictive())->assertSessionHasNoErrors();
    $archive = ArchiveGrant::sole();
    $lecture = route('archives.document', $archive);
    $this->actingAs($eleve)->get($lecture)->assertOk();
    $this->post(route('archives.demander', $archive), ['motif' => 'Vérification fictive'])->assertRedirect()->assertSessionHasNoErrors();
    $demande = ArchiveCorrection::sole();
    $nouvelle = app(GererInscription::class)->inscrire($autre->user, $autre->id, $nord->id, [
        'reference' => $annee->dossier->reference, 'alias' => $annee->dossier->alias, 'reinscription' => 1,
        'annee' => now()->year.'-'.now()->addYear()->year, 'formation' => 'Lettres', 'groupe' => 'Deuxième année',
        'debut' => now()->subDay()->toDateString(), 'fin' => now()->addMonths(6)->toDateString(),
    ]);
    $nouveauLien = AcademicLink::factory()->for($eleve)->verifie($nouvelle, $autre)->create();
    $this->get(route('ecole.choisir', $site->institution))->assertSee('Ancien étudiant')->assertSee('Deuxième année')->assertDontSee($annee->groupe->label);
    $this->get(route('scolarite.document', [$nouveauLien, $doc]))->assertNotFound();
    $this->get(route('scolarite.etudiant', $nouveauLien))->assertOk();
    $this->travelTo($archive->expires_at->copy()->subSecond());
    $this->get($lecture)->assertOk();
    $this->travel(1)->seconds();
    $this->get($lecture)->assertNotFound();
    $this->get(route('archives.voir', $site->institution))->assertNotFound();
    $this->post(route('archives.demander', $archive), ['motif' => 'Trop tard'])->assertNotFound();
    $this->actingAs($dir->user)->post(route('archives.repondre', [$dir, $site, $demande]), ['confirmation' => 1, 'decision' => 'contact'])->assertSessionHasNoErrors();
    $this->actingAs($eleve)->get(route('archives.suivi'))->assertSee('vérification complémentaire')->assertDontSee($doc->title);
    $this->get(route('scolarite.etudiant', $nouveauLien))->assertOk();
    $this->get($url)->assertNotFound();
    expect($annee->student_record_id)->toBe($nouvelle->student_record_id)->and($archive->expires_at->eq(DatesScolaires::aMinuit($archive->expires_at->copy()->timezone('Africa/Brazzaville')->toDateString())))->toBeTrue();
});

test('un remplacement exige une nouvelle décision sur le même bénéficiaire et la même inscription', function () {
    activerEssaiScolaire('archives');
    $accord = ArchiveGrant::factory()->create();
    $lien = $accord->lien;
    $site = $lien->campus;
    $dir = $lien->mandat;
    $compte = $lien->user;
    $corriger = route('archives.demander', $accord);
    $this->actingAs($compte);
    foreach ([1, 2] as $i) {
        $this->post($corriger, ['motif' => 'Erreur fictive à examiner'])->assertRedirect()->assertSessionHasNoErrors();
    }
    $demande = ArchiveCorrection::sole();
    $autre = ArchiveGrant::factory()->create();
    $version = AcademicDocument::factory()->for($accord->inscription, 'inscription')->create(['title' => 'Nouvelle version']);
    $this->actingAs($dir->user);
    $decision = route('archives.repondre', [$dir, $site, $demande]);
    $champs = ['confirmation' => 1, 'decision' => 'remplace'];
    $this->post($decision, $champs)->assertSessionHasErrors('autorisation');
    $this->post($decision, [...$champs, 'autorisation' => $autre->id])->assertNotFound();
    $this->post($decision, [...$champs, 'autorisation' => $accord->id])->assertNotFound();
    $this->post(route('archives.accorder', [$dir, $site, $lien, $autre->document]), autorisationFictive())->assertNotFound();
    $this->post(route('archives.accorder', [$dir, $site, $lien, $version]), autorisationFictive())->assertSessionHasNoErrors();
    $nouvelle = ArchiveGrant::where('academic_document_id', $version->id)->sole();
    $this->get(route('archives.gestion', [$dir, $site]))->assertSee($demande->reason)->assertSee($nouvelle->id)->assertDontSee($autre->user->email);
    $this->post($decision, [...$champs, 'autorisation' => $nouvelle->id])->assertRedirect()->assertSessionHasNoErrors();
    $this->post($decision, [...$champs, 'decision' => 'maintenu'])->assertConflict();
    $this->actingAs($compte)->get(route('archives.document', $accord))->assertNotFound();
    $this->get(route('archives.document', $nouvelle))->assertOk()->assertSee($version->title);
    $this->get(route('archives.suivi'))->assertSee('autorisé un autre document')->assertDontSee($version->title);
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    expect($demande->fresh()->replacement_grant_id)->toBe($nouvelle->id)
        ->and($lien->fresh()->status)->toBe('termine')->and($accord->document->fresh()->withdrawn_at)->toBeNull()
        ->and(Activity::all()->toJson())->not->toContain($demande->reason)
        ->and(DB::table('archive_corrections')->value('reason'))->not->toContain($demande->reason);
});

test('la délégation aux archives est distincte du dossier et le retrait du document s’applique sans délai', function () {
    activerEssaiScolaire('archives');
    $accord = ArchiveGrant::factory()->create();
    $site = $accord->lien->campus;
    $direction = $accord->lien->mandat;
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id, 'permissions' => ['dossier.documents']]);
    $agent = SchoolMembership::factory()->gestionnaire($site)->create(['role' => RoleEcole::Personnel, 'school_function_id' => $fonction->id]);
    $gestion = route('archives.gestion', [$agent, $site]);
    $this->actingAs($agent->user)->get($gestion)->assertNotFound();
    $this->get(route('ecole.espace', $agent))->assertDontSee('Accès aux archives');
    $fonction->forceFill(['permissions' => ['dossier.archives']])->save();
    $this->get(route('ecole.espace', $agent))->assertSee($gestion)->assertDontSee('Dossiers et inscriptions');
    $this->get($gestion)->assertSee($accord->document->title)->assertDontSee($accord->document->body);
    $this->get(route('scolarite.gestion', [$agent, $site]))->assertNotFound();
    $lien = route('archives.document', $accord);
    $this->actingAs($accord->user)->get($lien)->assertOk();
    $this->actingAs($direction->user)->post(route('scolarite.retirerDocument', [$direction, $site, $accord->document]))->assertSessionHasNoErrors();
    $this->actingAs($accord->user)->get($lien)->assertNotFound();
    expect($accord->fresh()->revoked_at)->not->toBeNull()->and($accord->document->fresh()->withdrawn_at)->not->toBeNull();
});

test('un ancien étudiant peut quitter entièrement l’école sans supprimer son compte ou les archives', function () {
    activerEssaiScolaire('archives');
    $accord = ArchiveGrant::factory()->create();
    $site = $accord->lien->campus;
    $compte = $accord->user;
    $preuve = app(QuitterEcole::class)->handle($compte, $site->institution_id, null)['preuve'];
    $this->actingAs($compte)->get(route('acces.index'))->assertSee('Mes archives');
    $this->get(route('acces.consequences', $site->institution))->assertSee($accord->document->title);
    $this->post(route('acces.quitter', $site->institution), ['confirmation' => 1, 'preuve' => $preuve])->assertSessionHasNoErrors();
    $this->get(route('mon-compte'))->assertOk()->assertDontSee($site->institution->name);
    $this->get(route('archives.document', $accord))->assertNotFound();
    expect(Enrollment::count())->toBe(1)->and(AcademicDocument::count())->toBe(1)->and($accord->fresh()->revoked_at)->not->toBeNull();
});
