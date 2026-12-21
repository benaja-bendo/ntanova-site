<?php

namespace App\Http\Controllers\Editorial;

use App\Actions\Editorial\Orienter;
use Illuminate\View\View;

class OrientationController
{
    public function __invoke(Orienter $orienter): View
    {
        return view('editorial.orientation', $orienter->handle());
    }
}
