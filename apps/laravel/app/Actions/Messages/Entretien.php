<?php

namespace App\Actions\Messages;

use App\Models\PublicRequest;
use App\Support\Enseignement;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class Entretien
{
    /** @return Builder<PublicRequest> */
    public function echus(): Builder
    {
        return PublicRequest::query()->where(function ($query): void {
            $query->whereRaw("closed_at + interval '12 months' <= ?", [now()])
                ->orWhere('spam_since', '<=', now()->subDays(30));
        });
    }

    public function purger(): int
    {
        $nombre = 0;
        do {
            $lot = DB::transaction(function (): int {
                $ids = $this->echus()->select('id')->orderBy('id')->limit(200)->lock('for update skip locked')->pluck('id');

                return $ids->isEmpty() ? 0 : $this->echus()->whereIn('id', $ids)->delete();
            }, 3);
            $nombre += $lot;
        } while ($lot === 200);

        DB::table('public_request_quotas')->where('expires_at', '<=', now())->delete();
        $this->passage('purge');

        return $nombre;
    }

    public function passage(string $tache): void
    {
        DB::table('public_request_tasks')->upsert([['task' => $tache, 'last_run' => now()]], 'task');
    }

    /** La dernière exécution connue est-elle trop ancienne, ou absente ? */
    public function enRetard(string $tache, int $minutes): bool
    {
        $passage = DB::table('public_request_tasks')->where('task', $tache)->value('last_run');

        return $passage === null || Carbon::parse($passage)->lt(now()->subMinutes($minutes));
    }

    /** @return list<string> */
    public function alertes(): array
    {
        $alertes = [];
        if ($this->enRetard('purge', 26 * 60)) {
            $echus = $this->echus()->count();
            $alertes[] = 'L’effacement automatique des anciens messages est en panne depuis plus d’un jour.'
                .($echus > 0 ? ' '.Enseignement::nombre($echus, 'message devrait déjà être effacé.', 'messages devraient déjà être effacés.') : '');
        }
        if (! config('contributions.alerte')) {
            $alertes[] = 'Aucun e-mail ne prévient quand un message arrive. Reviens voir cette liste.';
        } elseif ($this->enRetard('annonces', 30)) {
            $alertes[] = 'Les e-mails qui préviennent d’un nouveau message ne partent plus depuis 30 minutes.';
        }
        $echecs = PublicRequest::query()->whereNotNull('notice_error')->whereNull('notified_at')->count();
        if ($echecs) {
            $alertes[] = Enseignement::nombre($echecs, 'message n’a pas été annoncé par e-mail.', 'messages n’ont pas été annoncés par e-mail.');
        }
        $limite = DB::table('public_request_quotas')->where('bucket', Plafonds::jour())->value('limit_at');
        if ($limite) {
            $alertes[] = 'Trop de messages aujourd’hui : le formulaire public s’est fermé à '.Carbon::parse($limite)->timezone('Africa/Brazzaville')->format('H\hi').'.';
        }

        return $alertes;
    }
}
