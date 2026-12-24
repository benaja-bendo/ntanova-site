<?php

use App\Models\Campus;
use App\Models\CampusCycle;
use App\Models\CampusMedia;
use App\Models\CampusSectionProposal;
use App\Models\SchoolMembership;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/*
 * Un numéro ou un visage se cache avant la publication : la zone est pleine dans chaque version publique, et la photo
 * d'origine reste privée, telle quelle.
 */

/** La zone couvre largement le rectangle vif de l'image d'essai (de 40 à 60 % en largeur, de 40 à 50 % en hauteur). */
const ZONE = [0.38, 0.38, 0.24, 0.14];

function photoAvecNumero(): UploadedFile
{
    $image = imagecreatetruecolor(1600, 1200);
    imagefill($image, 0, 0, imagecolorallocate($image, 120, 130, 110));
    imagefilledrectangle($image, 640, 480, 959, 599, imagecolorallocate($image, 255, 0, 255));
    $chemin = tempnam(sys_get_temp_dir(), 'nt_masque_').'.png';
    imagepng($image, $chemin);

    return new UploadedFile($chemin, 'facade.png', 'image/png', null, true);
}

/** Le nombre de points de la couleur vive dans une image, quel que soit son format. */
function pointsVifs(string $octets): int
{
    $image = imagecreatefromstring($octets);
    $vifs = 0;
    for ($y = 0; $y < imagesy($image); $y++) {
        for ($x = 0; $x < imagesx($image); $x++) {
            $couleur = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            $vifs += $couleur['red'] > 170 && $couleur['blue'] > 170 && $couleur['green'] < 100 ? 1 : 0;
        }
    }

    return $vifs;
}

function contenuDe(TestResponse $reponse): string
{
    $base = $reponse->assertOk()->baseResponse;

    return method_exists($base, 'getFile') ? file_get_contents($base->getFile()->getPathname()) : $reponse->getContent();
}

beforeEach(function () {
    Storage::fake('local');
    config(['espaces.disque' => 'local']);
    $this->site = Campus::factory()->publiee()->create(['public_slug' => 'atelier', 'public_number' => 700306, 'city' => 'Ouesso']);
    CampusCycle::factory()->for($this->site)->create(['cycle' => 'primaire']);
    $this->ntanova = function (string $role = 'fondateur') {
        $agent = agentInterne($role);
        $this->actingAs($agent)->withSession(preuveDeSecondFacteur($agent));

        return $agent;
    };
    $this->deposer = function (): CampusSectionProposal {
        $this->post(route('admin.rubriques.enregistrer', [$this->site, 'photos']), [
            'kind' => 'cover', 'droit' => 'ecole', 'source' => 'Envoyée par le directeur', 'controle_personnes' => '1', 'fichier' => photoAvecNumero(),
        ])->assertSessionHasNoErrors();

        return CampusSectionProposal::query()->sole();
    };
    $this->masquer = fn (CampusSectionProposal $item, array $zones, ?int $revision = null): TestResponse => $this->post(
        route('admin.rubriques.masques', [$this->site, $item]),
        ['revision' => $revision ?? $item->refresh()->revision, 'zones' => json_encode($zones)],
    );
    $this->apercu = fn (CampusSectionProposal $item, array $options = []): string => contenuDe(
        $this->get(route('admin.rubriques.apercu', [$this->site, $item] + $options)));
});

it('ne laisse rien de la zone cachée dans aucune version publique, et garde l’original en privé', function () {
    ($this->ntanova)();
    $item = ($this->deposer)();
    $origine = $item->payload['fichier'];
    expect(pointsVifs(($this->apercu)($item)))->toBeGreaterThan(0);

    ($this->masquer)($item, [ZONE])->assertSessionHasNoErrors();
    // La confirmation est sous l'aperçu et prend le curseur, pas en haut de la page.
    $this->get(route('admin.rubriques.site', [$this->site, 'photos']))->assertOk()
        ->assertSee('<p class="statut" role="status" tabindex="-1" autofocus="autofocus">Zones enregistrées : l’aperçu montre la photo telle qu’elle sera publiée.', false);
    expect($item->refresh()->revision)->toBe(2)->and($item->payload['fichier'])->toBe($origine)
        ->and(pointsVifs(($this->apercu)($item)))->toBe(0)
        // La photo d'origine ne se relit que sur l'écran qui pose les zones.
        ->and(pointsVifs(($this->apercu)($item, ['image' => 'original'])))->toBeGreaterThan(0);
    $this->get(route('admin.rubriques.site', [$this->site, 'photos']))->assertOk()->assertSee('data-masques', false);

    $this->post(route('admin.rubriques.publier-fondateur', [$this->site, $item]), ['revision' => 2, 'motif' => 'Photo reçue', 'confirmer' => '1'])
        ->assertSessionHasNoErrors();
    $media = CampusMedia::query()->sole();
    foreach (['grand', 'apercu', 'vignette'] as $taille) {
        expect(pointsVifs(contenuDe($this->get(route('annuaire.media', [700306, $media->public_code, $taille])))))->toBe(0, $taille);
    }
    expect(pointsVifs(contenuDe($this->get('/partage/photos/700306/'.$media->public_code.'.jpg'))))->toBe(0, 'partage')
        // L'original reste là, inchangé et hors des fichiers publics ; les copies d'attente sont effacées.
        ->and(hash('sha256', Storage::disk('local')->get($origine['storage_path'])))->toBe($origine['sha256'])
        ->and($media->storage_path)->toStartWith('media/public/')
        ->and(Storage::disk('local')->allFiles('media/propositions'))->toBe([$origine['storage_path']]);
});

it('redemande de regarder : l’ancienne révision ne publie plus, et une photo approuvée retourne à la relecture', function () {
    ($this->ntanova)();
    $item = ($this->deposer)();
    ($this->ntanova)('decideur');
    $this->post(route('admin.rubriques.agir', [$this->site, $item]), ['geste' => 'approuver', 'revision' => 1])->assertSessionHasNoErrors();

    ($this->masquer)($item, [ZONE], 2)->assertSessionHasNoErrors();
    expect($item->refresh()->only(['status', 'revision', 'decided_by']))->toBe(['status' => 'envoyee', 'revision' => 3, 'decided_by' => null]);
    // Le même envoi répété ne compte qu'une fois, et un écran resté ouvert ne peut pas publier l'ancienne image.
    ($this->masquer)($item, [ZONE], 2)->assertSessionHasNoErrors();
    expect($item->refresh()->revision)->toBe(3);
    ($this->ntanova)('publication');
    $this->post(route('admin.rubriques.publier', [$this->site, $item]), ['revision' => 2])->assertSessionHasErrors('demande');
    ($this->masquer)($item, [])->assertForbidden();
    ($this->ntanova)('decideur');
    ($this->masquer)($item, [], 1)->assertSessionHasErrors('demande');
    $this->assertDatabaseCount('campus_media', 0);

    // Avant toute confirmation de l'école, une zone se retire et l'image revient.
    ($this->masquer)($item->refresh(), [])->assertSessionHasNoErrors();
    expect(pointsVifs(($this->apercu)($item)))->toBeGreaterThan(0)->and($item->refresh()->payload)->not->toHaveKey('fichier_masque');
});

it('cache davantage, jamais moins, après la confirmation de l’école', function () {
    $direction = SchoolMembership::factory()->directeurDuSite($this->site)->create();
    ($this->ntanova)();
    $item = ($this->deposer)();
    ($this->masquer)($item, [ZONE])->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('a_confirmer');
    $this->actingAs($direction->user)->post(route('ecole.rubriques.agir', [$direction, $this->site, $item]),
        ['geste' => 'confirmer', 'revision' => $item->revision, 'confirmation' => '1'])->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('confirmee');
    // L'école voit l'image masquée, même en demandant l'original, et ne pose pas de zone.
    expect(pointsVifs(contenuDe($this->get(route('ecole.rubriques.apercu', [$direction, $this->site, $item, 'image' => 'original'])))))->toBe(0);
    ($this->masquer)($item, [ZONE, [0.1, 0.1, 0.2, 0.2]])->assertForbidden();

    ($this->ntanova)('decideur');
    foreach ([[], [[0.38, 0.38, 0.10, 0.14]], [[0.1, 0.1, 0.2, 0.2]]] as $moins) {
        ($this->masquer)($item, $moins)->assertSessionHasErrors('zones');
    }
    ($this->masquer)($item, [[0.3, 0.3, 0.4, 0.3], [0.05, 0.05, 0.1, 0.1]])->assertSessionHasNoErrors();
    expect($item->refresh()->status)->toBe('confirmee')->and($item->payload['masques'])->toHaveCount(2)
        ->and(pointsVifs(($this->apercu)($item)))->toBe(0);
});

it('refuse des zones hors de l’image, trop petites ou trop nombreuses, et arrondit vers l’extérieur', function () {
    ($this->ntanova)();
    $item = ($this->deposer)();
    foreach ([
        [[0.9, 0.1, 0.2, 0.1]], [[-0.1, 0.1, 0.2, 0.1]], [[0.1, 0.1, 0.01, 0.2]], [[0.1, 0.1, 0.2]], [['a', 0.1, 0.2, 0.2]],
        array_fill(0, 7, [0.1, 0.1, 0.1, 0.1]),
    ] as $zones) {
        ($this->masquer)($item, $zones)->assertSessionHasErrors('zones');
    }
    expect($item->refresh()->revision)->toBe(1)->and($item->payload)->not->toHaveKey('masques');

    ($this->masquer)($item, [[0.12345, 0.5, 0.20001, 0.1]])->assertSessionHasNoErrors();
    [[$x, $y, $largeur, $hauteur]] = $item->refresh()->payload['masques'];
    expect([$x, $y, round($x + $largeur, 3), round($y + $hauteur, 3)])->toBe([0.123, 0.5, 0.324, 0.6]);
});

it('cacher une zone ne remet pas à zéro l’attente de l’école', function () {
    ($this->ntanova)();
    $item = ($this->deposer)();
    $attend = $item->updated_at->toDateTimeString();
    $this->travel(3)->days();
    ($this->ntanova)();
    ($this->masquer)($item, [ZONE])->assertSessionHasNoErrors();
    expect($item->refresh()->revision)->toBe(2)->and($item->updated_at->toDateTimeString())->toBe($attend);
});
