@use('App\Actions\Pages\FraisPublics')
@use('App\Models\RelayApplication')
@use('App\Support\Enseignement')
<x-mise-en-page :titre="$relais->name" :retour="['adresse' => route('admin.relais'), 'libelle' => 'Relais']">
    <p class="indication">{{ $relais->email }} · {{ $actif ? 'Relais en activité' : ($candidature?->status === 'suspendue' ? RelayApplication::ETATS['suspendue'] : 'N’est plus relais') }}</p>
    @if ($decider)
        <section class="dossier solde-relais" aria-labelledby="titre-solde">
            <h2 id="titre-solde">Reste à verser</h2>
            <p class="solde-reste">{{ FraisPublics::argent($relais->reste) }}</p>
            <dl>
                <div><dt>Gagné</dt><dd>{{ FraisPublics::argent($relais->gagne) }}</dd></div>
                <div><dt>Versé</dt><dd>{{ FraisPublics::argent($relais->verse) }}</dd></div>
            </dl>
        </section>
        @include('admin.relais-versement')

        <section aria-labelledby="titre-releves">
            <h2 id="titre-releves">Ses relevés</h2>
            @if ($relais->decides > 0)
                <p><strong>{{ Enseignement::nombre($relais->acceptes, 'accepté', 'acceptés') }} sur {{ Enseignement::nombre($relais->decides, 'décidé', 'décidés') }}</strong>, corrections comprises{{ $releves && $relais->anciens ? ' ('.$relais->anciens.' sur l’ancien site, absent'.($relais->anciens > 1 ? 's' : '').' de cette liste)' : '' }}.{{ $aExaminer ? ' '.$aExaminer.' à examiner.' : '' }}</p>
            @elseif ($aExaminer)
                <p><strong>Rien de décidé encore.</strong> {{ $aExaminer }} à examiner.</p>
            @endif
            @if ($releves?->isNotEmpty())
                <ul class="lignes-relais">
                    @foreach ($releves as $releve)
                        <li><a href="{{ route('admin.signalements.examiner', $releve) }}"><span><strong>{{ $releve->school_name }}</strong><span class="indication">{{ $releve::ETATS[$releve->status] }} · {{ Enseignement::date($releve->created_at) }}</span></span></a></li>
                    @endforeach
                </ul>
                {{ $releves->links() }}
            @elseif ($relais->decides === 0 && $aExaminer === 0)
                <x-ui.vide>Aucun relevé reçu.</x-ui.vide>
            @endif
        </section>
        @include('admin.relais-historique')
    @endif

    @if ($acces && $relais->id !== auth()->id())
        <section class="decisions-rares" aria-label="Accès à la collecte">
            @include('admin.relais-acces')
        </section>
    @endif
</x-mise-en-page>
