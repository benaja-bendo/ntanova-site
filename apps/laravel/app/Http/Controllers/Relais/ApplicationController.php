<?php

namespace App\Http\Controllers\Relais;

use App\Actions\Identite\ConnexionNavigateur;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ApplicationController extends Controller
{
    public function __invoke(): BinaryFileResponse
    {
        return response()->file($this->application(), ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function verrouiller(string $avis, ConnexionNavigateur $connexions): Response|RedirectResponse
    {
        $reference = $connexions->referenceFermee($avis);
        if (! $reference) {
            return to_route('accueil');
        }

        $meta = '<meta name="fermer-collecte" content="'.e($reference).'" data-accueil="'.e(route('accueil')).'">';
        $html = str_replace('<head>', '<head>'.$meta, (string) file_get_contents($this->application()));

        return response($html)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function application(): string
    {
        $dossier = config('espaces.relais');
        abort_unless(is_string($dossier) && is_file($dossier.'/index.html'), 503);

        return $dossier.'/index.html';
    }
}
