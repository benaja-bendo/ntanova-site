<?php

use App\Actions\Formations\ConstaterFormation;
use App\Actions\Formations\ContenuFormation;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

/*
 * Une école sans compte : le fondateur habilité publie une formation seul, en disant d'où elle vient.
 * Dès qu'une personne représente l'école, c'est elle qui confirme.
 */

beforeEach(function () {
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->create(['public_slug' => 'atelier', 'public_number' => 700306, 'city' => 'Ouesso']);
    $this->site->institution->update(['name' => 'Atelier des métiers fictif']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'technique']);
    $this->menuiserie = CampusProgram::factory()->for($this->site)->create([
        'cycle' => 'technique', 'title' => 'Menuiserie', 'public_code' => 'menuiserie', 'schedules' => ['jour'],
        'details_declared_on' => now()->subDays(20)->toDateString(), 'source' => 'ecole',
    ]);
    $this->fondateur = agentInterne('fondateur');
    $this->actingAs($this->fondateur)->withSession(preuveDeSecondFacteur($this->fondateur));
    $this->accueil = route('admin.formations.site', $this->site);
    $this->publication = route('admin.formations.publier-fondateur', $this->site);
    $this->hier = now()->subDay()->toDateString();
    $this->ebenisterie = [
        'geste' => 'apercu', 'titre' => 'Ébénisterie', 'cycle' => 'technique', 'duree' => '6', 'unite' => 'mois', 'rythmes' => ['soir'],
        'date' => $this->hier, 'source_origin' => 'declaration_ecole', 'source_reference' => 'Appel avec le responsable',
    ];
    $this->adresse = fn (string $geste, mixed ...$cible): string => route('admin.formations.preparer', [$this->site, $geste, ...$cible]);
    $this->apercevoir = fn (string $url, array $champs) => $this->post($url, ['preuve' => preuveDeFormation($this->get($url))] + $champs);
});

it('ajoute une formation en deux gestes, avec sa source, et la recherche la trouve', function () {
    $url = ($this->adresse)('creer');
    $this->get($this->accueil)->assertOk()->assertSee($url)->assertSeeText('Ajouter une formation')->assertDontSeeText('Demander une formation manquante');
    $version = $this->site->page_version;

    $apercu = ($this->apercevoir)($url, $this->ebenisterie)->assertOk()
        ->assertSeeTextInOrder(['Ce que verront les familles', 'Ébénisterie', '6 mois · Le soir', 'D’après l’établissement, le '.now()->subDay()->isoFormat('Do MMMM YYYY')])
        ->assertSeeText('Publier');
    $this->assertDatabaseCount('program_proposals', 0);
    $this->get('/ecoles/?q=ebenisterie+soir')->assertOk()->assertDontSeeText('Atelier des métiers fictif');

    $preuve = ['preuve' => preuveDeFormation($apercu), 'titre' => 'Substitution'];
    $this->post($this->publication, $preuve)->assertRedirect()->assertSessionHasNoErrors();
    $item = ProgramProposal::sole();
    expect($item->only(['status', 'founder_exception', 'author_id', 'decided_by', 'published_by', 'membership_id', 'missing']))->toBe([
        'status' => 'diffusee', 'founder_exception' => true, 'author_id' => $this->fondateur->id,
        'decided_by' => $this->fondateur->id, 'published_by' => $this->fondateur->id, 'membership_id' => null, 'missing' => null,
    ])->and($item->evidence['provenance'])->toBe([
        'source_origin' => 'declaration_ecole', 'source_reference' => 'Appel avec le responsable', 'source_date' => $this->hier,
    ])->and($this->site->refresh()->page_version)->toBe($version + 1);
    expect(Activity::query()->where('subject_id', $item->id)->orderBy('id')->pluck('event')->all())->toBe(['envoyer', 'decider_publication_fondateur']);
    $this->assertDatabaseHas('publication_decisions', ['campus_id' => $this->site->id, 'actor_id' => $this->fondateur->id, 'action' => 'corriger_fondateur']);
    expect(json_encode([DB::table('program_proposals')->sole(), DB::table('publication_decisions')->sole()], JSON_THROW_ON_ERROR))->not->toContain('Appel avec');

    $this->get($this->accueil)->assertOk()->assertSeeText('Déclaration d’une école')->assertSeeText('Appel avec le responsable')->assertDontSeeText('Substitution');
    $this->get(route('admin.historique'))->assertOk()->assertSeeText('(NTanova) a publié ce changement, sans deuxième personne.')->assertSeeText('Pourquoi : Appel avec le responsable');
    $this->get('/ecoles/?q=ebenisterie+soir')->assertOk()->assertSeeText('Atelier des métiers fictif');
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeTextInOrder(['Ébénisterie', '6 mois · Le soir', 'D’après l’établissement, le '.now()->subDay()->isoFormat('Do MMMM YYYY')])
        ->assertDontSee('Appel avec')->assertDontSeeText('confirmée');

    // Deuxième appui sur le même bouton : rien ne se refait.
    $this->post($this->publication, $preuve)->assertRedirect()->assertSessionHasNoErrors();
    $this->assertDatabaseCount('campus_programs', 2);
    $this->assertDatabaseCount('program_proposals', 1);
    expect($this->site->refresh()->page_version)->toBe($version + 1);
});

it('ne dit pas « publié » pour une saisie reprise en arrière après la publication', function () {
    $url = ($this->adresse)('creer');
    $formulaire = ['preuve' => preuveDeFormation($this->get($url))];
    $this->post($this->publication, ['preuve' => preuveDeFormation($this->post($url, $formulaire + $this->ebenisterie))])->assertSessionHasNoErrors();
    $reprise = preuveDeFormation($this->post($url, ['titre' => 'Ébénisterie d’art'] + $formulaire + $this->ebenisterie));
    $this->post($this->publication, ['preuve' => $reprise])->assertRedirect($this->accueil)
        ->assertSessionHasErrors(['formation' => 'Cette saisie a déjà été publiée. Pour la corriger, pars de la formation dans la liste.']);
    expect(CampusProgram::query()->orderBy('title')->pluck('title')->all())->toEqualCanonicalizing(['Menuiserie', 'Ébénisterie']);
});

it('publie un groupe et ses heures sans changer l’origine du reste de la formation', function () {
    $url = ($this->adresse)('ajouter_groupe', $this->menuiserie);
    $apercu = ($this->apercevoir)($url, [
        'geste' => 'apercu', 'groupe' => 'Adultes du mardi', 'etat' => 'inconnu', 'date' => $this->hier,
        'source_origin' => 'relais', 'source_reference' => 'Affiche de l’entrée',
        'seances' => [['jour' => '2', 'debut' => '18:30', 'fin' => '20:00'], ['jour' => '', 'debut' => '', 'fin' => '']],
    ])->assertOk()->assertSeeTextInOrder(['Menuiserie', 'Adultes du mardi', 'Mardi de 18 h 30 à 20 h 00', 'Vu sur place, le']);
    $this->post($this->publication, ['preuve' => preuveDeFormation($apercu)])->assertSessionHasNoErrors();

    $veille = now()->subDay()->isoFormat('Do MMMM YYYY');
    $page = $this->site->adressePublique().'/';
    $this->get($page)->assertOk()->assertSeeTextInOrder([
        'Menuiserie', 'D’après l’établissement, le '.now()->subDays(20)->isoFormat('Do MMMM YYYY'), 'Adultes du mardi', 'Mardi de 18 h 30 à 20 h 00', 'Vu sur place, le '.$veille,
    ]);

    // Le contrôle automatique lit la vraie page : « En ligne ».
    $item = ProgramProposal::sole();
    $lien = '?formation=menuiserie&groupe='.$this->menuiserie->refresh()->sessions[0]['code'];
    Http::fake([$page => Http::response($this->get($page)->getContent()), $page.$lien => Http::response($this->get($page.$lien)->getContent())]);
    expect(app(ConstaterFormation::class)->handle($item))->toBeTrue()->and($item->refresh()->etat())->toStartWith('En ligne');
});

it('corrige puis retire une formation, toujours seul', function () {
    $corriger = ($this->adresse)('corriger', $this->menuiserie);
    $apercu = ($this->apercevoir)($corriger, ['titre' => 'Menuiserie et charpente', 'source_origin' => 'fondateur'] + $this->ebenisterie)->assertOk()
        ->assertSeeTextInOrder(['Menuiserie et charpente', 'D’après NTanova, le']);
    $this->post($this->publication, ['preuve' => preuveDeFormation($apercu)])->assertSessionHasNoErrors();
    // Même appui rejoué alors que la formation a changé de version.
    $this->post($this->publication, ['preuve' => preuveDeFormation($apercu)])->assertRedirect()->assertSessionHasNoErrors();
    $page = $this->site->adressePublique().'/';
    $this->get($page)->assertOk()->assertSeeTextInOrder(['Menuiserie et charpente', 'D’après NTanova, le']);
    expect(ProgramProposal::sole()->evidence['provenance']['source_origin'])->toBe('fondateur');

    $retirer = ($this->adresse)('retirer', $this->menuiserie);
    $source = Arr::only($this->ebenisterie, ['geste', 'date', 'source_origin', 'source_reference']);
    $apercu = ($this->apercevoir)($retirer, ['motif' => 'Le responsable a arrêté ce cours.'] + $source)->assertOk()->assertSeeText('Menuiserie et charpente');
    $this->post($this->publication, ['preuve' => preuveDeFormation($apercu)])->assertSessionHasNoErrors()
        ->assertSessionHas('status', fn (string $message): bool => str_starts_with($message, 'C’est retiré.'));
    $this->post($this->publication, ['preuve' => preuveDeFormation($apercu)])->assertRedirect()->assertSessionHasNoErrors();
    $this->get($page)->assertOk()->assertDontSeeText('Menuiserie et charpente')->assertDontSee('a arrêté ce cours');
    expect($this->menuiserie->refresh()->retired_at)->not->toBeNull()->and(ProgramProposal::query()->count())->toBe(2);
});

it('dit aux familles qui a donné le renseignement', function (string $origine, string $phrase) {
    $apercu = ($this->apercevoir)(($this->adresse)('creer'), ['source_origin' => $origine] + $this->ebenisterie)->assertOk()->assertSeeText($phrase);
    $this->post($this->publication, ['preuve' => preuveDeFormation($apercu)])->assertSessionHasNoErrors();
    $this->get($this->site->adressePublique().'/?formation='.CampusProgram::query()->where('title', 'Ébénisterie')->sole()->public_code)
        ->assertOk()->assertSeeText($phrase.', le '.now()->subDay()->isoFormat('Do MMMM YYYY'));
})->with([
    'dit par l’école' => ['declaration_ecole', 'D’après l’établissement'], 'vu par un relais' => ['relais', 'Vu sur place'],
    'recherche du fondateur' => ['fondateur', 'D’après NTanova'], 'visiteur' => ['signalement', 'D’après NTanova'], 'institution' => ['institutionnel', 'D’après NTanova'],
]);

it('garde toute la saisie quand la source ou un renseignement manque', function (array $manque, string $message) {
    $reponse = ($this->apercevoir)(($this->adresse)('creer'), $manque + $this->ebenisterie)->assertUnprocessable()
        ->assertSeeText($message)->assertDontSeeText('Publier')->assertSessionMissing('_old_input');
    foreach (array_diff_key(['titre' => 'value="Ébénisterie"', 'duree' => 'value="6"', 'source_reference' => 'value="Appel avec le responsable"'], $manque) as $attendu) {
        $reponse->assertSee($attendu, false);
    }
    expect($reponse->getContent())->toMatch('/value="soir"[^>]*checked/');
    $this->assertDatabaseCount('program_proposals', 0);
})->with([
    'origine' => [['source_origin' => ''], 'Il manque l’origine de ce renseignement.'],
    'origine inventée' => [['source_origin' => 'rumeur'], 'Il manque l’origine de ce renseignement.'],
    'date' => [['date' => ''], 'Il manque la date de ce renseignement.'],
    'date future' => [['date' => '2100-01-01'], 'La date du renseignement ne peut pas être dans le futur.'],
    'référence' => [['source_reference' => '  '], 'Il manque une référence'],
    'titre' => [['titre' => ''], 'Il manque le nom de la formation.'],
    'tarif' => [['application_fee_xaf' => '25000'], 'Un tarif ne se publie pas ici'],
]);

it('prévient dès l’aperçu que la formation existe déjà', function () {
    ($this->apercevoir)(($this->adresse)('creer'), ['titre' => 'menuiserie'] + $this->ebenisterie)->assertUnprocessable()
        ->assertSeeText('existe déjà')->assertSee('value="menuiserie"', false);
});

it('signale une formation du même nom quand un seul des deux diplômes est connu', function (?string $enLigne, string $saisi, bool $signale) {
    $this->menuiserie->forceFill(['diploma' => $enLigne])->save();
    $reponse = ($this->apercevoir)(($this->adresse)('creer'), ['titre' => 'menuiserie', 'diplome' => $saisi] + $this->ebenisterie)->assertOk();
    if ($signale) {
        $reponse->assertSeeText('Même nom, même niveau')->assertSee(($this->adresse)('corriger', $this->menuiserie), false);
    } else {
        $reponse->assertDontSeeText('Même nom, même niveau');
    }
    // Un avertissement, pas un refus : deux formations proches peuvent vraiment exister.
    $this->post($this->publication, ['preuve' => preuveDeFormation($reponse)])->assertSessionHasNoErrors();
    $this->assertDatabaseCount('campus_programs', 2);
})->with([
    'diplôme oublié dans la saisie' => ['cap', '', true], 'diplôme absent de la page' => [null, 'cap', true], 'deux diplômes différents' => ['cap', 'bt', false],
]);

it('prépare une question pour l’école quand le renseignement manque', function () {
    $this->get(($this->adresse)('creer'))->assertOk()->assertSee(($this->adresse)('creer').'?question=1', false);
    $url = ($this->adresse)('creer').'?question=1';
    $this->post($url, [
        'preuve' => preuveDeFormation($this->get($url)->assertSeeText('Préparer une question')), 'geste' => 'demander', 'manque' => 'offre', 'origine' => 'relecture',
        'question' => 'Quels cours proposez-vous le soir ?', 'suivi' => now('Africa/Brazzaville')->addWeek()->toDateString(),
    ])->assertRedirect($this->accueil)->assertSessionHasNoErrors();
    expect(ProgramProposal::sole()->only(['status', 'missing', 'founder_exception']))->toBe(['status' => 'preparee', 'missing' => 'offre', 'founder_exception' => false]);
    $this->get($this->accueil)->assertOk()->assertSeeText('Quels cours proposez-vous le soir ?');
});

it('n’ouvre ce droit ni à l’administrateur ordinaire ni à une adresse appelée à la main', function () {
    $apercu = preuveDeFormation(($this->apercevoir)(($this->adresse)('creer'), $this->ebenisterie));
    $admin = agentInterne('administrateur');
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin));
    $this->get($this->accueil)->assertOk()->assertSeeText('Demander une formation manquante')->assertDontSeeText('Ajouter une formation');
    ($this->apercevoir)(($this->adresse)('creer'), $this->ebenisterie)->assertUnprocessable();
    $this->post($this->publication, ['preuve' => $apercu])->assertForbidden();

    // Un autre fondateur ne publie pas l'aperçu d'un collègue, ni un formulaire jamais relu.
    $autre = agentInterne('fondateur');
    $this->actingAs($autre)->withSession(preuveDeSecondFacteur($autre));
    $this->post($this->publication, ['preuve' => $apercu])->assertConflict();
    $this->post($this->publication, ['preuve' => preuveDeFormation($this->get(($this->adresse)('creer')))])->assertConflict();
    $this->assertDatabaseCount('program_proposals', 0);
    $this->assertDatabaseCount('campus_programs', 1);
});

it('laisse confirmer l’école dès qu’elle a un compte, même ouvert après l’aperçu', function () {
    $url = ($this->adresse)('creer');
    $formulaire = preuveDeFormation($this->get($url));
    $apercu = preuveDeFormation(($this->apercevoir)($url, $this->ebenisterie));
    SchoolMembership::factory()->directeurDuSite($this->site)->create();

    // L'aperçu d'avant le compte ne publie plus. Le même formulaire prépare maintenant un envoi à l'école.
    $this->post($this->publication, ['preuve' => $apercu])->assertRedirect($this->accueil)->assertSessionHasErrors(['representation']);
    $this->post($url, ['preuve' => $formulaire] + $this->ebenisterie)->assertOk()->assertSeeText('Envoyer à l’école')->assertDontSeeText('Publier');
    $this->assertDatabaseCount('program_proposals', 0);
    $this->assertDatabaseCount('campus_programs', 1);
});

it('attend la réponse d’une école invitée, même après l’aperçu', function () {
    $url = ($this->adresse)('creer');
    $formulaire = preuveDeFormation($this->get($url));
    $apercu = preuveDeFormation(($this->apercevoir)($url, $this->ebenisterie));
    SchoolInvitation::factory()->directeurDuSite($this->site)->create();

    $this->post($this->publication, ['preuve' => $apercu])->assertRedirect($this->accueil)->assertSessionHasErrors(['representation']);
    $this->post($url, ['preuve' => $formulaire] + $this->ebenisterie)->assertRedirect($this->accueil)->assertSessionHasErrors(['representation']);
    $this->get($this->accueil)->assertOk()->assertSeeText('Une invitation attend la réponse de cette école.')
        ->assertSeeText('Demander une formation manquante')->assertDontSeeText('Ajouter une formation');
    $this->assertDatabaseCount('program_proposals', 0);
    $this->assertDatabaseCount('campus_programs', 1);
});

it('refuse un aperçu dépassé sur la même formation, sans effacer le changement paru depuis', function () {
    $url = ($this->adresse)('corriger', $this->menuiserie);
    $apercu = preuveDeFormation(($this->apercevoir)($url, ['titre' => 'Menuiserie du soir'] + $this->ebenisterie));
    $this->menuiserie->forceFill(['title' => 'Menuiserie d’art', 'revision' => 2])->save();
    $this->post($this->publication, ['preuve' => $apercu])->assertRedirect()->assertSessionHasErrors();
    expect($this->menuiserie->refresh()->title)->toBe('Menuiserie d’art');
    $this->assertDatabaseCount('program_proposals', 0);
});

it('renvoie d’abord vers la première publication quand la page n’est pas en ligne', function () {
    $brouillon = Campus::factory()->create();
    CampusCycle::factory()->for($brouillon)->create(['cycle' => 'technique']);
    $this->get(route('admin.formations.site', $brouillon))->assertOk()
        ->assertSee(route('admin.catalogue.publier.voir', $brouillon))->assertDontSeeText('Ajouter une formation');
});

it('publie seul la réponse que l’école a donnée à une question', function () {
    $item = new ProgramProposal;
    $item->forceFill([
        'request_id' => (string) Str::uuid(), 'campus_id' => $this->site->id, 'institution_id' => $this->site->institution_id, 'operation' => 'creer',
        'author_id' => $this->fondateur->id, 'base_version' => 0, 'missing' => 'offre', 'status' => 'recue', 'revision' => 3,
        'evidence' => ['origine' => 'relecture', 'question' => 'Quels cours le soir ?', 'contact' => $this->hier, 'canal' => 'appel', 'recu' => $this->hier, 'reponse' => 'Ébénisterie, six mois'],
    ])->save();
    $url = route('admin.formations.completer', [$this->site, $item]);
    $this->get($this->accueil)->assertOk()->assertSee($url);
    $apercu = ($this->apercevoir)($url, $this->ebenisterie)->assertOk()->assertSeeText('Publier');
    $preuve = ['preuve' => preuveDeFormation($apercu)];
    $this->post($this->publication, $preuve)->assertRedirect()->assertSessionHasNoErrors();
    $this->post($this->publication, $preuve)->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'founder_exception', 'missing']))->toBe(['status' => 'diffusee', 'founder_exception' => true, 'missing' => 'offre'])
        ->and($item->evidence)->toHaveKeys(['reponse', 'provenance']);
    $this->assertDatabaseCount('campus_programs', 2);
});

it('garde l’origine d’une formation quand l’école y ajoute plus tard un groupe', function () {
    $this->menuiserie->forceFill(['source' => 'administration'])->save();
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $item = ProgramProposal::factory()->create([
        'campus_id' => $this->site->id, 'membership_id' => $mandat->id, 'operation' => 'ajouter_groupe', 'program_id' => $this->menuiserie->id, 'base_revision' => 1,
        'payload' => app(ContenuFormation::class)->preparer($this->site, 'ajouter_groupe', $this->menuiserie, null, ['groupe' => 'Samedi', 'etat' => 'inconnu', 'date' => $this->hier]),
        'status' => 'acceptee', 'decided_by' => agentInterne('decideur')->id, 'decided_at' => now(), 'revision' => 2,
    ]);
    $publication = agentInterne('publication');
    $this->actingAs($publication)->withSession(preuveDeSecondFacteur($publication))
        ->post(route('admin.formations.publier', [$this->site, $item]), ['revision' => 2])->assertSessionHasNoErrors();
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeTextInOrder(['Menuiserie', 'D’après NTanova, le', 'Samedi', 'Renseignements du']);
});
