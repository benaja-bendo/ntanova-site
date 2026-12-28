<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->ecole = Institution::factory()->create(['name' => 'Les Palmiers fictifs']);
    $this->site = Campus::factory()->for($this->ecole)->publiee()->create(['public_number' => 523490, 'public_slug' => 'les-palmiers', 'label' => null]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'autre_formation']);
    CampusProgram::factory()->for($this->site)->create([
        'cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais',
        'sessions' => [['code' => 'soir', 'title' => 'Débutants du soir', 'days' => [2], 'starts_at' => '18:30', 'ends_at' => '20:00']],
    ]);
    SchoolMembership::factory()->directeurEtablissement($this->ecole)->create();
    $this->question = route('dialogue.ecrire', [523490, 'formation' => 'anglais', 'groupe' => 'soir', 'sujet' => 'formation']);
});

it('dit pourquoi un compte est demandé et ramène à la même question après la confirmation de l’adresse', function () {
    Notification::fake();
    config(['mail.default' => 'smtp']);
    $explication = 'Un compte permet de recevoir la réponse. L’école ne voit ni votre nom ni votre e-mail.';

    $this->get($this->question)->assertRedirect(route('login'));
    $this->get(route('login'))->assertOk()
        ->assertSeeTextInOrder(['Les Palmiers fictifs', 'Anglais · Débutants du soir', $explication, 'Adresse e-mail', 'Se connecter', 'Créer un compte', 'Revenir à la page de l’école'])
        ->assertSee('name="password"', false);
    $this->get(route('register'))->assertOk()
        ->assertSeeText(['Les Palmiers fictifs', 'Anglais · Débutants du soir', $explication]);

    $this->post(route('register.store'), [
        'name' => 'Maman Fictive', 'email' => 'maman@exemple.test',
        'password' => 'un-mot-de-passe-solide', 'password_confirmation' => 'un-mot-de-passe-solide',
    ])->assertRedirect($this->question);
    $this->get($this->question)->assertRedirect(route('verification.notice'));
    $this->get(route('verification.notice'))->assertOk()
        ->assertSeeText('Ouvrez le lien reçu : vous retrouverez ensuite votre question pour Les Palmiers fictifs.');

    $compte = User::query()->where('email', 'maman@exemple.test')->sole();
    $lien = null;
    Notification::assertSentTo($compte, VerifyEmail::class, function (VerifyEmail $courrier) use ($compte, &$lien): bool {
        $lien = $courrier->toMail($compte)->actionUrl;

        return true;
    });
    $this->get($lien)->assertRedirect($this->question);

    // Onglet fermé : « Mon compte » propose de reprendre, jusqu'à l'envoi.
    $formulaire = $this->get(route('mon-compte'))->assertOk()
        ->assertSeeText('Reprendre votre question pour Les Palmiers fictifs')
        ->assertSee('href="'.e($this->question).'"', false);
    expect(session('question_en_cours'))->toBe(['numero' => '523490', 'formation' => 'anglais', 'groupe' => 'soir', 'sujet' => 'formation']);

    $envoi = $this->get($this->question)->assertOk()->viewData('envoi');
    $this->post(route('dialogue.envoyer', 523490), ['envoi' => $envoi, 'sujet' => 'formation', 'question' => 'Question fictive', 'accord' => '1'])
        ->assertRedirect();
    $this->get(route('mon-compte'))->assertOk()->assertDontSeeText('Reprendre votre question');
});

it('retrouve la question quand le lien est confirmé dans un autre navigateur', function () {
    config(['mail.default' => 'smtp']);
    $compte = User::factory()->unverified()->create();
    $this->actingAs($compte)->get($this->question)->assertRedirect(route('verification.notice'));
    $this->get(route('verification.notice'))->assertOk()
        ->assertSeeText('Le lien s’ouvre ailleurs ? Confirmez là-bas, puis revenez ici et rechargez la page.');

    $compte->forceFill(['email_verified_at' => now()])->save();
    $this->get(route('verification.notice'))->assertRedirect($this->question);
});

it('garde la page ordinaire pour toute autre adresse demandée, et la déconnexion efface tout', function (string $cas) {
    match ($cas) {
        'école non publiée' => $this->site->update(['publication' => 'retiree', 'retired_at' => now()]),
        'école injoignable' => SchoolMembership::query()->delete(),
        default => null,
    };
    $adresse = match ($cas) {
        'formation inconnue' => route('dialogue.ecrire', [523490, 'formation' => 'texte-injecte']),
        'autre page' => route('mon-compte').'?formation=texte-injecte',
        default => $this->question,
    };

    $this->withSession(['url.intended' => $adresse])->get(route('login'))->assertOk()
        ->assertDontSeeText('Les Palmiers fictifs')->assertDontSee('texte-injecte')
        ->assertDontSeeText('J’ai déjà un compte')->assertSeeText('Créer un compte')
        ->assertSessionMissing('question_en_cours');
})->with(['école non publiée', 'école injoignable', 'formation inconnue', 'autre page']);

it('oublie la question à la déconnexion', function () {
    $this->actingAs(User::factory()->create())->get($this->question)->assertOk()->assertSessionHas('question_en_cours');
    $this->post(route('logout'))->assertSessionMissing('question_en_cours');
});
