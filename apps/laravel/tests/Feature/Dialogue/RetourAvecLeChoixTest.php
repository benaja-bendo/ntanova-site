<?php

use App\Models\Campus;
use App\Models\CampusProgram;
use App\Models\PublicationAgreement;
use App\Models\SchoolMembership;
use App\Models\User;
use Dom\HTMLDocument;

beforeEach(function () {
    $this->site = Campus::factory()->publiee()->create(['public_number' => 760301, 'public_slug' => 'langues-retour', 'show_openings_public' => true,
        'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'said_on' => '2026-12-12', 'expires_on' => '2099-06-30', 'source' => 'ecole']]]);
    foreach (['autre_formation', 'primaire'] as $cycle) {
        $this->site->cycles()->create(['cycle' => $cycle]);
    }
    $this->anglais = CampusProgram::factory()->for($this->site)->create(['cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais',
        'sessions' => [['code' => 'soir', 'title' => 'Débutants du soir', 'slots' => [['day' => 2, 'start' => '18:30', 'end' => '20:00']], 'full' => false]]]);
    $this->direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    $this->actingAs(User::factory()->create());
    $this->lire = fn ($reponse): HTMLDocument => HTMLDocument::createFromString($reponse->getContent(), LIBXML_NOERROR);
    $this->retour = fn (HTMLDocument $page): string => $page->querySelector('main a.lien-compte[href*="/ecoles/"]')->getAttribute('href');
});

it('revient sur la fiche avec le même choix, puis rouvre la même question', function (array $choix, ?string $titre) {
    $formulaire = ($this->lire)($this->get(route('dialogue.ecrire', [760301, ...$choix, 'sujet' => 'autre']))->assertOk());
    $contexte = $formulaire->querySelector('p.contexte + p.contexte')?->textContent;
    $retour = ($this->retour)($formulaire);
    // Des codes publics seulement : ni sujet, ni jeton, ni identifiant privé.
    expect($retour)->toBe($this->site->adressePublique().'/'.($choix ? '?'.http_build_query($choix) : ''))->not->toContain($this->anglais->id);

    $fiche = ($this->lire)($this->get($retour)->assertOk());
    expect($fiche->querySelector('.choix-recu h2')?->textContent)->toBe($titre)->and($fiche->querySelector('.alerte[role=status]'))->toBeNull();
    $lien = $fiche->querySelector('.actions a[href*="poser-une-question"]')->getAttribute('href');
    $rouvert = ($this->lire)($this->get($lien)->assertOk());
    expect($rouvert->querySelector('p.contexte + p.contexte')?->textContent)->toBe($contexte)->and(($this->retour)($rouvert))->toBe($retour);

    // Une erreur de saisie ne perd ni le choix, ni le texte, et le texte n'entre pas dans le lien.
    $refus = ($this->lire)($this->post(route('dialogue.envoyer', 760301), ['envoi' => $rouvert->querySelector('[name=envoi]')->getAttribute('value'), 'sujet' => 'autre', 'question' => 'Texte gardé ici'])->assertUnprocessable());
    expect(($this->retour)($refus))->toBe($retour)->and($refus->querySelector('#question')->textContent)->toBe('Texte gardé ici');
})->with([
    'groupe' => [['formation' => 'anglais', 'groupe' => 'soir'], 'Anglais'],
    'formation seule' => [['formation' => 'anglais'], 'Anglais'],
    'classe' => [['classe' => 'primaire-cm2'], 'CM2'],
    'fiche sans choix' => [[], null],
]);

it('explique un choix disparu pendant la rédaction, sans en prendre un autre', function () {
    $formulaire = ($this->lire)($this->get(route('dialogue.ecrire', [760301, 'formation' => 'anglais', 'groupe' => 'soir']))->assertOk());
    $this->anglais->update(['sessions' => []]);
    $fiche = ($this->lire)($this->get(($this->retour)($formulaire))->assertOk());
    expect($fiche->querySelector('.alerte[role=status]')->textContent)->toContain('Ce choix n’est plus disponible')->and($fiche->querySelector('.choix-recu'))->toBeNull()
        ->and($fiche->querySelector('.actions a[href*="poser-une-question"]')->getAttribute('href'))->toEndWith('/ecoles/760301/poser-une-question');
});

it('reconnaît « CE 2 » écrit dans l’accord de frais, de la fiche à la question', function () {
    $relecteur = User::factory()->create()->id;
    PublicationAgreement::factory()->create(['campus_id' => $this->site->id, 'membership_id' => $this->direction->id, 'section' => 'frais', 'status' => 'diffuse',
        'payload' => ['tarifs' => [['cycle' => 'primaire', 'annee' => '2026-2027', 'classe' => 'CE 2', 'mode' => 'exact', 'montant' => 12000, 'periode' => 'mois']]],
        'verified_at' => now(), 'verified_by' => $relecteur, 'published_at' => now(), 'published_by' => $relecteur]);
    $fiche = ($this->lire)($this->get($this->site->adressePublique().'/?classe=primaire-ce2')->assertOk());
    $this->get($fiche->querySelector('.actions a[href*="poser-une-question"]')->getAttribute('href'))->assertOk()->assertSeeText('CE 2');
});
