<?php

use App\Models\Campus;
use App\Models\Institution;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('le numéro et les alias vérifiés mènent uniquement à la fiche actuellement publiée', function () {
    $site = Campus::factory()->publiee()->create(['public_slug' => 'les-pirogues', 'public_number' => 423456]);
    $courant = $site->adressePublique().'/';
    $adresses = ['ancienne-423456' => 'numerotee', 'congo/pointe-noire/pirogues' => 'geographique'];
    foreach ($adresses as $chemin => $type) {
        DB::table('campus_aliases')->insert(['id' => hash('sha256', $chemin), 'kind' => $type, 'address_path' => $chemin, 'campus_id' => $site->id]);
        $this->get('/ecoles/'.$chemin.'/?depuis=ancien')->assertRedirect($courant);
    }
    $this->get('/ecoles/autre-423456/')->assertNotFound();
    $this->get('/ecoles/423456/')->assertRedirect($courant);
    $this->get($courant)->assertOk()->assertSee('Partager la fiche')->assertSee('Accéder à mon école')
        ->assertSee(route('annuaire.numero', 423456).'/')->assertDontSee($site->id)->assertDontSee($site->institution_id);
    $site->update(['publication' => 'retiree', 'retired_at' => now()]);
    foreach (array_keys($adresses) as $chemin) {
        $this->get('/ecoles/'.$chemin.'/')->assertNotFound()->assertDontSee($site->institution->name);
    }
});

test('la recherche distingue les homonymes, respecte la sélection et exclut le brouillon', function () {
    foreach (['Brazzaville', 'Pointe-Noire', 'Ville secrète'] as $index => $ville) {
        $ecole = Institution::factory()->create(['name' => 'École des Pirogues']);
        Campus::factory()->publiee()->for($ecole)->create([
            'city' => $ville, 'label' => 'Témoin '.$index, 'public_number' => 412345 + $index,
            'public_slug' => 'pirogues', 'publication' => $index === 2 ? 'brouillon' : 'publiee',
        ]);
    }
    $this->get('/ecoles/?q=ecole')->assertOk()->assertSee('Témoin 0')->assertSee('Témoin 1')->assertDontSee('Ville secrète');
    $this->get('/ecoles/?q=Pirogues&ville=Brazzaville')->assertSee('Témoin 0')->assertDontSee('Témoin 1');
    $this->get('/ecoles/?q=412346')->assertDontSee('Témoin 0')->assertSee('Témoin 1');
    $this->get('/ecoles/?q[]=pirogues')->assertBadRequest();
    $this->get('/ecoles/?q=absent')->assertSee('Aucune fiche');
});

test('la demande de rattachement ne préremplit que le site public demandé', function () {
    activerEssaiScolaire();
    $site = Campus::factory()->publiee()->create(['public_number' => 412345, 'public_slug' => 'tresor']);
    $this->actingAs(User::factory()->create())->get(route('scolarite.demandes', ['numero' => 412345]))
        ->assertOk()->assertSee('value="'.$site->id.'" selected', false);
    $this->get(route('scolarite.demandes', ['numero' => 412346]))->assertNotFound();
});
