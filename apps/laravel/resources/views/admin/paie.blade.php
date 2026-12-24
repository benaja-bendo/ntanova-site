@use('App\Models\RelayPayoutCredit')
<x-mise-en-page titre="Paie et soldes des relais">
    <p><a class="lien-compte" href="{{ route('admin') }}">Tableau d’administration</a> · <a href="{{ route('admin.missions.index') }}">Missions</a></p>
    <p class="indication">Solde = Gagné − Versé. Jamais d’avance. Une erreur s’annule avec un motif sans rien effacer.</p>

    <h2>Soldes en cours</h2>
    <p>Reste dû à tous les relais : <strong>{{ number_format($soldes->sum('solde'), 0, ',', ' ') }} FCFA</strong></p>
    @forelse ($soldes as $ligne)
        <article class="dossier">
            <p><strong>{{ $ligne['relais']->name }}</strong> ({{ $ligne['relais']->email }})</p>
            <p>
                Gagné : <strong>{{ number_format($ligne['gagne'], 0, ',', ' ') }} FCFA</strong> ·
                Versé : <strong>{{ number_format($ligne['verse'], 0, ',', ' ') }} FCFA</strong> ·
                Reste dû : <x-ui.etat :ton="$ligne['solde'] > 0 ? 'pastille-attente' : 'pastille-publie'">{{ number_format($ligne['solde'], 0, ',', ' ') }} FCFA</x-ui.etat>
            </p>
        </article>
    @empty
        <x-ui.vide>Aucun relais enregistré.</x-ui.vide>
    @endforelse

    <h2 id="form-versement">Noter un versement Mobile Money</h2>
    <form method="post" action="{{ route('admin.paie.versements.enregistrer') }}" aria-labelledby="form-versement">
        @csrf
        <label for="v-relais">Relais</label>
        <select id="v-relais" name="relay_id" required>
            <option value="">Choisir un relais</option>
            @foreach ($relais as $compte)
                <option value="{{ $compte->id }}">{{ $compte->name }}</option>
            @endforeach
        </select>
        <label for="v-montant">Montant versé (FCFA, au plus le reste dû)</label>
        <input id="v-montant" type="text" inputmode="numeric" name="amount_xaf" required>
        <label for="v-date">Date du versement</label>
        <input id="v-date" type="date" name="paid_on" value="{{ $jour }}" max="{{ $jour }}" required>
        <label for="v-ref">Référence Mobile Money (facultative)</label>
        <input id="v-ref" type="text" name="reference" maxlength="80">
        <label for="v-note">Note (facultative)</label>
        <input id="v-note" type="text" name="note" maxlength="500">
        <button type="submit">Enregistrer le versement</button>
    </form>

    <h2 id="form-gain">Ajouter un gain hors application</h2>
    <form method="post" action="{{ route('admin.paie.gains.ajouter') }}" aria-labelledby="form-gain">
        @csrf
        <label for="g-relais">Relais</label>
        <select id="g-relais" name="relay_id" required>
            <option value="">Choisir un relais</option>
            @foreach ($relais as $compte)
                <option value="{{ $compte->id }}">{{ $compte->name }}</option>
            @endforeach
        </select>
        <label for="g-montant">Montant (FCFA)</label>
        <input id="g-montant" type="text" inputmode="numeric" name="amount_xaf" required>
        <label for="g-date">Date du travail</label>
        <input id="g-date" type="date" name="earned_on" value="{{ $jour }}" max="{{ $jour }}" required>
        <label for="g-reason">Motif (visible par le relais)</label>
        <input id="g-reason" type="text" name="reason" required minlength="2" maxlength="160">
        <button type="submit">Ajouter le gain</button>
    </form>

    <h2>Historique des gains</h2>
    @forelse ($gains as $credit)
        <article class="dossier">
            <p>
                <strong>{{ $credit->relais?->name }}</strong> · {{ number_format($credit->amount_xaf, 0, ',', ' ') }} FCFA · {{ RelayPayoutCredit::GENRES[$credit->kind] ?? $credit->kind }}
                @if ($credit->cancelled_at)<x-ui.etat ton="urgent">Annulé</x-ui.etat>@endif
            </p>
            <p>{{ $credit->reason }} ({{ $credit->earned_on->toDateString() }})</p>
            @if ($credit->cancelled_at)
                <p class="indication">Motif d’annulation : {{ $credit->cancel_reason }}</p>
            @else
                <form method="post" action="{{ route('admin.paie.gains.annuler', $credit) }}">
                    @csrf
                    <label for="ann-g-{{ $credit->id }}">Motif d’annulation</label>
                    <input id="ann-g-{{ $credit->id }}" type="text" name="motif" required minlength="2" maxlength="200">
                    <button type="submit" value="retirer">Annuler ce gain</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucun gain enregistré.</x-ui.vide>
    @endforelse
    {{ $gains->links() }}

    <h2>Historique des versements</h2>
    @forelse ($versements as $v)
        <article class="dossier">
            <p>
                <strong>{{ $v->relais?->name }}</strong> · {{ number_format($v->amount_xaf, 0, ',', ' ') }} FCFA · {{ $v->paid_on->toDateString() }}
                @if ($v->reference) · Réf. {{ $v->reference }}@endif
                @if ($v->cancelled_at)<x-ui.etat ton="urgent">Annulé</x-ui.etat>@endif
            </p>
            @if ($v->cancelled_at)
                <p class="indication">Motif d’annulation : {{ $v->cancel_reason }}</p>
            @else
                <form method="post" action="{{ route('admin.paie.versements.annuler', $v) }}">
                    @csrf
                    <label for="ann-v-{{ $v->id }}">Motif d’annulation</label>
                    <input id="ann-v-{{ $v->id }}" type="text" name="motif" required minlength="2" maxlength="200">
                    <button type="submit" value="retirer">Annuler ce versement</button>
                </form>
            @endif
        </article>
    @empty
        <x-ui.vide>Aucun versement enregistré.</x-ui.vide>
    @endforelse
    {{ $versements->links() }}
</x-mise-en-page>
