<?php

use App\Actions\Gouvernance\PasserDirection;
use App\Actions\Invitations\InviterDansUneEcole;
use App\Actions\Mandats\QuitterEcole;
use App\Actions\Pages\AccordDePublication;
use App\Enums\PermissionEcole;
use App\Enums\Publication;
use App\Enums\RoleEcole;
use App\Enums\RubriquePublique;
use App\Enums\StatutInvitation;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolFunction;
use App\Models\SchoolMembership;
use App\Models\User;
use App\Support\AdressesEcole;
use App\Support\ServicesScolaires;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('F08.1 : un changement d’école dans un second onglet ou une révocation en cours de saisie bloque tout enregistrement hors périmètre', function () {
    $ecoleA = Institution::factory()->create(['name' => 'École A F08']);
    $siteA = Campus::factory()->publiee()->for($ecoleA)->create(['public_number' => 780101, 'public_slug' => 'ecole-a-f08']);
    $ecoleB = Institution::factory()->create(['name' => 'École B F08']);
    $siteB = Campus::factory()->publiee()->for($ecoleB)->create(['public_number' => 780102, 'public_slug' => 'ecole-b-f08']);

    $personne = User::factory()->create();
    $mandatA = SchoolMembership::factory()->directeurDuSite($siteA)->for($personne)->create();
    $mandatB = SchoolMembership::factory()->directeurDuSite($siteB)->for($personne)->create();

    // Plusieurs écoles -> jamais de cumul, passage par Mon compte vers chaque école séparément
    $this->actingAs($personne)->get(route('mon-compte'))->assertOk()->assertSeeText('École A F08')->assertSeeText('École B F08');

    // Tentative de soumettre sur le site B avec le mandat A -> refusée
    $this->post(route('ecole.rubriques.enregistrer', [$mandatA, $siteB, 'localisation']), [
        'city' => 'Pointe-Noire',
        'landmark' => 'Mauvais établissement',
    ])->assertNotFound();

    // Révocation du mandat A entre affichage et validation -> refusée
    $this->get(route('ecole.page.rubrique', [$siteA->public_number, 'localisation-et-repere']))->assertOk();
    $mandatA->forceFill(['status' => 'retire', 'revoked_at' => now()])->save();

    $this->post(route('ecole.page.rubrique.enregistrer', [$siteA->public_number, 'localisation-et-repere']), [
        'city' => 'Pointe-Noire',
        'landmark' => 'Après révocation',
    ])->assertNotFound();
    expect($mandatB->fresh()->revoked_at)->toBeNull();
});

it('F08.2 : remplacement de la direction générale sur ETB-03 multi-sites : les invitations dépendantes expirent et les délégations acceptées survivent', function () {
    $ecole = Institution::factory()->create(['name' => 'Groupe Scolaire ETB-03']);
    $centre = Campus::factory()->publiee()->for($ecole)->create(['public_number' => 780201, 'public_slug' => 'etb03-centre', 'label' => 'Centre']);
    $nord = Campus::factory()->publiee()->for($ecole)->create(['public_number' => 780202, 'public_slug' => 'etb03-nord', 'label' => 'Nord']);

    $dgSortant = SchoolMembership::factory()->directeurEtablissement($ecole)->create();
    $dirCentre = SchoolMembership::factory()->directeurDuSite($centre)->create();
    $dirNord = SchoolMembership::factory()->directeurDuSite($nord)->create();

    // Délégation déjà acceptée (gestionnaire de page sur Centre)
    $delegationAcceptee = SchoolMembership::factory()->gestionnaire($centre)->create();
    // Invitation encore en attente émise par le DG sortant (via InviterDansUneEcole)
    $invSortant = app(InviterDansUneEcole::class)->handle(
        $dgSortant->user,
        'delegue-nord@example.test',
        RoleEcole::GestionnaireDePage,
        $ecole,
        $nord,
        mandat: $dgSortant,
    );

    // Départ volontaire du DG sortant (fin de mandat) -> invitations dépendantes annulées, délégation acceptée survit !
    $this->actingAs($dgSortant->user);
    $apercu = $this->get(route('acces.index'))->assertOk();
    expect($apercu->status())->toBe(200);

    // Fin de direction via PasserDirection::quitter ou QuitterEcole
    $sortie = app(QuitterEcole::class)->handle($dgSortant->user, $ecole->id, $dgSortant->id);
    app(QuitterEcole::class)->handle($dgSortant->user, $ecole->id, $dgSortant->id, $sortie['preuve']);

    expect($dgSortant->fresh()->revoked_at)->not->toBeNull()
        ->and($invSortant->fresh()->status)->toBe(StatutInvitation::Annulee)
        ->and($delegationAcceptee->fresh()->revoked_at)->toBeNull()
        ->and($dirCentre->fresh()->revoked_at)->toBeNull()
        ->and($dirNord->fresh()->revoked_at)->toBeNull();
});

it('F08.3 : séparation V04 (retrait public vs accès privé) et une secrétaire déléguée à la page ne peut pas consentir aux frais', function () {
    $ecole = Institution::factory()->create(['name' => 'Complexe V04 F08']);
    $centre = Campus::factory()->publiee()->for($ecole)->create(['public_number' => 780301, 'public_slug' => 'v04-centre', 'label' => 'Centre']);
    $nord = Campus::factory()->publiee()->for($ecole)->create(['public_number' => 780302, 'public_slug' => 'v04-nord', 'label' => 'Nord']);

    $dirCentre = SchoolMembership::factory()->directeurDuSite($centre)->create();
    $dirNord = SchoolMembership::factory()->directeurDuSite($nord)->create();

    // 1. Retrait de la page publique du Centre : la fiche publique répond 404, mais l'accès privé direction reste actif
    $centre->update(['publication' => Publication::Retiree, 'retired_at' => now()]);
    $this->get($centre->adressePublique().'/')->assertNotFound();
    expect($dirCentre->fresh()->revoked_at)->toBeNull()
        ->and($centre->fresh()->private_status)->toBe('ouvert');

    // 2. Suspension de l'accès privé du Nord : la page publique du Nord reste visible
    $nord->forceFill(['private_status' => 'suspendu'])->save();
    $this->get($nord->adressePublique().'/')->assertOk()->assertSeeText('Complexe V04 F08');
    $this->actingAs($dirNord->user)->get(route('ecole.page.espace', $nord->public_number))->assertNotFound();

    // 3. Une secrétaire déléguée à la page (ProposerSite) ne peut PAS consentir aux frais (PermissionEcole::AutoriserFrais réservée V07)
    $nord->forceFill(['private_status' => 'ouvert'])->save();
    $fonctionSecretaire = SchoolFunction::factory()->create([
        'institution_id' => $ecole->id,
        'campus_id' => $nord->id,
        'name' => 'Secrétariat Page',
        'permissions' => [PermissionEcole::ConsulterPage->value, PermissionEcole::ProposerSite->value, PermissionEcole::RepondreQuestions->value],
    ]);
    $secretaire = SchoolMembership::factory()->create([
        'institution_id' => $ecole->id,
        'campus_id' => $nord->id,
        'role' => RoleEcole::Personnel,
        'school_function_id' => $fonctionSecretaire->id,
    ]);
    $this->actingAs($secretaire->user)
        ->get(AdressesEcole::accords($nord, RubriquePublique::Frais, $secretaire))
        ->assertNotFound();
    $preuve = app(AccordDePublication::class)->preuve($nord, $secretaire, RubriquePublique::Frais);
    expect(fn () => app(AccordDePublication::class)->donner($secretaire->user, $secretaire->id, $nord->id, RubriquePublique::Frais, [
        'accord' => '1',
        'preuve' => $preuve,
        'tarifs' => [[
            'cycle' => 'primaire', 'annee' => '2026-2027', 'classe' => 'CM2', 'mode' => 'exact',
            'montant' => 25000, 'maximum' => null, 'periode' => 'mois', 'detail' => null, 'mois' => 9,
            'inscription' => null, 'reinscription' => null, 'cantine' => null, 'periode_cantine' => null, 'conditions' => null,
        ]],
    ]))->toThrow(NotFoundHttpException::class);
});

it('F08.4 : avec les essais scolaires désactivés par défaut, les accès directs restent fermés', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 780401, 'public_slug' => 'essais-off-f08']);
    $directeur = SchoolMembership::factory()->directeurDuSite($site)->create();

    config([
        'espaces.scolarite' => false,
        'espaces.professeur' => false,
        'espaces.famille' => false,
        'espaces.archives' => false,
    ]);

    expect(ServicesScolaires::actif())->toBeFalse();

    $this->actingAs($directeur->user);
    $this->get(route('scolarite.demandes'))->assertNotFound();
    $this->get(route('enseignement.index'))->assertNotFound();
    $this->get(route('famille.demandes'))->assertNotFound();
    $this->get(route('archives.suivi'))->assertNotFound();
});
