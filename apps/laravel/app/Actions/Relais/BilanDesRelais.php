<?php

namespace App\Actions\Relais;

use App\Enums\Role;
use App\Models\RelayApplication;
use App\Models\RelayPayoutCredit;
use App\Models\RelayPayoutTransfer;
use App\Models\SchoolReport;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Ce que NTanova sait de chaque relais : ses relevés décidés, puis gagné, versé et reste. Une seule lecture, quel que soit leur nombre. */
final class BilanDesRelais
{
    /** Ceux à qui il reste à verser d'abord, le plus gros reste en tête.
     * @return LengthAwarePaginator<int, User>
     */
    public function lister(bool $argent): LengthAwarePaginator
    {
        return $this->bilans()->where(fn (Builder $q) => $q
            ->whereHas('roles', fn ($role) => $role->where('name', Role::Relais->value)->where('guard_name', 'web'))
            ->orWhereIn('users.id', RelayApplication::query()->whereIn('status', ['acceptee', 'suspendue'])->select('user_id'))
            ->orWhereNotNull('gains.total')->orWhereNotNull('versements.total'))
            ->when($argent, fn ($q) => $q->orderByDesc('reste'))
            ->orderBy('users.name')->orderBy('users.id')->paginate(30);
    }

    public function pour(string $relais): User
    {
        return $this->bilans()->with('roles')->findOrFail($relais);
    }

    /** @return array{reste:int, relais:int} */
    public function aVerser(): array
    {
        $du = DB::query()->fromSub($this->bilans()->toBase(), 'bilans')->where('reste', '>', 0)->selectRaw('coalesce(sum(reste), 0) as reste, count(*) as relais')->first();

        return ['reste' => (int) $du->reste, 'relais' => (int) $du->relais];
    }

    /** Le prochain relais à payer : le plus gros reste. */
    public function suivant(): ?User
    {
        return $this->bilans()->whereRaw('coalesce(gains.total, 0) > coalesce(versements.total, 0)')->orderByDesc('reste')->orderBy('users.name')->orderBy('users.id')->first();
    }

    /** Gains et versements dans l'ordre des jours, annulés compris : rien ne s'efface.
     * @return LengthAwarePaginator<int, \stdClass>
     */
    public function historique(string $relais): LengthAwarePaginator
    {
        $gains = RelayPayoutCredit::query()->where('relay_id', $relais)
            ->selectRaw("id, 'gain' as sorte, amount_xaf, earned_on as jour, reason as texte, null as reference, created_at, cancelled_at, cancel_reason, origin, (select name from users where users.id = source_reviewed_by) as relu_par");
        $versements = RelayPayoutTransfer::query()->where('relay_id', $relais)
            ->selectRaw("id, 'versement' as sorte, amount_xaf, paid_on as jour, note as texte, reference, created_at, cancelled_at, cancel_reason, null as origin, null as relu_par");

        return DB::query()->fromSub($gains->toBase()->unionAll($versements->toBase()), 'ecritures')
            ->orderByDesc('jour')->orderByDesc('created_at')->orderByDesc('id')->paginate(15, ['*'], 'historique');
    }

    /** @return Builder<User> */
    private function bilans(): Builder
    {
        // Les relevés de l'ancien système comptent aussi : le relais les voit dans son application.
        $decisions = SchoolReport::query()->where('origin', 'relais')->whereIn('status', ['rattache', 'refuse'])
            ->selectRaw("author_id as relay_id, status = 'rattache' as accepte, false as ancien")->toBase()
            ->unionAll(DB::table('field_submissions')->whereIn('status', ['accepte', 'refuse'])->selectRaw("relay_id, status = 'accepte' as accepte, true as ancien"));

        return User::query()->select(['users.id', 'users.name', 'users.email'])
            ->selectRaw('coalesce(gains.total, 0)::int as gagne, coalesce(versements.total, 0)::int as verse, (coalesce(gains.total, 0) - coalesce(versements.total, 0))::int as reste')
            ->selectRaw('coalesce(releves.acceptes, 0)::int as acceptes, coalesce(releves.decides, 0)::int as decides, coalesce(releves.anciens, 0)::int as anciens')
            ->leftJoinSub(RelayPayoutCredit::query()->actifs()->selectRaw('relay_id, sum(amount_xaf) as total')->groupBy('relay_id'), 'gains', 'gains.relay_id', '=', 'users.id')
            ->leftJoinSub(RelayPayoutTransfer::query()->actifs()->selectRaw('relay_id, sum(amount_xaf) as total')->groupBy('relay_id'), 'versements', 'versements.relay_id', '=', 'users.id')
            ->leftJoinSub(DB::query()->fromSub($decisions, 'decisions')->selectRaw('relay_id, count(*) filter (where accepte) as acceptes, count(*) as decides, count(*) filter (where ancien) as anciens')->groupBy('relay_id'),
                'releves', 'releves.relay_id', '=', 'users.id');
    }
}
