<?php

use App\Models\AcademicDocument;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\AttendanceRecord;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\FamilyAuthorization;
use App\Models\ResultCorrection;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/** Un élève noté et pointé dans sa classe, un parent qui lit tout, et une autre classe de la même année. */
function eleveQuiChange(): array
{
    $donnees = inscriptionFictive();
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee] = $donnees;
    $avant = $annee->groupe;
    $apres = AcademicGroup::factory()->for($site)->create(['school_year' => $avant->school_year, 'program' => 'Quatrième', 'label' => 'B']);
    $cours = fn (AcademicGroup $groupe) => TeachingAssignment::factory()->for($groupe, 'groupe')->for($dir, 'mandat')
        ->create(['permissions' => ['appel', 'saisir', 'publier', 'corriger']]);
    $ancien = $cours($avant);
    $nouveau = $cours($apres);
    $note = AcademicResult::factory()->for($ancien, 'auteur')->for($annee, 'inscription')->publie()->create(['score' => '16']);
    $appel = AttendanceRecord::factory()->for($ancien, 'cours')->for($annee, 'inscription')->create();
    $attestation = AcademicDocument::factory()->for($annee, 'inscription')->create(['title' => 'Attestation fictive']);
    $famille = AcademicLink::factory()->verifie($annee, $dir)->create(['kind' => 'famille']);
    $accord = FamilyAuthorization::factory()->create(['academic_link_id' => $famille->id, 'permissions' => ['documents', 'resultats', 'presences']]);
    $accord->documents()->attach($attestation->id, ['enrollment_id' => $annee->id]);

    return [...$donnees, ...compact('avant', 'apres', 'ancien', 'nouveau', 'note', 'appel', 'attestation', 'famille')];
}

function changement(AcademicGroup $de, AcademicGroup $vers): array
{
    return ['de' => $de->id, 'vers' => $vers->id, 'confirmation' => '1'];
}

test('l’élève et son parent gardent la note, l’attestation et leur accès ; seule la classe change', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien, 'avant' => $avant, 'apres' => $apres,
        'ancien' => $ancien, 'nouveau' => $nouveau, 'note' => $note, 'appel' => $appel, 'attestation' => $doc, 'famille' => $famille] = eleveQuiChange();
    $gestion = route('scolarite.gestion', [$dir, $site]);
    $this->actingAs($dir->user)->get($gestion)->assertSeeText('Changer de classe')->assertSeeText('Quatrième · B');
    $this->travelTo(now()->addMinute());
    $this->post(route('scolarite.classe', [$dir, $site, $annee]), changement($avant, $apres))->assertRedirect()->assertSessionHasNoErrors();
    $jour = now('Africa/Brazzaville')->isoFormat('Do MMMM YYYY');
    $this->get($gestion)->assertSeeText('En '.$apres->classe().' depuis le '.$jour)->assertSeeText('Avant : '.$avant->classe())
        ->assertSeeText('Une note communiquée en '.$avant->classe().' ne se corrige plus et ne se retire plus')->assertSeeText('Pour le faire, remettez d’abord l’élève dans cette classe.');

    $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertOk()->assertSeeText($apres->classe())->assertSeeText('Avant : '.$avant->classe())
        ->assertSee('<strong>16/20</strong>', false)->assertSeeText('Attestation fictive')->assertDontSeeText($dir->user->name);
    $this->get(route('scolarite.document', [$lien, $doc]))->assertOk();
    $this->actingAs($famille->user)->get(route('famille.enfant', $famille))->assertOk()->assertSeeText('Avant : '.$avant->classe())
        ->assertSeeText('Une note a été publiée')->assertSeeText('Attestation fictive')->assertDontSeeText($dir->user->name);
    $this->get(route('famille.avis', [$famille, 'resultats', $note]))->assertOk()->assertSee('16/20');
    $this->get(route('famille.avis', [$famille, 'documents', $doc]))->assertOk();
    $this->get(route('famille.avis', [$famille, 'presences', $appel]))->assertOk();

    // Le nouveau professeur voit l'élève, pas ses notes d'avant. L'ancien ne le voit plus, même par l'adresse directe.
    $alias = $annee->dossier->alias;
    $this->actingAs($nouveau->user)->get(route('enseignement.cours', $nouveau))->assertSee($alias)->assertDontSee('16/20');
    $this->actingAs($ancien->user)->get(route('enseignement.cours', $ancien))->assertOk()->assertDontSee($alias);
    $this->post(route('enseignement.resultat', [$ancien, $annee]), ['geste' => 'corriger', 'revision' => 2, 'note' => 3, 'motif' => 'Refus attendu'])->assertNotFound();

    // Qui, quand, d'où et vers où : dans le journal, sans le nom de l'élève.
    $trace = Activity::query()->where('event', 'changer_classe')->sole();
    expect($trace->causer_id)->toBe($dir->user_id)->and($trace->subject_id)->toBe($annee->id)
        ->and($trace->properties->only(['de', 'vers', 'mandat'])->all())->toEqual(['de' => $avant->id, 'vers' => $apres->id, 'mandat' => $dir->id])
        ->and($trace->toJson())->not->toContain($alias)
        ->and($note->fresh()->only(['academic_group_id', 'subject', 'score', 'revision']))->toBe($note->only(['academic_group_id', 'subject', 'score', 'revision']))
        ->and($annee->fresh()->closed_at)->toBeNull()->and($lien->fresh()->status)->toBe('actif')->and($famille->fresh()->status)->toBe('actif')
        ->and(Enrollment::query()->count())->toBe(1);
});

test('la même matière se note et se pointe dans la nouvelle classe, sans toucher à celle d’avant', function () {
    activerEssaiScolaire('professeur', 'famille');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'etudiant' => $eleve, 'lien' => $lien, 'avant' => $avant, 'apres' => $apres,
        'nouveau' => $nouveau, 'note' => $note, 'famille' => $famille] = eleveQuiChange();
    $this->actingAs($dir->user)->post(route('scolarite.classe', [$dir, $site, $annee]), changement($avant, $apres))->assertSessionHasNoErrors();
    $noter = route('enseignement.resultat', [$nouveau, $annee]);
    // Déjà pointé le matin dans l'ancienne classe : l'appel de la nouvelle classe entière doit quand même passer.
    $this->actingAs($nouveau->user)->get(route('enseignement.cours', $nouveau))->assertSeeText('1 élève reste à pointer.');
    $this->post(route('enseignement.appel', $nouveau), ['jour' => now('Africa/Brazzaville')->toDateString(), 'presents' => [$annee->id => '0']])->assertRedirect()->assertSessionHasNoErrors();
    $this->post($noter, ['geste' => 'saisir', 'revision' => 0, 'note' => 9])->assertSessionHasNoErrors();
    $this->post($noter, ['geste' => 'publier', 'revision' => 1, 'confirmation' => 1])->assertSessionHasNoErrors();
    expect($note->fresh()->score)->toBe('16')->and(AcademicResult::query()->count())->toBe(2)->and(AttendanceRecord::query()->count())->toBe(2);
    // Deux notes de la même matière : celle d'avant porte sa classe.
    $page = $this->actingAs($eleve)->get(route('scolarite.etudiant', $lien))->assertSee('16/20')->assertSee('9/20');
    expect(substr_count($page->getContent(), 'classe d’avant : '.$avant->classe()))->toBe(1);
    $this->actingAs($famille->user)->get(route('famille.enfant', $famille))->assertSeeText('classe d’avant : '.$avant->classe());
    $this->get(route('famille.avis', [$famille, 'resultats', $note]))->assertSeeText('classe d’avant : '.$avant->classe());
});

test('un appel parti avec un élève qui vient de changer de classe revient avec les autres choix, sans rien enregistrer', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'avant' => $avant, 'apres' => $apres, 'nouveau' => $cours] = eleveQuiChange();
    $reste = inscriptionFictive($site, null, $dir, $apres)['inscription'];
    $part = inscriptionFictive($site, null, $dir, $apres)['inscription'];
    $vue = route('enseignement.cours', $cours);
    $appel = ['jour' => now('Africa/Brazzaville')->toDateString(), 'presents' => [$reste->id => '0', $part->id => '1']];
    $this->actingAs($cours->user)->get($vue)->assertSeeText($part->dossier->alias);
    $this->actingAs($dir->user)->post(route('scolarite.classe', [$dir, $site, $part]), changement($apres, $avant))->assertSessionHasNoErrors();

    $avantEnvoi = AttendanceRecord::query()->count();
    $page = $this->actingAs($cours->user)->from($vue)->followingRedirects()->post(route('enseignement.appel', $cours), $appel)->assertOk()
        ->assertSeeText('La liste de la classe a changé')->assertDontSeeText($part->dossier->alias);
    $coches = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelectorAll('input[type=radio][checked]');
    expect($coches->length)->toBe(1)->and($coches->item(0)->getAttribute('name'))->toBe('presents['.$reste->id.']')->and($coches->item(0)->getAttribute('value'))->toBe('0')
        ->and(AttendanceRecord::query()->count())->toBe($avantEnvoi);

    $this->post(route('enseignement.appel', $cours), ['presents' => [$reste->id => '0']] + $appel)->assertSessionHasNoErrors();
    expect(AttendanceRecord::query()->count())->toBe($avantEnvoi + 1);
    // Le cours retiré, lui, reste introuvable.
    $cours->forceFill(['revoked_at' => now()])->save();
    $this->post(route('enseignement.appel', $cours), $appel)->assertNotFound();
});

test('deux changements dans la même minute : le doublon ne fait rien, l’écran dépassé est refusé, le retour marche', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'avant' => $avant, 'apres' => $apres, 'ancien' => $ancien, 'nouveau' => $nouveau, 'note' => $note] = eleveQuiChange();
    $tiers = AcademicGroup::factory()->for($site)->create(['school_year' => $avant->school_year, 'program' => 'Quatrième', 'label' => 'C']);
    $url = route('scolarite.classe', [$dir, $site, $annee]);
    $this->actingAs($dir->user)->post($url, changement($avant, $apres))->assertSessionHasNoErrors();
    $this->post($url, changement($avant, $apres))->assertSessionHasNoErrors();
    expect(Activity::query()->where('event', 'changer_classe')->count())->toBe(1);
    $this->post($url, changement($avant, $tiers))->assertSessionHasErrors('vers');
    expect($annee->fresh()->academic_group_id)->toBe($apres->id);
    $this->post($url, changement($apres, $avant))->assertSessionHasNoErrors();
    expect($annee->fresh()->academic_group_id)->toBe($avant->id)->and(Activity::query()->where('event', 'changer_classe')->count())->toBe(2);
    $this->actingAs($ancien->user)->get(route('enseignement.cours', $ancien))->assertSee($annee->dossier->alias)->assertSee('16/20');
    $this->actingAs($nouveau->user)->get(route('enseignement.cours', $nouveau))->assertDontSee($annee->dossier->alias);
});

test('une classe d’une autre école, d’un autre lieu ou d’une autre année est refusée, comme un compte sans ce droit', function () {
    activerEssaiScolaire('famille');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'avant' => $avant, 'apres' => $apres] = eleveQuiChange();
    $url = route('scolarite.classe', [$dir, $site, $annee]);
    $nord = Campus::factory()->for($site->institution)->create(['label' => 'Nord']);
    $ailleurs = inscriptionFictive(Campus::factory()->publiee()->create());
    $refusees = [
        AcademicGroup::factory()->for($nord)->create(['school_year' => $avant->school_year]),
        AcademicGroup::factory()->for($site)->create(['school_year' => '2031-2032']),
        $ailleurs['inscription']->groupe,
    ];
    $this->actingAs($dir->user);
    foreach ($refusees as $groupe) {
        $this->post($url, changement($avant, $groupe))->assertNotFound();
        $this->get(route('scolarite.gestion', [$dir, $site]))->assertDontSee($groupe->id);
    }
    $this->post($url, [...changement($avant, $apres), 'confirmation' => null])->assertSessionHasErrors('confirmation');
    $this->post(route('scolarite.classe', [$dir, $site, $ailleurs['inscription']]), changement($avant, $apres))->assertNotFound();
    $this->actingAs($ailleurs['direction']->user)->post($url, changement($avant, $apres))->assertNotFound();
    $this->post(route('scolarite.classe', [$ailleurs['direction'], $site, $annee]), changement($avant, $apres))->assertNotFound();
    // Le secrétariat prépare un dossier, il ne décide pas de ce que les professeurs voient.
    $secretariat = SchoolMembership::factory()->gestionnaire($site)->create();
    $this->actingAs($secretariat->user)->post(route('scolarite.classe', [$secretariat, $site, $annee]), changement($avant, $apres))->assertNotFound();
    // Un parent qui travaille à l'école ne déplace pas son propre enfant.
    $parent = SchoolMembership::factory()->directeurDuSite($nord)->create();
    AcademicLink::factory()->for($dir->user)->verifie($annee, $parent)->create(['kind' => 'famille']);
    $this->actingAs($dir->user)->post($url, changement($avant, $apres))->assertForbidden();
    AcademicLink::query()->where('user_id', $dir->user_id)->delete();
    $annee->forceFill(['closed_at' => now()])->save();
    $this->post($url, changement($avant, $apres))->assertConflict();
    expect($annee->fresh()->academic_group_id)->toBe($avant->id)->and(Activity::query()->where('event', 'changer_classe')->exists())->toBeFalse();
});

test('un dossier déjà passé par une autre inscription dans la classe choisie le dit', function () {
    activerEssaiScolaire();
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee, 'avant' => $avant, 'apres' => $apres] = eleveQuiChange();
    Enrollment::factory()->for($apres, 'groupe')->for($annee->dossier, 'dossier')->create(['closed_at' => now()]);
    $this->actingAs($dir->user)->post(route('scolarite.classe', [$dir, $site, $annee]), changement($avant, $apres))->assertSessionHasErrors('vers');
    expect($annee->fresh()->academic_group_id)->toBe($avant->id);
});

test('la base garde les classes de chaque inscription et refuse une note dans une classe où l’élève n’a jamais été', function () {
    ['inscription' => $annee, 'avant' => $avant, 'apres' => $apres, 'nouveau' => $nouveau, 'note' => $note] = eleveQuiChange();
    $demande = ResultCorrection::factory()->for($note, 'resultat')->create();
    expect(DB::table('enrollment_groups')->where('enrollment_id', $annee->id)->pluck('academic_group_id')->all())->toBe([$avant->id])
        ->and(fn () => DB::transaction(fn () => AcademicResult::factory()->for($nouveau, 'auteur')->for($annee, 'inscription')->create()))->toThrow('result_enrollment');
    $annee->forceFill(['academic_group_id' => $apres->id])->save();
    AcademicResult::factory()->for($nouveau, 'auteur')->for($annee, 'inscription')->create();
    expect(DB::table('enrollment_groups')->where('enrollment_id', $annee->id)->count())->toBe(2)
        ->and($demande->fresh()->status)->toBe('attente');
    // Revenir en arrière effacerait la preuve d'un passage : la migration refuse.
    $migration = require database_path('migrations/2026_12_28_100000_keep_the_groups_of_an_enrollment.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
});
