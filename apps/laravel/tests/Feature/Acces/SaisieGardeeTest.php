<?php

use App\Models\Campus;
use App\Models\GovernanceCase;
use App\Models\RelayApplication;
use App\Models\RepresentationRequest;
use App\Models\SchoolInvitation;
use App\Models\SchoolOwnership;
use App\Models\User;
use Dom\HTMLDocument;
use Dom\HTMLElement;

/** Renvoie ce que montre la page après un refus : chaque champ du formulaire, et les fautes écrites à côté. */
function saisieRendue(string $page, string $action, array $champs): array
{
    $reponse = test()->from($page)->post($action, $champs);
    // Un geste qui se relit ramène sur le formulaire rouvert, pas en haut de la page.
    $ancre = str_contains($action, '/admin/') || str_ends_with($action, '/nommer') ? '#saisie' : '';
    $reponse->assertRedirect($page.$ancre);
    $document = HTMLDocument::createFromString(test()->get($page)->assertOk()->getContent(), LIBXML_NOERROR);
    $formulaire = $document->querySelector('main form[data-non-envoye]');
    expect($formulaire)->not->toBeNull()->and($formulaire->id)->toBe('saisie')->and($formulaire->querySelector('.erreur[role=alert]'))->not->toBeNull()
        // La faute s'écrit une fois, près de son champ, et rien ne la cache.
        ->and($document->querySelectorAll('main .erreur[role=alert]')->length)->toBe(1);
    for ($bloc = $formulaire->parentElement; $bloc !== null; $bloc = $bloc->parentElement) {
        expect($bloc->tagName !== 'DETAILS' || $bloc->hasAttribute('open'))->toBeTrue();
    }

    return array_map(fn (HTMLElement $champ): string => $champ->tagName === 'TEXTAREA' ? $champ->textContent
        : ($champ->tagName === 'SELECT' ? (string) $champ->querySelector('option[selected]')?->getAttribute('value') : (string) $champ->getAttribute('value')),
        array_filter(array_combine(array_keys($champs), array_map(fn (string $nom) => $formulaire->querySelector('[name="'.$nom.'"]'), array_keys($champs)))));
}

/** Les écrans où un refus effaçait ce qui avait été écrit. Chacun rend : la page, l'adresse du geste et une saisie que le serveur refuse. */
dataset('formulaires refusés', [
    'refuser une candidature' => [function (): array {
        $demande = RelayApplication::factory()->create();

        return [route('admin.relais'), route('admin.relais.traiter', $demande), ['formulaire' => $demande->id, 'revision' => '1', 'geste' => 'refuser', 'message' => str_repeat('Zone déjà couverte. ', 20)]];
    }],
    'refuser une représentation' => [function (): array {
        $demande = RepresentationRequest::factory()->create();

        return [route('admin.representation.index'), route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-refuser', 'revision' => '1', 'geste' => 'refuser', 'message' => str_repeat('Fonction non confirmée. ', 25)]];
    }],
    'poser une question' => [function (): array {
        $demande = RepresentationRequest::factory()->create();

        return [route('admin.representation.index'), route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-preciser', 'revision' => '1', 'geste' => 'preciser', 'message' => str_repeat('Quel est votre rôle ? ', 25)]];
    }],
    'inviter après vérification' => [function (): array {
        $demande = RepresentationRequest::factory()->create();

        return [route('admin.representation.index'), route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-inviter', 'revision' => '1', 'geste' => 'inviter',
            'message' => 'Fonction confirmée par le secrétariat.', 'canal' => 'appel', 'date' => today()->addDays(3)->toDateString(), 'note' => 'Appel au secrétariat', 'independant' => '1']];
    }],
    'répondre à NTanova' => [function (): array {
        $demande = RepresentationRequest::factory()->create(['status' => 'precision']);
        test()->actingAs($demande->user);

        return [route('representation.index'), route('representation.reagir', $demande), ['formulaire' => $demande->id, 'revision' => '1', 'geste' => 'repondre', 'message' => str_repeat('Je tiens le secrétariat. ', 25)]];
    }],
    'ouvrir un désaccord' => [function (): array {
        $site = Campus::factory()->create();

        return [route('admin.gouvernance.voir', $site->institution_id), route('admin.gouvernance.ouvrir', $site->institution_id), ['formulaire' => 'ouvrir-'.$site->id, 'site' => $site->id, 'motif' => str_repeat('Deux personnes se disent en poste. ', 20)]];
    }],
    'ouvrir un désaccord comme promoteur' => [function (): array {
        $titre = SchoolOwnership::factory()->create();
        test()->actingAs($titre->user);

        return [route('promoteur.voir', $titre), route('promoteur.ouvrir', $titre), ['formulaire' => 'ouvrir-ecole', 'motif' => str_repeat('Je ne reconnais pas cette direction. ', 20)]];
    }],
    'clore un désaccord' => [function (): array {
        $cas = GovernanceCase::factory()->create();

        return [route('admin.gouvernance.voir', $cas->institution_id), route('admin.gouvernance.clore', [$cas->institution_id, $cas]), ['formulaire' => 'clore-'.$cas->id, 'motif' => str_repeat('Les deux personnes sont d’accord. ', 20)]];
    }],
    'nommer une direction' => [function (): array {
        $site = Campus::factory()->create();

        return [route('admin.gouvernance.voir', $site->institution_id), route('admin.gouvernance.nommer', $site->institution_id), ['formulaire' => 'nommer-'.$site->id, 'site' => $site->id, 'email' => 'future@example.test',
            'effet' => now()->addDays(2)->format('Y-m-d\TH:i'), 'canal' => 'ecrit', 'date' => today()->addDays(3)->toDateString(), 'note' => 'Lettre de la fondatrice', 'confirmation' => '1']];
    }],
    'nommer une direction comme promoteur' => [function (): array {
        $titre = SchoolOwnership::factory()->create();
        test()->actingAs($titre->user);

        return [route('promoteur.voir', $titre), route('promoteur.nommer', $titre), ['formulaire' => 'nommer-ecole', 'email' => 'future@example.test', 'canal' => 'ecrit', 'date' => today()->addDays(3)->toDateString(), 'note' => 'Décision du conseil', 'confirmation' => '1']];
    }],
    'ajouter un promoteur' => [function (): array {
        $site = Campus::factory()->create();

        return [route('admin.gouvernance.voir', $site->institution_id), route('admin.gouvernance.verifier', $site->institution_id), ['formulaire' => 'verifier', 'email' => 'inconnue@example.test', 'site' => $site->id,
            'canal' => 'sur_place', 'date' => today()->toDateString(), 'note' => 'Rencontre à l’école', 'confirmation' => '1']];
    }],
    'retirer un promoteur' => [function (): array {
        $titre = SchoolOwnership::factory()->create();

        return [route('admin.gouvernance.voir', $titre->institution_id), route('admin.gouvernance.terminer', [$titre->institution_id, $titre]), ['formulaire' => 'terminer-'.$titre->id, 'motif' => str_repeat('L’école a été cédée. ', 30)]];
    }],
    'suspendre un espace privé' => [function (): array {
        $site = Campus::factory()->create(['private_status' => 'ouvert']);

        return [route('admin.gouvernance.voir', $site->institution_id), route('admin.gouvernance.espace', [$site->institution_id, $site]), ['formulaire' => 'espace-'.$site->id.'-suspendu', 'initial' => 'ouvert', 'statut' => 'suspendu', 'motif' => str_repeat('Demande de la direction. ', 25)]];
    }],
    'suspendre des messages' => [function (): array {
        $personne = User::factory()->create();

        return [route('admin.utilisateurs.voir', $personne), route('admin.utilisateurs.dialogue', $personne), ['formulaire' => 'messagerie', 'geste' => 'bloquer', 'motif' => str_repeat('Propos répétés. ', 20)]];
    }],
    'suspendre une collecte' => [function (): array {
        $relais = agentInterne('relais');

        return [route('admin.relais.voir', $relais), route('admin.relais.suspendre', $relais), ['formulaire' => 'collecte', 'message' => str_repeat('Téléphone égaré. ', 25)]];
    }],
]);

test('un formulaire refusé rend ce qui a été écrit, avec la faute à côté', function (Closure $cas) {
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    [$page, $action, $champs] = $cas();
    // Laravel retire les espaces autour d'une saisie.
    $attendus = array_map(trim(...), array_diff_key($champs, ['geste' => 1]));

    expect(array_diff_key(saisieRendue($page, $action, $champs), ['geste' => 1]))->toBe($attendus);
})->with('formulaires refusés');

/** Un motif de deux lettres n'explique rien : refusé partout, avec le nom du champ tel qu'il se lit à l'écran. */
test('un motif trop court est refusé, et la phrase reprend le nom affiché', function (Closure $cas, string $champ, string $libelle) {
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    [$page, $action, $champs] = $cas();
    $this->from($page)->post($action, [$champ => 'no'] + $champs)->assertSessionHasErrors([$champ => 'Le champ « '.$libelle.' » doit contenir au moins 3 caractères.']);
    $rendu = $this->get($page)->assertOk()->getContent();
    $saisie = HTMLDocument::createFromString($rendu, LIBXML_NOERROR)->querySelector('#saisie [name="'.$champ.'"]');
    expect($saisie->getAttribute('minlength'))->toBe('3')
        ->and(trim($saisie->ownerDocument->querySelector('label[for="'.$saisie->id.'"]')->textContent))->toBe($libelle);
})->with([
    'refuser une candidature' => [function (): array {
        $demande = RelayApplication::factory()->create();

        return [route('admin.relais'), route('admin.relais.traiter', $demande), ['formulaire' => $demande->id, 'revision' => '1', 'geste' => 'refuser']];
    }, 'message', 'Motif du refus'],
    'suspendre une collecte acceptée' => [function (): array {
        $relais = agentInterne('relais');
        $demande = RelayApplication::factory()->for($relais)->create(['status' => 'acceptee', 'decided_by' => auth()->id(), 'decided_at' => now()]);

        return [route('admin.relais.voir', $relais), route('admin.relais.traiter', $demande), ['formulaire' => 'collecte', 'revision' => '1', 'geste' => 'suspendre']];
    }, 'message', 'Motif de la suspension'],
    'suspendre une collecte sans candidature' => [function (): array {
        $relais = agentInterne('relais');

        return [route('admin.relais.voir', $relais), route('admin.relais.suspendre', $relais), ['formulaire' => 'collecte']];
    }, 'message', 'Motif de la suspension'],
    'suspendre des messages' => [function (): array {
        $personne = User::factory()->create();

        return [route('admin.utilisateurs.voir', $personne), route('admin.utilisateurs.dialogue', $personne), ['formulaire' => 'messagerie', 'geste' => 'bloquer']];
    }, 'motif', 'Motif de la suspension'],
    'refuser une représentation' => [function (): array {
        $demande = RepresentationRequest::factory()->create();

        return [route('admin.representation.index'), route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-refuser', 'revision' => 1, 'geste' => 'refuser']];
    }, 'message', 'Ta réponse à la personne'],
    'poser une question' => [function (): array {
        $demande = RepresentationRequest::factory()->create();

        return [route('admin.representation.index'), route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-preciser', 'revision' => 1, 'geste' => 'preciser']];
    }, 'message', 'Ta question'],
    'ouvrir un désaccord' => [function (): array {
        $site = Campus::factory()->create();

        return [route('admin.gouvernance.voir', $site->institution_id), route('admin.gouvernance.ouvrir', $site->institution_id), ['formulaire' => 'ouvrir-'.$site->id, 'site' => $site->id]];
    }, 'motif', 'Qui n’est pas d’accord, et sur quoi'],
    'clore un désaccord' => [function (): array {
        $cas = GovernanceCase::factory()->create();

        return [route('admin.gouvernance.voir', $cas->institution_id), route('admin.gouvernance.clore', [$cas->institution_id, $cas]), ['formulaire' => 'clore-'.$cas->id]];
    }, 'motif', 'Ce que tu as vérifié, et ta conclusion'],
    'annuler une invitation' => [function (): array {
        $invitation = SchoolInvitation::factory()->gestionnaire()->create();

        return [route('admin.invitations.index'), route('admin.invitations.annuler', $invitation), ['formulaire' => 'annuler-'.$invitation->id]];
    }, 'motif', 'Motif de l’annulation'],
]);

test('une demande changée entre-temps se dit, et rend ce qui a été écrit', function () {
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $demande = RepresentationRequest::factory()->create();
    $demande->forceFill(['revision' => 2])->save();
    $page = route('admin.representation.index');
    $this->from($page)->post(route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-refuser', 'revision' => 1, 'geste' => 'refuser', 'message' => 'Fonction non confirmée.'])->assertRedirect($page);
    $this->get($page)->assertOk()->assertSeeText('Ça a changé entre-temps.')->assertSee('Fonction non confirmée.</textarea>', false)->assertSee('name="revision" value="2"', false);
});

test('quand le formulaire n’existe plus, l’écran ne dit pas que ce qui a été écrit est là', function () {
    $agent = agentInterne('gestionnaire_acces');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $demande = RepresentationRequest::factory()->create();
    $demande->forceFill(['revision' => 2, 'status' => 'retiree'])->save();
    $page = route('admin.representation.index');
    $this->from($page)->followingRedirects()->post(route('admin.representation.decider', $demande), ['formulaire' => $demande->id.'-refuser', 'revision' => 1, 'geste' => 'refuser', 'message' => 'Fonction non confirmée.'])
        ->assertOk()->assertSeeText('Ça a changé entre-temps. Rien n’a été enregistré.')->assertDontSee('Fonction non confirmée.')->assertDontSeeText('toujours là');
});

test('ni mot de passe ni code ne reviennent après un refus', function () {
    $personne = User::factory()->create();
    $this->from('/login')->post('/login', ['email' => $personne->email, 'password' => 'Secret-de-test-42', 'code' => '123456'])->assertRedirect('/login');
    expect(array_intersect_key(session()->getOldInput(), array_flip(['password', 'code'])))->toBe([]);
    $this->get('/login')->assertOk()->assertDontSee('Secret-de-test-42')->assertDontSee('123456');
});
