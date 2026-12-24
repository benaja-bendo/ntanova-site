<?php

use App\Actions\Pages\ConfirmerFiche;
use App\Models\Campus;
use App\Models\PageConfirmation;
use Illuminate\Support\Carbon;

it('distingue la classe, ses places datées et son effectif, y compris au changement de jour au Congo', function () {
    Carbon::setTestNow('2026-12-21 22:59:00 UTC');
    $site = Campus::factory()->publiee()->create(['public_number' => 732412, 'public_slug' => 'soleil',
        'contact_deadlines' => [['school_year' => '2026-2027', 'deadline' => '2026-12-21', 'declared_on' => '2026-12-17']],
        'show_openings_public' => true, 'show_class_sizes_public' => true,
        'openings' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'state' => 'peu', 'said_on' => '2026-11-21', 'expires_on' => '2026-12-21']],
        'class_sizes' => [['cycle' => 'primaire', 'level_label' => 'CM2', 'band' => '20_a_34', 'said_on' => '2026-11-21']],
        'facts' => [['key' => 'eau', 'value' => 'present', 'observed_on' => '2026-11-21', 'source' => 'terrain'], ['key' => 'cantine', 'value' => 'absent', 'observed_on' => '2026-11-21', 'source' => 'terrain']],
        'admissions' => [['school_year' => '2026-2027', 'declared_on' => '2026-12-17', 'documents' => ['Bulletin de notes'], 'steps' => [['step' => 'selection']]]],
        'posts' => [['title' => 'Réunion', 'body' => '<script>test</script>', 'published_on' => '2026-12-17']],
    ]);
    $site->cycles()->create(['cycle' => 'primaire']);
    $this->get('/ecoles/?q=classe+de+CM2')->assertOk()->assertSee('classe=primaire-cm2');
    $this->get('/ecoles/?q=CM1')->assertOk()->assertDontSee('732412');
    $url = $site->adressePublique().'/?classe=primaire-cm2';
    $this->get($url)->assertOk()->assertSeeText('Peu de places')->assertSeeText('20 à 34 élèves')->assertSeeText('Date limite annoncée')
        ->assertSeeText('Eau')->assertDontSeeText('Cantine')->assertSeeText('Bulletin de notes')->assertSeeText('Concours ou entretien')->assertSeeText('Réunion')
        ->assertDontSee('<script>test', false)->assertSee('classe=primaire-cm2')->assertDontSeeText('Ce choix n’est plus disponible');
    Carbon::setTestNow('2026-12-21 23:00:00 UTC');
    $this->get($url)->assertOk()->assertDontSeeText('Peu de places')->assertDontSeeText('Date limite annoncée')->assertSeeText('20 à 34 élèves');
    $site->forceFill(['show_class_sizes_public' => false])->save();
    $this->get($url)->assertOk()->assertDontSeeText('20 à 34 élèves')->assertSeeText('Ce choix n’est plus disponible');
});

it('ne maintient pas la confirmation de la direction ni son affiche après un changement de cours', function () {
    $site = Campus::factory()->publiee()->create(['public_number' => 732413, 'public_slug' => 'soleil']);
    $site->cycles()->create(['cycle' => 'primaire']);
    $preuve = app(ConfirmerFiche::class)->empreinte($site);
    PageConfirmation::factory()->create(['campus_id' => $site->id, 'fingerprint' => $preuve]);
    $this->get('/partage/affiche/732413/')->assertOk()->assertSee('/partage/qr/732413.svg');
    $site->programs()->create(['cycle' => 'primaire', 'title' => 'Initiation']);
    $this->get('/partage/affiche/732413/')->assertNotFound();
    $this->get($site->adressePublique())->assertOk()->assertSeeText('Initiation')->assertDontSeeText('Tenue par l’école')->assertSeeText('Ajoutée par NTanova');
});
