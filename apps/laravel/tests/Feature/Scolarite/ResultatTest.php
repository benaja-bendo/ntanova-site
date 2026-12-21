<?php

use App\Models\AcademicResult;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\PageProposal;
use App\Models\ResultCorrection;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

function coursFictif(Enrollment $inscription, SchoolMembership $dir, array $droits, ?User $professeur = null, string $matiere = 'Littérature'): TeachingAssignment
{
    return TeachingAssignment::factory()->for($inscription->groupe, 'groupe')->for($dir, 'mandat')->for($professeur ?? User::factory()->create())
        ->create(['subject' => $matiere, 'permissions' => $droits]);
}

function resultatFictif(string $geste, int $revision, array $options = []): array
{
    return [...['geste' => $geste, 'revision' => $revision, 'confirmation' => 1], ...$options];
}

test('la note est un brouillon privé puis un seul résultat communiqué, toute correction exige une seconde personne', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $annee,'lien' => $lien,'etudiant' => $eleve] = inscriptionFictive();
    $camarade = inscriptionFictive($site, null, $dir, $annee->groupe);
    $saisie = coursFictif($annee, $dir, ['saisir', 'corriger', 'valider']);
    $publication = coursFictif($annee, $dir, ['publier']);
    $lecture = coursFictif($annee, $dir, ['valider']);
    $presence = coursFictif($annee, $dir, ['appel']);
    $action = fn (TeachingAssignment $cours) => route('enseignement.resultat', [$cours, $annee]);
    $url = route('scolarite.etudiant', $lien);
    $this->actingAs($saisie->user)->get(route('enseignement.cours', $saisie))->assertSee('Saisir une note')->assertDontSee('Communiquer la note');
    $this->post($action($saisie), resultatFictif('saisir', 0, ['note' => 21]))->assertSessionHasErrors('note');
    $this->post($action($saisie), resultatFictif('saisir', 0, ['note' => 0]))->assertSessionHasNoErrors();
    $this->post($action($saisie), resultatFictif('saisir', 0, ['note' => 12]))->assertConflict();
    $this->post($action($saisie), resultatFictif('saisir', 1, ['note' => 12]))->assertSessionHasNoErrors();
    $this->post($action($saisie), resultatFictif('publier', 2))->assertNotFound();
    $this->post($action($saisie), resultatFictif('corriger', 2, ['note' => 11, 'motif' => 'Refus attendu']))->assertConflict();
    $this->actingAs($eleve)->get($url)->assertSee('Littérature')->assertDontSee('<strong>12/20</strong>', false)->assertDontSee('Brouillon');
    $this->actingAs($lecture->user)->get(route('enseignement.cours', $lecture))->assertDontSee('<strong>12/20</strong>', false);
    $this->actingAs($publication->user)->get(route('enseignement.cours', $publication))->assertSee('<strong>12/20</strong>', false)->assertSee('Communiquer la note')->assertDontSee('Saisir une note');
    $this->post($action($publication), resultatFictif('publier', 2, ['confirmation' => null]))->assertSessionHasErrors('confirmation');
    $this->post($action($publication), resultatFictif('publier', 2))->assertRedirect()->assertSessionHasNoErrors();
    $this->post($action($publication), resultatFictif('publier', 3))->assertConflict();
    $this->actingAs($eleve)->get($url)->assertSee('<strong>12/20</strong>', false)->assertDontSee('Saisir une note');
    $this->actingAs($saisie->user)->post($action($saisie), resultatFictif('saisir', 3, ['note' => 15]))->assertConflict();
    $this->post($action($saisie), resultatFictif('corriger', 3, ['note' => 15, 'motif' => 'Motif confidentiel fictif']))->assertSessionHasNoErrors();
    $this->get(route('enseignement.cours', $saisie))->assertSee('Une seconde personne')->assertDontSee('Valider la correction');
    $demande = ResultCorrection::sole();
    $decision = resultatFictif('accepter', 4, ['correction' => $demande->id]);
    $this->post($action($saisie), $decision)->assertForbidden();
    $this->actingAs($publication->user)->post($action($publication), $decision)->assertNotFound();
    $this->actingAs($eleve)->get($url)->assertSee('<strong>12/20</strong>', false)->assertDontSee('15/20')->assertDontSee('Motif confidentiel');
    $this->actingAs($lecture->user)->get(route('enseignement.cours', $lecture))->assertSee('Valider la correction')->assertSee('15/20');
    $this->post($action($lecture), [...$decision, 'confirmation' => null])->assertSessionHasErrors('confirmation');
    $this->post($action($lecture), $decision)->assertRedirect()->assertSessionHasNoErrors();
    $this->post($action($lecture), $decision)->assertConflict();
    $this->actingAs($eleve)->get($url)->assertSee('15/20')->assertDontSee('<strong>12/20</strong>', false)->assertDontSee('Motif confidentiel');
    $this->actingAs($camarade['etudiant'])->get(route('scolarite.etudiant', $camarade['lien']))->assertDontSee('15/20');
    $this->actingAs($presence->user)->get(route('enseignement.cours', $presence))->assertDontSee('15/20')->assertDontSee('Motif confidentiel');
    $this->get($site->adressePublique())->assertOk()->assertDontSee('15/20')->assertDontSee('Littérature')->assertDontSee($annee->dossier->alias);
    $this->actingAs($dir->user)->get(route('scolarite.gestion', [$dir, $site]))->assertDontSee('15/20');
    expect(AcademicResult::sole()->score)->toBe('15')->and($demande->fresh()->previous_score)->toBe('12')
        ->and($demande->fresh()->reviewer_id)->toBe($lecture->user_id)->and($demande->author_id)->toBe($saisie->user_id)
        ->and(PageProposal::count())->toBe(0)->and(Activity::all()->toJson())->not->toContain('Motif confidentiel')
        ->and(DB::table('academic_results')->value('score'))->not->toBe('15')
        ->and(DB::table('result_corrections')->value('reason'))->not->toContain('Motif confidentiel');
    config(['scolarite.professeur' => false]);
    $this->actingAs($eleve)->get($url)->assertDontSee('15/20')->assertDontSee('Littérature');
    $this->actingAs($saisie->user)->get(route('enseignement.cours', $saisie))->assertNotFound();
});

test('ni le titre de directeur, ni un autre groupe, ni un autre cours ne permettent de se noter ou de corriger un tiers', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $annee,'lien' => $lien,'etudiant' => $eleve] = inscriptionFictive();
    $direction = SchoolMembership::factory()->directeurEtablissement($site->institution)->for($eleve)->create();
    $droits = ['saisir', 'publier', 'corriger', 'valider'];
    $moi = coursFictif($annee, $dir, $droits, $eleve);
    $autre = coursFictif($annee, $dir, $droits);
    $mauvaise = coursFictif($annee, $dir, $droits, null, 'Histoire');
    $nord = inscriptionFictive(Campus::factory()->for($site->institution)->create(['label' => 'Nord']));
    $groupe = coursFictif($nord['inscription'], $nord['direction'], $droits);
    $url = fn (TeachingAssignment $cours) => route('enseignement.resultat', [$cours, $annee]);
    $this->actingAs($eleve)->get(route('ecole.page.espace', $site->public_number))->assertOk();
    $this->post($url($moi), resultatFictif('saisir', 0, ['note' => 20]))->assertNotFound();
    $this->get(route('enseignement.cours', $moi))->assertDontSee($annee->dossier->alias);
    $this->actingAs($groupe->user)->post($url($groupe), resultatFictif('saisir', 0, ['note' => 20]))->assertNotFound();
    $resultat = AcademicResult::factory()->for($autre, 'auteur')->for($annee, 'inscription')->publie()->create();
    $demande = ResultCorrection::factory()->for($resultat, 'resultat')->create();
    $decision = resultatFictif('accepter', 2, ['correction' => $demande->id]);
    $this->actingAs($eleve)->post($url($moi), $decision)->assertNotFound();
    $this->post(route('scolarite.repondre', $lien), ['geste' => 'retirer', 'revision' => 1])->assertSessionHasNoErrors();
    $this->post($url($moi), $decision)->assertNotFound();
    $this->actingAs($mauvaise->user)->post($url($mauvaise), $decision)->assertConflict();
    $this->actingAs($groupe->user)->post($url($groupe), $decision)->assertNotFound();
    expect($resultat->fresh()->score)->toBe('12')->and($demande->fresh()->status)->toBe('attente');
});

test('la perte du cours empêche de valider une correction ouverte et le refus conserve le résultat initial', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $annee] = inscriptionFictive();
    $auteur = coursFictif($annee, $dir, ['corriger']);
    $autre = coursFictif($annee, $dir, ['corriger']);
    $validation = coursFictif($annee, $dir, ['valider']);
    $resultat = AcademicResult::factory()->for($auteur, 'auteur')->for($annee, 'inscription')->publie()->create();
    $demande = ResultCorrection::factory()->for($resultat, 'resultat')->create();
    $decision = route('enseignement.resultat', [$validation, $annee]);
    $action = route('enseignement.resultat', [$autre, $annee]);
    $this->actingAs($autre->user)->post($action, resultatFictif('corriger', 2, ['note' => 16, 'motif' => 'Autre calcul']))->assertConflict();
    $this->actingAs($dir->user)->post(route('enseignement.retirer', [$dir, $site, $auteur]), ['revision' => 1, 'confirmation' => 1])->assertSessionHasNoErrors();
    $this->actingAs($validation->user)->post($decision, resultatFictif('accepter', 2, ['correction' => $demande->id]))->assertConflict();
    $this->actingAs($autre->user)->post($action, resultatFictif('corriger', 2, ['note' => 16, 'motif' => 'Nouvelle vérification']))->assertSessionHasNoErrors();
    expect($demande->fresh()->status)->toBe('caduque');
    $nouvelle = ResultCorrection::where('status', 'attente')->sole();
    $this->actingAs($validation->user)->post($decision, resultatFictif('refuser', 3, ['correction' => $demande->id]))->assertNotFound();
    $this->post($decision, ['geste' => 'refuser', 'revision' => 3, 'correction' => $nouvelle->id])->assertSessionHasNoErrors();
    expect($nouvelle->fresh()->status)->toBe('refusee')->and($resultat->fresh()->score)->toBe('12');
});
