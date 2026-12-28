<?php

namespace App\Http\Controllers\Editorial;

use App\Support\ExempleFictif;
use Illuminate\Http\Response;

final class ExemplesController
{
    public function guide(): Response
    {
        return response()->view('editorial.guide', [], 200, ['X-Robots-Tag' => 'noindex']);
    }

    public function demo(): Response
    {
        return response()->view('editorial.demo', ['exemple' => ExempleFictif::ecole()], 200, ['X-Robots-Tag' => 'noindex']);
    }
}
