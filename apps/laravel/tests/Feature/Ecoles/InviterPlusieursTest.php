<?php

use App\Actions\Invitations\AccepterInvitation;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\RoleEcole;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\SchoolFunction;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Notifications\InvitationEcole;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

/*
 * Une direction colle les adresses de son personnel : chacun reçoit une invitation à son nom, avec l'accès le plus limité.
 */

beforeEach(function () {
    Notification::fake();
    $this->site = Campus::factory()->publiee()->create(['public_number' => 610310, 'public_slug' => 'les-palmiers']);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    // La vérification s'ouvre à sa propre adresse : un refus, lui, laisse sa redirection à lire.
    $this->verifier = function (string $liste, array $champs = []) {
        $reponse = ($this->poser)($liste, $champs);

        return $reponse->isRedirect(route('ecole.page.invitations.plusieurs.verifier', 610310)) ? $this->get($reponse->headers->get('Location')) : $reponse;
    };
    $this->poser = fn (string $liste, array $champs = []) => $this->actingAs($this->direction->user)
        ->post(route('ecole.page.invitations.plusieurs.verifier', 610310), ['liste' => $liste, 'campus_id' => $this->site->id, ...$champs]);
    $this->envoyer = fn (array|string $liste, array $champs = []) => $this->actingAs($this->direction->user)
        ->post(route('ecole.page.invitations.plusieurs.envoyer', 610310), ['liste' => implode("\n", (array) $liste), 'campus_id' => $this->site->id, ...$champs]);
});

test('chaque ligne collée est vérifiée avant l’envoi, et une adresse fausse au milieu n’arrête pas les autres', function () {
    $this->actingAs($this->direction->user)->get(route('ecole.page.invitations.index', 610310))->assertSee(route('ecole.page.invitations.plusieurs', 610310));
    $this->get(route('ecole.page.invitations.plusieurs', 610310))->assertOk()->assertSeeText('lire la page et ses demandes en cours, sans rien changer');
    $liste = "un@exemple.test\nPas une adresse <script>\n Deux Prof <DEUX@exemple.test>; un@exemple.test\n\n".$this->direction->user->email.', trois@exemple.test';
    ($this->verifier)($liste)->assertOk()
        ->assertSeeTextInOrder(['un@exemple.test', 'Prête', 'Pas une adresse <script>', 'Adresse mal écrite', 'deux@exemple.test', 'Prête', 'un@exemple.test', 'Écrite deux fois',
            $this->direction->user->email, 'Votre propre adresse', 'trois@exemple.test', 'Prête'])
        ->assertSeeText('Envoyer 3 invitations');
    expect(SchoolInvitation::count() + SchoolFunction::count())->toBe(0);
    Notification::assertNothingSent();

    ($this->envoyer)($liste)->assertRedirect(route('ecole.page.invitations.index', 610310))->assertSessionHasNoErrors();
    $page = $this->get(route('ecole.page.invitations.index', 610310))->assertSeeText('3 invitations envoyées')->assertSeeText('3 sans réponse');
    // Les lignes refusées se lisent dans le bandeau : un bloc écrit dedans le refermait, et il paraissait vide.
    expect(HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('main .attention')->textContent)
        ->toContain('Ces lignes ne sont pas parties', 'Pas une adresse <script>', 'Adresse mal écrite');
    expect(SchoolInvitation::query()->pluck('email')->sort()->values()->all())->toBe(['deux@exemple.test', 'trois@exemple.test', 'un@exemple.test'])
        ->and(SchoolFunction::sole()->permissions)->toBe(['page.consulter'])
        ->and(SchoolInvitation::query()->get()->every(fn (SchoolInvitation $i) => $i->role === RoleEcole::Personnel && $i->campus_id === $this->site->id && $i->invited_by === $this->direction->user_id))->toBeTrue();
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 3);

    // Un double appui, ou la même liste recollée, n'envoie rien de plus et le dit.
    ($this->envoyer)($liste)->assertSessionHasNoErrors();
    ($this->verifier)($liste)->assertSeeText('Déjà invitée, sans réponse')->assertDontSeeText('Prête')->assertDontSee('value="envoyer"', false);
    expect(SchoolInvitation::count())->toBe(3);
    Notification::assertSentOnDemandTimes(InvitationEcole::class, 3);
});

test('la vérification se recharge et se retrouve par « Retour », sans adresse e-mail dans le lien ni second envoi', function () {
    $adresse = route('ecole.page.invitations.plusieurs.verifier', 610310);
    $formulaire = route('ecole.page.invitations.plusieurs', 610310);
    ($this->poser)("un@exemple.test\npas une adresse")->assertRedirect($adresse);
    foreach ([1, 2] as $_) {
        $this->get($adresse)->assertOk()->assertSeeText('un@exemple.test')->assertSeeText('Adresse mal écrite')->assertSeeText('Envoyer 1 invitation');
    }
    // Une autre direction, dans la même session, ne retrouve rien de cette liste.
    $ailleurs = SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->create(['public_number' => 610311, 'public_slug' => 'ailleurs']))->for($this->direction->user)->create();
    $this->get(route('ecole.page.invitations.plusieurs.verifier', 610311))->assertRedirect(route('ecole.page.invitations.plusieurs', 610311));

    ($this->envoyer)('un@exemple.test')->assertSessionHasNoErrors();
    $this->get($adresse)->assertRedirect($formulaire);
    $this->get($formulaire)->assertOk()->assertDontSeeText('un@exemple.test');
    expect(SchoolInvitation::count())->toBe(1)->and($ailleurs->exists)->toBeTrue();
});

test('chacun entre avec sa propre adresse et ne peut que lire ; la direction élargit ensuite', function () {
    ($this->envoyer)(['un@exemple.test', 'deux@exemple.test'])->assertSessionHasNoErrors();
    [$un, $deux] = collect(['un', 'deux'])->map(fn (string $nom) => SchoolInvitation::query()->where('email', $nom.'@exemple.test')->sole());
    $autre = User::factory()->create(['email' => 'autre@exemple.test']);
    $compte = User::factory()->create(['email' => 'un@exemple.test']);
    // L'invitation d'un autre ne s'accepte ni ne se refuse, et rien ne dit à qui elle est.
    foreach (['accepter', 'refuser'] as $geste) {
        foreach ([$autre, $compte] as $curieux) {
            $reponse = $this->actingAs($curieux)->post(route('mon-compte.invitations.'.$geste, $deux));
            $reponse->assertNotFound()->assertDontSee('deux@exemple.test')->assertDontSee($this->site->institution->name);
        }
    }
    expect($deux->fresh()->status)->toBe(StatutInvitation::EnAttente)->and(SchoolMembership::query()->where('role', RoleEcole::Personnel)->exists())->toBeFalse();

    $this->actingAs($compte)->post(route('mon-compte.invitations.accepter', $un))->assertRedirect();
    $acces = SchoolMembership::query()->where('user_id', $compte->id)->sole();
    expect($acces->campus_id)->toBe($this->site->id)->and($compte->can('propose', [$this->site, $acces]))->toBeFalse();
    $this->get(route('ecole.page.espace', 610310))->assertOk();
    foreach (['ecole.page.equipe.index', 'ecole.page.invitations.index', 'ecole.page.invitations.plusieurs', 'ecole.page.fonctions.index'] as $reserve) {
        $this->get(route($reserve, 610310))->assertNotFound();
    }
    $this->get(route('ecole.page.questions.index', 610310))->assertNotFound();
    $this->post(route('ecole.page.invitations.plusieurs.envoyer', 610310), ['liste' => 'ami@exemple.test', 'campus_id' => $this->site->id])->assertNotFound();
    $this->actingAs($this->direction->user)->get(route('ecole.page.invitations.index', 610310))->assertSeeText('1 acceptée')->assertSeeText('1 sans réponse');
    ($this->verifier)('un@exemple.test')->assertSeeText('Déjà dans votre équipe');

    $this->post(route('ecole.page.invitations.store', 610310), ['modele' => 'page', 'email' => 'un@exemple.test', 'campus_id' => $this->site->id])->assertSessionHasNoErrors();
    $large = app(AccepterInvitation::class)->handle(SchoolInvitation::query()->pending()->where('email', 'un@exemple.test')->sole()->id, $compte);
    expect($compte->can('propose', [$this->site, $large]))->toBeTrue();
});

test('le nombre d’envois est limité, dans la liste comme dans l’heure, et chaque refus se lit', function () {
    $noms = fn (int $nombre, string $prefixe) => array_map(fn (int $i) => $prefixe.$i.'@exemple.test', range(1, $nombre));
    ($this->verifier)(implode("\n", $noms(InviterDansUneEcole::LIMITE_PAR_HEURE + 1, 'a')))->assertRedirect()->assertSessionHasErrors('liste');
    ($this->envoyer)($noms(InviterDansUneEcole::LIMITE_PAR_HEURE + 1, 'a'))->assertSessionHasErrors('liste');
    expect(SchoolInvitation::count())->toBe(0);
    $this->freezeTime();
    RateLimiter::increment('invitations:'.$this->direction->user_id, 3600, InviterDansUneEcole::LIMITE_PAR_HEURE - 2);
    ($this->verifier)(implode("\n", $noms(3, 'b')))->assertOk()->assertSeeText('Vous pouvez encore en envoyer 2 pendant cette heure. Les autres pourront partir à partir de');
    ($this->envoyer)($noms(3, 'b'))->assertSessionHasNoErrors();
    expect(SchoolInvitation::count())->toBe(2);
    $this->get(route('ecole.page.invitations.index', 610310))->assertSeeText('2 invitations envoyées')->assertSeeText('b3@exemple.test')->assertSeeText('Limite d’une heure atteinte');
    // Plus rien à envoyer pendant l'heure : l'écran dit quand réessayer, au lieu de « 0 » sous des lignes prêtes.
    $quand = now()->addHour()->ceilMinute()->timezone('Africa/Brazzaville')->format('H \h i');
    ($this->verifier)('c1@exemple.test')->assertOk()->assertSeeText('La limite de '.InviterDansUneEcole::LIMITE_PAR_HEURE.' invitations par heure est atteinte. Réessayez à partir de '.$quand)
        ->assertDontSeeText('en envoyer 0')->assertDontSeeText('Prête')->assertDontSee('value="envoyer"', false);
    ($this->verifier)('')->assertSessionHasErrors('liste');
    ($this->verifier)(" \n , ")->assertSessionHasErrors('liste');
});

test('une école n’invite pas pour une autre, ni par l’adresse, ni par le lieu', function () {
    $ailleurs = SchoolMembership::factory()->directeurDuSite(Campus::factory()->publiee()->create(['public_number' => 610311, 'public_slug' => 'ailleurs']))->create();
    ($this->envoyer)('un@exemple.test', ['campus_id' => $ailleurs->campus_id])->assertForbidden();
    ($this->verifier)('un@exemple.test', ['campus_id' => $ailleurs->campus_id])->assertForbidden();
    $this->actingAs($ailleurs->user)->get(route('ecole.page.invitations.plusieurs', 610310))->assertNotFound();
    $this->post(route('ecole.page.invitations.plusieurs.envoyer', 610310), ['liste' => 'un@exemple.test', 'campus_id' => $this->site->id])->assertNotFound();
    expect(SchoolInvitation::count() + SchoolFunction::count())->toBe(0);

    // L'état d'une adresse ne parle que de cette école : ni compte ailleurs, ni invitation d'une autre.
    User::factory()->create(['email' => 'connu@exemple.test']);
    ($this->envoyer)('connu@exemple.test')->assertSessionHasNoErrors();
    $this->actingAs($ailleurs->user)->post(route('ecole.page.invitations.plusieurs.verifier', 610311), ['liste' => "connu@exemple.test\ninconnu@exemple.test", 'campus_id' => $ailleurs->campus_id])
        ->assertRedirect($verification = route('ecole.page.invitations.plusieurs.verifier', 610311));
    $this->get($verification)->assertOk()->assertDontSeeText('Déjà')->assertSeeText('Envoyer 2 invitations');
});

test('au-delà de cent invitations, l’écran dit qu’il montre seulement les plus récentes', function () {
    $lire = fn () => $this->actingAs($this->direction->user)->get(route('ecole.page.invitations.index', 610310))->assertOk();
    SchoolInvitation::factory()->count(100)->gestionnaire($this->site)->expiree()->create();
    $cent = $lire()->assertSeeText('100 expirées')->assertDontSeeText('les 100 invitations les plus récentes');
    $document = HTMLDocument::createFromString($cent->getContent(), LIBXML_NOERROR);
    expect($document->querySelectorAll('details.ligne-invitation:not([open]) > summary'))->toHaveCount(100)
        ->and($document->querySelector('a[href="#envoyees"]'))->not->toBeNull();
    SchoolInvitation::factory()->gestionnaire($this->site)->expiree()->create();
    $lire()->assertSeeText('Cette page montre les 100 invitations les plus récentes.');
});
