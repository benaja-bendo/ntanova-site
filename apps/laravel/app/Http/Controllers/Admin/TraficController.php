<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Trafic\LireTrafic;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class TraficController extends Controller
{
    public function __invoke(Request $request, LireTrafic $trafic): View
    {
        $champs = $request->validate(['periode' => 'nullable|integer|in:'.implode(',', LireTrafic::PERIODES)]);

        return view('admin.trafic', $trafic->handle((int) ($champs['periode'] ?? 30)));
    }
}
