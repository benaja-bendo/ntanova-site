<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Metier\Acces\Identite;
use Illuminate\View\View;

/** La première page privée : qui est connecté, et à quel niveau. Les espaces viendront avec leurs lots. */
final class CompteController extends Controller
{
    public function __invoke(Identite $identite): View
    {
        return view('compte.show', ['identite' => $identite]);
    }
}
