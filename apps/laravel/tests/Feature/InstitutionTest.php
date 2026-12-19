<?php

use App\Models\Campus;
use App\Models\Institution;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('crée un établissement avec un UUID et le genre « non indiqué » par défaut', function () {
    $institution = Institution::create(['name' => 'Complexe scolaire Les Aigles'])->refresh();

    expect(Str::isUuid($institution->id))->toBeTrue()
        ->and($institution->kind)->toBe('non_indique');
});

it('refuse un nom vide, blanc ou de plus de 200 caractères', function (string $name) {
    Institution::factory()->create(['name' => $name]);
})->with([
    'vide' => '',
    'blanc' => '   ',
    'trop long' => fn () => str_repeat('a', 201),
])->throws(QueryException::class);

it('accepte un nom de 200 caractères', function () {
    expect(Institution::factory()->create(['name' => str_repeat('a', 200)])->exists)->toBeTrue();
});

it('refuse de supprimer pour de bon un établissement qui a des sites', function () {
    $institution = Institution::factory()->create();
    Campus::factory()->for($institution)->create();

    expect(fn () => DB::transaction(fn () => $institution->forceDelete()))->toThrow(QueryException::class);
    expect(Institution::count())->toBe(1);
});

it('place un établissement dans la corbeille sans toucher à ses sites', function () {
    $institution = Institution::factory()->create();
    $campus = Campus::factory()->for($institution)->create();

    $institution->delete();

    expect(Institution::count())->toBe(0)
        ->and(Institution::withTrashed()->count())->toBe(1)
        ->and($campus->fresh()->exists)->toBeTrue();
});
