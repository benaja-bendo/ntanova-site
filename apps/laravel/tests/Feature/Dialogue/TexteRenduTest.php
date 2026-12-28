<?php

use App\Enums\StatutMandat;
use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusProgram;
use App\Models\Institution;
use App\Models\SchoolEnquiry;
use App\Models\SchoolMembership;
use App\Models\User;

beforeEach(function () {
    $this->ecole = Institution::factory()->create(['name' => 'Les Hibiscus fictifs']);
    $this->site = Campus::factory()->for($this->ecole)->publiee()->create(['public_number' => 523490, 'public_slug' => 'les-hibiscus', 'label' => null]);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'autre_formation']);
    $this->cours = CampusProgram::factory()->for($this->site)->create(['cycle' => 'autre_formation', 'title' => 'Anglais', 'public_code' => 'anglais',
        'sessions' => [['code' => 'soir', 'title' => 'Débutants du soir', 'days' => [2], 'starts_at' => '18:30', 'ends_at' => '20:00']]]);
    $this->direction = SchoolMembership::factory()->directeurEtablissement($this->ecole)->create();
    $this->auteur = User::factory()->create();
    $this->texte = 'Mon enfant peut-il venir le mardi soir ?';
});

function ouvrirQuestion(): string
{
    return test()->actingAs(test()->auteur)
        ->get(route('dialogue.ecrire', [523490, 'formation' => 'anglais', 'groupe' => 'soir']))->assertOk()->viewData('envoi');
}

it('rend le texte et une issue quand l’école cesse d’être joignable pendant la rédaction', function (string $cas, string $motif, bool $accord, int $statut) {
    $envoi = ouvrirQuestion();
    match ($cas) {
        'direction suspendue' => $this->direction->forceFill(['status' => StatutMandat::Suspendu])->save(),
        'page retirée' => $this->site->update(['publication' => 'retiree', 'retired_at' => now()]),
        'cours modifié' => $this->cours->update(['sessions' => [['code' => 'soir', 'title' => 'Débutants du soir', 'days' => [4], 'starts_at' => '18:30', 'ends_at' => '20:00']]]),
    };
    $reponse = $this->post(route('dialogue.envoyer', 523490), ['envoi' => $envoi, 'sujet' => 'formation', 'question' => $this->texte, ...($accord ? ['accord' => '1'] : [])]);

    $reponse->assertStatus($statut)->assertSeeText(['Votre question n’est pas partie', $motif, $this->texte])
        ->assertDontSee('name="accord"', false)->assertSessionMissing(['_old_input', 'question'])
        ->assertHeader('Cache-Control', 'no-store, private');
    expect((string) json_encode(session()->all()))->not->toContain('mardi soir');
    $this->assertDatabaseCount('school_enquiries', 0);
})->with([
    ['direction suspendue', 'ne reçoit plus de questions', true, 404],
    ['direction suspendue', 'ne reçoit plus de questions', false, 404],
    ['page retirée', 'n’est plus publiée', true, 404],
    ['cours modifié', 'ont changé', true, 409],
]);

it('ne montre jamais ce texte à un autre compte ouvert entre-temps', function () {
    $envoi = ouvrirQuestion();
    $this->direction->forceFill(['status' => StatutMandat::Suspendu])->save();
    $this->actingAs(User::factory()->create())
        ->post(route('dialogue.envoyer', 523490), ['envoi' => $envoi, 'sujet' => 'formation', 'question' => $this->texte, 'accord' => '1'])
        ->assertDontSee($this->texte);
    $this->assertDatabaseCount('school_enquiries', 0);
});

it('rend aussi une nouvelle question écrite dans un échange dont l’école est partie', function () {
    $envoi = ouvrirQuestion();
    $this->post(route('dialogue.envoyer', 523490), ['envoi' => $envoi, 'sujet' => 'formation', 'question' => 'Première question', 'accord' => '1'])->assertRedirect();
    $message = SchoolEnquiry::query()->sole();
    $message->forceFill(['answer' => 'Oui.', 'answered_at' => now(), 'answer_membership_id' => $this->direction->id])->save();
    $this->direction->forceFill(['status' => StatutMandat::Suspendu])->save();

    $this->post(route('dialogue.suivre', $message), ['precision' => $this->texte])->assertStatus(404)
        ->assertSeeText(['Votre question n’est pas partie', 'ne reçoit plus de questions', $this->texte]);
    $this->assertDatabaseCount('school_enquiry_messages', 0);
});
