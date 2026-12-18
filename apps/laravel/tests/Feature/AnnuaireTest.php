<?php

namespace Tests\Feature;

use App\Metier\Annuaire\CataloguePublic;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AnnuaireTest extends TestCase
{
    public function test_la_sante_ne_divulgue_aucun_detail(): void
    {
        $this->get('/up')->assertNoContent()->assertHeaderMissing('Set-Cookie');
    }

    public function test_les_exemples_sont_fermes_hors_de_la_pile_locale(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->get('/ecoles/')->assertNotFound()->assertDontSee('Groupe scolaire');
        $this->get('/api/v1/ecoles/158427')->assertNotFound()->assertDontSee('Groupe scolaire');
    }

    public function test_le_lien_court_conserve_le_numero_et_la_barre_finale(): void
    {
        $this->get('/ecoles/158427/')->assertRedirect()
            ->assertHeader('Location', '/ecoles/groupe-scolaire-exemple-158427/');

        $this->get('/ecoles/autre-158427/')->assertNotFound();
        $this->get('/ecoles/000000/')->assertNotFound();
    }

    public function test_la_lecture_publique_reste_anonyme_et_fermee_aux_autres_origines(): void
    {
        $reponse = $this->withHeader('Origin', 'https://exemple.invalid')
            ->get('/api/v1/ecoles/158427')->assertOk()
            ->assertHeaderMissing('Access-Control-Allow-Origin')
            ->assertHeaderMissing('Set-Cookie')
            ->assertJsonPath('data.numero', '158427')
            ->assertJsonPath('data.horaires', ['matin']);

        $this->assertTrue(Str::isUuid($reponse->headers->get('X-Request-Id')));
        $this->assertTrue($reponse->headers->hasCacheControlDirective('no-store'));
        Http::assertNothingSent();
    }

    public function test_les_erreurs_http_ne_renvoient_ni_saisie_ni_trace(): void
    {
        foreach (['000000', '1584277', 'essai-inconnu'] as $numero) {
            $this->get('/api/v1/ecoles/'.$numero)->assertNotFound()
                ->assertHeader('X-Request-Id')->assertExactJson(['erreur' => 'introuvable']);
        }

        $this->postJson('/api/v1/ecoles/158427', ['nom' => 'exemple'])
            ->assertMethodNotAllowed()->assertHeader('Allow', 'GET, HEAD')
            ->assertExactJson(['erreur' => 'methode_refusee']);
    }

    public function test_une_panne_ne_se_fait_pas_passer_pour_une_fiche_absente(): void
    {
        $this->mock(CataloguePublic::class)->shouldReceive('parNumero')
            ->once()->andThrow(new \RuntimeException('Détail interne'));

        $this->get('/api/v1/ecoles/158427')->assertServerError()
            ->assertExactJson(['erreur' => 'indisponible']);
    }
}
