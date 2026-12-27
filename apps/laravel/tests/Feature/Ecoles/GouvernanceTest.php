<?php

use App\Actions\Gouvernance\NommerDirection;
use App\Actions\Gouvernance\PasserDirection;
use App\Actions\Gouvernance\TraiterLitige;
use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\AnnulerInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Invitations\RefuserInvitation;
use App\Actions\Invitations\RenvoyerInvitation;
use App\Actions\Mandats\DeleguerFonction;
use App\Actions\Mandats\QuitterEcole;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Enums\StatutMandat;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

beforeEach(fn () => Notification::fake());

function designation(User $personne, array $options = []): array
{
    return ['email' => $personne->email, 'note' => 'Décision fictive vérifiée', 'date' => today()->toDateString(), 'canal' => 'ecrit', 'confirmation' => '1', ...$options];
}

test('la qualité vérifiée et confirmée permet la passation générale sans déplacer un campus ni les autres mandats', function () {
    $agent = agentInterne('gestionnaire_acces');
    $proprietaire = User::factory()->create();
    $entrant = User::factory()->create();
    $site = Campus::factory()->create();
    $ecole = $site->institution;
    $sortant = SchoolMembership::factory()->directeurEtablissement($ecole)->for($proprietaire)->create();
    $local = SchoolMembership::factory()->directeurDuSite($site)->create();
    $autre = SchoolMembership::factory()->gestionnaire($site)->for($proprietaire)->create();
    $attente = app(InviterDansUneEcole::class)->handle($proprietaire, 'attente@exemple.test', RoleEcole::GestionnaireDePage, $ecole, $site, mandat: $sortant);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->get(route('admin.gouvernance.index'))->assertOk();
    $this->get(route('admin.gouvernance.voir', $ecole))->assertOk()->assertSee('Remplacer '.$proprietaire->name);
    $this->post(route('admin.gouvernance.verifier', $ecole), designation($agent))->assertSessionHasErrors('email');
    relireEtConfirmer(route('admin.gouvernance.verifier', $ecole), designation($proprietaire))->assertSessionHasNoErrors();
    $titre = SchoolOwnership::sole();
    $champs = designation($entrant, ['sortant' => $sortant->id]);
    $this->actingAs($proprietaire)->get(route('promoteur.voir', $titre))->assertNotFound();
    $this->post(route('promoteur.accepter', $titre))->assertRedirect();
    $this->get(route('ecole.choisir', $ecole))->assertOk()->assertSee('Promoteur')->assertSee('Directeur');
    $this->get(route('promoteur.voir', $titre))->assertOk()->assertDontSee('Décision fictive');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post(route('admin.gouvernance.nommer', $ecole), $champs)->assertSessionHasErrors('nomination');
    $this->post('/admin/invitations', ['role' => 'directeur', 'email' => $entrant->email, 'institution_id' => $ecole->id,
        'verification_channel' => 'appel', 'verified_on' => today()->toDateString(), 'verification_note' => 'Contact indépendant'])->assertSessionHasErrors('invitation');
    $this->actingAs($proprietaire);
    relireEtConfirmer(route('promoteur.nommer', $titre), $champs)->assertSessionHasNoErrors();
    expect($sortant->refresh()->revoked_at)->toBeNull();
    $invitation = SchoolInvitation::where('role', 'directeur')->sole();
    $this->actingAs($entrant)->post(route('mon-compte.invitations.accepter', $invitation))->assertSessionHasNoErrors();
    expect($sortant->refresh()->status)->toBe(StatutMandat::Retire)->and($attente->refresh()->status)->toBe(StatutInvitation::Annulee)
        ->and($titre->refresh()->revoked_at)->toBeNull()->and($local->refresh()->revoked_at)->toBeNull()
        ->and(SchoolMembership::query()->direction($ecole->id, null)->open()->sole()->user_id)->toBe($entrant->id);
    $this->actingAs($proprietaire)->get(route('ecole.espace', $sortant))->assertNotFound();
    $this->get(route('ecole.espace', $autre))->assertOk();
    $this->get(route('promoteur.voir', $titre))->assertOk();
});

test('à minuit et demi au Congo, une vérification datée du jour est acceptée, celle du lendemain refusée', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 23:30:00', 'UTC'));
    $agent = agentInterne('gestionnaire_acces');
    [$promoteur, $entrant] = User::factory()->count(2)->create();
    $ecole = Campus::factory()->create()->institution;
    $verifier = route('admin.gouvernance.verifier', $ecole);

    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))
        ->post($verifier, designation($promoteur, ['date' => '2026-12-25']))->assertSessionHasErrors('date');
    relireEtConfirmer($verifier, designation($promoteur, ['date' => '2026-12-24']))->assertSessionHasNoErrors();
    $titre = SchoolOwnership::sole();
    $this->actingAs($promoteur)->post(route('promoteur.accepter', $titre))->assertRedirect();
    $nommer = route('promoteur.nommer', $titre);
    $this->post($nommer, designation($entrant, ['date' => '2026-12-25']))->assertSessionHasErrors('date');
    relireEtConfirmer($nommer, designation($entrant, ['date' => '2026-12-24']))->assertSessionHasNoErrors();
    expect(SchoolInvitation::query()->sole()->verified_on->toDateString())->toBe('2026-12-24');
});

test('la date programmée ferme le mandat sortant à la seconde prévue, même sans successeur', function (bool $accepte) {
    $sortant = SchoolMembership::factory()->create();
    $entrant = User::factory()->create();
    $titre = SchoolOwnership::factory()->create(['institution_id' => $sortant->institution_id]);
    $debut = now()->addDays(2)->startOfMinute();
    $champs = designation($entrant, ['sortant' => $sortant->id, 'effet' => $debut->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i')]);
    $invitation = app(NommerDirection::class)->handle($titre->user, $sortant->institution, $champs, $titre);
    if ($accepte) {
        $mandat = app(AccepterInvitation::class)->handle($invitation->id, $entrant);
        $this->actingAs($entrant)->get(route('ecole.espace', $mandat))->assertNotFound();
    }
    $this->travelTo($debut->copy()->subSecond());
    $this->actingAs($sortant->user)->get(route('ecole.espace', $sortant))->assertOk();
    $this->travelTo($debut);
    $this->get(route('ecole.espace', $sortant))->assertNotFound();
    $this->actingAs($titre->user)->get(route('promoteur.voir', $titre))->assertOk()->assertSee($accepte ? $entrant->name : 'Direction vacante');
    expect(SchoolMembership::query()->vacances()->exists())->toBe(! $accepte);
    if ($accepte) {
        $this->actingAs($entrant)->get(route('ecole.espace', $mandat))->assertOk();
    }
})->with([true, false]);

test('annuler ou refuser une invitation datée rend le poste à la direction en place, avant la date seulement', function (string $fin) {
    $sortant = SchoolMembership::factory()->create();
    [$entrant, $agent] = [User::factory()->create(), agentInterne('gestionnaire_acces')];
    $titre = SchoolOwnership::factory()->create(['institution_id' => $sortant->institution_id]);
    $effet = now()->addDays(2)->startOfMinute();
    $invitation = app(NommerDirection::class)->handle($titre->user, $sortant->institution,
        designation($entrant, ['sortant' => $sortant->id, 'effet' => $effet->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i')]), $titre);
    expect($sortant->refresh()->ends_at->equalTo($effet))->toBeTrue();
    if ($fin === 'départ fixé autrement') {
        $sortant->forceFill(['ends_at' => $effet->copy()->addDay()])->save();
    }
    if ($fin === 'date passée') {
        $this->travelTo($effet->copy()->addMinute());
    }
    match ($fin) {
        'refusée' => app(RefuserInvitation::class)->handle($invitation->id, $entrant),
        'école quittée' => app(QuitterEcole::class)->handle($entrant, $sortant->institution_id, null, app(QuitterEcole::class)->handle($entrant, $sortant->institution_id, null)['preuve']),
        default => app(AnnulerInvitation::class)->handle($invitation, 'Mauvaise personne', $agent),
    };
    $rendu = ! in_array($fin, ['départ fixé autrement', 'date passée'], true);
    expect($invitation->refresh()->status)->toBe(StatutInvitation::Annulee)->and($sortant->refresh()->ends_at === null)->toBe($rendu)
        ->and($invitation->succession_cancelled_at)->not->toBeNull()
        ->and(PasserDirection::aVenir($sortant->institution_id, null)->exists())->toBeFalse()
        ->and(Activity::query()->where('log_name', 'invitations')->latest('id')->value('event'))->toBe(in_array($fin, ['refusée', 'école quittée'], true) ? 'refuse' : 'annule');
    $this->travelTo($effet->copy()->addDays(2));
    expect(SchoolMembership::query()->direction($sortant->institution_id, null)->open()->exists())->toBe($rendu);
})->with(['annulée', 'refusée', 'école quittée', 'départ fixé autrement', 'date passée']);

/** Une direction dont le départ est daté dans trente jours, et l'invitation de sa relève, expirée sans réponse au quinzième. */
function releveExpiree(?SchoolOwnership $titre = null, bool $marquee = true): array
{
    $sortant = SchoolMembership::factory()->create($titre ? ['institution_id' => $titre->institution_id] : []);
    $agent = agentInterne('gestionnaire_acces');
    $effet = now()->addDays(30)->startOfMinute();
    $invitation = app(NommerDirection::class)->handle($titre->user ?? $agent, $sortant->institution,
        designation(User::factory()->create(), ['sortant' => $sortant->id, 'effet' => dateSaisie($effet)]), $titre);
    test()->travelTo(now()->addDays(15));
    if ($marquee) {
        test()->artisan('invitations:expirer')->assertSuccessful();
    }
    test()->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));

    return [$sortant->refresh(), $invitation->refresh(), $effet, $agent];
}

function dateSaisie(DateTimeInterface $date): string
{
    return CarbonImmutable::instance($date)->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i');
}

test('une invitation expirée avant sa date se dit, et laisse désigner quelqu’un d’autre à la même date, à une autre, ou sans date', function (string $choix, bool $marquee) {
    [$sortant, $ancienne, $effet] = releveExpiree(marquee: $marquee);
    $ecole = $sortant->institution;
    $this->get(route('admin.gouvernance.voir', $ecole))->assertOk()->assertSeeText('L’invitation a expiré')
        ->assertSeeText('Remplacer '.$sortant->user->name)->assertSee('value="'.dateSaisie($effet).'"', false);

    $nouvelle = ['même date' => $effet, 'autre date' => $effet->copy()->addDays(10), 'sans date' => null][$choix];
    $champs = designation($entrant = User::factory()->create(), ['sortant' => $sortant->id, 'effet' => $nouvelle ? dateSaisie($nouvelle) : null]);
    relireEtConfirmer(route('admin.gouvernance.nommer', $ecole), $champs)->assertSessionHasNoErrors();
    $invitation = SchoolInvitation::query()->pending()->sole();
    expect($invitation->email)->toBe($entrant->email)->and($invitation->predecessor_id)->toBe($sortant->id)
        ->and($sortant->refresh()->ends_at?->equalTo($nouvelle) ?? $nouvelle === null)->toBeTrue()
        ->and($ancienne->refresh()->succession_cancelled_at)->not->toBeNull();
    // Seule la nouvelle compte : l'ancienne ne rend plus rien, et la suite se passe comme d'habitude.
    $this->get(route('admin.gouvernance.voir', $ecole))->assertDontSeeText('L’invitation a expiré');
    app(AccepterInvitation::class)->handle($invitation->id, $entrant);
    $this->travelTo(($nouvelle ?? now())->copy()->addMinute());
    expect(SchoolMembership::query()->direction($ecole->id, null)->open()->sole()->user_id)->toBe($entrant->id);
})->with([['même date', true], ['autre date', true], ['sans date', true], ['même date', false]]);

test('le promoteur aussi peut désigner de nouveau après une invitation expirée', function () {
    [$sortant, , $effet] = releveExpiree($titre = SchoolOwnership::factory()->create());
    $this->actingAs($titre->user)->get(route('promoteur.voir', $titre))->assertOk()->assertSeeText('L’invitation a expiré')->assertSeeText('Remplacer '.$sortant->user->name)
        ->assertDontSeeText('Garder '.$sortant->user->name);
    relireEtConfirmer(route('promoteur.nommer', $titre), designation(User::factory()->create(), ['sortant' => $sortant->id, 'effet' => dateSaisie($effet)]))->assertSessionHasNoErrors();
    expect(SchoolInvitation::query()->pending()->count())->toBe(1);
});

test('NTanova rend son poste à la personne en place quand l’invitation a expiré avant sa date, jamais après', function () {
    [$sortant, $invitation, $effet] = releveExpiree();
    $nom = $sortant->user->name;
    $page = route('admin.gouvernance.voir', $sortant->institution);
    $annuler = [route('admin.invitations.annuler', $invitation), ['formulaire' => 'garder-ecole', 'retour' => 'direction', 'motif' => 'Elle reste en poste']];
    $this->get($page)->assertSeeText('Garder '.$nom.' à la direction');
    $relecture = $this->from($page)->post(...$annuler);
    $this->get($relecture->headers->get('Location'))->assertOk()->assertSeeText('Garder '.$nom.' à la direction ?')->assertSeeText('est annulé');
    expect($sortant->refresh()->ends_at)->not->toBeNull();
    $this->from($page);
    relireEtConfirmer(...$annuler)->assertSessionHasNoErrors()->assertRedirect($page);
    $this->get($page)->assertSeeText($nom.' garde la direction.')->assertDontSeeText('L’invitation a expiré');
    expect($sortant->refresh()->ends_at)->toBeNull()->and($invitation->refresh()->status)->toBe(StatutInvitation::Annulee);

    [$parti, $tardive, $effet] = releveExpiree();
    $this->travelTo($effet->copy()->addMinute());
    expect(fn () => app(AnnulerInvitation::class)->handle($tardive, 'Trop tard', agentInterne('gestionnaire_acces')))->toThrow(InvitationImpossible::class, 'expiré');
    expect($parti->refresh()->ends_at)->not->toBeNull()->and(SchoolMembership::query()->direction($parti->institution_id, null)->open()->exists())->toBeFalse();
});

test('une passation datée fait expirer à son heure les invitations de la direction sortante', function () {
    $site = Campus::factory()->create();
    $sortant = SchoolMembership::factory()->directeurDuSite($site)->create();
    $titre = SchoolOwnership::factory()->create(['institution_id' => $site->institution_id]);
    $inviter = fn (string $email) => app(InviterDansUneEcole::class)->handle($sortant->user, $email, RoleEcole::GestionnaireDePage, $site->institution, $site, mandat: $sortant->fresh());
    $avant = $inviter('avant@exemple.test');
    // Deux missions proposées avant que le départ soit daté : l'une sans fin, l'autre au-delà de la date.
    $agent = User::factory()->create();
    $debut = now()->addDays(2)->startOfMinute();
    $deleguer = fn (array $champs = []) => app(DeleguerFonction::class)->handle($sortant->user, $sortant->id, [
        'email' => $agent->email, 'site' => $site->id, 'version' => 1,
        'fonction' => SchoolFunction::factory()->create(['institution_id' => $site->institution_id, 'name' => fake()->unique()->word()])->id, ...$champs]);
    $sansFin = $deleguer();
    $longue = $deleguer(['fin' => $debut->copy()->addWeek()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i')]);
    app(NommerDirection::class)->handle($titre->user, $site->institution, designation(User::factory()->create(),
        ['site' => $site->id, 'sortant' => $sortant->id, 'effet' => $debut->copy()->timezone('Africa/Brazzaville')->format('Y-m-d\TH:i')]), $titre);
    $apres = $inviter('apres@exemple.test');
    // La direction est encore là : les missions déjà proposées s'acceptent. Une nouvelle reste bornée à son départ.
    $mandats = [app(AccepterInvitation::class)->handle($sansFin->id, $agent), app(AccepterInvitation::class)->handle($longue->id, $agent)];
    expect(fn () => $deleguer())->toThrow(ValidationException::class);
    // Même prolongée par l'administration, elle ne dépasse pas la date de départ.
    app(RenvoyerInvitation::class)->handle($avant, agentInterne('gestionnaire_acces'), prolonger: true);
    $this->travelTo($debut->copy()->subSecond());
    expect($avant->refresh()->isPending())->toBeTrue()->and($apres->refresh()->isPending())->toBeTrue();
    $this->travelTo($debut);
    expect($avant->refresh()->isPending())->toBeFalse()->and($apres->refresh()->isPending())->toBeFalse()
        ->and(SchoolMembership::query()->open()->whereKey([$mandats[0]->id, $mandats[1]->id])->count())->toBe(2);
});

test('un agent promoteur d’un site ne clôt pas le désaccord qui porte sur toute son école', function () {
    $agent = agentInterne('gestionnaire_acces');
    $autre = agentInterne('gestionnaire_acces');
    $site = Campus::factory()->create();
    SchoolOwnership::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id, 'user_id' => $agent->id]);
    $cas = app(TraiterLitige::class)->ouvrir($autre, $site->institution_id, null, 'Désaccord fictif');
    $url = route('admin.gouvernance.clore', [$site->institution, $cas]);
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent))->post($url, ['motif' => 'Décision prise'])->assertForbidden();
    $this->actingAs($autre)->withSession(preuveDeSecondFacteur($autre));
    relireEtConfirmer($url, ['motif' => 'Décision indépendante'])->assertSessionHasNoErrors();
});

test('un désaccord gèle la passation future déjà acceptée jusqu’à un examen humain', function () {
    $direction = SchoolMembership::factory()->create();
    $titre = SchoolOwnership::factory()->create(['institution_id' => $direction->institution_id]);
    $entrant = User::factory()->create();
    $agent = agentInterne();
    $champs = designation($entrant, ['sortant' => $direction->id, 'effet' => now()->addDays(2)->format('Y-m-d\TH:i')]);
    $invitation = app(NommerDirection::class)->handle($titre->user, $direction->institution, $champs, $titre);
    $mandat = app(AccepterInvitation::class)->handle($invitation->id, $entrant);
    $this->actingAs($titre->user)->post(route('promoteur.ouvrir', $titre), ['motif' => 'Désaccord sur la nomination'])->assertSessionHasNoErrors();
    $cas = GovernanceCase::sole();
    $this->post(route('promoteur.nommer', $titre), $champs)->assertSessionHasErrors('nomination');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer(route('admin.gouvernance.clore', [$direction->institution, $cas]), ['motif' => 'Décision indépendante'])->assertSessionHasNoErrors();
    $this->travel(3)->days();
    expect($direction->refresh()->ends_at)->toBeNull()->and($mandat->refresh()->status)->toBe(StatutMandat::Retire)
        ->and(SchoolMembership::query()->open()->sole()->id)->toBe($direction->id);
});

test('pour une autorité publique ou plusieurs promoteurs la preuve d’accord est obligatoire', function (string $mode) {
    $ecole = Institution::factory()->create(['kind' => $mode === 'public' ? 'publique' : 'privee']);
    if ($mode === 'collectif') {
        SchoolOwnership::factory()->count(2)->create(['institution_id' => $ecole->id]);
    }
    $agent = agentInterne('gestionnaire_acces');
    $entrant = User::factory()->create();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $url = route('admin.gouvernance.nommer', $ecole);
    $this->post($url, designation($entrant))->assertSessionHasErrors('nomination');
    relireEtConfirmer($url, designation($entrant, ['accord' => $mode]))->assertSessionHasNoErrors();
    expect(SchoolInvitation::sole()->authority)->toBe($mode);
    $this->actingAs($entrant)->post(route('mon-compte.invitations.accepter', SchoolInvitation::sole()))->assertSessionHasNoErrors();
    expect(SchoolMembership::sole()->role)->toBe(RoleEcole::Directeur);
})->with(['public', 'collectif']);

test('le promoteur relit la personne qu’il a invitée, et une seconde adresse lui dit que le lieu attend déjà une réponse', function () {
    $titre = SchoolOwnership::factory()->create();
    [$premiere, $seconde] = User::factory()->count(2)->create();
    $voir = route('promoteur.voir', $titre);
    $this->actingAs($titre->user)->get($voir)->assertOk()->assertSeeText('C’est à vous de choisir la direction.');
    relireEtConfirmer(route('promoteur.nommer', $titre), designation($premiere))->assertSessionHasNoErrors();

    // Un second onglet, resté ouvert, tente une autre adresse, puis la même : chaque refus dit vrai.
    foreach ([[$seconde, 'Une personne est déjà invitée à diriger ce lieu.'], [$premiere, 'Une invitation est déjà en attente pour cette adresse']] as [$personne, $phrase]) {
        $this->post(route('promoteur.nommer', $titre), designation($personne))->assertSessionHasErrors('nomination');
        expect(session('errors')->first('nomination'))->toStartWith($phrase);
    }

    $invitation = SchoolInvitation::sole();
    $limite = $invitation->expires_at->copy()->timezone('Africa/Brazzaville')->format('d/m/Y à H:i');
    $this->get($voir)->assertOk()->assertSeeText('Vous avez invité '.$premiere->email.' à diriger')->assertSeeText($limite)
        ->assertSeeText('Demandez à NTanova d’annuler cette invitation')->assertDontSeeText('C’est à vous de choisir la direction.')
        ->assertDontSeeText('Annuler l’invitation')->assertDontSeeText($seconde->email);

    // Partie de NTanova, l'adresse ne se montre pas.
    $invitation->forceFill(['from_administration' => true, 'invited_by' => agentInterne('gestionnaire_acces')->id])->save();
    $this->get($voir)->assertOk()->assertSeeText('Une personne est déjà invitée à diriger. Elle peut accepter')->assertSeeText($limite)
        ->assertDontSeeText($premiere->email)->assertDontSeeText('C’est à vous de choisir la direction.');

    // Partie d'un autre promoteur, elle n'est pas de NTanova : la phrase ne le dit pas.
    $invitation->forceFill(['from_administration' => false, 'invited_by' => User::factory()->create()->id])->save();
    $this->get($voir)->assertOk()->assertSeeText('Une personne est déjà invitée à diriger.')->assertDontSeeText('NTanova a déjà invité')->assertDontSeeText($premiere->email);
});

test('une fin de titre annule une nomination en attente, sans pouvoir nommer sur le site voisin', function () {
    $site = Campus::factory()->create();
    $autre = Campus::factory()->for($site->institution)->create();
    $titre = SchoolOwnership::factory()->create(['institution_id' => $site->institution_id, 'campus_id' => $site->id]);
    $entrant = User::factory()->create();
    $agent = agentInterne();
    $url = route('promoteur.nommer', $titre);
    $this->actingAs($titre->user)->post($url, designation($entrant, ['site' => $autre->id]))->assertSessionHasErrors('nomination');
    relireEtConfirmer($url, designation($entrant, ['site' => $site->id]))->assertSessionHasNoErrors();
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    relireEtConfirmer(route('admin.gouvernance.terminer', [$site->institution, $titre]), ['motif' => 'Cession examinée'])->assertSessionHasNoErrors();
    expect(fn () => app(AccepterInvitation::class)->handle(SchoolInvitation::sole()->id, $entrant))->toThrow(InvitationImpossible::class);
    expect(SchoolMembership::count())->toBe(0);
});

test('l’agent suspend les accès et les rouvre sans toucher à la fiche', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'test', 'public_number' => 615932]);
    $agent = agentInterne('gestionnaire_acces');
    $mandat = SchoolMembership::factory()->gestionnaire($site)->create();
    $url = route('admin.gouvernance.espace', [$site->institution, $site]);
    foreach ([['ouvert', 'suspendu', 404], ['suspendu', 'ouvert', 200]] as [$de,$vers,$code]) {
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
        relireEtConfirmer($url, ['initial' => $de, 'statut' => $vers, 'motif' => 'Demande documentée'])->assertSessionHasNoErrors();
        $this->actingAs($mandat->user)->get(route('ecole.page.espace', $site->public_number))->assertStatus($code);
        $this->get('/ecoles/test-615932/')->assertOk();
    }
});
