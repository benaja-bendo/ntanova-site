<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * La page publique n'a pas pu être lue. Le message va au journal du serveur, jamais à l'écran.
 */
class PageIllisible extends RuntimeException {}
