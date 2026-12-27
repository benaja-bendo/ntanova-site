@use('App\Actions\Pages\FraisPublics')
@use('App\Models\RelayPayoutCredit')
@use('App\Support\Enseignement')
{{-- Une écriture annulée reste là, barrée, avec sa raison. --}}
<section aria-labelledby="historique">
    <h2 id="historique">Gains et versements</h2>
    @if ($historique->isEmpty())
        <x-ui.vide>Rien encore. Un relevé accepté se compte sur l’écran où tu l’acceptes.</x-ui.vide>
    @else
        <ul class="ecritures">
            @foreach ($historique as $ligne)
                @php($gain = $ligne->sorte === 'gain')
                {{-- Le calcul, la relecture et la reprise sont trois faits : un relecteur inconnu se dit, il ne se remplace pas. --}}
                @php($texte = match ($ligne->origin) {
                    RelayPayoutCredit::CALCUL_ANCIEN => 'Calcul automatique avant migration · '.($ligne->relu_par ? 'relevé relu par '.$ligne->relu_par.' le '.Enseignement::date($ligne->jour) : 'relecteur inconnu'),
                    RelayPayoutCredit::MANUEL_ANCIEN => $ligne->texte.' · noté à la main avant migration',
                    default => $ligne->texte,
                })
                <li id="ecriture-{{ $ligne->id }}" @class(['annulee' => $ligne->cancelled_at])>
                    <span><strong>{{ $gain ? 'Gagné' : 'Versé' }}</strong> · {{ Enseignement::date($ligne->jour) }}</span>
                    <b>@if ($ligne->cancelled_at)<s>{{ $gain ? '+' : '−' }}&nbsp;{{ FraisPublics::argent($ligne->amount_xaf) }}</s>@else{{ $gain ? '+' : '−' }}&nbsp;{{ FraisPublics::argent($ligne->amount_xaf) }}@endif</b>
                    @if ($texte || $ligne->reference)<p class="indication">{{ implode(' · ', array_filter([$texte, $ligne->reference ? 'Réf. '.$ligne->reference : null])) }}</p>@endif
                    @if ($ligne->cancelled_at)
                        <p><strong>Annulé le {{ Enseignement::date($ligne->cancelled_at) }}</strong> · {{ $ligne->cancel_reason }}</p>
                    @else
                        <details @if (old('ecriture') === $ligne->id) open @endif>
                            <summary>Annuler</summary>
                            <form method="post" action="{{ $gain ? route('admin.paie.gains.annuler', $ligne->id) : route('admin.paie.versements.annuler', $ligne->id) }}">
                                @csrf
                                <input type="hidden" name="ecriture" value="{{ $ligne->id }}">
                                <x-ui.champ nom="motif" id="motif-{{ $ligne->id }}" libelle="Raison" aide="La ligne reste ici, barrée, avec cette raison." maxlength="200" required :fautif="old('ecriture') === $ligne->id" :value="old('ecriture') === $ligne->id ? old('motif') : ''"/>
                                <x-ui.bouton second>{{ $gain ? 'Annuler ce gain' : 'Annuler ce versement' }}</x-ui.bouton>
                            </form>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
        {{ $historique->fragment('historique')->links() }}
    @endif
    <details class="detail-fiche" @if (old('earned_on') !== null) open @endif>
        <summary>Ajouter un gain pour un travail hors de l’application</summary>
        <form method="post" action="{{ route('admin.paie.gains.ajouter') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="relay_id" value="{{ $relais->id }}">
            <input type="hidden" name="envoi" value="{{ Str::uuid7() }}">
            <input type="hidden" name="reste_lu" value="{{ $relais->reste }}">
            <x-ui.champ nom="amount_xaf" id="gain-montant" libelle="Montant gagné, en FCFA" inputmode="numeric" maxlength="12" required :fautif="old('earned_on') !== null" :value="old('earned_on') !== null ? old('amount_xaf') : ''"/>
            <x-ui.champ nom="earned_on" libelle="Date du travail" type="date" :max="$jour" required :value="old('earned_on', $jour)"/>
            <x-ui.champ nom="reason" libelle="Travail fait" aide="Pour toi : le relais ne lit aucun montant ni cette phrase." maxlength="160" required :value="old('reason')"/>
            @error('autre_gain')
                <p class="erreur" role="alert" id="faute-autre-gain">{{ $message }}</p>
                <label><input type="checkbox" name="autre_gain" value="1" required aria-describedby="faute-autre-gain"> C’est un autre gain, à ajouter aussi</label>
            @enderror
            <x-ui.bouton second>Ajouter ce gain</x-ui.bouton>
        </form>
    </details>
</section>
