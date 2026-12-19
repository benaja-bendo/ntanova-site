<?php

namespace App\Enums;

enum Publication: string
{
    case Brouillon = 'brouillon';
    case Publiee = 'publiee';
    case Retiree = 'retiree';
}
