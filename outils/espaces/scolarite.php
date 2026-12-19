<?php

use App\Models\AcademicDocument;
use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\ArchiveGrant;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\FamilyAuthorization;
use App\Models\SchoolMembership;
use App\Models\StudentRecord;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/contexte-fictif.php';

// Ce scénario est ajouté après le contrôle de l'import. Un redémarrage ne recrée jamais un droit supprimé.
DB::transaction(function (): void {
    if (DB::scalar("select exists(select 1 from pg_database where datname='ntanova_source_test' and datallowconn)")
        || ! DB::table('import_snapshots')->exists() || DB::table('academic_groups')->exists()) {
        throw new LogicException('Catalogue isolé et jeu scolaire vierge requis.');
    }
    $compte = fn (string $nom): User => User::whereEmail($nom.'@exemple.test')->sole();
    $site = fn (int $numero): Campus => Campus::where('public_number', $numero)->sole();
    $jardins = $site(458201);
    $rive = $site(458202);
    $marche = $site(458206);
    $jardins->institution->forceFill(['brand_colour' => '#11436f', 'emblem' => 'pirogue'])->save();
    $site(458204)->institution->forceFill(['brand_colour' => '#ffe68b'])->save();

    $direction = SchoolMembership::factory()->directeurEtablissement($jardins->institution)->for($compte('alex'))->create();
    SchoolMembership::factory()->directeurDuSite($marche)->for($compte('direction'))->create();
    SchoolMembership::factory()->gestionnaire($rive)->for($compte('seconde'))->create();
    $groupe = AcademicGroup::factory()->for($jardins)->create();
    $autre = AcademicGroup::factory()->for($rive)->create(['label' => 'Groupe B']);
    $ancien = AcademicGroup::factory()->for($jardins)->create(['school_year' => now()->subYear()->year.'-'.now()->year, 'label' => 'Année close']);

    $inscrire = function (AcademicGroup $g, string $nom, string $reference, bool $clos = false) use ($direction): Enrollment {
        $dossier = StudentRecord::factory()->create(['institution_id' => $direction->institution_id, 'alias' => $nom, 'reference' => $reference]);

        return Enrollment::factory()->for($g, 'groupe')->create([
            'prepared_by' => $direction->user_id, 'student_record_id' => $dossier->id, 'closed_at' => $clos ? now() : null,
        ]);
    };
    $eli = $inscrire($groupe, 'Éli du groupe A', 'ETU-001001');
    $inscrire($groupe, 'Élève témoin B', 'ETU-001002');
    $inscrire($autre, 'Élève de la Rive', 'ETU-001003');
    $charlie = $inscrire($groupe, 'Charlie du groupe A', 'ETU-001004');
    $passe = $inscrire($ancien, 'Ariel témoin', 'ETU-001005', true);
    AcademicLink::factory()->for($compte('eleve'))->verifie($eli, $direction)->create();
    AcademicLink::factory()->for($compte('seconde'))->verifie($charlie, $direction)->create();
    $lien = AcademicLink::factory()->for($compte('famille'))->verifie($eli, $direction)->create(['kind' => 'famille']);
    FamilyAuthorization::factory()->create(['academic_link_id' => $lien->id, 'permissions' => ['resultats']]);
    $prof = TeachingAssignment::factory()->for($compte('prof'))->create(['academic_group_id' => $groupe->id, 'membership_id' => $direction->id, 'permissions' => ['appel', 'saisir', 'publier']]);
    AcademicResult::factory()->publie()->create(['author_assignment_id' => $prof->id, 'enrollment_id' => $eli->id, 'score' => '14']);
    AcademicDocument::factory()->create(['enrollment_id' => $eli->id, 'approved_by' => $direction->user_id, 'title' => 'Attestation réservée à Éli']);
    $fin = AcademicLink::factory()->for($compte('ancien'))->verifie($passe, $direction)->create(['status' => 'termine', 'revoked_at' => now()]);
    $doc = AcademicDocument::factory()->create(['enrollment_id' => $passe->id, 'approved_by' => $direction->user_id, 'title' => 'Attestation de fin d’année']);
    ArchiveGrant::factory()->create(['academic_link_id' => $fin->id, 'academic_document_id' => $doc->id]);

    activity('simulation')->causedBy($compte('admin'))->event('jeu_scolaire')->log('Scénario fictif de scolarité après import');
});
echo "Fonctions et dossiers fictifs prêts.\n";
