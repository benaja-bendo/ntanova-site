<?php

use App\Actions\Ecoles\SimulerOperationStructurelle;
use App\Enums\Publication;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RelayMission;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\SchoolOwnership;
use App\Models\SchoolReport;
use App\Models\SchoolReportContact;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('F04.1 : retrouve sans troncature au-delà de 200 établissements et 100 sites (ETB-07), sans sensibilité aux accents', function () {
    $decideur = agentInterne('decideur');
    $admin = User::factory()->withTwoFactor()->create();
    Role::Administrateur->preparer();
    $admin->assignRole(Role::Administrateur->value);

    // Insertion rapide de 210 établissements et 110 sites pour reproduire ETB-07
    $now = now();
    $instRows = [];
    for ($i = 1; $i <= 210; $i++) {
        $instRows[] = [
            'id' => (string) Str::uuid(),
            'name' => sprintf('Collège Alpha %03d', $i),
            'kind' => 'privee',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    $cibleInstId = (string) Str::uuid();
    $instRows[] = [
        'id' => $cibleInstId,
        'name' => 'École Zénith de Tié-Tié',
        'kind' => 'privee',
        'created_at' => $now,
        'updated_at' => $now,
    ];
    DB::table('institutions')->insert($instRows);

    $campusRows = [];
    for ($j = 1; $j <= 110; $j++) {
        $campusRows[] = [
            'id' => (string) Str::uuid(),
            'institution_id' => $instRows[$j]['id'],
            'label' => sprintf('Site %03d', $j),
            'city' => 'Pointe-Noire',
            'district' => null,
            'publication' => Publication::Publiee->value,
            'public_number' => 740000 + $j,
            'public_slug' => 'college-alpha-'.$j,
            'private_status' => 'ouvert',
            'shifts' => '[]',
            'page_version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    $siteBrouillonId = (string) Str::uuid();
    $campusRows[] = [
        'id' => $siteBrouillonId,
        'institution_id' => $cibleInstId,
        'label' => 'Annexe Nord',
        'city' => 'Pointe-Noire',
        'district' => 'Tié-Tié',
        'publication' => Publication::Brouillon->value,
        'public_number' => null,
        'public_slug' => null,
        'private_status' => 'ouvert',
        'shifts' => '[]',
        'page_version' => 0,
        'created_at' => $now,
        'updated_at' => $now,
    ];
    DB::table('campuses')->insert($campusRows);

    // 1. Catalogue : l'établissement #211 (au-delà de 200) est trouvable sans accents et son brouillon sans numéro apparaît
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->get(route('admin.catalogue.index', ['recherche' => 'Tie-Tie']))
        ->assertOk()
        ->assertSeeText('École Zénith de Tié-Tié')
        ->assertSeeText('Brouillon');
    $this->get(route('admin.catalogue.ajouter', ['recherche_ecole' => 'Zenith']))->assertOk()->assertSeeText('École Zénith de Tié-Tié');

    // 2. Missions : le site #111 (au-delà de 100, brouillon sans numéro) est trouvable par recherche de site
    $this->get(route('admin.missions.index', ['recherche_site' => 'Zenith']))
        ->assertOk()
        ->assertSeeText('École Zénith de Tié-Tié')
        ->assertSeeText('[brouillon]');

    // 3. Invitations : l'établissement #211 et plus de 100 invitations sont paginés sans troncature
    $invRows = [];
    for ($k = 1; $k <= 105; $k++) {
        $invRows[] = [
            'id' => (string) Str::uuid(),
            'institution_id' => $instRows[0]['id'],
            'campus_id' => null,
            'email' => sprintf('inv%03d@example.test', $k),
            'role' => 'directeur',
            'status' => 'en_attente',
            'invited_by' => $admin->id,
            'verification_channel' => 'appel',
            'verified_on' => $now->toDateString(),
            'verification_note' => 'Vérification fictive ETB-07',
            'expires_at' => $now->copy()->addDays(14),
            'created_at' => $now->copy()->subMinutes($k),
            'updated_at' => $now->copy()->subMinutes($k),
        ];
    }
    DB::table('school_invitations')->insert($invRows);

    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))
        ->followingRedirects()->post(route('admin.invitations.chercher'), ['recherche_ecole' => 'Zenith', 'recherche_inv' => 'inv105@example.test'])
        ->assertOk()
        ->assertSeeText('École Zénith de Tié-Tié')
        ->assertSeeText('inv105@example.test');
});

it('F04.2 : CatalogueController::creer applique le même contrôle de portée globale que ExaminerSignalement et recherche les homonymes sans accents', function () {
    $decideur = agentInterne('decideur');
    $ecoleAvecDirecteur = Institution::factory()->create(['name' => 'Lycée Étoile du Sud']);
    SchoolMembership::factory()->directeurEtablissement($ecoleAvecDirecteur)->create();

    $ecoleAvecPromoteur = Institution::factory()->create(['name' => 'Institut Étoile du Nord']);
    SchoolOwnership::factory()->for($ecoleAvecPromoteur)->create(['campus_id' => null]);

    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur));

    // Ajout sans case portee refusé quand un mandat global existe
    $this->post(route('admin.catalogue.creer'), [
        'institution_id' => $ecoleAvecDirecteur->id,
        'ville' => 'Pointe-Noire',
        'libelle' => 'Annexe Loandjili',
    ])->assertSessionHasErrors('portee');

    // Avec case portee accepté
    $this->post(route('admin.catalogue.creer'), [
        'institution_id' => $ecoleAvecDirecteur->id,
        'ville' => 'Pointe-Noire',
        'libelle' => 'Annexe Loandjili',
        'portee' => '1',
    ])->assertRedirect(route('admin.catalogue.site', Campus::query()->where('label', 'Annexe Loandjili')->sole()))->assertSessionHasNoErrors();

    // Même règle avec un titre de propriété global
    $this->post(route('admin.catalogue.creer'), [
        'institution_id' => $ecoleAvecPromoteur->id,
        'ville' => 'Brazzaville',
        'libelle' => 'Site Bacongo',
    ])->assertSessionHasErrors('portee');

    // Recherche d'homonyme sans accent dans l'examen d'un signalement
    $signalement = SchoolReport::factory()->create(['school_name' => 'Lycee Etoile du Sud', 'city' => 'Pointe-Noire']);
    $this->get(route('admin.signalements.examiner', $signalement))
        ->assertOk()
        ->assertSeeText('Est-ce une de ces écoles ?')
        ->assertSeeText('Lycée Étoile du Sud')
        ->assertSeeText('brouillon');
});

it('F04.3 : le dossier d’un site réunit provenance, manques, suivis anti-doublon et cloisonne les contacts privés', function () {
    $decideur = agentInterne('decideur');
    $admin = User::factory()->withTwoFactor()->create();
    Role::Administrateur->preparer();
    $admin->assignRole(Role::Administrateur->value);
    $relais = User::factory()->create();
    Role::Relais->preparer();
    $relais->assignRole(Role::Relais->value);

    $site = Campus::factory()->brouillon()->create([
        'city' => 'Dolisie',
        'provenance_notes' => [[
            'origin' => 'autre_source_documentee',
            'source_label' => 'Répertoire fictif municipal',
            'source_reference' => 'REF-DOL-04',
            'source_date' => '2026-12-01',
        ]],
    ]);

    $releve = SchoolReport::factory()->create([
        'origin' => 'relais',
        'author_id' => $relais->id,
        'campus_id' => $site->id,
        'status' => 'rattache',
        'school_name' => $site->institution->name,
    ]);
    $contact = new SchoolReportContact;
    $contact->school_report_id = $releve->id;
    $contact->details = [
        'fonction' => 'secretariat',
        'nom' => 'M. Secrétaire Privé',
        'whatsapp' => '242068887766',
        'accord' => true,
        'accordLe' => now()->toIso8601String(),
    ];
    $contact->save();

    $mission = new RelayMission;
    $mission->relay_id = $relais->id;
    $mission->campus_id = $site->id;
    $mission->city = 'Dolisie';
    $mission->title = 'Relever l’enseigne';
    $mission->amount_xaf = 500;
    $mission->status = 'ouverte';
    $mission->assigned_by = $decideur->id;
    $mission->save();

    // Un décideur non-administrateur voit le dossier, la provenance et l'avertissement anti-doublon mission, mais PAS les contacts privés
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->get(route('admin.catalogue.site', $site))
        ->assertOk()
        ->assertSeeText('Répertoire fictif municipal')
        ->assertSeeText('Un relais a déjà une visite à faire ici')
        ->assertDontSeeText('Mission')->assertDontSeeText('une mission')
        ->assertDontSeeText('M. Secrétaire Privé')
        ->assertDontSeeText('242068887766')
        ->assertDontSeeText('+242 06 888 77 66');

    // Un administrateur voit les contacts privés
    $this->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))
        ->get(route('admin.catalogue.site', $site))
        ->assertOk()
        ->assertSeeText('M. Secrétaire Privé')
        ->assertSeeText('+242 06 888 77 66');
});

it('F04.4 : la simulation d’impact structurel mesure tous les objets touchés sans jamais modifier la base', function () {
    $decideur = agentInterne('decideur');
    $siteSource = Campus::factory()->publiee()->create([
        'public_number' => 740401,
        'public_slug' => 'ecole-source-f04',
        'city' => 'Pointe-Noire',
    ]);
    $siteCible = Campus::factory()->publiee()->create([
        'public_number' => 740402,
        'public_slug' => 'ecole-cible-f04',
        'city' => 'Pointe-Noire',
    ]);
    SchoolMembership::factory()->directeurEtablissement($siteSource->institution)->create();
    SchoolMembership::factory()->directeurEtablissement($siteCible->institution)->create();
    SchoolEnquiry::factory()->for($siteSource)->create();

    $sim = app(SimulerOperationStructurelle::class)->simuler($siteSource, 'fusionner_sites', null, $siteCible);
    expect($sim['reversible_en_simulation'])->toBeTrue()
        ->and($sim['objets_touches']['questions_familles'])->toBe(1)
        ->and($sim['objets_touches']['mandats_globaux_source'])->toBe(1)
        ->and(implode(' ', $sim['risques']))->toContain('740401')
        ->and(implode(' ', $sim['risques']))->toContain('740402');

    // Vérification via l'écran HTTP du dossier
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))
        ->get(route('admin.catalogue.site', [
            'site' => $siteSource,
            'sim_operation' => 'transferer_site',
            'sim_cible_ecole' => $siteCible->institution_id,
        ]))
        ->assertOk()
        ->assertSeeText('Simulation seule — aucune donnée modifiée')
        ->assertSeeText('Ce qui bloque le déplacement')->assertSeeText('ce lieu passerait sous sa responsabilité');

    // Aucune mutation effectuée en base
    expect($siteSource->fresh()->institution_id)->not->toBe($siteCible->institution_id)
        ->and($siteSource->fresh()->public_number)->toBe(740401);
});
