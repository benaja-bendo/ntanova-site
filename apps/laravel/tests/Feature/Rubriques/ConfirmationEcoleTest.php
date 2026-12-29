<?php

use App\Actions\Pilotage\DemandesATraiter;
use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\CorrectionAConfirmer;
use App\Support\AdressesEcole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * Une école qui a un compte : NTanova prépare une correction, l'école la confirme ou la refuse, puis NTanova publie.
 * Rien ne paraît sans la réponse de l'école.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(now('Africa/Brazzaville')->setTime(10, 0));
    $this->site = Campus::factory()->publiee()->enRelecture()->create([
        'public_slug' => 'centre', 'public_number' => 700410, 'city' => 'Brazzaville', 'landmark' => 'Portail vert',
    ]);
    $this->site->institution->update(['name' => 'Complexe scolaire fictif']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->directrice = $this->mandat->user;
    $this->fondateur = agentInterne('fondateur');
    $this->repere = 'Portail bleu, face à la pharmacie';
    $this->source = 'Appel de la directrice le 20 décembre';

    $this->ntanova = fn (?User $agent = null) => $this->actingAs($agent ?? $this->fondateur)->withSession(preuveDeSecondFacteur($agent ?? $this->fondateur));
    $this->preparer = function (array $champs = [], string $rubrique = 'localisation', ?User $agent = null): TestResponse {
        ($this->ntanova)($agent);

        return $this->from(route('admin.rubriques.site', [$this->site, $rubrique]))->post(route('admin.rubriques.enregistrer', [$this->site, $rubrique]),
            $champs + ['city' => 'Brazzaville', 'landmark' => $this->repere, 'source_reference' => $this->source]);
    };
    $this->envoyee = function (mixed ...$suite): CampusSectionProposal {
        ($this->preparer)(...$suite)->assertRedirect()->assertSessionHasNoErrors();

        return CampusSectionProposal::query()->where('status', 'a_confirmer')->latest('id')->firstOrFail();
    };
    $this->maPage = route('ecole.page.hub', $this->site->public_number);
    $this->repondre = fn (CampusSectionProposal $item, string $geste, array $champs = [], ?User $compte = null): TestResponse => $this
        ->actingAs($compte ?? $this->directrice)->from($this->maPage)
        ->post(route('ecole.page.rubrique.agir', [$this->site->public_number, $item]), $champs + ['geste' => $geste, 'revision' => $item->revision]);
    $this->publier = function (CampusSectionProposal $item, ?User $agent = null): TestResponse {
        ($this->ntanova)($agent);

        return $this->from(route('admin.rubriques.index'))->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => $item->fresh()->revision]);
    };
});

test('l’école confirme ce que NTanova a préparé, puis le fondateur publie sa correction sans collègue', function () {
    ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()
        ->assertSeeText('tu prépares, elle confirme, puis tu publies')->assertSeeText('Envoyer à l’école')->assertDontSeeText('Envoyer en relecture');
    ($this->preparer)()->assertRedirect()->assertSessionHas('status', 'C’est envoyé à l’école. La page ne change pas tant qu’elle n’a pas confirmé.');
    $item = CampusSectionProposal::sole();
    expect($item->status)->toBe('a_confirmer')->and($item->confirmation_due_at->toDateString())->toBe(now()->addDays(30)->toDateString())
        ->and($item->only(['membership_id', 'confirmed_by', 'decided_by', 'founder_exception']))
        ->toBe(['membership_id' => null, 'confirmed_by' => null, 'decided_by' => null, 'founder_exception' => false]);
    $this->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()
        ->assertSeeTextInOrder(['À confirmer par l’école', 'Portail vert', $this->repere, 'Gardé en privé : '.$this->source])
        ->assertDontSee(route('admin.rubriques.publier', [$this->site, $item]))->assertDontSee(route('admin.rubriques.publier-fondateur', [$this->site, $item]));

    // Ce que la direction voit en premier, puis l'avant et l'après, sans la source privée.
    $this->actingAs($this->directrice)->get(route('ecole.page.espace', $this->site->public_number))->assertOk()
        ->assertSeeTextInOrder(['À confirmer', 'Rien ne change sans votre accord', 'Lire la correction et répondre', 'Page publique'])->assertSee($this->maPage.'#a-confirmer');
    $this->get($this->maPage)->assertOk()
        ->assertSeeTextInOrder(['À confirmer (1)', 'Localisation', 'Portail vert', $this->repere, 'Confirmer', 'Refuser'])
        ->assertDontSeeText('Vos demandes (')->assertDontSeeText('Appel de la directrice')->assertDontSee($this->fondateur->email);

    ($this->repondre)($item, 'confirmer')->assertRedirect($this->maPage)->assertSessionHas('status', 'Merci, c’est confirmé. NTanova va mettre la page à jour. Vous verrez ici quand ce sera fait.');
    $item->refresh();
    expect($item->only(['status', 'confirmed_by', 'membership_id', 'membership_revision', 'decided_by']))->toBe([
        'status' => 'confirmee', 'confirmed_by' => $this->directrice->id, 'membership_id' => $this->mandat->id,
        'membership_revision' => $this->mandat->revision, 'decided_by' => null,
    ]);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeText('Portail vert')->assertDontSeeText($this->repere);
    $this->actingAs($this->directrice)->get($this->maPage)->assertOk()->assertDontSeeText('À confirmer (')->assertSeeText('Confirmée, bientôt en ligne');

    ($this->ntanova)()->get(route('admin.rubriques.index'))->assertOk()->assertSee(route('admin.rubriques.publier', [$this->site, $item]));
    ($this->publier)($item)->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'decided_by', 'published_by']))
        ->toBe(['status' => 'diffusee', 'decided_by' => $this->fondateur->id, 'published_by' => $this->fondateur->id])
        ->and($this->site->refresh()->landmark)->toBe($this->repere);
    $this->get($this->site->adressePublique().'/')->assertOk()->assertSeeText($this->repere);
});

test('rien ne se publie sans la confirmation, même en appelant l’adresse à la main', function () {
    $item = ($this->envoyee)();
    ($this->publier)($item)->assertRedirect()->assertSessionHasErrors(['demande' => 'L’école n’a pas encore confirmé cette correction. Rien n’a été publié.']);
    ($this->publier)($item, agentInterne('fondateur'))->assertSessionHasErrors('demande');
    ($this->ntanova)();
    $this->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), ['revision' => 1, 'motif' => 'Correction', 'confirmer' => '1'])->assertSessionHasErrors();
    foreach (['approuver', 'preciser', 'refuser', 'confirmer'] as $geste) {
        $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => $geste, 'revision' => 1, 'message' => 'Accord reçu'])->assertForbidden();
    }
    // Ni l'équipe, ni une seconde personne de NTanova ne répond à la place de l'école.
    ($this->ntanova)(agentInterne());
    $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertForbidden();

    expect($item->refresh()->status)->toBe('a_confirmer')->and($this->site->refresh()->landmark)->toBe('Portail vert');
});

test('l’école refuse avec sa raison, qui arrive telle quelle, et la page ne change pas', function () {
    $item = ($this->envoyee)();
    $this->followingRedirects();
    // Une raison faite d'espaces n'en est pas une : le message se lit à côté du champ, qui reste ouvert.
    $retour = ($this->repondre)($item, 'refuser', ['message' => '   '])->assertOk();
    expect($retour->getContent())->toMatch('/<details class="reponse-refus"\s+open.*<\/textarea>\s*<p class="erreur" role="alert"\s+tabindex="-1" autofocus\s*>Dites à NTanova pourquoi vous refusez\./s')
        ->and($item->refresh()->status)->toBe('a_confirmer');
    $raison = 'Le portail est resté vert : c’est l’annexe qui a été repeinte.';
    ($this->repondre)($item, 'refuser', ['message' => $raison])->assertRedirect($this->maPage)
        ->assertSessionHas('status', 'Merci. La page ne change pas. NTanova a reçu votre raison.');

    $this->get($this->maPage)->assertOk()->assertDontSeeText('À confirmer (')->assertDontSeeText('Demande refusée');
    $this->get(AdressesEcole::rubrique($this->site, 'localisation', $this->mandat))->assertOk()->assertSeeText('Refusée par votre école')->assertSeeText($raison);
    ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()->assertSeeTextInOrder(['Refusée par l’école', 'Raison du refus', $raison]);
    $this->get(route('admin.rubriques.ma-page', $this->site))->assertOk()->assertSeeTextInOrder(['Demande refusée', $raison]);
    $this->get(route('admin.rubriques.index'))->assertOk()->assertDontSeeText($raison);
    $this->get(route('admin.rubriques.index', ['statut' => 'ecole']))->assertOk()->assertDontSeeText($raison);
    $this->get(route('admin.rubriques.index', ['statut' => 'refusees']))->assertOk()->assertSeeText($raison);
    ($this->publier)($item)->assertSessionHasErrors('demande');
    expect($this->site->refresh()->landmark)->toBe('Portail vert');
});

test('sans réponse après 30 jours, la correction se ferme sans rien changer', function () {
    $item = ($this->envoyee)();
    $this->travel(29)->days();
    $this->artisan('confirmations:expirer')->assertSuccessful();
    expect($item->refresh()->status)->toBe('a_confirmer');

    // Passé le délai, avant même le passage de nuit, confirmer ne suffit plus ; dire non reste possible.
    $this->travel(1)->days();
    ($this->repondre)($item, 'confirmer')->assertRedirect()->assertSessionHasErrors('demande');
    expect($item->refresh()->status)->toBe('a_confirmer');
    $this->artisan('confirmations:expirer')->assertSuccessful();
    expect($item->refresh()->only(['status', 'revision', 'confirmed_by']))->toBe(['status' => 'sans_reponse', 'revision' => 2, 'confirmed_by' => null]);
    $this->artisan('confirmations:expirer')->assertSuccessful();
    expect($item->refresh()->revision)->toBe(2);

    ($this->repondre)($item, 'confirmer')->assertSessionHasErrors('demande');
    ($this->publier)($item)->assertSessionHasErrors('demande');
    ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()->assertSeeText('Sans réponse de l’école après 30 jours');
    ($this->preparer)()->assertSessionHasNoErrors();
    expect(CampusSectionProposal::query()->where('status', 'a_confirmer')->count())->toBe(1)->and($this->site->refresh()->landmark)->toBe('Portail vert');
});

test('un accès retiré ou changé après la confirmation arrête la publication', function (Closure $changer) {
    $item = ($this->envoyee)();
    ($this->repondre)($item, 'confirmer')->assertSessionHasNoErrors();
    $changer($this->mandat->fresh());
    ($this->publier)($item)->assertRedirect()->assertSessionHasErrors('mandat');
    expect($item->refresh()->status)->toBe('confirmee')->and($this->site->refresh()->landmark)->toBe('Portail vert');

    // Le fondateur reprend sa demande, puis la prépare de nouveau.
    ($this->ntanova)()->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'annuler', 'revision' => $item->revision])->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('retiree');
})->with([
    'retiré' => [fn (SchoolMembership $mandat) => $mandat->forceFill(['status' => StatutMandat::Retire, 'revoked_at' => now()])->save()],
    'suspendu' => [fn (SchoolMembership $mandat) => $mandat->forceFill(['status' => StatutMandat::Suspendu])->save()],
    'modifié' => [fn (SchoolMembership $mandat) => $mandat->forceFill(['revision' => $mandat->revision + 1])->save()],
]);

test('seule l’équipe de cette école répond, avec un accès ouvert', function () {
    $item = ($this->envoyee)();
    $voisine = Campus::factory()->publiee()->enRelecture()->create(['public_slug' => 'voisine', 'public_number' => 700411]);
    $autre = SchoolMembership::factory()->directeurDuSite($voisine)->create();
    ($this->repondre)($item, 'confirmer', [], $autre->user)->assertNotFound();
    $this->post(route('ecole.page.rubrique.agir', [$voisine->public_number, $item]), ['geste' => 'confirmer', 'revision' => 1])->assertNotFound();
    $this->get(route('ecole.page.espace', $voisine->public_number))->assertOk()->assertDontSeeText('Lire la correction et répondre');

    $this->mandat->forceFill(['status' => StatutMandat::Suspendu])->save();
    ($this->repondre)($item, 'confirmer')->assertNotFound();
    expect($item->refresh()->status)->toBe('a_confirmer');

    // Un gestionnaire de page peut proposer cette rubrique : il peut aussi la confirmer.
    $gestionnaire = SchoolMembership::factory()->gestionnaire($this->site)->create();
    ($this->repondre)($item, 'confirmer', [], $gestionnaire->user)->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->confirmed_by)->toBe($gestionnaire->user_id);
});

test('la personne qui a préparé la correction ne la confirme pas pour l’école', function () {
    $deux = SchoolMembership::factory()->gestionnaire($this->site)->for($this->fondateur)->create();
    $item = ($this->envoyee)();
    ($this->repondre)($item, 'confirmer', [], $deux->user)->assertForbidden();
    ($this->repondre)($item, 'refuser', ['message' => 'Non'], $deux->user)->assertForbidden();
    expect($item->refresh()->status)->toBe('a_confirmer');
    Notification::assertSentTo($this->directrice, CorrectionAConfirmer::class);
    Notification::assertNotSentTo($this->fondateur, CorrectionAConfirmer::class);
    refuseParLaBase(fn () => $item->forceFill(['confirmed_by' => $this->fondateur->id, 'membership_id' => $deux->id, 'membership_revision' => 1, 'status' => 'confirmee'])->save());
});

test('ce qui est commun à plusieurs sites revient à la direction de l’établissement', function () {
    $annexe = Campus::factory()->for($this->site->institution)->publiee()->enRelecture()->create(['public_slug' => 'annexe', 'public_number' => 700412]);
    $generale = SchoolMembership::factory()->directeurEtablissement($this->site->institution)->create();
    $jour = now()->toDateString();
    $item = ($this->envoyee)(['statement_body' => 'Bienvenue à tous.', 'statement_stated_on' => $jour], 'mot_direction');
    Notification::assertSentTo($generale->user, CorrectionAConfirmer::class);
    Notification::assertNotSentTo($this->directrice, CorrectionAConfirmer::class);

    $this->actingAs($this->directrice)->get($this->maPage)->assertOk()->assertSeeText('la direction de l’établissement doit y répondre');
    ($this->repondre)($item, 'confirmer')->assertForbidden();
    ($this->repondre)($item, 'confirmer', [], $generale->user)->assertRedirect()->assertSessionHasNoErrors();
    ($this->publier)($item)->assertSessionHasNoErrors();
    expect($annexe->refresh()->statement_body)->toBe('Bienvenue à tous.');
});

test('un double appui et une page restée ouverte ne répondent qu’une fois', function () {
    $item = ($this->envoyee)();
    ($this->repondre)($item, 'confirmer')->assertSessionHasNoErrors();
    ($this->repondre)($item, 'confirmer')->assertRedirect($this->maPage)->assertSessionHasNoErrors();
    ($this->repondre)($item, 'refuser', ['message' => 'Finalement non'])->assertSessionHasErrors('demande');
    expect($item->refresh()->only(['status', 'revision']))->toBe(['status' => 'confirmee', 'revision' => 2]);

    // Avant la publication, l'école peut encore retirer son accord : NTanova lit un refus.
    ($this->repondre)($item, 'annuler')->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'confirmed_by', 'membership_id']))->toBe(['status' => 'refusee', 'confirmed_by' => null, 'membership_id' => null]);
    ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()
        ->assertSeeText('L’école a retiré son accord le ')->assertDontSeeText('avait confirmé')->assertDontSeeText('Raison du refus');
    $this->actingAs($this->directrice)->followingRedirects()->get(route('ecole.rubriques.site', [$this->mandat, $this->site, 'localisation']))->assertOk()
        ->assertSeeText('Vous avez retiré votre accord le ')->assertDontSeeText('avait confirmé')->assertDontSeeText('Raison du refus');
    ($this->publier)($item)->assertSessionHasErrors('demande');
    expect($this->site->refresh()->landmark)->toBe('Portail vert');
});

test('le fondateur retire sa demande tant qu’elle attend, et l’école ne la voit plus à confirmer', function () {
    $item = ($this->envoyee)();
    ($this->ntanova)()->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'annuler', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('retiree');
    $this->actingAs($this->directrice)->get(route('ecole.page.espace', $this->site->public_number))->assertOk()->assertDontSeeText('Lire la correction et répondre');
    $this->get(route('ecole.page.historique', $this->site->public_number))->assertOk()->assertSeeText('Annulée par NTanova');
    ($this->repondre)($item->forceFill(['revision' => 1]), 'confirmer')->assertSessionHasErrors('demande');
});

test('un refus et un silence de l’école se lisent sur l’accueil pendant deux semaines, sans compter comme du travail', function () {
    $lu = function (): string {
        expect(app(DemandesATraiter::class)->lire($this->fondateur, $this->fondateur->gestesInternes())['nombres']['tout'])->toBe(0);

        return (string) ($this->ntanova)()->get(route('admin'))->assertOk()->getContent();
    };
    expect($lu())->not->toContain('Du côté des écoles');

    $item = ($this->envoyee)();
    expect($lu())->toContain('À confirmer par l’école : 1');
    ($this->repondre)($item, 'refuser', ['message' => 'Le portail est resté vert.'])->assertSessionHasNoErrors();
    expect($lu())->toContain('Refusée par l’école', 'Le portail est resté vert.')->not->toContain('Sans réponse de l’école', 'À confirmer par l’école');
    ($this->envoyee)();
    $this->travel(30)->days();
    $this->artisan('confirmations:expirer')->assertSuccessful();
    expect($lu())->toContain('Sans réponse de l’école')->not->toContain('Le portail est resté vert.');

    ($this->ntanova)()->get(route('admin.historique', ['statut' => 'refusee', 'origine' => 'ntanova']))->assertOk()->assertSeeText('Refusée par l’école');
    $this->travel(15)->days();
    expect($lu())->not->toContain('Du côté des écoles');
});

test('la source privée est demandée avant l’envoi, sans perdre la saisie', function () {
    $this->followingRedirects();
    ($this->preparer)(['source_reference' => ''])->assertOk()->assertSee($this->repere)->assertSeeText('Note d’où vient ce renseignement');
    $this->assertDatabaseCount('campus_section_proposals', 0);
    $item = ($this->envoyee)();
    expect(json_encode(DB::table('campus_section_proposals')->find($item->id), JSON_THROW_ON_ERROR))->not->toContain('Appel de la directrice', 'Portail bleu');
});

test('le courriel ne dit rien du contenu, et part une fois par jour au plus', function () {
    ($this->envoyee)();
    Notification::assertSentTo($this->directrice, CorrectionAConfirmer::class, function (CorrectionAConfirmer $courriel): bool {
        $texte = (string) $courriel->toMail($this->directrice)->render();
        expect($texte)->toContain('Complexe scolaire fictif', 'Rien ne change sur la page sans votre accord')
            ->not->toContain('Portail', 'Localisation', $this->source)->and($courriel->shouldSend($this->directrice, 'mail'))->toBeTrue();

        return true;
    });
    $jour = now()->toDateString();
    ($this->envoyee)(['observed_on' => $jour, 'equipements' => ['eau' => ['value' => 'present']]], 'equipements');
    Notification::assertSentToTimes($this->directrice, CorrectionAConfirmer::class, 1);
    $this->travel(25)->hours();
    ($this->envoyee)(['declared_on' => $jour, 'cycles' => ['primaire', 'college']], 'enseignement');
    Notification::assertSentToTimes($this->directrice, CorrectionAConfirmer::class, 2);

    // Tout a trouvé sa réponse avant le départ du courriel : il ne part plus.
    CampusSectionProposal::query()->update(['status' => 'retiree']);
    expect((new CorrectionAConfirmer($this->site->id, 'Complexe scolaire fictif'))->shouldSend($this->directrice, 'mail'))->toBeFalse();
});

test('la page dit que NTanova a donné le renseignement, même confirmé par l’école', function () {
    $item = ($this->envoyee)(['declared_on' => now()->toDateString(), 'cycles' => ['primaire'], 'teaching_languages' => ['fr', 'en']], 'enseignement');
    ($this->repondre)($item, 'confirmer')->assertSessionHasNoErrors();
    ($this->publier)($item)->assertSessionHasNoErrors();
    expect($this->site->refresh()->languages_source)->toBe('administration');
    ($this->ntanova)()->get(route('admin.historique', ['origine' => 'ntanova']))->assertOk()->assertSeeText('(NTanova) a proposé ce changement.')->assertSeeText('(école) a confirmé.');
    $this->get(route('admin.historique', ['origine' => 'ecole', 'circuit' => 'rubriques']))->assertOk()->assertSeeText('Aucun changement');
});

test('une correction dépassée ne se confirme pas, et ne demande rien à l’école', function () {
    $item = ($this->envoyee)();
    $this->site->forceFill(['landmark' => 'Portail rouge'])->save();
    $this->actingAs($this->directrice)->get($this->maPage)->assertOk()->assertSeeText('NTanova doit vous envoyer une page corrigée')->assertDontSee('value="confirmer"', false);
    ($this->repondre)($item, 'confirmer')->assertSessionHasErrors('conflit');
    expect($item->refresh()->status)->toBe('a_confirmer');
});

test('une demande préparée avant le compte rejoint l’école au lieu de se publier sans elle', function () {
    $this->mandat->delete();
    ($this->preparer)()->assertSessionHasNoErrors();
    $item = CampusSectionProposal::sole();
    expect($item->status)->toBe('envoyee');
    $mandat = SchoolMembership::factory()->directeurDuSite($this->site)->create();

    $decideur = agentInterne();
    ($this->ntanova)($decideur)->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertSessionHasErrors('representation');
    ($this->ntanova)()->get(route('admin.rubriques.site', [$this->site, 'localisation']))->assertOk()
        ->assertSeeText('Cette école a maintenant un compte')->assertDontSee(route('admin.rubriques.publier-fondateur', [$this->site, $item]));
    $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'transmettre', 'revision' => 1])->assertRedirect()->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('a_confirmer');
    Notification::assertSentTo($mandat->user, CorrectionAConfirmer::class);
    ($this->repondre)($item, 'confirmer', [], $mandat->user)->assertSessionHasNoErrors();
    ($this->publier)($item)->assertSessionHasNoErrors();
    expect($this->site->refresh()->landmark)->toBe($this->repere);
});

test('un collègue sans l’habilitation du fondateur laisse un autre publier ce qu’il a préparé', function () {
    $collegue = agentInterne();
    $item = ($this->envoyee)([], 'localisation', $collegue);
    ($this->repondre)($item, 'confirmer')->assertSessionHasNoErrors();
    ($this->publier)($item, $collegue)->assertForbidden();
    ($this->publier)($item)->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('diffusee');
});

test('la base refuse un état qui sauterait la réponse de l’école', function (array $valeurs) {
    $item = ($this->envoyee)();
    refuseParLaBase(fn () => DB::table('campus_section_proposals')->where('id', $item->id)->update($valeurs));
})->with([
    'publiée sans accord' => [['status' => 'diffusee', 'published_at' => '2026-12-23 10:00:00']],
    'acceptée par NTanova' => [['status' => 'acceptee']],
    'confirmée par personne' => [['status' => 'confirmee']],
    'à confirmer sans échéance' => [['confirmation_due_at' => null]],
    'publiée par le fondateur seul' => [['founder_exception' => true]],
]);

test('l’école voit la photo préparée par NTanova avant de répondre, sans son origine privée', function () {
    Storage::fake('local');
    config(['espaces.disque' => 'local']);
    $item = ($this->envoyee)(['kind' => 'cover', 'droit' => 'ecole', 'source' => 'Envoyée par le directeur', 'controle_personnes' => '1', 'fichier' => creerImageTest()], 'photos');
    $image = AdressesEcole::rubriqueApercu($this->site, $item, $this->mandat);
    $this->actingAs($this->directrice)->get($this->maPage)->assertOk()->assertSee($image)->assertDontSeeText('Envoyée par le directeur');
    $this->get($image)->assertOk()->assertHeader('content-type', 'image/webp');
    ($this->repondre)($item, 'refuser', ['message' => 'Ce n’est pas notre portail.'])->assertSessionHasNoErrors();
    expect(Storage::disk('local')->allFiles('media/propositions'))->toBe([]);
});

test('l’état d’une correction publiée se lit en ligne pour l’école', function () {
    $item = ($this->envoyee)();
    ($this->repondre)($item, 'confirmer');
    ($this->publier)($item);
    $item->refresh()->noterControle(null);
    $this->actingAs($this->directrice)->get($this->maPage)->assertOk()->assertSeeText('En ligne')->assertSeeText('Votre page est à jour');
});
