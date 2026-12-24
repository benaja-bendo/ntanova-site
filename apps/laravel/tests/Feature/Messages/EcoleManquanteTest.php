<?php

use App\Actions\Messages\Deposer;
use App\Enums\Publication;
use App\Models\Campus;
use App\Models\Institution;
use App\Models\PublicRequest;
use App\Models\SchoolReport;
use App\Models\User;
use Dom\HTMLDocument;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(fn () => config(['contributions.ouvertes' => true]));

/** @param array<string,mixed> $champs */
function signalerManque(string $nom, string $ville, array $champs = []): TestResponse
{
    return test()->post('/contribuer', $champs + ['envoi' => Deposer::cle('absente'), 'nature' => 'absente', 'revision' => 1,
        'origine' => 'direct', 'nomEcole' => $nom, 'ville' => $ville]);
}

/** @param array<string,mixed> $champs */
function ecoleDeLAnnuaire(string $nom, string $ville, array $champs = []): Campus
{
    static $numero = 740000;
    $numero++;
    $site = Campus::factory()->publiee()->for(Institution::factory()->create(['name' => $nom, 'kind' => 'privee']))->create();
    $site->forceFill($champs + ['city' => $ville, 'district' => null, 'public_number' => $numero, 'public_slug' => 'ecole-'.$numero])->save();

    return $site;
}

/** Un message déjà ouvert par l'administration, qui reste connectée. */
function messageOuvert(string $nom, string $ville, array $champs = []): PublicRequest
{
    signalerManque($nom, $ville, $champs)->assertOk();
    $message = PublicRequest::query()->whereNull('opened_at')->sole();
    $admin = agentInterne();
    test()->actingAs($admin)->withSession(preuveDeSecondFacteur($admin))
        ->post(route('admin.messages.agir', $message), ['geste' => 'ouvrir', 'version' => 1])->assertRedirect();

    return $message->refresh();
}

/** Ce que le formulaire de création enverrait sans que personne n'y touche. */
function saisieDeCreation(TestResponse $page): array
{
    $champs = [];
    $formulaire = HTMLDocument::createFromString($page->assertOk()->getContent(), LIBXML_NOERROR)
        ->querySelector('form[action="'.route('admin.catalogue.creer').'"]:has([name="ville"])');
    foreach ($formulaire->querySelectorAll('input[name], select[name]') as $champ) {
        $nom = $champ->getAttribute('name');
        if ($nom === '_token' || (in_array($champ->getAttribute('type'), ['radio', 'checkbox'], true) && ! $champ->hasAttribute('checked'))) {
            continue;
        }
        $valeur = $champ->tagName === 'SELECT' ? $champ->querySelector('option[selected]')?->getAttribute('value') : $champ->getAttribute('value');
        $nom === 'vues[]' ? $champs['vues'][] = $valeur : $champs[$nom] = (string) $valeur;
    }

    return $champs;
}

function versLaCreation(PublicRequest $message, array $reponse = []): TestResponse
{
    return test()->post(route('admin.messages.ecole', $message), ['version' => $message->row_version] + $reponse);
}

test('le nom et la ville suffisent, et le formulaire ne demande pas qui écrit', function () {
    // La page d'où la personne vient part avec sa demande ; une valeur inconnue ne passe pas.
    $this->get('/contribuer/?type=manque&depuis=villes')->assertSee('name="origine" value="villes"', false);
    $this->get('/contribuer/?type=manque&depuis=ailleurs')->assertSee('name="origine" value="direct"', false);
    $page = $this->get('/contribuer/?type=manque')->assertOk()->assertDontSee('name="nomPersonne"', false);
    $requis = [];
    foreach (HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelectorAll('[data-formulaire-public] [required]') as $champ) {
        $requis[] = $champ->getAttribute('name');
    }
    expect($requis)->toBe(['nomEcole', 'ville']);

    $recu = signalerManque('École du Pont', 'Dolisie')->assertOk();
    $message = PublicRequest::query()->sole();
    expect($message->contenu())->toBe(['nomEcole' => 'École du Pont', 'origine' => 'direct', 'reponse' => 'non', 'ville' => 'Dolisie'])
        ->and($message->reply_state)->toBe('non_demandee');
    $recu->assertSee($message->id)->assertSeeText('Merci')->assertSeeText('rien ne paraît')
        ->assertSeeText('nous ne vous écrirons pas')->assertDontSeeText('peut-être déjà');
});

test('une coordonnée écrite sans choisir de réponse n’est ni perdue ni gardée en silence', function () {
    signalerManque('École du Pont', 'Dolisie', ['coordonnee' => 'famille@exemple.test'])->assertUnprocessable()
        ->assertSeeText('Indiquez si vous souhaitez une réponse.')->assertSee('famille@exemple.test');
    signalerManque('École du Pont', 'Dolisie', ['reponse' => 'email', 'coordonnee' => 'famille@exemple.test', 'nomPersonne' => 'Nom Fictif'])
        ->assertOk()->assertSeeText('par e-mail');
    expect(PublicRequest::query()->sole()->contenu())->toHaveKey('coordonnee')->not->toHaveKey('nomPersonne');
});

test('la page de fin propose une fiche publiée qui ressemble, et le message part quand même', function () {
    $site = ecoleDeLAnnuaire('Groupe scolaire Les Palmiers', 'Pointe-Noire');
    signalerManque('ecole palmier', 'Pointe-Noire')->assertOk()
        ->assertSeeText('Elle est peut-être déjà dans l’annuaire')->assertSeeText('Groupe scolaire Les Palmiers')
        ->assertSee('href="'.$site->adressePublique().'/"', false)->assertDontSee($site->id);
    $this->assertDatabaseCount('public_requests', 1);
});

test('un visiteur n’apprend rien d’une fiche qui n’est pas publique, ni d’un numéro', function () {
    ecoleDeLAnnuaire('École Secrète', 'Dolisie', ['publication' => Publication::Brouillon]);
    ecoleDeLAnnuaire('École Secrète', 'Dolisie', ['publication' => Publication::Retiree, 'retired_at' => now()]);
    ecoleDeLAnnuaire('École Secrète', 'Dolisie')->delete();
    ecoleDeLAnnuaire('Autre Nom', 'Ouesso', ['signboard_phone' => '242060000000']);
    signalerManque('École Secrète', 'Dolisie', ['reponse' => 'whatsapp', 'coordonnee' => '06 000 00 00'])->assertOk()
        ->assertDontSeeText('peut-être déjà')->assertDontSee(['Secrète', 'Autre Nom', 'numéro']);
});

test('cinq brouillons qui ressemblent ne cachent pas la fiche publiée', function () {
    foreach (range(1, 6) as $_) {
        ecoleDeLAnnuaire('Les Palmiers', 'Pointe-Noire', ['publication' => Publication::Brouillon]);
    }
    $site = ecoleDeLAnnuaire('Les Palmiers Bleus', 'Pointe-Noire');
    signalerManque('Les Palmiers', 'Pointe-Noire')->assertSee($site->adressePublique());
});

test('un message devient une école en brouillon sans rien ressaisir, puis se clôt', function () {
    $message = messageOuvert('École du Pont', 'Dolisie', ['repere' => 'Après le pont, à gauche', 'niveaux' => ['P', 'C'], 'autreChose' => 'Portail vert']);
    $this->get(route('admin.messages.detail', $message))->assertSeeText('Créer cette école')
        ->assertSeeText('Formulaire ouvert directement')->assertSeeText('Primaire')->assertSeeText('Non, je ne souhaite pas de réponse');

    $this->followingRedirects();
    $creation = versLaCreation($message)->assertSeeText($message->id)->assertSeeText('Primaire');
    $saisie = saisieDeCreation($creation);
    expect($saisie)->toMatchArray(['nom' => 'École du Pont', 'ville' => 'Dolisie', 'repere' => 'Après le pont, à gauche', 'quartier' => '',
        'source_origin' => 'signalement', 'source_reference' => $message->id, 'message' => $message->id]);

    $envoi = ['type' => 'privee', 'compare' => '1'] + $saisie;
    $this->post(route('admin.catalogue.creer'), $envoi)->assertSessionHasNoErrors()->assertRedirect(route('admin.messages.detail', $message));
    $site = Campus::query()->with('institution')->sole();
    expect($site->institution->name)->toBe('École du Pont')->and($site->publication)->toBe(Publication::Brouillon)
        ->and($site->only(['city', 'landmark', 'profile_source']))->toBe(['city' => 'Dolisie', 'landmark' => 'Après le pont, à gauche', 'profile_source' => 'signalement'])
        ->and($site->provenance_notes[0]['source_reference'])->toBe($message->id)
        ->and($message->refresh()->only(['campus_id', 'state', 'decision']))->toBe(['campus_id' => $site->id, 'state' => 'close', 'decision' => 'existe']);
    $this->get(route('admin.messages.detail', $message))->assertSee(route('admin.catalogue.site', $site));
    $this->get(route('annuaire'))->assertDontSee('École du Pont');

    // Un second appui ou un second agent, écran déjà ouvert : la même école.
    $this->post(route('admin.catalogue.creer'), ['nom' => 'École du Pont Neuf', 'ville' => 'Nkayi'] + $envoi)->assertRedirect(route('admin.messages.detail', $message));
    expect(Campus::query()->count())->toBe(1)->and(Institution::query()->count())->toBe(1);
});

test('aucune coordonnée de la personne ne quitte le dossier du message', function () {
    $message = messageOuvert('École du Pont', 'Dolisie', ['reponse' => 'whatsapp', 'coordonnee' => '06 000 00 00', 'autreChose' => 'Demander Fictive au portail']);
    $this->get(route('admin.messages.detail', $message))->assertSee('242060000000');
    $this->followingRedirects();
    $creation = versLaCreation($message)->assertDontSee(['242060000000', 'Demander Fictive']);
    $this->post(route('admin.catalogue.creer'), ['type' => 'privee', 'compare' => '1'] + saisieDeCreation($creation))->assertSessionHasNoErrors();
    $site = Campus::query()->sole();
    $this->get(route('admin.catalogue.site', $site))->assertOk()->assertSee($message->id)->assertDontSee(['242060000000', 'Demander Fictive']);

    // La personne attend une réponse : le message garde son école mais ne se clôt pas seul.
    expect($message->refresh()->only(['campus_id', 'state', 'decision', 'reply_state']))
        ->toBe(['campus_id' => $site->id, 'state' => 'ouverte', 'decision' => 'existe', 'reply_state' => 'a_faire']);
});

test('« C’est la même » rattache le message à la fiche et le clôt, sans rien créer', function (Publication $etat) {
    $site = ecoleDeLAnnuaire('Les Palmiers', 'Pointe-Noire', ['publication' => $etat]);
    $message = messageOuvert('École les palmiers', 'Pointe-Noire');
    $this->get(route('admin.messages.detail', $message))->assertSeeText('Est-ce une de ces écoles ?')->assertSeeText('Rattacher le message à sa fiche, sans rien créer')->assertSee('value="meme:'.$site->id.'"', false);

    versLaCreation($message, ['reponse' => 'meme:'.$site->id])->assertRedirect(route('admin.messages.detail', $message));
    expect($message->refresh()->only(['campus_id', 'state', 'decision']))->toBe(['campus_id' => $site->id, 'state' => 'close', 'decision' => 'deja_presente'])
        ->and(Campus::query()->count())->toBe(1);
})->with([Publication::Publiee, Publication::Brouillon]);

test('la réponse donnée dans le dossier suit jusqu’à la création, et reste contrôlée à l’envoi', function () {
    $connue = ecoleDeLAnnuaire('Les Palmiers', 'Dolisie');
    $message = messageOuvert('Les Palmiers', 'Pointe-Noire');

    $this->followingRedirects();
    $creation = versLaCreation($message, ['reponse' => 'autre', 'vues' => [$connue->id], 'raison' => 'L’autre est à Dolisie']);
    $saisie = saisieDeCreation($creation);
    expect($saisie)->toMatchArray(['reponse' => 'autre', 'vues' => [$connue->id], 'raison' => 'L’autre est à Dolisie']);

    $envoi = ['type' => 'privee'] + $saisie;
    $this->post(route('admin.catalogue.creer'), ['raison' => ''] + $envoi)->assertSessionHasErrors('raison');
    expect($message->refresh()->campus_id)->toBeNull();
    $this->post(route('admin.catalogue.creer'), $envoi)->assertSessionHasNoErrors();
    expect($message->refresh()->campus_id)->toBe(Campus::query()->where('city', 'Pointe-Noire')->sole()->id);
});

test('« Un autre site » garde le message, et « C’est la même » répond aussi depuis la création', function () {
    $connue = ecoleDeLAnnuaire('Les Palmiers', 'Dolisie');
    $message = messageOuvert('Les Palmiers', 'Pointe-Noire');
    $this->followingRedirects();
    $creation = versLaCreation($message, ['reponse' => 'site:'.$connue->id]);
    $this->post(route('admin.catalogue.creer'), ['compare' => '1'] + saisieDeCreation($creation))->assertSessionHasNoErrors();
    $site = Campus::query()->where('city', 'Pointe-Noire')->sole();
    expect($site->institution_id)->toBe($connue->institution_id)->and($message->refresh()->campus_id)->toBe($site->id);

    $second = messageOuvert('Les Palmiers', 'Dolisie');
    $this->post(route('admin.catalogue.creer'), ['reponse' => 'meme:'.$connue->id, 'message' => $second->id])
        ->assertRedirect(route('admin.messages.detail', $second));
    expect($second->refresh()->only(['campus_id', 'state']))->toBe(['campus_id' => $connue->id, 'state' => 'close']);
});

test('un message traité entre-temps, d’une autre nature ou lu sans droit ne crée aucune école', function () {
    $message = messageOuvert('École du Pont', 'Dolisie');
    $envoi = ['nom' => 'École du Pont', 'type' => 'privee', 'ville' => 'Dolisie', 'compare' => '1', 'message' => $message->id];
    versLaCreation($message->forceFill(['row_version' => 1]), ['reponse' => 'meme:'.Str::uuid()])->assertNotFound();
    $message->refresh();
    $this->post(route('admin.messages.agir', $message), ['geste' => 'decider', 'decision' => 'introuvable', 'version' => $message->row_version])->assertSessionHasNoErrors();
    $this->post(route('admin.messages.agir', $message), ['geste' => 'clore', 'version' => $message->refresh()->row_version])->assertSessionHasNoErrors();
    $this->post(route('admin.catalogue.creer'), $envoi)->assertSessionHasErrors('message');

    $contact = PublicRequest::factory()->create(['state' => 'ouverte', 'opened_at' => now()]);
    $this->post(route('admin.catalogue.creer'), ['message' => $contact->id] + $envoi)->assertSessionHasErrors('message');
    $this->get(route('admin.messages.detail', $contact))->assertOk()->assertDontSeeText('Créer cette école');

    $decideur = agentInterne('decideur');
    $this->actingAs($decideur)->withSession(preuveDeSecondFacteur($decideur))->post(route('admin.catalogue.creer'), $envoi)->assertForbidden();
    $this->post(route('admin.messages.ecole', $message), ['version' => $message->refresh()->row_version])->assertForbidden();
    expect(Campus::query()->count())->toBe(0)->and(Institution::query()->count())->toBe(0);
});

test('avec un compte, le signalement devient aussi un brouillon sans ressaisie', function () {
    $this->actingAs(User::factory()->create())->post(route('signalements.envoyer'), ['envoi' => (string) Str::uuid(), 'nom' => 'École du Pont',
        'ville' => 'Dolisie', 'quartier' => 'Tsila', 'type' => 'privee', 'precision' => 'Après le pont, à gauche', 'source' => 'particulier'])->assertSessionHasNoErrors();
    $item = SchoolReport::query()->sole();
    $agent = agentInterne('decideur');
    $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));
    $page = $this->get(route('admin.signalements.examiner', [$item, 'creer' => 1]))->assertOk();
    $champs = [];
    foreach (HTMLDocument::createFromString($page->getContent(), LIBXML_NOERROR)->querySelectorAll('#fiche input[name], #fiche select[name], #fiche textarea[name]') as $champ) {
        $champs[$champ->getAttribute('name')] = $champ->tagName === 'SELECT' ? $champ->querySelector('option[selected]')?->getAttribute('value')
            : ($champ->tagName === 'TEXTAREA' ? $champ->textContent : $champ->getAttribute('value'));
    }
    $this->post(route('admin.signalements.decider', $item), $champs)->assertSessionHasNoErrors();
    expect(Campus::query()->sole()->only(['city', 'district', 'landmark']))->toBe(['city' => 'Dolisie', 'district' => 'Tsila', 'landmark' => 'Après le pont, à gauche']);
});
