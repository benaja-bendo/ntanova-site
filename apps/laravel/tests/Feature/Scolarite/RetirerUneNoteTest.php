<?php

use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\FamilyAuthorization;
use App\Models\ResultCorrection;
use App\Models\TeachingAssignment;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/** Une note communiquée au mauvais élève, celui qui la donne, un second professeur, et un parent qui lit les notes. */
function noteAuMauvaisEleve(): array
{
    activerEssaiScolaire('professeur', 'famille');
    $donnees = inscriptionFictive();
    ['direction' => $dir, 'inscription' => $annee] = $donnees;
    $cours = fn (array $droits) => TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->create(['permissions' => $droits]);
    $prof = $cours(['saisir', 'publier', 'corriger', 'valider']);
    $second = $cours(['valider']);
    $note = AcademicResult::factory()->for($prof, 'auteur')->for($annee, 'inscription')->publie()->create(['score' => '17']);
    $famille = AcademicLink::factory()->verifie($annee, $dir)->create(['kind' => 'famille']);
    FamilyAuthorization::factory()->create(['academic_link_id' => $famille->id, 'permissions' => ['resultats']]);

    return [...$donnees, ...compact('prof', 'second', 'note', 'famille')];
}

test('le retrait se demande, une deuxième personne l’accepte, et la note ne se lit plus nulle part sauf dans la trace', function () {
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien, 'prof' => $prof, 'second' => $second, 'note' => $note, 'famille' => $famille] = noteAuMauvaisEleve();
    $deProf = route('enseignement.resultat', [$prof, $annee]);
    $deSecond = route('enseignement.resultat', [$second, $annee]);
    $demande = ['geste' => 'retirer', 'revision' => 2, 'motif' => 'Note posée au mauvais élève'];
    $this->actingAs($prof->user)->get(route('enseignement.cours', $prof))->assertSeeText('Demander le retrait')->assertSeeText('Un autre professeur de ce cours doit accepter');
    $this->post($deProf, [...$demande, 'motif' => ''])->assertSessionHasErrors('motif');
    $this->post($deProf, $demande)->assertRedirect()->assertSessionHasNoErrors();
    $this->get(route('enseignement.cours', $prof))->assertSeeText('Retrait demandé')->assertDontSeeText('Accepter le retrait')->assertDontSee('value="corriger"', false);
    $retrait = ResultCorrection::sole();
    $accord = ['geste' => 'accepter', 'revision' => 3, 'correction' => $retrait->id, 'confirmation' => 1];

    // Tant que personne n'a accepté, rien ne change pour la famille. Celui qui demande n'accepte pas.
    $this->post($deProf, $accord)->assertForbidden();
    $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertSee('17/20')->assertDontSeeText('Note retirée');

    $this->actingAs($second->user)->get(route('enseignement.cours', $second))->assertSeeText('Accepter le retrait')->assertSeeText('Note posée au mauvais élève');
    $this->post($deSecond, [...$accord, 'confirmation' => null])->assertSessionHasErrors('confirmation');
    $this->post($deSecond, $accord)->assertRedirect()->assertSessionHasNoErrors();
    $this->post($deSecond, $accord)->assertConflict();

    foreach ([[$eleve, route('scolarite.etudiant', $lien), 'Note retirée'], [$famille->user, route('famille.enfant', $famille), 'Une note a été retirée'],
        [$famille->user, route('famille.avis', [$famille, 'resultats', $note]), 'Note retirée'], [$prof->user, route('enseignement.cours', $prof), 'Une note a été retirée'],
        [$second->user, route('enseignement.cours', $second), 'Une note a été retirée']] as [$compte, $page, $texte]) {
        $this->actingAs($compte)->get($page)->assertOk()->assertSeeText($texte)->assertDontSee('17/20')->assertDontSee('/20</strong>', false)
            ->when($compte->isNot($prof->user) && $compte->isNot($second->user), fn ($lu) => $lu->assertDontSeeText('mauvais élève')->assertDontSee($prof->user->name));
    }
    $this->actingAs($dir->user)->get(route('scolarite.gestion', [$dir, $site]))->assertDontSee('17/20');

    // La trace : qui a demandé, qui a accepté, quand, et la note d'avant, chiffrée.
    expect($note->fresh())->score->toBeNull()->withdrawn_at->not->toBeNull()
        ->and($retrait->fresh())->status->toBe('acceptee')->previous_score->toBe('17')->reviewer_id->toBe($second->user_id)->author_id->toBe($prof->user_id)->reviewed_at->not->toBeNull()
        ->and(DB::table('result_corrections')->value('previous_score'))->not->toBe('17')
        ->and(Activity::query()->where('event', 'resultat_retirer')->sole()->causer_id)->toBe($prof->user_id)
        ->and(Activity::query()->where('event', 'retrait_accepter')->sole()->causer_id)->toBe($second->user_id)
        ->and(Activity::all()->toJson())->not->toContain('mauvais élève');
});

test('après un retrait, l’élève peut recevoir sa vraie note, et la note retirée le reste', function () {
    ['inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien, 'prof' => $prof, 'note' => $note] = noteAuMauvaisEleve();
    $note->forceFill(['score' => null, 'withdrawn_at' => now()])->save();
    $url = route('enseignement.resultat', [$prof, $annee]);
    $this->actingAs($prof->user)->get(route('enseignement.cours', $prof))->assertSeeText('Saisir une note');
    $this->post($url, ['geste' => 'corriger', 'revision' => 2, 'note' => 5, 'motif' => 'Refus attendu'])->assertConflict();
    $this->post($url, ['geste' => 'saisir', 'revision' => 0, 'note' => 8])->assertSessionHasNoErrors();
    $this->post($url, ['geste' => 'publier', 'revision' => 1, 'confirmation' => 1])->assertSessionHasNoErrors();
    $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertSee('8/20')->assertSeeText('Note retirée')->assertDontSee('17/20');
});

test('un retrait refusé laisse la note, et une note n’a jamais deux demandes à la fois', function (string $premier) {
    ['inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien, 'prof' => $prof, 'second' => $second, 'note' => $note] = noteAuMauvaisEleve();
    $url = route('enseignement.resultat', [$prof, $annee]);
    $retrait = ['geste' => 'retirer', 'motif' => 'Mauvais élève'];
    $correction = ['geste' => 'corriger', 'note' => 11, 'motif' => 'Mauvais total'];
    [$un, $deux] = $premier === 'retrait' ? [$retrait, $correction] : [$correction, $retrait];
    $this->actingAs($prof->user)->post($url, [...$un, 'revision' => 2])->assertSessionHasNoErrors();
    // Un second onglet, à jour ou non, n'ajoute rien.
    $this->post($url, [...$deux, 'revision' => 2])->assertConflict();
    $this->post($url, [...$deux, 'revision' => 3])->assertConflict();
    $demande = ResultCorrection::sole();
    $this->actingAs($second->user)->post(route('enseignement.resultat', [$second, $annee]), ['geste' => 'refuser', 'revision' => 3, 'correction' => $demande->id])->assertSessionHasNoErrors();
    expect($demande->fresh()->status)->toBe('refusee')->and($note->fresh())->score->toBe('17')->withdrawn_at->toBeNull();
    $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertSee('17/20')->assertDontSeeText('Note retirée');
    // La demande refusée laisse la place à une autre.
    $this->actingAs($prof->user)->post($url, [...$deux, 'revision' => 4])->assertSessionHasNoErrors();
})->with(['retrait', 'correction']);

test('le professeur efface son brouillon ; ni un collègue, ni une note communiquée ne passent par là', function () {
    ['direction' => $dir, 'inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien, 'prof' => $prof, 'second' => $second, 'note' => $note] = noteAuMauvaisEleve();
    $url = route('enseignement.resultat', [$prof, $annee]);
    $this->actingAs($prof->user)->post($url, ['geste' => 'effacer', 'revision' => 2, 'confirmation' => 1])->assertConflict();
    $note->delete();
    $this->post($url, ['geste' => 'saisir', 'revision' => 0, 'note' => 4])->assertSessionHasNoErrors();
    $collegue = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->create(['permissions' => ['saisir', 'publier']]);
    $effacer = ['geste' => 'effacer', 'revision' => 1, 'confirmation' => 1];
    $this->actingAs($collegue->user)->get(route('enseignement.cours', $collegue))->assertSee('4/20')->assertDontSeeText('Effacer ce brouillon');
    $this->post(route('enseignement.resultat', [$collegue, $annee]), $effacer)->assertForbidden();
    $this->actingAs($second->user)->post(route('enseignement.resultat', [$second, $annee]), $effacer)->assertNotFound();
    $this->actingAs($prof->user)->get(route('enseignement.cours', $prof))->assertSeeText('Effacer ce brouillon');
    $this->post($url, [...$effacer, 'confirmation' => null])->assertSessionHasErrors('confirmation');
    $this->post($url, $effacer)->assertRedirect()->assertSessionHasNoErrors();
    expect(AcademicResult::query()->count())->toBe(0)->and(Activity::query()->where('event', 'resultat_effacer')->sole()->causer_id)->toBe($prof->user_id);
    $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertDontSeeText('Note retirée');
});

test('la base refuse une note retirée qui garde son chiffre, et le retour en arrière qui perdrait un retrait', function () {
    ['note' => $note] = noteAuMauvaisEleve();
    foreach ([['withdrawn_at' => now()], ['score' => null]] as $faux) {
        expect(fn () => DB::transaction(fn () => DB::table('academic_results')->where('id', $note->id)->update($faux)))->toThrow('result_withdrawal');
    }
    $note->forceFill(['score' => null, 'withdrawn_at' => now()])->save();
    $migration = require database_path('migrations/2026_12_28_110000_withdraw_a_published_result.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
});
