<?php

use App\Actions\Formations\ContenuFormation;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\ProgramProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\CorrectionAConfirmer;
use App\Support\Enseignement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/*
 * Une école qui a un compte : NTanova relit une formation avec sa source, l'envoie à l'école, et ne la publie
 * qu'une fois confirmée.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->create(['public_slug' => 'centre', 'public_number' => 700420, 'city' => 'Brazzaville']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'technique']);
    $this->menuiserie = CampusProgram::factory()->for($this->site)->create(['cycle' => 'technique', 'title' => 'Menuiserie', 'public_code' => 'menuiserie', 'schedules' => ['jour']]);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->directrice = $this->mandat->user;
    $this->fondateur = agentInterne('fondateur');
    $this->accueil = route('admin.formations.site', $this->site);
    $this->envoi = route('admin.formations.envoyer-ecole', $this->site);
    $this->publication = route('admin.formations.publier-fondateur', $this->site);
    $this->ebenisterie = [
        'geste' => 'apercu', 'titre' => 'Ébénisterie', 'cycle' => 'technique', 'duree' => '6', 'unite' => 'mois', 'rythmes' => ['soir'],
        'date' => now()->subDay()->toDateString(), 'source_origin' => 'declaration_ecole', 'source_reference' => 'Appel avec le responsable',
    ];
    $this->ntanova = fn (?User $agent = null) => $this->actingAs($agent ?? $this->fondateur)->withSession(preuveDeSecondFacteur($agent ?? $this->fondateur));
    $this->apercevoir = function (array $champs = [], string $geste = 'creer', mixed ...$cible): TestResponse {
        ($this->ntanova)();
        $url = route('admin.formations.preparer', [$this->site, $geste, ...$cible]);

        return $this->post($url, ['preuve' => preuveDeFormation($this->get($url))] + $champs + $this->ebenisterie);
    };
    $this->envoyee = function (mixed ...$suite): ProgramProposal {
        $this->post($this->envoi, ['preuve' => preuveDeFormation(($this->apercevoir)(...$suite)->assertOk())])->assertRedirect($this->accueil)->assertSessionHasNoErrors();

        return ProgramProposal::query()->where('status', 'a_confirmer')->latest('id')->firstOrFail();
    };
    $this->maPage = route('ecole.page.hub', $this->site->public_number);
    $this->repondre = fn (ProgramProposal $item, string $geste, array $champs = [], ?User $compte = null): TestResponse => $this
        ->actingAs($compte ?? $this->directrice)->from($this->maPage)
        ->post(route('ecole.page.formations.agir', [$this->site->public_number, $item]), $champs + ['geste' => $geste, 'revision' => $item->revision]);
    $this->publier = function (ProgramProposal $item, ?User $agent = null): TestResponse {
        ($this->ntanova)($agent);

        return $this->from($this->accueil)->post(route('admin.formations.publier', [$this->site, $item]), ['revision' => $item->fresh()->revision]);
    };
});

test('l’école confirme une formation préparée par NTanova, puis le fondateur la publie', function () {
    ($this->ntanova)()->get($this->accueil)->assertOk()->assertSeeText('Cette école a un compte : tu prépares, elle confirme, puis tu publies.')->assertSeeText('Ajouter une formation');
    $apercu = ($this->apercevoir)()->assertOk()->assertSeeTextInOrder(['Ce que verront les familles', 'Ébénisterie', 'Rien ne paraît avant qu’elle confirme', 'Envoyer à l’école'])
        ->assertDontSeeText('Publier sur la page');
    $preuve = ['preuve' => preuveDeFormation($apercu)];
    $this->post($this->publication, $preuve)->assertConflict();
    $this->post($this->envoi, $preuve)->assertRedirect($this->accueil)->assertSessionHas('status', 'C’est envoyé à l’école. La page ne change pas tant qu’elle n’a pas confirmé.');
    $this->post($this->envoi, $preuve)->assertRedirect($this->accueil)->assertSessionHasNoErrors();
    $item = ProgramProposal::sole();
    expect($item->only(['status', 'membership_id', 'confirmed_by', 'decided_by', 'founder_exception']))
        ->toBe(['status' => 'a_confirmer', 'membership_id' => null, 'confirmed_by' => null, 'decided_by' => null, 'founder_exception' => false]);
    Notification::assertSentToTimes($this->directrice, CorrectionAConfirmer::class, 1);
    $this->get($this->accueil)->assertOk()->assertSeeTextInOrder(['À confirmer par l’école', 'Ébénisterie', 'Appel avec le responsable'])
        ->assertDontSee(route('admin.formations.publier', [$this->site, $item]));

    $this->actingAs($this->directrice)->get(route('ecole.page.espace', $this->site->public_number))->assertOk()->assertSeeText('Lire la correction et répondre');
    $this->get($this->maPage)->assertOk()->assertSeeTextInOrder(['À confirmer (1)', 'Proposé par NTanova : ajouter une formation', 'Ébénisterie',
        'Sous la formation, les familles liront : « '.($mention = 'D’après l’établissement, le '.Enseignement::date(now()->subDay())).' ».', 'Préparée par NTanova le '.Enseignement::date(now()), 'Confirmer', 'Refuser'])
        ->assertDontSeeText('Appel avec le responsable')->assertDontSee($this->fondateur->email);
    ($this->repondre)($item, 'confirmer')->assertRedirect($this->maPage)->assertSessionHasNoErrors();
    ($this->repondre)($item, 'confirmer')->assertRedirect($this->maPage)->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'revision', 'confirmed_by', 'membership_id']))
        ->toBe(['status' => 'confirmee', 'revision' => 2, 'confirmed_by' => $this->directrice->id, 'membership_id' => $this->mandat->id]);
    ($this->ntanova)()->get($this->accueil)->assertOk()->assertSeeText('Publier sur la page publique');
    $this->assertDatabaseCount('campus_programs', 1);

    ($this->publier)($item)->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'decided_by', 'published_by', 'founder_exception']))
        ->toBe(['status' => 'diffusee', 'decided_by' => $this->fondateur->id, 'published_by' => $this->fondateur->id, 'founder_exception' => false]);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeTextInOrder(['Ébénisterie', $mention]);
});

test('rien ne se publie sans la confirmation, même en appelant l’adresse à la main', function () {
    $item = ($this->envoyee)();
    ($this->publier)($item)->assertRedirect()->assertSessionHasErrors(['demande' => 'L’école n’a pas encore confirmé cette correction. Rien n’a été publié.']);
    ($this->publier)($item, agentInterne('fondateur'))->assertSessionHasErrors('demande');
    foreach (['approuver', 'preciser', 'refuser', 'confirmer'] as $geste) {
        $this->post(route('admin.formations.agir', [$this->site, $item]), ['geste' => $geste, 'revision' => 1, 'message' => 'Accord reçu'])->assertForbidden();
    }
    expect($item->refresh()->status)->toBe('a_confirmer');
    $this->assertDatabaseCount('campus_programs', 1);
});

test('l’école refuse avec sa raison, et ne lit pas le motif privé d’un retrait', function () {
    $item = ($this->envoyee)(['motif' => 'Formateur parti, dit un voisin'], 'retirer', $this->menuiserie);
    $this->actingAs($this->directrice)->get($this->maPage)->assertOk()->assertSeeText('Menuiserie')->assertDontSeeText('dit un voisin');
    ($this->repondre)($item, 'refuser')->assertRedirect($this->maPage)->assertSessionHasErrors('message');
    ($this->repondre)($item, 'refuser', ['message' => 'La menuiserie continue.'])->assertRedirect($this->maPage)
        ->assertSessionHas('status', 'Merci. La page ne change pas. NTanova a reçu votre raison.');
    $this->get(route('ecole.page.formations', $this->site->public_number))->assertOk()->assertSeeText('Refusée par votre école')->assertDontSeeText('dit un voisin');
    ($this->ntanova)()->get($this->accueil)->assertOk()->assertSeeTextInOrder(['Refusée par l’école', 'La menuiserie continue.']);
    ($this->publier)($item)->assertSessionHasErrors('demande');
    expect($this->menuiserie->refresh()->retired_at)->toBeNull();
});

test('l’école retire son accord : personne ne lit une raison qu’elle n’a pas écrite', function () {
    $item = ($this->envoyee)();
    ($this->repondre)($item, 'confirmer')->assertSessionHasNoErrors();
    ($this->repondre)($item->refresh(), 'annuler')->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('refusee');
    $this->get(route('ecole.page.formations', $this->site->public_number))->assertOk()->assertSeeText('Vous avez retiré votre accord le ')->assertDontSeeText('Raison du refus');
    ($this->ntanova)()->get($this->accueil)->assertOk()->assertSeeText('L’école a retiré son accord le ')->assertDontSeeText('Raison du refus')->assertDontSeeText('avait confirmé');
});

test('sans réponse après 30 jours, la formation proposée se ferme', function () {
    $item = ($this->envoyee)();
    $this->travel(30)->days();
    ($this->repondre)($item, 'confirmer')->assertSessionHasErrors('demande');
    $this->artisan('confirmations:expirer')->assertSuccessful();
    expect($item->refresh()->status)->toBe('sans_reponse');
    ($this->publier)($item)->assertSessionHasErrors('demande');
    $this->assertDatabaseCount('campus_programs', 1);
});

test('un accès retiré entre-temps arrête la publication', function () {
    $item = ($this->envoyee)();
    ($this->repondre)($item, 'confirmer')->assertSessionHasNoErrors();
    $this->mandat->forceFill(['status' => StatutMandat::Retire, 'revoked_at' => now()])->save();
    ($this->publier)($item)->assertSessionHasErrors('mandat');
    ($this->ntanova)()->post(route('admin.formations.agir', [$this->site, $item]), ['geste' => 'annuler', 'revision' => 2])->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('retiree');
    $this->assertDatabaseCount('campus_programs', 1);
});

test('l’équipe d’une autre école ne répond pas', function () {
    $item = ($this->envoyee)();
    $voisine = Campus::factory()->publiee()->create(['public_slug' => 'voisine', 'public_number' => 700421]);
    $autre = SchoolMembership::factory()->directeurDuSite($voisine)->create();
    ($this->repondre)($item, 'confirmer', [], $autre->user)->assertNotFound();
    $this->post(route('ecole.page.formations.agir', [$voisine->public_number, $item]), ['geste' => 'confirmer', 'revision' => 1])->assertNotFound();
    expect($item->refresh()->status)->toBe('a_confirmer');
});

test('un accès retiré avant l’envoi n’envoie rien dans le vide', function () {
    $preuve = ['preuve' => preuveDeFormation(($this->apercevoir)()->assertOk())];
    $this->mandat->forceFill(['status' => StatutMandat::Retire, 'revoked_at' => now()])->save();
    $this->post($this->envoi, $preuve)->assertRedirect($this->accueil)->assertSessionHasErrors('representation');
    $this->assertDatabaseCount('program_proposals', 0);
    Notification::assertNothingSent();
});

test('une demande acceptée avant le compte attend maintenant l’école', function () {
    $this->mandat->delete();
    $item = new ProgramProposal;
    $item->forceFill([
        'request_id' => (string) Str::uuid(), 'campus_id' => $this->site->id, 'institution_id' => $this->site->institution_id, 'operation' => 'retirer',
        'program_id' => $this->menuiserie->id, 'author_id' => $this->fondateur->id, 'base_version' => $this->site->page_version, 'base_revision' => 1,
        'evidence' => ['origine' => 'relecture', 'question' => 'Toujours ouverte ?', 'contact' => now()->subDay()->toDateString(), 'canal' => 'appel', 'recu' => now()->subDay()->toDateString(), 'reponse' => 'Fermée'],
        'missing' => 'offre', 'payload' => ['avant' => ContenuFormation::edition($this->menuiserie), 'apres' => [], 'date' => now()->subDay()->toDateString(), 'revoir' => null, 'motif' => 'Fermée'],
        'status' => 'acceptee', 'proposed_at' => now(), 'decided_by' => ($decideur = agentInterne())->id, 'decided_at' => now(),
    ])->save();
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();

    ($this->publier)($item, $decideur)->assertSessionHasErrors();
    ($this->ntanova)()->get($this->accueil)->assertOk()->assertSeeText('Cette école a maintenant un compte')->assertDontSee(route('admin.formations.publier', [$this->site, $item]));
    expect($this->menuiserie->refresh()->retired_at)->toBeNull();
    $this->actingAs($mandat->user)->get($this->maPage)->assertOk()->assertDontSeeText('À confirmer (');
});

test('la base refuse un état qui sauterait la réponse de l’école', function (array $valeurs) {
    $item = ($this->envoyee)();
    refuseParLaBase(fn () => DB::table('program_proposals')->where('id', $item->id)->update($valeurs));
})->with([
    'publiée sans accord' => [['status' => 'diffusee', 'published_at' => '2026-12-23 10:00:00']],
    'acceptée par NTanova' => [['status' => 'acceptee']],
    'confirmée par personne' => [['status' => 'confirmee']],
    'à confirmer sans échéance' => [['confirmation_due_at' => null]],
]);
