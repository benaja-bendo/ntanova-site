<?php

use App\Actions\Formations\ConstaterFormation;
use App\Actions\Formations\PublierFormation;
use App\Actions\Formations\SuivreFormation;
use App\Models\ProgramProposal;
use Illuminate\Support\Facades\Http;

it('vérifie la fiche et le lien partagé et détecte une ancienne page encore servie', function (bool $ancien) {
    $item = ProgramProposal::factory()->create();
    $url = $item->campus->adressePublique().'/';
    $avant = $this->get($url)->assertOk()->getContent();
    app(SuivreFormation::class)->agir(agentInterne('decideur'), $item->campus_id, $item->id, null, ['geste' => 'approuver', 'revision' => 1]);
    app(PublierFormation::class)->handle(agentInterne('publication'), $item->campus_id, $item->id, 2);
    $item->refresh();
    $lien = $url.'?formation='.$item->formation->public_code;
    $fiche = $this->get($url)->assertOk()->getContent();
    $partage = $this->get($lien)->assertOk()->getContent();
    Http::fake([$url => Http::response($fiche), $lien => Http::response($ancien ? $avant : $partage)]);
    expect(app(ConstaterFormation::class)->handle($item))->toBe(! $ancien);
    expect($item->refresh()->status)->toBe($ancien ? 'diffusee' : 'constatee')->and($item->check_attempts)->toBe(1)->and($item->next_check_at === null)->toBe(! $ancien);
    Http::assertSentCount(2);
})->with([true, false]);
