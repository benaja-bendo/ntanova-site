<?php

namespace App\Actions\Pages;

use Closure;
use Illuminate\Validation\ValidationException;

/**
 * Un élément de la page (rubrique, photo, formation, groupe, horaires) qui a changé depuis l'envoi d'une demande.
 * Seul l'élément visé compte : une publication faite ailleurs sur la page ne crée jamais de conflit.
 */
final readonly class ConflitElement
{
    /** Ce que lit l'école : répondre à une demande dépassée ne mènerait nulle part. */
    public const DEPASSEE = 'Votre demande est dépassée. Pour garder votre version, envoyez-en une nouvelle.';

    public const A_REPRENDRE = 'Annule cette demande, puis prépares-en une nouvelle.';

    /** Ce que lit l'école devant une correction préparée par NTanova : elle n'a rien à refaire. */
    public const NOUVELLE_VERSION = 'NTanova doit vous envoyer une nouvelle version : ne confirmez pas celle-ci.';

    public function __construct(public string $element, public string $actuel) {}

    /**
     * Compare la valeur gardée à l'envoi et la valeur en ligne, champ par champ.
     *
     * @param  array<string,mixed>  $avant
     * @param  array<string,mixed>  $actuel
     * @param  Closure(list<string>):string  $texte  Écrit la valeur en ligne des seuls champs qui ont changé.
     */
    public static function entre(string $element, array $avant, array $actuel, Closure $texte): ?self
    {
        $changes = array_values(array_filter(
            array_keys($actuel),
            fn (string $champ): bool => ! array_key_exists($champ, $avant) || ! self::memes($avant[$champ], $actuel[$champ]),
        ));

        return $changes === [] ? null : new self($element, $texte($changes));
    }

    public function message(): string
    {
        $actuel = rtrim($this->actuel, '. ');

        return '« '.$this->element.' » a changé sur la page depuis cette demande. Aujourd’hui sur la page : '
            .$actuel.(str_ends_with($actuel, '»') ? '' : '.');
    }

    public function bloquer(string $suite = 'Refuse cette demande ou demande une précision.'): never
    {
        throw ValidationException::withMessages(['conflit' => $this->message().' '.$suite]);
    }

    /** Au moment de publier : dire d'abord que rien n'a paru. Les gestes possibles se lisent sur la demande, selon les droits. */
    public function bloquerPublication(): never
    {
        throw ValidationException::withMessages(['conflit' => 'Rien n’a été publié. '.$this->message()]);
    }

    /** Une autre fenêtre ou une autre personne a déjà fait avancer la demande : ce n'est pas un conflit de contenu. */
    public static function dejaTraitee(string $etat): never
    {
        throw ValidationException::withMessages([
            'demande' => 'Cette demande a déjà été traitée. Son état actuel : '.$etat.'. Rien d’autre n’a été enregistré.',
        ]);
    }

    public static function memes(mixed $une, mixed $autre): bool
    {
        return self::empreinte($une) === self::empreinte($autre);
    }

    /** La base réordonne les clés d'un objet JSON : elles ne comptent pas, l'ordre d'une liste oui. */
    private static function empreinte(mixed $valeur): string
    {
        $ranger = function (mixed $v) use (&$ranger): mixed {
            if (! is_array($v)) {
                return $v;
            }
            if (! array_is_list($v)) {
                ksort($v);
            }

            return array_map($ranger, $v);
        };

        return json_encode($ranger($valeur), JSON_THROW_ON_ERROR);
    }
}
