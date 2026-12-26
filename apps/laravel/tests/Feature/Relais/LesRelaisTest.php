<?php

use App\Actions\Relais\GererPaieRelais;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\RelayApplication;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    Role::Relais->preparer();
    $this->agent = agentInterne('fondateur');
    $this->actingAs($this->agent)->withSession(preuveDeSecondFacteur($this->agent));
    $this->relais = function (string $nom, int $gagne = 0, int $verse = 0): User {
        $compte = User::factory()->create(['name' => $nom]);
        $compte->assignRole(Role::Relais->value);
        $jour = now('Africa/Brazzaville')->toDateString();
        if ($gagne > 0) {
            app(GererPaieRelais::class)->ajouterGain($this->agent, ['relay_id' => $compte->id, 'amount_xaf' => $gagne, 'earned_on' => $jour, 'reason' => 'Travail fictif']);
        }
        if ($verse > 0) {
            app(GererPaieRelais::class)->enregistrerVersement($this->agent, ['relay_id' => $compte->id, 'amount_xaf' => $verse, 'paid_on' => $jour]);
        }

        return $compte;
    };
    $this->textes = fn (string $adresse, string $choix): array => array_map(
        fn ($noeud): string => Str::squish(str_replace("\u{A0}", ' ', $noeud->textContent)),
        iterator_to_array(HTMLDocument::createFromString($this->get($adresse)->assertOk()->getContent(), LIBXML_NOERROR)->querySelectorAll($choix)),
    );
});

it('montre d’abord les candidatures, puis à qui il reste à verser, puis les autres', function () {
    ($this->relais)('Awa Soldée', 1500, 1500);
    ($this->relais)('Bob Petit Reste', 1000, 500);
    ($this->relais)('Cléo Gros Reste', 3500);
    ($this->relais)('Dany Neuf');
    RelayApplication::factory()->for(User::factory()->create(['name' => 'Elie Candidat']))->create();

    expect(($this->textes)(route('admin.relais'), 'main h2'))->toBe(['Candidatures à décider', 'À payer', 'Les autres relais'])
        ->and(($this->textes)(route('admin.relais'), '.lignes-relais strong'))->toBe(['Cléo Gros Reste', 'Bob Petit Reste', 'Awa Soldée', 'Dany Neuf'])
        ->and(($this->textes)(route('admin.relais'), '.lignes-relais b'))->toBe(['3 500 FCFA', '500 FCFA', '0 FCFA', '0 FCFA'])
        ->and(($this->textes)(route('admin.relais'), 'article h3'))->toBe(['Elie Candidat']);
    $this->get(route('admin.relais'))->assertSeeText("Il reste 4\u{A0}000\u{A0}FCFA à verser à 2 relais.");
});

it('la candidature se décide sur place, et l’écran dit ce qui reste', function () {
    [$une, $deux] = [RelayApplication::factory()->create(), RelayApplication::factory()->create()];
    $this->from(route('admin.relais'))->post(route('admin.relais.traiter', $une), ['revision' => 1, 'geste' => 'accepter'])
        ->assertRedirect(route('admin.relais'))->assertSessionHas('status', 'Candidature acceptée pour '.$une->user->name.' : la collecte lui est ouverte. Il en reste 1 à décider.');
    $this->from(route('admin.relais'))->followingRedirects()->post(route('admin.relais.traiter', $deux), ['revision' => 1, 'geste' => 'refuser', 'message' => '', 'candidature' => $deux->id])
        ->assertOk()->assertSee('faute-motif-'.$deux->id, false);
    expect($deux->refresh()->status)->toBe('attente');
});

it('compte le taux sur les relevés décidés, ceux de l’ancien site compris', function () {
    $lou = ($this->relais)('Lou Terrain');
    foreach (['rattache', 'rattache', 'refuse', 'soumis', 'retire', 'precision'] as $etat) {
        SchoolReport::factory()->create(['author_id' => $lou->id, 'origin' => 'relais', 'status' => $etat, 'campus_id' => $etat === 'rattache' ? Campus::factory()->create()->id : null]);
    }
    DB::table('field_submissions')->insert(['id' => Str::uuid(), 'relay_id' => $lou->id, 'status' => 'refuse', 'sign_name' => 'Ancienne', 'taken_at' => now(), 'received_at' => now(), 'payload' => '{}', 'origin' => 'terrain']);
    $this->get(route('admin.relais.voir', $lou))->assertSeeText('2 acceptés sur 4 décidés')->assertSeeText('1 à examiner')->assertSeeText('1 sur l’ancien site, absent de cette liste');
    expect(($this->textes)(route('admin.relais'), '.lignes-relais .indication'))->toBe(['2 acceptés sur 4 décidés']);
});

it('la page d’un relais montre gagné, versé, reste, et tout l’historique', function () {
    $lou = ($this->relais)('Lou Terrain', 3500, 2000);
    expect(($this->textes)($page = route('admin.relais.voir', $lou), '.solde-reste'))->toBe(['1 500 FCFA'])
        ->and(($this->textes)($page, '.solde-relais dd'))->toBe(['3 500 FCFA', '2 000 FCFA'])
        ->and(($this->textes)($page, '.ecritures b'))->toEqualCanonicalizing(['+ 3 500 FCFA', '− 2 000 FCFA'])
        ->and(($this->textes)($page, 'select'))->toBe([]);
});

it('les soldes se lisent en autant de requêtes pour un relais que pour huit', function () {
    $compter = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get(route('admin.relais'))->assertOk();

        return count(DB::getQueryLog());
    };
    ($this->relais)('Un', 500);
    $compter();
    $un = $compter();
    foreach (range(2, 8) as $rang) {
        ($this->relais)('Relais '.$rang, 500 * $rang, 500);
    }
    expect($compter())->toBe($un);
});

it('chacun ne voit que sa part : l’argent à qui décide, les candidatures à qui gère les accès', function () {
    $lou = ($this->relais)('Lou Terrain', 3500);
    SchoolReport::factory()->create(['author_id' => $lou->id, 'origin' => 'relais', 'school_name' => 'École Relevée']);
    $this->get(route('admin.relais.voir', $lou))->assertSee('École Relevée');
    RelayApplication::factory()->for(User::factory()->create(['name' => 'Elie Candidat']))->create();
    foreach (['gestionnaire_acces' => ['Elie Candidat', 'FCFA'], 'decideur' => ['FCFA', 'Elie Candidat']] as $role => [$voit, $ignore]) {
        $agent = agentInterne($role);
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
        $this->get(route('admin.relais'))->assertOk()->assertSee('Lou Terrain')->assertSee($voit)->assertDontSee($ignore);
        $page = $this->get(route('admin.relais.voir', $lou))->assertOk();
        $role === 'decideur' ? $page->assertSee('FCFA')->assertDontSee('Suspendre la collecte')->assertDontSee('École Relevée') : $page->assertDontSee('FCFA')->assertSee('Suspendre la collecte');
    }
    $relecteur = agentInterne('relecteur');
    $this->actingAs($relecteur)->withSession(preuveDeSecondFacteur($relecteur));
    $this->get(route('admin.relais'))->assertForbidden();
    $this->get(route('admin.relais.voir', $lou))->assertForbidden();
});

it('un compte qui n’a jamais été relais n’a pas de page ici', function () {
    $this->get(route('admin.relais.voir', User::factory()->create()))->assertNotFound();
});
