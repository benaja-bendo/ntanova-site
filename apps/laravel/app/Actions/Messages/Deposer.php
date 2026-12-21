<?php

namespace App\Actions\Messages;

use App\Models\Campus;
use App\Models\PublicRequest;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class Deposer
{
    public function __construct(private Plafonds $plafonds) {}

    /** Lié au formulaire et à son contexte public. Le navigateur ne décide pas de la date. */
    public static function cle(string $nature, ?string $numero = null): string
    {
        return Crypt::encryptString(implode('|', ['demande', $nature, $numero, now()->timestamp, Str::uuid()]));
    }

    private function valide(string $cle, string $nature, ?string $numero): bool
    {
        try {
            $jeton = explode('|', Crypt::decryptString($cle));
        } catch (DecryptException) {
            return false;
        }

        return count($jeton) === 5 && array_slice($jeton, 0, 3) === ['demande', $nature, (string) $numero]
            && ctype_digit($jeton[3]) && Str::isUuid($jeton[4])
            && (int) $jeton[3] <= now()->timestamp && (int) $jeton[3] >= now()->subDays(7)->timestamp;
    }

    /**
     * La même clé peut arriver de deux onglets avant le premier INSERT.
     * Le verrou de ligne sérialise ensuite la lecture de l'administrateur et les changements.
     *
     * @param  array<string,mixed>  $contenu
     * @return array{code:string,reference:?string}
     */
    public function handle(string $nature, array $contenu, string $cle, int $revision, string $connexion, bool $piege = false): array
    {
        return DB::transaction(function () use ($nature, $contenu, $cle, $revision, $connexion, $piege): array {
            $empreinte = hash('sha256', $cle);
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$empreinte]);
            $messages = PublicRequest::query()->where('key_hash', $empreinte)->orderBy('received_at')->orderBy('id')->lockForUpdate()->get();
            $initial = null;
            $total = 0;
            foreach ($messages as $message) {
                if (! isset($message->handling['follows'])) {
                    $initial = $message;
                }
                foreach ($message->versions as $version) {
                    if ($version['content'] === $contenu && $message->kind === $nature) {
                        return ['code' => 'deja_enregistree', 'reference' => $message->id];
                    }
                    $total++;
                }
            }

            $reference = $initial?->id;
            $numero = $contenu['fiche'] ?? null;
            if (! $this->valide($cle, $nature, $numero)) {
                return ['code' => 'expiree', 'reference' => $reference];
            }

            $site = $numero ? Campus::query()->publiques()->where('public_number', $numero)->sharedLock()->first(['id']) : null;
            if ($numero && ! $site) {
                return ['code' => 'fiche_absente', 'reference' => $reference];
            }

            $retard = $initial && $revision < $initial->current_revision && ! isset($initial->versions[$revision]);
            $suite = $initial && ! $retard && ($initial->opened_at || $initial->state !== 'recue' || isset($initial->versions[$revision]));
            if ($initial && ($total >= 8 || ($suite && $messages->count() >= 4))) {
                $suivi = $initial->handling;
                if (! isset($suivi['limit_reached_at'])) {
                    $suivi['limit_reached_at'] = now()->toIso8601String();
                    $initial->forceFill(['handling' => $suivi, 'row_version' => $initial->row_version + 1])->save();
                }

                return ['code' => 'limite_atteinte', 'reference' => $reference];
            }
            if (! $this->plafonds->reserver($connexion, ! $initial || $suite)) {
                return ['code' => 'plafond', 'reference' => $reference];
            }

            $nouvelle = ['content' => $contenu, 'late' => $retard, 'received_at' => now()->toIso8601String()];
            if (! $initial || $suite) {
                $message = new PublicRequest;
                $message->forceFill([
                    'id' => PublicRequest::reference($nature), 'kind' => $nature, 'key_hash' => $empreinte, 'campus_id' => $site?->id,
                    'current_revision' => $revision, 'versions' => [$revision => $nouvelle],
                    'state' => $piege ? 'indesirable' : 'recue', 'received_at' => now(),
                    'spam_since' => $piege ? now() : null, 'notice_due_at' => $piege ? null : now(),
                    ...$this->reponse($contenu),
                    'handling' => [
                        'events' => [['what' => $suite ? 'suite' : 'recue', 'at' => now()->toIso8601String()]],
                        'removal' => $nature === 'retrait' ? [] : null,
                        'follows' => $reference,
                    ],
                ])->save();

                return ['code' => $suite ? 'suite' : 'enregistree', 'reference' => $message->id];
            }

            $versions = $initial->versions;
            $versions[$revision] = $nouvelle;
            ksort($versions);
            $suivi = $initial->handling;
            $code = $retard ? 'version_ancienne' : 'mise_a_jour';
            $suivi['events'][] = ['what' => $code, 'at' => now()->toIso8601String()];
            if (! $retard) {
                $initial->forceFill(['current_revision' => $revision, ...$this->reponse($contenu)]);
            }
            $initial->forceFill(['versions' => $versions, 'row_version' => $initial->row_version + 1, 'handling' => $suivi])->save();

            return compact('code', 'reference');
        }, 3);
    }

    /** @param array<string,mixed> $contenu
     * @return array<string,string> */
    private function reponse(array $contenu): array
    {
        return [
            'reply_channel' => $contenu['reponse'],
            'reply_state' => $contenu['reponse'] === 'non' ? 'non_demandee' : 'a_faire',
        ];
    }
}
