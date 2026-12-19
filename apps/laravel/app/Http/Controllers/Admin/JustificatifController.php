<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Relais\EnregistrerPieces;
use App\Http\Controllers\Controller;
use App\Models\SchoolReport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class JustificatifController extends Controller
{
    public function __invoke(Request $request, string $id, string $photo, EnregistrerPieces $pieces): Response
    {
        $rapport = SchoolReport::query()->where('origin', 'relais')->where('author_id', '!=', $request->user()->id)->findOrFail($id);

        return $pieces->lire($rapport, $photo);
    }
}
