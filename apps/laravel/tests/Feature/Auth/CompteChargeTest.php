<?php

use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\RepresentationRequest;
use App\Models\SchoolEnquiry;
use App\Models\SchoolInvitation;
use App\Models\SchoolMembership;
use App\Models\SchoolReport;
use App\Models\User;
use App\Support\PersonneConnectee;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

/*
 * Un compte chargé : l'aperçu reste court, la liste entière à un geste, et rien de personnel n'entre dans l'espace d'une école.
 */

beforeEach(function () {
    $this->personne = User::factory()->create(['name' => 'Camille Fictive', 'email' => 'camille@exemple.test']);
    $this->numero = 780000;
    $this->site = fn (string $nom): Campus => Campus::factory()->publiee()->for(Institution::factory()->create(['name' => $nom]))
        ->create(['public_number' => ++$this->numero, 'public_slug' => 'ecole-'.$this->numero, 'label' => null]);
    $this->reponse = function (string $nom, array $champs = []): SchoolEnquiry {
        $site = ($this->site)($nom);

        return SchoolEnquiry::factory()->pourSite($site)->create(['user_id' => $this->personne->id, 'answer' => 'Bonjour, oui.', 'answered_at' => now(),
            'answer_membership_id' => SchoolMembership::factory()->directeurDuSite($site)->create()->id, ...$champs]);
    };
    $this->requetes = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->personne)->get(route('mon-compte'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
});

test('trois réponses, trois écoles et trois démarches au plus, avec le chemin de la liste entière', function () {
    foreach (range(1, 5) as $n) {
        ($this->reponse)("École réponse $n", ['updated_at' => now()->subMinutes($n), 'visitor_read_at' => $n === 5 ? null : now()->addMinute()]);
        SchoolMembership::factory()->directeurDuSite(($this->site)("École dirigée $n"))->for($this->personne)->create();
        SchoolReport::factory()->create(['author_id' => $this->personne->id, 'school_name' => "École signalée $n", 'status' => $n === 5 ? 'precision' : 'soumis', 'updated_at' => now()->subDays($n)]);
    }
    $page = $this->actingAs($this->personne)->get(route('mon-compte'))->assertOk()
        // La seule non lue passe devant, même plus ancienne.
        ->assertSeeTextInOrder(['Nouvelle réponse · École réponse 5', 'Réponse · École réponse 1', 'Réponse · École réponse 2', 'Voir les 5 réponses', 'Signalement d’école à compléter', 'Mes informations'])
        ->assertDontSeeText('École réponse 3')->assertSeeText('Voir mes 5 écoles')->assertSeeText('Voir toutes mes demandes');
    $doc = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR);
    expect($doc->querySelectorAll('#espaces .choix')->length)->toBe(3)
        ->and($doc->querySelectorAll('.co-demarches > li')->length)->toBe(3)
        ->and(array_map(fn ($e) => $e->id, iterator_to_array($doc->querySelectorAll('#reponses, #espaces, #demandes, #securite, #invitations'))))->toHaveCount(5);

    $this->get(route('mon-compte.demandes'))->assertOk()->assertSeeTextInOrder(['École signalée 5', 'École signalée 1', 'École signalée 4']);
    $this->get(route('mon-compte.espaces'))->assertOk()->assertSeeText('École dirigée 5')->assertSeeText('Voir la page publique · ');
});

test('le compte ne coûte pas une requête de plus par école, réponse ou démarche', function () {
    $ajouter = function (int $n): void {
        ($this->reponse)("École réponse $n");
        SchoolMembership::factory()->directeurDuSite(($this->site)("École dirigée $n"))->for($this->personne)->create();
        SchoolInvitation::factory()->gestionnaire(($this->site)("École invitante $n"))->create(['email' => $this->personne->email]);
        SchoolReport::factory()->create(['author_id' => $this->personne->id]);
        RepresentationRequest::factory()->create(['user_id' => $this->personne->id, 'campus_id' => ($this->site)("École représentée $n")->id]);
    };
    $ajouter(1);
    $ajouter(2);
    ($this->requetes)();
    $avant = ($this->requetes)();
    foreach (range(3, 8) as $n) {
        $ajouter($n);
    }

    expect(($this->requetes)())->toBeLessThanOrEqual($avant);
});

test('l’espace d’une école montre qui est là, sans message privé, invitation ni autre école', function () {
    ($this->reponse)('École de ma question', ['answer' => 'Texte tout à fait privé']);
    SchoolInvitation::factory()->gestionnaire(($this->site)('École qui invite'))->create(['email' => $this->personne->email]);
    $ici = SchoolMembership::factory()->directeurDuSite(($this->site)('École ouverte'))->for($this->personne)->create();
    SchoolMembership::factory()->directeurDuSite(($this->site)('Seconde école'))->for($this->personne)->create();

    $page = $this->actingAs($this->personne)->get(route('ecole.page.espace', $ici->campus->public_number))->assertOk()->assertSeeText('École ouverte');
    foreach (['École de ma question', 'Texte tout à fait privé', 'École qui invite', 'Seconde école', 'camille@exemple.test'] as $prive) {
        $page->assertDontSeeText($prive);
    }
    $lien = HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelector('.haut a');
    expect($lien->getAttribute('href'))->toBe(route('mon-compte'))->and($lien->querySelector('.rond-personne')->textContent)->toBe('C');
});

test('une invitation reçue n’ouvre rien, et un rôle suspendu pendant la visite se ferme à la page suivante', function () {
    $invitante = ($this->site)('École qui invite');
    SchoolInvitation::factory()->gestionnaire($invitante)->create(['email' => $this->personne->email]);
    $suspendu = SchoolMembership::factory()->directeurDuSite(($this->site)('École bientôt fermée'))->for($this->personne)->create();
    $garde = SchoolMembership::factory()->directeurDuSite(($this->site)('École gardée'))->for($this->personne)->create();
    $espace = fn (Campus $site) => $this->get(route('ecole.page.espace', $site->public_number));

    $this->actingAs($this->personne)->get(route('mon-compte'))->assertSeeText('Une invitation à examiner');
    $espace($invitante)->assertNotFound();
    $espace($suspendu->campus)->assertOk();
    $suspendu->forceFill(['status' => StatutMandat::Suspendu])->save();
    $espace($suspendu->campus)->assertNotFound();
    $espace($garde->campus)->assertOk();
    $this->get(route('mon-compte'))->assertOk()->assertSeeText('accès sont en pause')->assertDontSeeText('École bientôt fermée');
});

test('la salutation garde le nom tel qu’il est écrit et se passe d’un nom trop long', function (string $nom, string $attendu, string $initiale) {
    $personne = PersonneConnectee::de(User::factory()->make(['name' => $nom]));
    expect($personne->salutation())->toBe($attendu)->and($personne->initiale())->toBe($initiale);
})->with([
    ['  MABIALA   Grâce ', 'Bonjour, MABIALA Grâce', 'M'],
    ['élodie', 'Bonjour, élodie', 'É'],
    ['Marie-Antoinette Loubassou-Nganga de Mpila', 'Bonjour', 'M'],
]);
