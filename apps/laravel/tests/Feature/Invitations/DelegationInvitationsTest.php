<?php

use App\Actions\Invitations\InviterDansUneEcole;
use App\Enums\CanalVerification;
use App\Enums\RoleEcole;
use App\Exceptions\InvitationImpossible;
use App\Models\Campus;
use App\Models\SchoolInvitation;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Tests\Fixtures\JeuEcoles;

/*
 * Qui peut inviter qui, écrit en dur sur le jeu partagé : A (A1, A2 ; A3 retiré), B (B1, B2 ; B3 dans la corbeille),
 * C (C1 en brouillon), D (dans la corbeille, avec D1). La liste donne les sites où le compte peut inviter un
 * gestionnaire de page ; personne ne peut jamais, par la Policy, inviter un directeur.
 */

dataset('sites où un compte invite un gestionnaire', [
    'administrateur sans mandat (par ses routes seulement)' => ['administrateur sans mandat', []],
    'relais sans mandat' => ['relais sans mandat', []],
    'compte sans rien' => ['sans rien', []],
    'directeur de A' => ['directeur de A', ['A1', 'A2']],
    'directeur du seul site A1' => ['directeur de A1', ['A1']],
    'gestionnaire de A1' => ['gestionnaire de A1', []],
    'directeur de B' => ['directeur de B', ['B1', 'B2']],
    'gestionnaire de A1 et directeur de B' => ['mixte gestionnaire A1 et directeur B', ['B1', 'B2']],
    'directeur de A suspendu' => ['directeur de A suspendu', []],
    'directeur de A retiré' => ['directeur de A retiré', []],
    'administrateur et gestionnaire de B1' => ['administrateur et gestionnaire de B1', []],
    'directeur d\'un établissement supprimé' => ['directeur de D supprimé', []],
]);

it('limite l\'invitation d\'un gestionnaire au périmètre de direction du compte', function (string $compte, array $sites) {
    $jeu = JeuEcoles::creer();
    $gate = Gate::forUser($jeu->comptes[$compte]);

    $autorises = $jeu->autorises(fn ($ressource) => $ressource instanceof Campus
        && $gate->allows('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, $ressource]));

    expect($autorises['sites'])->toBe($sites)
        ->and($jeu->etiquettes(Campus::query()->directedBy($jeu->comptes[$compte])->get()))->toBe($sites);
})->with('sites où un compte invite un gestionnaire');

it('n\'autorise jamais la Policy à inviter un directeur, ni un gestionnaire sans site', function () {
    $jeu = JeuEcoles::creer();

    foreach ($jeu->comptes as $nom => $compte) {
        foreach ($jeu->sites as $site) {
            expect($compte->can('create', [SchoolInvitation::class, RoleEcole::Directeur, $site]))->toBeFalse("$nom invite un directeur");
        }

        expect($compte->can('create', [SchoolInvitation::class, RoleEcole::GestionnaireDePage, null]))->toBeFalse("$nom invite sans site");
    }
});

it('ne laisse entrer dans l\'écran des invitations que les directeurs d\'un établissement existant', function () {
    $jeu = JeuEcoles::creer();

    $entrent = collect($jeu->comptes)->filter(fn (User $compte) => $compte->can('viewAny', SchoolInvitation::class))->keys()->sort()->values()->all();

    expect($entrent)->toBe(['directeur de A', 'directeur de A1', 'directeur de B', 'mixte gestionnaire A1 et directeur B']);
});

it('refuse à l\'Action ce que la délégation refuse, et ouvre à l\'administrateur les deux rôles', function (string $compte, RoleEcole $role, string $site, bool $permis) {
    Notification::fake();
    $jeu = JeuEcoles::creer();
    $invitant = $compte === 'nouvel administrateur' ? compteAdministrateur() : $jeu->comptes[$compte];
    $lieu = $jeu->sites[$site];
    $verification = ($role === RoleEcole::Directeur || $compte === 'nouvel administrateur') ? [CanalVerification::Appel, '2026-12-01', 'Appel au secrétariat.'] : [];

    $inviter = fn () => app(InviterDansUneEcole::class)->handle($invitant, 'nouvelle@example.test', $role, $lieu->institution, $lieu, ...$verification);

    if ($permis) {
        expect($inviter()->role)->toBe($role)
            ->and(SchoolInvitation::query()->count())->toBe(1);
    } else {
        expect($inviter)->toThrow(InvitationImpossible::class, InvitationImpossible::nonAutorisee()->getMessage())
            ->and(SchoolInvitation::query()->count())->toBe(0);
    }
})->with([
    'administrateur sans direction en place' => ['nouvel administrateur', RoleEcole::GestionnaireDePage, 'C1', true],
    'administrateur avec une direction en place' => ['nouvel administrateur', RoleEcole::GestionnaireDePage, 'B2', false],
    'administrateur : un directeur de site' => ['nouvel administrateur', RoleEcole::Directeur, 'C1', true],
    'directeur d\'établissement : un gestionnaire de son établissement' => ['directeur de A', RoleEcole::GestionnaireDePage, 'A2', true],
    'directeur d\'établissement : un gestionnaire d\'un autre établissement' => ['directeur de A', RoleEcole::GestionnaireDePage, 'B1', false],
    'directeur d\'établissement : un directeur (escalade)' => ['directeur de A', RoleEcole::Directeur, 'A1', false],
    'directeur de site : un gestionnaire de son site' => ['directeur de A1', RoleEcole::GestionnaireDePage, 'A1', true],
    'directeur de site : un gestionnaire du site voisin' => ['directeur de A1', RoleEcole::GestionnaireDePage, 'A2', false],
    'directeur de site : un directeur (escalade)' => ['directeur de A1', RoleEcole::Directeur, 'A1', false],
    'gestionnaire : n\'invite personne' => ['gestionnaire de A1', RoleEcole::GestionnaireDePage, 'A1', false],
    'compte sans mandat' => ['sans rien', RoleEcole::GestionnaireDePage, 'A1', false],
    'mandat suspendu' => ['directeur de A suspendu', RoleEcole::GestionnaireDePage, 'A1', false],
    'mandat retiré' => ['directeur de A retiré', RoleEcole::GestionnaireDePage, 'A1', false],
    'relais' => ['relais sans mandat', RoleEcole::GestionnaireDePage, 'A1', false],
]);

it('exige du directeur invité son canal, sa date et sa note de vérification, avant toute écriture', function (?CanalVerification $canal, ?string $date, ?string $note) {
    Notification::fake();
    $site = Campus::factory()->publiee()->create();

    expect(fn () => app(InviterDansUneEcole::class)->handle(compteAdministrateur(), 'directeur@example.test', RoleEcole::Directeur, $site->institution, null, $canal, $date, $note))
        ->toThrow(InvitationImpossible::class, InvitationImpossible::verificationManquante()->getMessage())
        ->and(SchoolInvitation::query()->count())->toBe(0);
})->with([
    'sans canal' => [null, '2026-12-01', 'Appel.'],
    'sans date' => [CanalVerification::Appel, null, 'Appel.'],
    'sans note' => [CanalVerification::Appel, '2026-12-01', null],
    'note vide' => [CanalVerification::Appel, '2026-12-01', '   '],
    'note de plus de 300 signes' => [CanalVerification::Appel, '2026-12-01', str_repeat('a', 301)],
]);

it('autorise un gestionnaire sans vérification, invité par un directeur', function () {
    Notification::fake();
    $directeur = JeuEcoles::creer()->comptes['directeur de A'];
    $site = Campus::query()->directedBy($directeur)->firstOrFail();

    $invitation = app(InviterDansUneEcole::class)->handle($directeur, 'gestionnaire@example.test', RoleEcole::GestionnaireDePage, $site->institution, $site);

    expect($invitation->verification_channel)->toBeNull()
        ->and($invitation->invited_by)->toBe($directeur->id);
});

it('lit, annule et renvoie les invitations d\'un seul périmètre de direction, jamais un directeur ni un autre établissement', function () {
    $jeu = JeuEcoles::creer();
    $administrateur = compteAdministrateur();
    $dansA1 = SchoolInvitation::factory()->gestionnaire($jeu->sites['A1'])->parUnDirecteur($administrateur)->create();
    $dansA2 = SchoolInvitation::factory()->gestionnaire($jeu->sites['A2'])->parUnDirecteur($administrateur)->create();
    $dansB1 = SchoolInvitation::factory()->gestionnaire($jeu->sites['B1'])->parUnDirecteur($administrateur)->create();
    $directeurDeA = SchoolInvitation::factory()->directeurEtablissement($jeu->etablissements['A'])->parUnDirecteur($administrateur)->create();
    $destinataire = User::factory()->create(['email' => $dansA1->email]);

    $attendus = [
        'directeur de A' => [$dansA1, $dansA2],
        'directeur de A1' => [$dansA1],
        'directeur de B' => [$dansB1],
        'gestionnaire de A1' => [],
        'directeur de A suspendu' => [],
        'administrateur sans mandat' => [],
    ];

    foreach ($attendus as $nom => $permises) {
        $compte = $jeu->comptes[$nom];

        foreach ([$dansA1, $dansA2, $dansB1, $directeurDeA] as $invitation) {
            $permis = collect($permises)->contains($invitation);

            expect($compte->can('cancel', $invitation))->toBe($permis, "$nom annule")
                ->and($compte->can('resend', $invitation))->toBe($permis, "$nom renvoie")
                ->and($compte->can('view', $invitation))->toBe($permis, "$nom lit")
                ->and(SchoolInvitation::query()->managedBy($compte)->whereKey($invitation->id)->exists())->toBe($permis, "$nom : portée");
        }
    }

    expect($destinataire->can('view', $dansA1))->toBeTrue()
        ->and($destinataire->can('cancel', $dansA1))->toBeFalse()
        ->and(User::factory()->unverified()->create(['email' => $dansA2->email])->can('view', $dansA2))->toBeFalse();
});

it('relit le périmètre en base : un modèle falsifié ne donne aucun droit', function () {
    $jeu = JeuEcoles::creer();
    $invitation = SchoolInvitation::factory()->gestionnaire($jeu->sites['B1'])->parUnDirecteur(compteAdministrateur())->create();
    $falsifiee = SchoolInvitation::query()->findOrFail($invitation->id);
    $falsifiee->institution_id = $jeu->etablissements['A']->id;
    $falsifiee->campus_id = $jeu->sites['A1']->id;

    expect($jeu->comptes['directeur de A']->can('cancel', $falsifiee))->toBeFalse();
});
