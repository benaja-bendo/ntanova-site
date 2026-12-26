{{-- Ce qui est parti du téléphone se note ici ; rien ne part de NTanova. --}}
@if ($relais->reste > 0)
    <section class="dossier" aria-labelledby="titre-versement" id="versement">
        <h2 id="titre-versement">Noter un versement</h2>
        <form method="post" action="{{ route('admin.paie.versements.enregistrer') }}" autocomplete="off">
            @csrf
            <input type="hidden" name="relay_id" value="{{ $relais->id }}">
            <x-ui.champ nom="amount_xaf" id="versement-montant" libelle="Montant versé, en FCFA" inputmode="numeric" maxlength="12" required :fautif="old('paid_on') !== null" :value="old('paid_on') !== null ? old('amount_xaf') : ''"/>
            <x-ui.champ nom="paid_on" id="versement-jour" libelle="Date du versement" type="date" :max="$jour" required :value="old('paid_on', $jour)"/>
            <x-ui.bouton>Noter ce versement</x-ui.bouton>
        </form>
    </section>
@endif
