<?php

use App\Enums\Publication;
use App\Models\Campus;
use App\Models\Institution;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('crée un site avec un UUID, en brouillon et rattaché à son établissement', function () {
    $institution = Institution::factory()->create();

    $campus = $institution->campuses()->create(['label' => 'Campus de Loandjili'])->refresh();

    expect(Str::isUuid($campus->id))->toBeTrue()
        ->and($campus->publication)->toBe(Publication::Brouillon)
        ->and($campus->retired_at)->toBeNull()
        ->and($campus->institution->is($institution))->toBeTrue()
        ->and($institution->campuses)->toHaveCount(1);
});

it('refuse un site sans établissement ou vers un établissement inconnu', function () {
    Campus::factory()->create(['institution_id' => (string) Str::uuid()]);
})->throws(QueryException::class);

it('refuse un site retiré sans date de retrait', function () {
    Campus::factory()->create(['publication' => Publication::Retiree, 'retired_at' => null]);
})->throws(QueryException::class);

it('refuse en base une publication inconnue', function () {
    $institution = Institution::factory()->create();

    DB::table('campuses')->insert([
        'id' => (string) Str::uuid(),
        'institution_id' => $institution->id,
        'publication' => 'archivee',
    ]);
})->throws(QueryException::class);

it('refuse un libellé vide, blanc ou de plus de 120 caractères, et accepte l\'absence de libellé', function (string $label) {
    Campus::factory()->create(['label' => $label]);
})->with([
    'vide' => '',
    'blanc' => '   ',
    'trop long' => fn () => str_repeat('a', 121),
])->throws(QueryException::class);

it('accepte un libellé de 120 caractères et une implantation sans libellé', function () {
    expect(Campus::factory()->create(['label' => str_repeat('a', 120)])->exists)->toBeTrue()
        ->and(Campus::factory()->create(['label' => null])->exists)->toBeTrue();
});

it('dit « actif » quand le site n\'est ni supprimé ni retiré, brouillon compris', function () {
    $brouillon = Campus::factory()->brouillon()->create();
    $publiee = Campus::factory()->publiee()->create();
    $retiree = Campus::factory()->retiree()->create();
    $supprimee = Campus::factory()->supprimee()->create();

    expect(Campus::active()->pluck('id')->all())
        ->toEqualCanonicalizing([$brouillon->id, $publiee->id])
        ->and($brouillon->isActive())->toBeTrue()
        ->and($publiee->isActive())->toBeTrue()
        ->and($retiree->isActive())->toBeFalse()
        ->and($supprimee->isActive())->toBeFalse();
});

it('fait concorder active() et isActive() pour chacun des quatre états', function (string $state) {
    $campus = Campus::factory()->{$state}()->create();
    $selected = Campus::withTrashed()->active()->whereKey($campus->id)->exists();

    expect($campus->fresh() ?? Campus::withTrashed()->find($campus->id))->not->toBeNull()
        ->and($campus->isActive())->toBe($selected);
})->with(['brouillon', 'publiee', 'retiree', 'supprimee']);

it('exclut un site publié puis retiré et le réintègre une fois republié', function () {
    $campus = Campus::factory()->publiee()->create();

    $campus->update(['publication' => Publication::Retiree, 'retired_at' => now()]);
    expect(Campus::active()->whereKey($campus->id)->exists())->toBeFalse();

    $campus->update(['publication' => Publication::Publiee, 'retired_at' => null]);
    expect(Campus::active()->whereKey($campus->id)->exists())->toBeTrue();
});
