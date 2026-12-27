<?php

namespace App\Actions\Fortify;

use App\Models\User;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;
use Symfony\Component\Mime\Email;

/**
 * En démonstration, montrer le courrier parti. Un lien qui ouvre un compte reste au navigateur qui l'a demandé ;
 * les autres messages attendent leur destinataire, qui les lit avec un compte à cette adresse confirmée.
 */
final class CourrierLocal
{
    private const LIENS_DE_COMPTE = ['/email/verify/' => 'Confirmer mon adresse', '/reset-password/' => 'Choisir un nouveau mot de passe',
        '/mon-compte/adresse/' => 'Confirmer ma nouvelle adresse'];

    private const GARDES = 20;

    public function handle(MessageSent $envoi): void
    {
        if (! config('espaces.simulation') || config('mail.default') !== 'smtp') {
            return;
        }
        $liens = self::liens($envoi->message);
        foreach ($liens as $lien) {
            foreach (self::LIENS_DE_COMPTE as $prefixe => $titre) {
                if (str_starts_with($lien, config('app.url').$prefixe)) {
                    if (request()->hasSession()) {
                        Session::put('demonstration.courrier', [
                            'titre' => $titre, 'lien' => $lien, 'date' => now()->timestamp,
                            'adresse' => $envoi->message->getTo()[0]->getAddress(),
                        ]);
                    }

                    // Jamais dans la boîte : ce lien ouvre un compte.
                    return;
                }
            }
        }
        foreach ($envoi->message->getTo() as $destinataire) {
            $cle = self::cle($destinataire->getAddress());
            Cache::put($cle, encrypt(array_slice([[
                'objet' => (string) $envoi->message->getSubject(), 'texte' => self::texte($envoi->message),
                'lien' => $liens[0] ?? null, 'date' => now()->timestamp,
            ], ...self::boite($destinataire->getAddress())], 0, self::GARDES)), now()->addDay());
        }
    }

    /** @return list<array{objet: string, texte: list<string>, lien: string|null, date: int}> */
    public static function pour(?User $compte): array
    {
        return config('espaces.simulation') && $compte?->hasVerifiedEmail() ? self::boite($compte->email) : [];
    }

    /** @return list<array{objet: string, texte: list<string>, lien: string|null, date: int}> */
    private static function boite(string $adresse): array
    {
        $gardes = Cache::get(self::cle($adresse));

        return is_string($gardes) ? decrypt($gardes) : [];
    }

    private static function cle(string $adresse): string
    {
        return 'demonstration.courrier.'.hash('sha256', mb_strtolower($adresse));
    }

    /**
     * Les liens du message vers ce site, sans celui de l'en-tête.
     *
     * @return list<string>
     */
    private static function liens(Email $message): array
    {
        preg_match_all('~href="([^"]+)"~', (string) $message->getHtmlBody(), $trouves);
        $hotes = [parse_url((string) config('app.url'), PHP_URL_HOST), ...array_values(config('espaces.hotes'))];

        return array_values(array_unique(array_filter(array_map(fn (string $lien): string => html_entity_decode($lien, ENT_QUOTES | ENT_HTML5), $trouves[1]),
            fn (string $lien): bool => in_array(parse_url($lien, PHP_URL_HOST), $hotes, true) && rtrim($lien, '/') !== rtrim((string) config('app.url'), '/'))));
    }

    /**
     * Le message lui-même : sans l'en-tête du site, sans l'adresse du bouton ni l'aide qui la répète.
     *
     * @return list<string>
     */
    private static function texte(Email $message): array
    {
        $blocs = array_map(trim(...), preg_split('/\R{2,}/', html_entity_decode((string) $message->getTextBody(), ENT_QUOTES | ENT_HTML5)) ?: []);
        $gardes = [];
        foreach ($blocs as $rang => $bloc) {
            if (str_starts_with($bloc, 'Si le bouton')) {
                break;
            }
            if ($bloc !== '' && ! ($rang === 0 && str_contains($bloc, '://')) && ! preg_match('~^[^\n]{1,80}: https?://\S+$~u', $bloc)) {
                $gardes[] = ltrim($bloc, '# ');
            }
        }

        return $gardes;
    }
}
