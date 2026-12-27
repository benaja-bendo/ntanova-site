<?php

use App\Actions\Ecoles\ComparerFiches;
use App\Actions\Ecoles\ExaminerSignalement;
use App\Actions\Ecoles\FusionnerBrouillons;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** @return array{string, array<string, mixed>} */
function fusionAJouer(User $agent, Campus $range, Campus $reste): array
{
    return ['fusionner', ['acteur' => $agent->id, 'range' => $range->id, 'reste' => $reste->id, 'preuve' => app(ComparerFiches::class)->handle($range, $reste)['preuve']]];
}

/** @return array{User, Campus, Campus} */
function brouillonsJumeaux(): array
{
    $fiche = fn (): Campus => Campus::factory()->brouillon()->create(['institution_id' => Institution::factory()->create(['name' => 'École des Flamboyants', 'kind' => 'privee'])->id, 'city' => 'Pointe-Noire'])->refresh()->load('institution');

    return [compteAdministrateur(), $fiche(), $fiche()];
}

/** Un refus se lit ; une erreur de la base, jamais. */
function sansErreurDeLaBase(array $resultats): void
{
    expect(array_filter($resultats, fn (array $un): bool => is_a($un['classe'] ?? '', QueryException::class, true) || ($un['sqlstate'] ?? null) !== null))->toBe([]);
}

test('la même fusion deux fois, ou dans les deux sens à la fois, ne range qu’une fiche', function (bool $croisees) {
    [$agent, $a, $b] = brouillonsJumeaux();
    $resultats = $this->jouerEnSimultane([fusionAJouer($agent, $a, $b), $croisees ? fusionAJouer($agent, $b, $a) : fusionAJouer($agent, $a, $b)]);
    sansErreurDeLaBase($resultats);
    expect(array_filter(array_column($resultats, 'ok')))->toHaveCount(1)->and(Campus::query()->whereKey([$a->id, $b->id])->count())->toBe(1)
        ->and(DB::table('publication_decisions')->where('action', 'fusionner')->count())->toBe(1);
})->with(['deux fois' => false, 'dans les deux sens' => true]);

test('un relevé rattaché pendant une fusion suit, ou se refuse, mais ne se perd jamais', function (bool $fusionDAbord) {
    [$agent, $range, $reste] = brouillonsJumeaux();
    $releve = SchoolReport::factory()->create();
    $rattacher = ['auteur' => $agent->id, 'item' => $releve->id, 'site' => $range->id];
    [, $fusion] = fusionAJouer($agent, $range, $reste);
    DB::beginTransaction();
    if ($fusionDAbord) {
        app(FusionnerBrouillons::class)->handle($agent, $range->id, $reste->id, $fusion['preuve'], [], 'Même école');
        $second = $this->lancerActeur('rattacher-releve', $rattacher, false);
    } else {
        app(ExaminerSignalement::class)->handle($agent, $releve->id, ['revision' => 1, 'geste' => 'rattacher', 'message' => 'Vérifié', 'site' => $range->id, 'compare' => 1], true);
        $second = $this->lancerActeur('fusionner', $fusion, false);
    }
    $this->attendre(fn () => $this->attentesDeVerrouDeLigne() >= 1 || ! $second->running(), 'le second geste attend la fiche');
    DB::commit();
    $resultat = $this->resultat($second);
    sansErreurDeLaBase([$resultat]);
    // Rattaché d'abord, il a suivi. Sinon la fiche n'existe plus : il attend encore d'être reconnu.
    expect($resultat['ok'])->toBe(! $fusionDAbord, json_encode($resultat, JSON_UNESCAPED_UNICODE))
        ->and($releve->fresh()->campus_id)->toBe($fusionDAbord ? null : $reste->id)->and($range->fresh()->trashed())->toBeTrue();
})->with(['la fusion d’abord' => true, 'le relevé d’abord' => false]);
