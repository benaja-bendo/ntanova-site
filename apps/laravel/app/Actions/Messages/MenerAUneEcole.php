<?php

namespace App\Actions\Messages;

use App\Actions\Ecoles\ReconnaitreEcole;
use App\Enums\Role;
use App\Models\Campus;
use App\Models\PublicRequest;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Une école absente signalée sans compte devient une fiche en brouillon, ou retrouve la sienne. La création reste celle du
 * catalogue. Du message ne sortent que le nom, le lieu et la référence : jamais une coordonnée ni un texte libre.
 *
 * @phpstan-import-type Proche from ReconnaitreEcole
 */
final readonly class MenerAUneEcole
{
    public function __construct(private ReconnaitreEcole $reconnaitre, private Traiter $traiter) {}

    public static function attend(PublicRequest $message): bool
    {
        return $message->kind === 'absente' && $message->opened_at !== null && $message->state === 'ouverte'
            && $message->campus_id === null && ! isset(Traiter::LIBELLES[$message->decision]);
    }

    /** @return list<Proche> */
    public function proches(PublicRequest $message): array
    {
        return self::attend($message) ? $this->reconnaitre->handle(self::cherchee($message->contenu())) : [];
    }

    /**
     * Pour la page de fin : seulement ce que l'annuaire montre déjà à tout le monde.
     *
     * @param  array<string,mixed>  $contenu
     * @return list<array{nom:string,lieu:string,lien:string}>
     */
    public function dejaPubliques(array $contenu): array
    {
        return array_values(array_filter(array_map(
            fn (array $proche): ?array => Formulaire::fiche((string) $proche['site']->public_number),
            $this->reconnaitre->handle(self::cherchee($contenu), publiques: true),
        )));
    }

    /** Ce que la création reçoit déjà rempli. Le repère n'est pas un arrondissement : il a son propre champ.
     * @return array<string,string>
     */
    public function saisie(PublicRequest $message): array
    {
        $contenu = $message->contenu();

        return [
            'nom' => (string) ($contenu['nomEcole'] ?? ''), 'ville' => (string) ($contenu['ville'] ?? ''), 'repere' => (string) ($contenu['repere'] ?? ''),
            'source_origin' => 'signalement', 'source_label' => 'Message d’un visiteur', 'source_reference' => $message->id,
            'source_date' => $message->received_at->timezone('Africa/Brazzaville')->toDateString(), 'message' => $message->id,
        ];
    }

    /** Dans la transaction qui crée : le verrou fait attendre un second agent, qui trouve alors l'école du premier. */
    public function reserver(User $acteur, string $reference): PublicRequest
    {
        abort_unless($acteur->hasRole(Role::Administrateur), 403);
        $message = PublicRequest::query()->lockForUpdate()->find($reference);
        if ($message === null || ($message->campus_id === null && ! self::attend($message))) {
            throw ValidationException::withMessages(['message' => 'Rien n’est créé : ce message n’attend plus d’école. Relisez-le, et rouvrez-le si besoin.']);
        }

        return $message;
    }

    public function rattacher(User $acteur, PublicRequest $message, Campus $site, bool $creee): PublicRequest
    {
        return $this->traiter->handle($acteur, $message->id, $message->row_version, 'retrouver', ['site' => $site->id, 'decision' => $creee ? 'existe' : 'deja_presente']);
    }

    public static function suite(PublicRequest $message): string
    {
        return $message->state === 'close' ? ' Ce message est clos.' : ' Il reste à répondre à la personne, puis à clore ce message.';
    }

    /**
     * @param  array<string,mixed>  $contenu
     * @return array{nom:string, ville:?string, quartier:null, libelle:null, position:null, numeros:list<string>, ecole:null}
     */
    private static function cherchee(array $contenu): array
    {
        return ['nom' => (string) ($contenu['nomEcole'] ?? ''), 'ville' => $contenu['ville'] ?? null, 'quartier' => null,
            'libelle' => null, 'position' => null, 'numeros' => [], 'ecole' => null];
    }
}
