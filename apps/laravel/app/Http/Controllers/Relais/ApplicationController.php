<?php

namespace App\Http\Controllers\Relais;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class ApplicationController extends Controller
{
    public function __invoke(): BinaryFileResponse
    {
        $dossier = config('espaces.relais');
        abort_unless(is_string($dossier) && is_file($dossier.'/index.html'), 503);

        return response()->file($dossier.'/index.html', ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
