@use('App\Actions\Pages\FraisPublics')
@use('App\Support\Enseignement')
{{-- Ce qui est parti du téléphone se note ici ; rien ne part de NTanova. Deux temps : écrire, puis relire avant de noter. --}}
@php($prevu = data_get(session('versement'), 'relais') === $relais->id ? session('versement') : null)
@if ($prevu)
    <section class="dossier" aria-labelledby="titre-versement" id="versement">
        <h2 id="titre-versement">Confirmer ce versement</h2>
        <p><strong>{{ FraisPublics::argent($prevu['montant']) }} à {{ $relais->name }}, le {{ Enseignement::date($prevu['jour']) }}.</strong><br>
            @if ($prevu['reference'])Numéro de la transaction : {{ $prevu['reference'] }}.<br>
            @endif
            Il restera {{ FraisPublics::argent($prevu['reste'] - $prevu['montant']) }}.</p>
        @if ($prevu['deja'])<p class="attention">Tu as déjà noté ce montant pour ce jour-là. Continue seulement si c’est un autre versement.</p>@endif
        <form method="post" action="{{ route('admin.paie.versements.enregistrer') }}" class="actions">
            @csrf
            @foreach (['relay_id' => $relais->id, 'amount_xaf' => $prevu['montant'], 'paid_on' => $prevu['jour'], 'reference' => $prevu['reference'], 'envoi' => $prevu['envoi'], 'reste_lu' => $prevu['reste']] as $nom => $valeur)
                <input type="hidden" name="{{ $nom }}" value="{{ $valeur }}">
            @endforeach
            <x-ui.bouton name="confirme" value="1">Confirmer le versement</x-ui.bouton>
            <x-ui.bouton name="modifier" value="1" second>Modifier</x-ui.bouton>
        </form>
    </section>
@elseif ($relais->reste > 0)
    @php($repris = old('paid_on') !== null)
    <section class="dossier" aria-labelledby="titre-versement" id="versement">
        <h2 id="titre-versement">Noter un versement</h2>
        <p class="indication">Verse d’abord l’argent depuis ton téléphone, puis note-le ici.</p>
        <form method="post" action="{{ route('admin.paie.versements.enregistrer') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="relay_id" value="{{ $relais->id }}">
            <x-ui.champ nom="amount_xaf" id="versement-montant" libelle="Montant versé, en FCFA" inputmode="numeric" maxlength="12" required :fautif="$repris" :value="$repris ? old('amount_xaf') : ''"/>
            <x-ui.champ nom="paid_on" id="versement-jour" libelle="Date du versement" type="date" :max="$jour" required :value="old('paid_on', $jour)"/>
            <x-ui.champ nom="reference" id="versement-reference" libelle="Numéro de la transaction (si tu l’as)" maxlength="80" :value="old('reference')"/>
            <x-ui.bouton>Relire avant de noter</x-ui.bouton>
        </form>
    </section>
@elseif ($suivant)
    <p>Rien à lui verser. Il en reste {{ $autresAPayer }} à payer · <a href="{{ route('admin.relais.voir', $suivant) }}">Voir le suivant</a></p>
@endif
