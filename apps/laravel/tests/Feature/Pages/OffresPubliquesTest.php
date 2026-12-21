<?php

use App\Models\Campus;
use App\Models\CampusProgram;
use Illuminate\Support\Facades\DB;
use Tests\Fixtures\JeuRecherche;

it('ne révèle que la formation du lien sur ce site et supprime la réponse après retrait', function () {
    JeuRecherche::creer();
    $site = Campus::where('public_number', 700006)->firstOrFail();
    $offre = CampusProgram::where('campus_id', $site->id)->where('title', 'Anglais débutants')->firstOrFail();
    $offre->forceFill(['duration' => 4, 'duration_unit' => 'mois'])->save();
    $selection = '?formation='.$offre->public_code;
    $this->get($site->adressePublique().'/'.$selection)->assertOk()
        ->assertSeeText('Anglais débutants')->assertSeeText('4 mois')->assertSeeText('En journée')
        ->assertSee(route('annuaire.numero', $site->public_number).'/'.$selection);
    $this->get('/ecoles/centre-les-flamboyants-700005/'.$selection)
        ->assertOk()->assertDontSee('Anglais débutants')->assertSee('Ce choix n’est plus disponible');
    $offre->forceFill(['retired_at' => now()])->save();
    $this->get($site->adressePublique().'/'.$selection)->assertOk()
        ->assertSee('Ce choix n’est plus disponible')->assertDontSee('Anglais débutants')
        ->assertDontSee('4 mois')->assertSee('Informatique bureautique');
});

it('évite de présenter le numéro d’enseigne non confirmé comme une visite ou un contact WhatsApp', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'test', 'public_number' => 812361, 'signboard_phone' => '242000000000']);
    $this->get($site->adressePublique().'/')->assertOk()->assertSee('tel:+242000000000', false)
        ->assertSee('Numéro non confirmé')->assertDontSee('relevé sur l’enseigne')->assertDontSee('wa.me/');
});

it('retire aussi les formations d’un cycle retiré', function () {
    JeuRecherche::creer();
    $site = Campus::where('public_number', 700006)->firstOrFail();
    DB::table('campus_cycles')->where('campus_id', $site->id)->update(['retired_at' => now()]);
    $this->get($site->adressePublique().'/')->assertOk()->assertDontSee('Informatique bureautique')->assertDontSee('Anglais débutants');
});
