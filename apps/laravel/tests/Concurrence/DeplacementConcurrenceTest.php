<?php

use App\Actions\Ecoles\DeplacerSite;
use App\Actions\Ecoles\ExaminerSignalement;
use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\Institution;
use App\Models\SchoolInvitation;
use App\Models\SchoolReport;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Un lieu en ligne, l'école où le ranger, et de quoi jouer le déplacement. */
function deplacementAJouer(): array
{
    $site = Campus::factory()->publiee()->create();
    $arrivee = Institution::factory()->create();
    $agent = compteAdministrateur();

    return [$site, $arrivee, $agent, ['deplacer-site', ['acteur' => $agent->id, 'site' => $site->id, 'ecole' => $arrivee->id, 'version' => $site->page_version]]];
}

/** Un refus se lit ; une erreur de la base, jamais. */
function sansErreurBrute(array $resultats): void
{
    expect(array_filter($resultats, fn (array $un): bool => is_a($un['classe'] ?? '', QueryException::class, true) || ($un['sqlstate'] ?? null) !== null))->toBe([]);
}

test('un déplacement confirmé deux fois en même temps ne se fait qu’une fois', function () {
    [$site, $arrivee, , $geste] = deplacementAJouer();
    $resultats = $this->jouerEnSimultane([$geste, $geste]);
    sansErreurBrute($resultats);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)->and($site->fresh()->institution_id)->toBe($arrivee->id)
        ->and(DB::table('publication_decisions')->count())->toBe(1);
});

test('deux lieux échangés entre deux écoles en même temps ne se bloquent pas', function () {
    [$site, $arrivee, $agent, $geste] = deplacementAJouer();
    $autre = Campus::factory()->publiee()->create(['institution_id' => $arrivee->id, 'city' => 'Ouesso']);
    $depart = $site->institution_id;
    $resultats = $this->jouerEnSimultane([$geste, ['deplacer-site', ['acteur' => $agent->id, 'site' => $autre->id, 'ecole' => $depart, 'version' => $autre->page_version]]]);
    expect(array_column($resultats, 'message'))->toBe([])->and($site->fresh()->institution_id)->toBe($arrivee->id)->and($autre->fresh()->institution_id)->toBe($depart);
});

test('une invitation envoyée pendant le déplacement ne change jamais d’école', function () {
    [$site, $arrivee, $agent, $geste] = deplacementAJouer();
    $depart = $site->institution_id;
    $resultats = $this->jouerEnSimultane([$geste, ['inviter', ['invitant' => $agent->id, 'email' => 'nouvelle@exemple.test', 'institution' => $depart, 'site' => $site->id]]]);
    sansErreurBrute($resultats);
    // L'une ou l'autre, jamais les deux.
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)
        ->and($site->fresh()->institution_id)->toBe($resultats[0]['ok'] ? $arrivee->id : $depart)
        ->and(SchoolInvitation::query()->where('institution_id', $depart)->count())->toBe($resultats[0]['ok'] ? 0 : 1);
});

test('un désaccord ouvert pendant le déplacement l’arrête, ou arrive après lui', function () {
    [$site, $arrivee, $agent, $geste] = deplacementAJouer();
    $resultats = $this->jouerEnSimultane([$geste, ['ouvrir-desaccord', ['acteur' => $agent->id, 'ecole' => $site->institution_id, 'site' => $site->id]]]);
    sansErreurBrute($resultats);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)
        ->and(GovernanceCase::query()->count())->toBe($resultats[0]['ok'] ? 0 : 1);
});

/** Le premier geste a écrit sans avoir fini ; le second attend son tour, puis lit ce qui a vraiment eu lieu. */
test('un relevé rattaché pendant le retour n’est jamais emporté sans être vu', function (bool $retourDAbord) {
    [$site, $arrivee, $agent] = deplacementAJouer();
    $depart = $site->institution_id;
    app(DeplacerSite::class)->handle($agent, $site->id, $arrivee->id, $site->page_version, 'Rangé dans la mauvaise école');
    $releve = SchoolReport::factory()->create();
    $version = $site->page_version + 1;
    DB::beginTransaction();
    if ($retourDAbord) {
        app(DeplacerSite::class)->annuler($agent, $site->id, $version, 'C’était la bonne');
        $second = $this->lancerActeur('rattacher-releve', ['auteur' => $agent->id, 'item' => $releve->id, 'site' => $site->id], false);
    } else {
        app(ExaminerSignalement::class)->handle($agent, $releve->id, ['revision' => 1, 'geste' => 'rattacher', 'message' => 'Vérifié', 'site' => $site->id, 'compare' => 1], true);
        $second = $this->lancerActeur('annuler-deplacement', ['acteur' => $agent->id, 'site' => $site->id, 'version' => $version], false);
    }
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 1 || ! $second->running(), 'le second geste attend le lieu');
    DB::commit();
    $resultat = $this->resultat($second);
    // Le relevé vise le lieu, où qu'il soit : il réussit. Arrivé en premier, il retient le lieu où il est.
    expect($resultat['ok'])->toBe($retourDAbord, json_encode($resultat, JSON_UNESCAPED_UNICODE))
        ->and($releve->fresh()->campus_id)->toBe($site->id)->and($site->fresh()->institution_id)->toBe($retourDAbord ? $depart : $arrivee->id);
    if (! $retourDAbord) {
        expect($resultat['message'])->toContain('un relevé ou un signalement est arrivé');
    }
})->with(['le retour d’abord' => true, 'le relevé d’abord' => false]);
