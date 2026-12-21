<?php

namespace App\Http\Controllers;

use App\Actions\Pages\ApercuSocial;
use App\Actions\Pages\ConfirmerFiche;
use App\Models\Campus;
use App\Support\AdressesPubliques;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Response;

final class PartageController extends Controller
{
    public function image(ApercuSocial $apercu, ?string $slug = null, ?string $numero = null): Response
    {
        $site = $numero ? Campus::query()->publiques()->with('institution')->where('public_number', $numero)->where('public_slug', $slug)->firstOrFail() : null;

        return response($apercu->png($site), 200, ['Content-Type' => 'image/png']);
    }

    public function qr(string $numero): Response
    {
        abort_unless(Campus::query()->publiques()->where('public_number', $numero)->exists(), 404);
        $writer = new Writer(new ImageRenderer(new RendererStyle(480, 4), new SvgImageBackEnd));

        return response($writer->writeString($this->lien($numero)), 200, ['Content-Type' => 'image/svg+xml', 'X-Robots-Tag' => 'noindex']);
    }

    public function affiche(string $numero, ConfirmerFiche $confirmation): Response
    {
        $site = Campus::query()->publiques()->with('institution')->where('public_number', $numero)->firstOrFail();
        abort_unless($confirmation->presentation($site)['confirmation'] !== null, 404);

        return response()->view('affiche', ['site' => $site, 'lien' => $this->lien($numero)], 200, ['X-Robots-Tag' => 'noindex']);
    }

    private function lien(string $numero): string
    {
        return AdressesPubliques::absolue('ecoles/'.$numero.'/');
    }
}
