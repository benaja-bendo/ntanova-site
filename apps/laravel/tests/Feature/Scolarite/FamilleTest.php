<?php

use App\Actions\Scolarite\InstruireRattachement;
use App\Enums\RoleEcole;
use App\Models\AcademicDocument;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\ArchiveCorrection;
use App\Models\ArchiveGrant;
use App\Models\AttendanceRecord;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\FamilyAuthorization;
use App\Models\ResultCorrection;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\DatesScolaires;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

function demandeFamille(Enrollment $inscription): array
{
    return ['site' => $inscription->campus_id, 'annee' => $inscription->school_year, 'reference' => $inscription->dossier->reference, 'fictif' => '1'];
}

function autorisationFamille(Enrollment $inscription, array $options = []): array
{
    $jour = now('Africa/Brazzaville')->startOfDay();

    return [...['geste' => 'accepter', 'revision' => 1, 'inscription' => $inscription->id, 'methode' => 'dossier_appel',
        'verification' => '1', 'representation' => '1', 'debut' => $jour->toDateString(),
        'reexamen' => $jour->copy()->addWeeks(2)->toDateString(), 'fin' => $jour->copy()->addMonth()->toDateString(),
        'droits' => ['resultats']], ...$options];
}

function situationFamille(?Campus $site = null): array
{
    $donnees = inscriptionFictive($site);
    $annee = $donnees['inscription'];
    $doc = AcademicDocument::factory()->for($annee, 'inscription')->create(['title' => 'Document '.substr($annee->id, -8)]);
    $confidentiel = AcademicDocument::factory()->for($annee, 'inscription')->create(['title' => 'Document interne']);
    $cours = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($donnees['direction'], 'mandat')
        ->create(['permissions' => ['appel', 'saisir', 'publier']]);
    $note = AcademicResult::factory()->for($cours, 'auteur')->for($annee, 'inscription')->publie()->create(['score' => '16']);
    $appel = AttendanceRecord::factory()->for($cours, 'cours')->for($annee, 'inscription')->create();

    return [...$donnees, ...compact('doc', 'confidentiel', 'cours', 'note', 'appel')];
}

function demanderFamille(User $compte, Enrollment $annee): AcademicLink
{
    return app(InstruireRattachement::class)->demander($compte, demandeFamille($annee), 'famille');
}

test('la famille reste fermée et ne peut pas emprunter la voie réservée aux étudiants', function () {
    activerEssaiScolaire('professeur');
    ['direction' => $dir,'site' => $site,'inscription' => $annee] = inscriptionFictive();
    $parent = User::factory()->create();
    $this->actingAs($parent)->get(route('mon-compte'))->assertDontSee('Suivre un enfant');
    $this->get(route('famille.demandes'))->assertNotFound();
    $this->post(route('famille.demander'), demandeFamille($annee))->assertNotFound();
    activerEssaiScolaire('famille');
    $this->get(route('mon-compte'))->assertSee('Suivre un enfant');
    $this->get(route('famille.demandes'))->assertDontSee($annee->dossier->alias);
    $this->post(route('famille.demander'), demandeFamille($annee))->assertRedirect()->assertSessionHasNoErrors();
    $lien = AcademicLink::where('kind', 'famille')->sole();
    $url = route('famille.enfant', $lien);
    $this->get($url)->assertNotFound();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    $this->post(route('scolarite.repondre', $lien), ['geste' => 'retirer', 'revision' => 1])->assertNotFound();
    $champs = autorisationFamille($annee);
    $decision = route('famille.traiter', [$dir, $site, $lien]);
    $this->actingAs($dir->user)->post(route('scolarite.traiter', [$dir, $site, $lien]), $champs)->assertNotFound();
    foreach (['methode', 'representation', 'verification', 'droits', 'reexamen', 'fin'] as $champ) {
        $this->post($decision, [...$champs, $champ => null])->assertSessionHasErrors($champ);
    }
    $this->post($decision, [...$champs, 'droits' => ['direction']])->assertSessionHasErrors('droits.0');
    $this->post($decision, [...$champs, 'droits' => ['documents']])->assertSessionHasErrors('documents');
    $this->post($decision, [...$champs, 'fin' => now()->addYear()->toDateString()])->assertSessionHasErrors('reexamen');
    $this->post($decision, ['geste' => 'refuser', 'message' => 'Présentation insuffisante', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();
    $this->actingAs($parent)->get(route('famille.demandes'))->assertSee('Présentation insuffisante');
    $this->get($url)->assertNotFound();
    expect(FamilyAuthorization::count())->toBe(0);
});

test('un parent, deux enfants et deux écoles, la contestation de l’un laisse l’autre accessible', function () {
    activerEssaiScolaire('professeur', 'famille');
    Mail::fake();
    Notification::fake();
    $parent = User::factory()->create();
    $premier = situationFamille();
    $second = situationFamille(Campus::factory()->publiee()->create(['label' => 'Nord', 'public_number' => 615931, 'public_slug' => 'les-plateaux']));
    $a = demanderFamille($parent, $premier['inscription']);
    $b = demanderFamille($parent, $second['inscription']);
    $dir = $premier['direction'];
    $traiter = route('famille.traiter', [$dir, $premier['site'], $a]);
    $champs = autorisationFamille($premier['inscription'], ['droits' => ['documents', 'presences'], 'documents' => [$premier['doc']->id]]);
    $this->actingAs($dir->user)->get(route('scolarite.gestion', [$dir, $premier['site']]))->assertSee('Vérifier la représentation');
    $this->post($traiter, [...$champs, 'documents' => [$second['doc']->id]])->assertNotFound();
    $this->post($traiter, $champs)->assertSessionHasNoErrors();
    $this->actingAs($second['direction']->user)->post(route('famille.traiter', [$second['direction'], $second['site'], $b]), autorisationFamille($second['inscription']))->assertSessionHasNoErrors();
    $url = route('famille.enfant', $a);
    $documentAutorise = route('famille.avis', [$a, 'documents', $premier['doc']]);
    $presence = route('famille.avis', [$a, 'presences', $premier['appel']]);
    $note = route('famille.avis', [$b, 'resultats', $second['note']]);
    $this->actingAs($parent)->get(route('mon-compte'))->assertSee($premier['site']->institution->name)->assertSee($second['site']->institution->name)->assertDontSee($premier['doc']->title);
    $this->get(route('ecole.choisir', $premier['site']->institution))->assertRedirect($url);
    $this->get($url)->assertSee($premier['inscription']->dossier->alias)->assertDontSee($second['inscription']->dossier->alias);
    $this->get($url)->assertSee($documentAutorise)->assertSee($presence)->assertSee($premier['doc']->title)
        ->assertDontSee($premier['confidentiel']->title)->assertDontSee($premier['inscription']->groupe->label)
        ->assertDontSee('Une note a été')->assertDontSee($premier['cours']->user->email);
    $this->get($documentAutorise)->assertOk()->assertSee($premier['doc']->body);
    $this->get($presence)->assertOk()->assertSee('Présent');
    $this->get(route('famille.avis', [$a, 'documents', $premier['confidentiel']]))->assertNotFound();
    $this->get(route('famille.avis', [$a, 'documents', $second['doc']]))->assertNotFound();
    $this->get(route('famille.avis', [$a, 'resultats', $premier['note']]))->assertNotFound();
    $this->get(route('scolarite.document', [$premier['lien'], $premier['doc']]))->assertNotFound();
    $this->get(route('famille.enfant', $b))->assertSee($note)->assertDontSee('16/20')->assertDontSee($second['doc']->title);
    $this->get($note)->assertOk()->assertSee('16/20');
    $this->get(route('famille.avis', [$b, 'resultats', $premier['note']]))->assertNotFound();
    $this->actingAs($dir->user)->post($traiter, ['geste' => 'suspendre', 'revision' => 2])->assertSessionHasNoErrors();
    $this->actingAs($parent)->get($url)->assertNotFound();
    $this->get($presence)->assertNotFound();
    $this->get($documentAutorise)->assertNotFound();
    $this->get($note)->assertOk();
    $this->get(route('mon-compte'))->assertDontSee($premier['site']->institution->name)->assertSee($second['site']->institution->name);
    $this->get(route('famille.demandes'))->assertSee('Lien suspendu');
    $this->post(route('famille.repondre', $a), ['geste' => 'accepter', 'revision' => 3])->assertConflict();
    $this->actingAs($dir->user)->post($traiter, [...$champs, 'revision' => 3, 'verification' => null])->assertSessionHasErrors('verification');
    $this->post($traiter, autorisationFamille($premier['inscription'], ['revision' => 3]))->assertSessionHasNoErrors();
    $this->actingAs($parent)->get($url)->assertOk()->assertSee('Une note a été publiée');
    $this->get($documentAutorise)->assertNotFound();
    $this->get($presence)->assertNotFound();
    $this->get($note)->assertOk();
    $this->actingAs($dir->user)->post($traiter, ['geste' => 'retirer', 'revision' => 4])->assertSessionHasNoErrors();
    $this->actingAs($parent)->get($url)->assertNotFound();
    $this->get($note)->assertOk();
    expect(FamilyAuthorization::count())->toBe(3)->and(Activity::all()->toJson())->not->toContain($premier['doc']->body);
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('deux représentants ont chacun leur compte, seule l’école invite et chaque décision est indépendante', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['direction' => $dir,'site' => $site,'inscription' => $annee,'doc' => $doc,'etudiant' => $eleve,'note' => $note] = situationFamille();
    $premier = User::factory()->create();
    $second = User::factory()->create();
    $candidat = demanderFamille($premier, $annee);
    $this->actingAs($dir->user)->post(route('famille.traiter', [$dir, $site, $candidat]), autorisationFamille($annee))->assertSessionHasNoErrors();
    $champs = [...autorisationFamille($annee, ['droits' => ['documents'], 'documents' => [$doc->id]]), 'email' => $second->email, 'repondre_avant' => now()->addWeek()->toDateString()];
    $url = route('famille.inviter', [$dir, $site, $annee]);
    $this->actingAs($premier)->post($url, $champs)->assertNotFound();
    $fonction = SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id, 'permissions' => ['dossier.decider']]);
    $secretaire = SchoolMembership::factory()->for($premier)->gestionnaire($site)->create(['role' => RoleEcole::Personnel, 'school_function_id' => $fonction->id]);
    $this->post(route('famille.inviter', [$secretaire, $site, $annee]), $champs)->assertForbidden();
    $this->actingAs($dir->user)->post($url, [...$champs, 'email' => $eleve->email])->assertSessionHasErrors('inscription');
    $this->post($url, [...$champs, 'email' => $dir->user->email])->assertForbidden();
    $this->post($url, $champs)->assertRedirect()->assertSessionHasNoErrors();
    $invite = AcademicLink::where('user_id', $second->id)->sole();
    // Un double envoi ne change rien ; un autre périmètre ne passe pas pour enregistré.
    $this->post($url, $champs)->assertSessionHasNoErrors();
    $this->post($url, [...$champs, 'droits' => ['presences'], 'documents' => []])->assertSessionHasErrors('droits');
    $this->post(route('famille.inviter', [$dir, $site, $annee]), [...$champs, 'email' => $premier->email])->assertSessionHasErrors('droits');
    expect(FamilyAuthorization::count())->toBe(2)->and($invite->fresh()->revision)->toBe(1);
    $lecture = route('famille.avis', [$invite, 'documents', $doc]);
    $noteUrl = route('famille.avis', [$candidat, 'resultats', $note]);
    $this->actingAs($second)->get($lecture)->assertNotFound();
    $this->get(route('famille.demandes'))->assertSee('Accepter le rattachement')->assertSee('Documents choisis');
    $this->post(route('famille.repondre', $invite), ['geste' => 'accepter', 'revision' => 1])->assertSessionHasNoErrors();
    $this->get($lecture)->assertOk();
    $this->get($noteUrl)->assertNotFound();
    $this->actingAs($premier)->get($lecture)->assertNotFound();
    $this->get($noteUrl)->assertOk();
    $this->post(route('famille.traiter', [$secretaire, $site, $invite]), ['geste' => 'retirer', 'revision' => 2])->assertForbidden();
    $this->actingAs($second)->post(route('famille.repondre', $invite), ['geste' => 'retirer', 'revision' => 2])->assertSessionHasNoErrors();
    $this->get($lecture)->assertNotFound();
    $this->actingAs($premier)->get($noteUrl)->assertOk();
    $this->actingAs($eleve)->get($noteUrl)->assertNotFound();
});

test('la date de réexamen fictive ferme les avis et les liens, l’école recontrôle la représentation sans seuil d’âge', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['direction' => $dir,'site' => $site,'inscription' => $annee,'note' => $note,'doc' => $doc,'confidentiel' => $autre] = situationFamille();
    $parent = User::factory()->create();
    $lien = demanderFamille($parent, $annee);
    $decision = route('famille.traiter', [$dir, $site, $lien]);
    $champs = autorisationFamille($annee, ['debut' => now('Africa/Brazzaville')->addDays(2)->toDateString()]);
    $this->actingAs($dir->user)->post($decision, $champs)->assertSessionHasNoErrors();
    $url = route('famille.avis', [$lien, 'resultats', $note]);
    $espace = route('famille.enfant', $lien);
    $this->actingAs($parent)->get($url)->assertNotFound();
    $this->travelTo(DatesScolaires::aMinuit($champs['debut']));
    $this->get($url)->assertOk();
    $this->travelTo(DatesScolaires::aMinuit($champs['reexamen'])->subSecond());
    $this->get($espace)->assertSee($url);
    $this->travel(1)->seconds();
    $this->get($espace)->assertNotFound();
    $this->get($url)->assertNotFound();
    $this->get(route('famille.demandes'))->assertSee('L’école doit vérifier de nouveau votre lien');
    $this->get(route('mon-compte'))->assertDontSee($site->institution->name);
    $this->post(route('famille.demander'), demandeFamille($annee))->assertSessionHasNoErrors();
    $this->get($url)->assertNotFound();
    $champs2 = autorisationFamille($annee, ['droits' => ['documents'], 'documents' => [$doc->id], 'revision' => 2]);
    $this->actingAs($dir->user)->post($decision, [...$champs2, 'representation' => null])->assertSessionHasErrors('representation');
    $this->post($decision, $champs2)->assertSessionHasNoErrors();
    $this->post($decision, $champs2)->assertConflict();
    $this->actingAs($parent)->get($url)->assertNotFound();
    $this->get(route('famille.avis', [$lien, 'documents', $autre]))->assertNotFound();
    $lecture = route('famille.avis', [$lien, 'documents', $doc]);
    $this->get($lecture)->assertOk();
    $this->actingAs($dir->user)->post(route('scolarite.retirerDocument', [$dir, $site, $doc]))->assertSessionHasNoErrors();
    $this->actingAs($parent)->get($lecture)->assertNotFound();
    $this->get($espace)->assertDontSee($doc->title);
    expect(FamilyAuthorization::whereNotNull('superseded_at')->count())->toBe(1)
        ->and(AcademicLink::where('kind', 'famille')->count())->toBe(1);
});

test('les résultats non communiqués, le groupe suivant et les autres années sont exclus des avis', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['direction' => $dir,'site' => $site,'inscription' => $annee,'note' => $note] = situationFamille();
    $inscription = Enrollment::factory()->for($annee->groupe, 'groupe')->create();
    $parent = User::factory()->create();
    $lien = demanderFamille($parent, $annee);
    $this->actingAs($dir->user)->post(route('famille.traiter', [$dir, $site, $lien]), autorisationFamille($annee))->assertSessionHasNoErrors();
    $note->forceFill(['published_at' => null, 'publisher_assignment_id' => null])->save();
    $autre = AcademicResult::factory()->for($note->auteur, 'auteur')->for($inscription, 'inscription')->publie()->create();
    $this->actingAs($parent)->get(route('famille.enfant', $lien))->assertSee('Aucune information disponible')->assertDontSee($inscription->dossier->alias);
    $this->get(route('famille.avis', [$lien, 'resultats', $note]))->assertNotFound();
    $this->get(route('famille.avis', [$lien, 'resultats', $autre]))->assertNotFound();
    $this->actingAs($dir->user)->post(route('scolarite.clore', [$dir, $site, $annee]), ['confirmation' => 1])->assertSessionHasNoErrors();
    $this->actingAs($parent)->get(route('famille.enfant', $lien))->assertNotFound();
    $this->get(route('ecole.choisir', $site->institution))->assertNotFound();
    expect($lien->fresh()->status)->toBe('termine');
});

test('une nouvelle vérification pendant la pause d’un essai le dit et ne retire pas les droits que le formulaire ne montre pas', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['direction' => $dir, 'site' => $site, 'inscription' => $annee, 'doc' => $doc, 'note' => $note] = situationFamille();
    $parent = User::factory()->create();
    $lien = demanderFamille($parent, $annee);
    $decision = route('famille.traiter', [$dir, $site, $lien]);
    $champs = autorisationFamille($annee, ['droits' => ['documents', 'resultats', 'presences'], 'documents' => [$doc->id]]);
    $this->actingAs($dir->user)->post($decision, $champs)->assertSessionHasNoErrors();
    $this->get(route('scolarite.gestion', [$dir, $site]))->assertDontSee('essai aujourd’hui en pause');
    config(['scolarite.professeur' => false]);
    $this->get(route('scolarite.gestion', [$dir, $site]))->assertSee('essai aujourd’hui en pause');
    $this->post($decision, [...$champs, 'revision' => 2, 'droits' => ['documents']])->assertSessionHasNoErrors();
    activerEssaiScolaire('professeur');
    expect(FamilyAuthorization::whereNull('superseded_at')->sole()->permissions)->toEqualCanonicalizing(['documents', 'resultats', 'presences']);
    $this->actingAs($parent)->get(route('famille.avis', [$lien, 'resultats', $note]))->assertOk();
});

test('le conflit suit la personne : un représentant de l’enfant ne décide rien sur son dossier, même avec un titre de direction', function () {
    activerEssaiScolaire('archives', 'famille');
    ['direction' => $dir, 'site' => $site, 'inscription' => $annee, 'lien' => $lienEleve, 'etudiant' => $eleve] = inscriptionFictive();
    $tiers = SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    AcademicLink::factory()->for($dir->user)->verifie($annee, $tiers)->create(['kind' => 'famille']);
    $doc = AcademicDocument::factory()->for($annee, 'inscription')->create();
    $annee->forceFill(['closed_at' => now()])->save();
    $lienEleve->retirer(null, 'termine');
    $suivante = Enrollment::factory()->for(AcademicGroup::factory()->for($site)->create(['label' => 'Groupe B']), 'groupe')
        ->create(['student_record_id' => $annee->student_record_id]);
    $docSuivant = AcademicDocument::factory()->for($suivante, 'inscription')->create();
    $demande = demanderFamille(User::factory()->create(), $suivante);
    $specimen = ['titre' => 'Spécimen', 'texte' => 'Contenu fictif', 'fictif' => 1];
    $accorder = route('archives.accorder', [$dir, $site, $lienEleve, $doc]);

    $this->actingAs($dir->user)->post(route('famille.traiter', [$dir, $site, $demande]), ['geste' => 'refuser', 'message' => 'Refus', 'revision' => 1])->assertForbidden();
    $this->post(route('scolarite.valider', [$dir, $site, $suivante]), $specimen)->assertForbidden();
    $this->post(route('scolarite.retirerDocument', [$dir, $site, $docSuivant]))->assertForbidden();
    $this->post(route('scolarite.clore', [$dir, $site, $suivante]), ['confirmation' => 1])->assertForbidden();
    $this->post($accorder, ['confirmation' => 1, 'fin' => now()->addWeek()->toDateString()])->assertForbidden();

    $this->actingAs($tiers->user)->post(route('archives.accorder', [$tiers, $site, $lienEleve, $doc]), ['confirmation' => 1, 'fin' => now()->addWeek()->toDateString()])->assertSessionHasNoErrors();
    $acces = ArchiveGrant::sole();
    $this->actingAs($eleve)->post(route('archives.demander', $acces), ['motif' => 'Vérification fictive'])->assertSessionHasNoErrors();
    $correction = ArchiveCorrection::sole();
    $this->actingAs($dir->user)->post(route('archives.repondre', [$dir, $site, $correction]), ['confirmation' => 1, 'decision' => 'maintenu'])->assertForbidden();
    $this->post(route('archives.retirer', [$dir, $site, $acces]), ['confirmation' => 1])->assertForbidden();

    $this->actingAs($tiers->user)->post(route('archives.repondre', [$tiers, $site, $correction]), ['confirmation' => 1, 'decision' => 'maintenu'])->assertSessionHasNoErrors();
    $this->post(route('famille.traiter', [$tiers, $site, $demande]), ['geste' => 'refuser', 'message' => 'Refus', 'revision' => 1])->assertSessionHasNoErrors();
    $this->post(route('scolarite.valider', [$tiers, $site, $suivante]), $specimen)->assertSessionHasNoErrors();
    expect($suivante->fresh()->closed_at)->toBeNull()->and($docSuivant->fresh()->withdrawn_at)->toBeNull()->and($acces->fresh()->revoked_at)->toBeNull();
});

test('l’avis au parent dit simplement quelle note est publiée ou corrigée, sans la donner', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['inscription' => $annee, 'direction' => $dir, 'note' => $note] = situationFamille();
    $lien = AcademicLink::factory()->verifie($annee, $dir)->create(['kind' => 'famille']);
    FamilyAuthorization::factory()->create(['academic_link_id' => $lien->id]);
    $page = fn () => $this->actingAs($lien->user)->get(route('famille.enfant', $lien))->assertOk()
        ->assertSeeText($note->subject)->assertDontSeeText('/20')->assertDontSeeText('simulées')->assertDontSeeText('Chaque ouverture vérifie');
    $page()->assertSeeText('Une note a été publiée')->assertDontSeeText('corrigée');
    $correction = ResultCorrection::factory()->for($note, 'resultat')->create();
    // Une correction encore à valider ne se dit pas à la famille.
    $page()->assertSeeText('Une note a été publiée')->assertDontSeeText('corrigée');
    $second = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->create(['permissions' => ['valider']]);
    $correction->forceFill(['status' => 'acceptee', 'reviewer_assignment_id' => $second->id, 'reviewer_id' => $second->user_id, 'reviewed_at' => now()])->save();
    $page()->assertSeeText('Une note a été corrigée')->assertDontSeeText('Une note a été publiée')->assertDontSeeText($correction->reason);
});
