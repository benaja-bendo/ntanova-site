<?php

use App\Models\AcademicGroup;
use App\Models\AcademicLink;
use App\Models\AcademicResult;
use App\Models\Campus;
use App\Models\Enrollment;
use App\Models\ResultCorrection;
use App\Models\SchoolMembership;
use App\Models\TeachingAssignment;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('invitation scolaire et demande simultanées donnent un seul lien en attente de la personne', function () {
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $inscription = Enrollment::factory()->for(AcademicGroup::factory()->for($site), 'groupe')->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $personne = User::factory()->create();
    $resultats = $this->jouerEnSimultane([
        ['demander-lien', ['site' => $site->id, 'reference' => $inscription->dossier->reference, 'annee' => $inscription->school_year, 'compte' => $personne->id]],
        ['inviter-lien', ['site' => $site->id, 'inscription' => $inscription->id, 'email' => $personne->email, 'acteur' => $direction->user_id, 'mandat' => $direction->id, 'methode' => 'dossier_appel', 'verification' => 1, 'repondre_avant' => now()->addDays(3)->toDateString()]],
    ]);
    expect(array_column($resultats, 'ok'))->toBe([true, true])
        ->and($resultats[0]['valeur'])->toBe($resultats[1]['valeur'])
        ->and(AcademicLink::sole()->status)->toBe('invitation')
        ->and(AcademicLink::sole()->accepted_at)->toBeNull();
});

test('deux validations simultanées d’une correction ne remplacent la note qu’une fois', function () {
    $resultat = AcademicResult::factory()->publie()->create();
    $demande = ResultCorrection::factory()->for($resultat, 'resultat')->create();
    $cours = TeachingAssignment::factory()->for($resultat->auteur->mandat, 'mandat')->for($resultat->inscription->groupe, 'groupe')
        ->count(2)->create(['permissions' => ['valider']]);
    $choix = $cours->map(fn ($prof) => ['corriger-note', ['compte' => $prof->user_id, 'cours' => $prof->id, 'inscription' => $resultat->enrollment_id,
        'geste' => 'accepter', 'revision' => $resultat->revision, 'correction' => $demande->id, 'confirmation' => 1]])->all();
    $reponses = $this->jouerEnSimultane($choix);
    expect(array_filter(array_column($reponses, 'ok')))->toHaveCount(1)
        ->and(array_column($reponses, 'classe'))->toBe([HttpException::class])
        ->and($resultat->fresh()->revision)->toBe($resultat->revision + 1)
        ->and($resultat->fresh()->score)->toBe('15')
        ->and(Activity::query()->where('event', 'resultat_accepter')->sole()->causer_id)->toBe($demande->fresh()->reviewer_id);
});

test('deux comptes ne prennent pas en même temps le même dossier, et une clôture simultanée ne laisse aucun accès ouvert', function (string $second) {
    $site = Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']);
    $inscription = Enrollment::factory()->for(AcademicGroup::factory()->for($site), 'groupe')->create();
    $direction = SchoolMembership::factory()->directeurDuSite($site)->create();
    $gestes = User::factory()->count(2)->create()->map(fn (User $personne) => ['traiter-lien', [
        'lien' => AcademicLink::factory()->for($personne)->for($site)->create(['reference' => $inscription->dossier->reference])->id,
        'acteur' => $direction->user_id, 'mandat' => $direction->id, 'site' => $site->id, 'inscription' => $inscription->id,
        'geste' => 'accepter', 'revision' => 1, 'methode' => 'dossier_appel', 'verification' => 1]])->all();
    if ($second === 'clore') {
        $gestes[1] = ['clore-inscription', ['acteur' => $direction->user_id, 'mandat' => $direction->id, 'site' => $site->id, 'inscription' => $inscription->id]];
    }
    $reponses = $this->jouerEnSimultane($gestes);
    if ($second === 'clore') {
        expect($reponses[1]['ok'])->toBeTrue()->and($inscription->fresh()->closed_at)->not->toBeNull()
            ->and(AcademicLink::query()->where('enrollment_id', $inscription->id)->whereIn('status', ['actif', 'invitation'])->count())->toBe(0);
    } else {
        expect(array_filter(array_column($reponses, 'ok')))->toHaveCount(1)
            ->and(AcademicLink::query()->where('status', 'actif')->count())->toBe(1);
    }
})->with(['accepter', 'clore']);

test('deux classes choisies en même temps pour un élève : une seule gagne, et une note de l’ancien professeur ne change jamais de classe', function (string $second) {
    $avant = AcademicGroup::factory()->for(Campus::factory()->publiee()->create(['label' => 'Centre', 'public_number' => 615932, 'public_slug' => 'les-palmiers']))->create();
    $inscription = Enrollment::factory()->for($avant, 'groupe')->create();
    $direction = SchoolMembership::factory()->directeurDuSite($avant->campus)->create();
    $cours = TeachingAssignment::factory()->for($avant, 'groupe')->for($direction, 'mandat')->create(['permissions' => ['saisir']]);
    $gestes = collect(['B', 'C'])->map(fn (string $nom) => ['changer-classe', ['acteur' => $direction->user_id, 'mandat' => $direction->id, 'site' => $avant->campus_id,
        'inscription' => $inscription->id, 'de' => $avant->id, 'vers' => AcademicGroup::factory()->for($avant->campus)->create(['school_year' => $avant->school_year, 'label' => $nom])->id]])->all();
    if ($second === 'note') {
        $gestes[1] = ['corriger-note', ['compte' => $cours->user_id, 'cours' => $cours->id, 'inscription' => $inscription->id, 'geste' => 'saisir', 'revision' => 0, 'note' => 12]];
    }
    $reponses = $this->jouerEnSimultane($gestes);
    if ($second === 'note') {
        // La note passe avant le changement, ou n'existe pas : jamais dans la nouvelle classe.
        expect($reponses[0]['ok'])->toBeTrue()->and($inscription->fresh()->academic_group_id)->toBe($gestes[0][1]['vers'])
            ->and(AcademicResult::query()->pluck('academic_group_id')->all())->toBe($reponses[1]['ok'] ? [$avant->id] : []);
    } else {
        $gagnant = array_search(true, array_column($reponses, 'ok'), true);
        expect(array_filter(array_column($reponses, 'ok')))->toHaveCount(1)
            ->and($inscription->fresh()->academic_group_id)->toBe($gestes[$gagnant][1]['vers']);
    }
    expect(Activity::query()->where('event', 'changer_classe')->count())->toBe(1);
})->with(['deux classes' => 'classe', 'une note' => 'note']);
