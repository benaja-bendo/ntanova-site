<?php

namespace App\Enums;

enum StatutMandat: string
{
    case Actif = 'actif';
    case Suspendu = 'suspendu';
    case Retire = 'retire';
}
