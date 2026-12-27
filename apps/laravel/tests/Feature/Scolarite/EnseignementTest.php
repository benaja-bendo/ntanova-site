<?php

use App\Actions\Mandats\QuitterEcole;
use App\Actions\Mandats\RetirerMandat;
use App\Models\AttendanceRecord;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Support\DatesScolaires;
use Dom\HTMLDocument;
use Spatie\Activitylog\Models\Activity;

function remplacementFictif(Enrollment $inscription, User $professeur, array $options = []): array
{
    $jour = now('Africa/Brazzaville');

    return [...['groupe' => $inscription->academic_group_id, 'email' => $professeur->email, 'matiere' => 'Littérature', 'droits' => ['appel'],
        'repondre_avant' => $jour->copy()->addDays(2)->toDateString(), 'debut' => $jour->copy()->addDay()->toDateString(),
        'fin' => $jour->copy()->addDays(15)->toDateString(), 'confirmation' => 1], ...$options];
}

function pointageFictif(Enrollment $eleve, string $present = '1'): array
{
    return ['jour' => now('Africa/Brazzaville')->toDateString(), 'presents' => [$eleve->id => $present]];
}

test('la direction confie un remplacement de deux semaines à un seul groupe, invitation et dates distinctes', function () {
    activerEssaiScolaire();
    ['site' => $site,'direction' => $dir,'inscription' => $annee] = inscriptionFictive();
    $prof = User::factory()->create();
    $nord = Campus::factory()->for($site->institution)->create(['label' => 'Nord']);
    $autre = inscriptionFictive($nord)['inscription'];
    $url = route('enseignement.equipe', [$dir, $site]);
    $champs = remplacementFictif($annee, $prof);
    $this->actingAs($dir->user)->get($url)->assertNotFound();
    $this->post($url, $champs)->assertNotFound();
    $this->get(route('scolarite.gestion', [$dir, $site]))->assertDontSee('Affectations des professeurs');
    activerEssaiScolaire('professeur');
    $secretariat = SchoolMembership::factory()->gestionnaire($site)->create();
    $this->actingAs($secretariat->user)->post(route('enseignement.inviter', [$secretariat, $site]), $champs)->assertNotFound();
    $this->actingAs($dir->user)->get(route('scolarite.gestion', [$dir, $site]))->assertSee($url);
    $this->get($url)->assertOk()->assertSee('Confier un cours')->assertSee($annee->academic_group_id)->assertDontSee($autre->academic_group_id);
    $this->post($url, [...$champs, 'groupe' => $autre->academic_group_id])->assertNotFound();
    $this->post($url, [...$champs, 'email' => $dir->user->email])->assertForbidden();
    $this->post($url, [...$champs, 'droits' => ['appel', 'direction']])->assertSessionHasErrors('droits.1');
    foreach ([1, 2] as $i) {
        $this->post($url, $champs)->assertRedirect()->assertSessionHasNoErrors();
    }
    $cours = TeachingAssignment::sole();
    $this->post($url, [...$champs, 'droits' => ['publier']])->assertSessionHasErrors('groupe');
    $this->get($url)->assertSee('Invitation en attente');
    $vue = route('enseignement.cours', $cours);
    $appel = route('enseignement.appel', $cours);
    $this->get($vue)->assertNotFound();
    $reponse = route('enseignement.repondre', $cours);
    $this->post($reponse, ['geste' => 'accepter', 'revision' => 1])->assertNotFound();
    $this->actingAs($prof)->get(route('enseignement.index'))->assertSee('Accepter ce cours')->assertDontSee($annee->dossier->alias);
    $this->get($vue)->assertNotFound();
    $this->post($reponse, ['geste' => 'accepter', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();
    $this->post($reponse, ['geste' => 'accepter', 'revision' => 1])->assertConflict();
    $this->get($vue)->assertNotFound();
    $this->get(route('mon-compte'))->assertDontSee($site->institution->name);
    $this->travelTo(DatesScolaires::aMinuit($champs['debut']));
    $this->get(route('mon-compte'))->assertSee($site->institution->name);
    $this->get(route('ecole.choisir', $site->institution))->assertRedirect($vue);
    $this->get($vue)->assertSee('Professeur');
    $this->get($vue)->assertOk()->assertSee($annee->dossier->alias)->assertDontSee($annee->dossier->reference)
        ->assertDontSee($autre->dossier->alias)->assertSee('Présent')->assertDontSee('Publier')->assertDontSee('Saisir');
    $this->post(route('enseignement.appel', $cours), pointageFictif($autre))->assertSessionHasErrors('liste');
    expect(AttendanceRecord::count())->toBe(0);
    $premier = pointageFictif($annee);
    $this->post($appel, $premier)->assertRedirect()->assertSessionHasNoErrors();
    $this->post($appel, $premier)->assertRedirect()->assertSessionHasNoErrors();
    $this->post($appel, pointageFictif($annee, '0'))->assertConflict();
    $this->get($vue)->assertSee('Présence enregistrée');
    $this->travelTo(DatesScolaires::aMinuit($champs['fin'])->subSecond());
    $this->post($appel, $premier)->assertSessionHasErrors('jour');
    $dernier = pointageFictif($annee);
    $this->get($vue)->assertOk()->assertSee('Absent');
    $this->travel(1)->seconds();
    $this->post($appel, $dernier)->assertNotFound();
    $this->get($vue)->assertNotFound();
    $this->get(route('mon-compte'))->assertDontSee($site->institution->name);
    expect(AttendanceRecord::sole()->cours->user_id)->toBe($prof->id)
        ->and(Activity::where('event', 'appel')->sole()->causer_id)->toBe($prof->id);
});

test('la même personne voit ses choix de rôle mais son inscription reste hors de son registre d’appel même après restitution', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $moi,'etudiant' => $personne,'lien' => $lien] = inscriptionFictive();
    $autre = inscriptionFictive($site, null, $dir, $moi->groupe)['inscription'];
    $cours = TeachingAssignment::factory()->for($moi->groupe, 'groupe')->for($dir, 'mandat')->for($personne)->create();
    $vue = route('enseignement.cours', $cours);
    $appel = route('enseignement.appel', $cours);
    $this->actingAs($personne)->get(route('ecole.choisir', $site->institution))->assertSee('Étudiant')->assertSee('Professeur');
    $this->get(route('scolarite.etudiant', $lien))->assertSee($moi->dossier->alias)->assertDontSee($autre->dossier->alias);
    $this->get($vue)->assertSee($autre->dossier->alias)->assertDontSee($moi->dossier->alias);
    $this->post($appel, pointageFictif($moi))->assertSessionHasErrors('liste');
    $this->post(route('scolarite.repondre', $lien), ['geste' => 'retirer', 'revision' => 1])->assertSessionHasNoErrors();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    $this->get($vue)->assertSee($autre->dossier->alias)->assertDontSee($moi->dossier->alias);
    $this->post($appel, pointageFictif($moi))->assertSessionHasErrors('liste');
    $this->post(route('enseignement.appel', $cours), pointageFictif($autre))->assertSessionHasNoErrors();
    $this->actingAs($dir->user)->post(route('enseignement.retirer', [$dir, $site, $cours]), ['confirmation' => 'on', 'revision' => 1])->assertSessionHasNoErrors();
    $this->actingAs($personne)->get($vue)->assertNotFound();
    $this->post(route('enseignement.appel', $cours), pointageFictif($autre))->assertNotFound();
    expect(AttendanceRecord::sole()->enrollment_id)->toBe($autre->id);
});

test('une direction peut enseigner sur invitation d’une autre direction compétente et son cours survit à la passation', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $annee] = inscriptionFictive();
    $general = SchoolMembership::factory()->directeurEtablissement($site->institution)->create();
    $url = route('enseignement.equipe', [$general, $site]);
    $champs = remplacementFictif($annee, $dir->user, ['debut' => now('Africa/Brazzaville')->toDateString()]);
    $this->actingAs($general->user)->post($url, $champs)->assertSessionHasNoErrors();
    $this->post($url, [...$champs, 'matiere' => 'Histoire'])->assertSessionHasNoErrors();
    $cours = TeachingAssignment::where('subject', 'Littérature')->sole();
    $attente = TeachingAssignment::where('subject', 'Histoire')->sole();
    $this->actingAs($dir->user)->post(route('enseignement.repondre', $cours), ['geste' => 'accepter', 'revision' => 1])->assertSessionHasNoErrors();
    app(RetirerMandat::class)->handle($general, 'Fin de la direction générale.', $general->user);
    $this->get(route('ecole.choisir', $site->institution))->assertSee('Professeur')->assertSee($dir->libelle());
    $this->get(route('enseignement.cours', $cours))->assertOk()->assertDontSee('Gérer mon équipe');
    $this->post(route('enseignement.repondre', $attente), ['geste' => 'accepter', 'revision' => 1])->assertConflict();
    expect($attente->fresh()->revoked_at)->not->toBeNull()->and($cours->fresh()->revoked_at)->toBeNull();
    $this->post(route('enseignement.repondre', $cours), ['geste' => 'retirer', 'confirmation' => 1, 'revision' => 2])->assertSessionHasNoErrors();
    $this->get(route('enseignement.cours', $cours))->assertNotFound();
    $this->get(route('ecole.page.espace', $site->public_number))->assertOk();
});

test('la date limite de réponse et le départ complet sont relus même dans une session existante', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site,'direction' => $dir,'inscription' => $annee,'etudiant' => $compte,'lien' => $lien] = inscriptionFictive();
    $fabrique = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->for($compte);
    $invitation = $fabrique->create(['accepted_at' => null]);
    $this->travelTo($invitation->fresh()->invitation_expires_at);
    $this->actingAs($compte)->get(route('enseignement.index'))->assertSee('Invitation indisponible')->assertDontSee('Accepter ce cours');
    $this->post(route('enseignement.repondre', $invitation), ['geste' => 'accepter', 'revision' => 1])->assertConflict();
    $cours = $fabrique->create(['subject' => 'Histoire']);
    $this->get(route('enseignement.cours', $cours))->assertOk();
    $action = app(QuitterEcole::class);
    $preuve = $action->handle($compte, $site->institution_id, null)['preuve'];
    $nouveau = $fabrique->create(['subject' => 'Écriture']);
    $this->post(route('acces.quitter', $site->institution), ['confirmation' => 1, 'preuve' => $preuve])->assertConflict();
    $this->get(route('acces.index'))->assertSee('Écriture');
    $this->get(route('acces.consequences', $site->institution))->assertOk();
    $actualisee = $action->handle($compte, $site->institution_id, null)['preuve'];
    $this->post(route('acces.quitter', $site->institution), ['confirmation' => 1, 'preuve' => $actualisee])->assertRedirect()->assertSessionHasNoErrors();
    $this->get(route('enseignement.cours', $nouveau))->assertNotFound();
    $this->get(route('scolarite.etudiant', $lien))->assertNotFound();
    expect($annee->fresh()->closed_at)->toBeNull()->and($cours->fresh()->revoked_at)->not->toBeNull();
});

test('« Mes cours » ne se montre qu’avec une affectation en attente ou active', function () {
    activerEssaiScolaire('professeur');
    ['direction' => $dir, 'inscription' => $annee, 'etudiant' => $eleve] = inscriptionFictive();
    $lien = 'Mes cours';
    $this->actingAs($eleve)->get(route('mon-compte'))->assertOk()->assertDontSee($lien);
    $this->get(route('enseignement.index'))->assertOk();
    $cours = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->for($eleve)->create();
    $voir = fn (array $etat) => tap($cours)->forceFill(['accepted_at' => now(), 'revoked_at' => null, 'starts_at' => now()->subDay(),
        'ends_at' => now()->addWeek(), 'invitation_expires_at' => now()->addDay(), ...$etat])->save();
    foreach ([['accepted_at' => null], [], ['starts_at' => now()->addDay()]] as $ouverte) {
        $voir($ouverte);
        $this->get(route('mon-compte'))->assertSee($lien);
    }
    foreach ([['accepted_at' => null, 'invitation_expires_at' => now()->subDay()], ['revoked_at' => now()], ['accepted_at' => now()->subWeek(), 'invitation_expires_at' => now()->subDays(2), 'starts_at' => now()->subWeek(), 'ends_at' => now()->subMinute()]] as $fermee) {
        $voir($fermee);
        $this->get(route('mon-compte'))->assertDontSee($lien);
    }
});

test('un professeur part de ses cours, voit l’appel à faire, et un cours retiré s’explique à lui seul', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site, 'direction' => $dir, 'inscription' => $moi, 'etudiant' => $prof] = inscriptionFictive();
    $eleve = inscriptionFictive($site, null, $dir, $moi->groupe)['inscription'];
    $cours = TeachingAssignment::factory()->for($moi->groupe, 'groupe')->for($dir, 'mandat')->for($prof)->create(['permissions' => ['appel']]);
    $depart = route('enseignement.index');
    $vue = route('enseignement.cours', $cours);

    // Son propre dossier ne compte pas : il ne se pointe pas lui-même.
    $this->actingAs($prof)->get($depart)->assertOk()->assertSeeText('1 élève à pointer')->assertSeeText('Faire l’appel')->assertSee($vue, false);
    $this->post(route('enseignement.appel', $cours), pointageFictif($eleve))->assertSessionHasNoErrors();
    $this->get($depart)->assertSeeText('L’appel d’aujourd’hui est fait.')->assertDontSeeText('Faire l’appel');

    $cours->forceFill(['revoked_at' => now()])->save();
    $this->get($vue)->assertNotFound()->assertSeeText('Ce cours ne vous est plus confié.')->assertSee($depart, false)
        ->assertDontSeeText($eleve->dossier->alias)->assertDontSeeText($cours->subject);
    $this->post(route('enseignement.appel', $cours), pointageFictif($eleve))->assertNotFound()->assertSeeText('n’a pas été pris en compte');
    $this->get($depart)->assertDontSee($vue, false);
    $this->actingAs(User::factory()->create())->get($vue)->assertNotFound()->assertDontSeeText('Ce cours ne vous est plus confié.');
});

test('l’appel se choisit puis s’enregistre en une fois : rien n’est coché d’avance, et rien ne se change après', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site, 'direction' => $dir, 'inscription' => $annee] = inscriptionFictive();
    $autre = inscriptionFictive($site, null, $dir, $annee->groupe)['inscription'];
    $ailleurs = inscriptionFictive(Campus::factory()->for($site->institution)->create(['label' => 'Nord']))['inscription'];
    $cours = TeachingAssignment::factory()->for($annee->groupe, 'groupe')->for($dir, 'mandat')->create(['permissions' => ['appel']]);
    $vue = route('enseignement.cours', $cours);
    $appel = route('enseignement.appel', $cours);
    $lire = fn () => HTMLDocument::createFromString($this->get($vue)->assertOk()->getContent(), LIBXML_NOERROR);

    $page = $this->actingAs($cours->user)->get($vue)->assertDontSeeText('Repère du groupe')->assertDontSeeText(substr($annee->id, -8));
    $page->assertSeeText('Une fois enregistré, un appel ne se change plus.');
    $doc = $lire();
    expect($doc->querySelectorAll('input[type=radio][name^="presents["]')->length)->toBe(4)
        ->and($doc->querySelectorAll('input[type=radio][checked]')->length)->toBe(0);

    $jour = now('Africa/Brazzaville')->toDateString();
    $this->from($vue)->post($appel, ['jour' => $jour])->assertSessionHasErrors('presents');
    // Un élève d'un autre groupe glissé dans l'envoi : rien n'est gardé, pour personne.
    $this->post($appel, ['jour' => $jour, 'presents' => [$annee->id => '1', $ailleurs->id => '1']])->assertRedirect($vue)->assertSessionHasErrors('liste');
    $this->post($appel, ['jour' => $jour, 'presents' => ['pas-un-identifiant' => '1']])->assertNotFound();
    expect(AttendanceRecord::count())->toBe(0);

    $this->post($appel, ['jour' => $jour, 'presents' => [$annee->id => '1', $autre->id => '0']])->assertRedirect($vue)
        ->assertSessionHas('status', 'Appel enregistré : 1 présent, 1 absent. Tous les élèves sont pointés.');
    expect(AttendanceRecord::pluck('present', 'enrollment_id')->all())->toEqual([$annee->id => true, $autre->id => false])
        ->and(Activity::where('event', 'appel')->count())->toBe(2)->and($lire()->querySelectorAll('input[type=radio]')->length)->toBe(0);
    $this->get($vue)->assertSeeText('Présence enregistrée')->assertSeeText('Absence enregistrée');
    $this->post($appel, pointageFictif($autre, '1'))->assertConflict();
});

test('la classe entière tient sur un écran, et l’appel dit combien d’élèves restent à pointer', function () {
    activerEssaiScolaire('professeur');
    ['site' => $site, 'direction' => $dir, 'inscription' => $premier] = inscriptionFictive();
    foreach (range(2, 32) as $i) {
        $eleves[$i] = inscriptionFictive($site, null, $dir, $premier->groupe)['inscription'];
    }
    $cours = TeachingAssignment::factory()->for($premier->groupe, 'groupe')->for($dir, 'mandat')->create(['permissions' => ['appel']]);
    $vue = route('enseignement.cours', $cours);
    $page = $this->actingAs($cours->user)->get($vue)->assertOk()->assertSeeText('32 élèves restent à pointer.');
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    expect($doc->querySelectorAll('.eleve-cours')->length)->toBe(32)
        // Les choix se gardent pour ce cours, ce jour et cette connexion.
        ->and($doc->querySelector('#appel')->getAttribute('data-appel'))->toBe($cours->id)
        ->and($doc->querySelector('.sortie-espace')->getAttribute('data-jour'))->toBe(now('Africa/Brazzaville')->toDateString())
        ->and($doc->querySelector('.sortie-espace')->getAttribute('data-seance'))->not->toBe('')->not->toContain(session()->getId());

    $presents = array_map(fn (): string => '1', array_flip(array_map(fn ($eleve) => $eleve->id, array_slice($eleves, 0, 30))));
    $this->from($vue)->post(route('enseignement.appel', $cours), ['jour' => now('Africa/Brazzaville')->toDateString(), 'presents' => $presents])
        ->assertSessionHas('status', 'Appel enregistré : 30 présents, 0 absent. 2 élèves restent à pointer.');
    $this->get($vue)->assertSeeText('2 élèves restent à pointer.');
});
