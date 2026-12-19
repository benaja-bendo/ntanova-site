<x-mise-en-page :titre="$item->school_name">
    <p><a href="{{ route('admin.signalements.index') }}">Tous les signalements</a></p>
    <p class="contexte">{{ $item::SOURCES[$item->origin] }} · {{ $item::ETATS[$item->status] }}</p>
    <p>{{ $item->city ?? 'Localité à préciser' }} {{ $item->district }} · {{ $item::TYPES[$item->kind] }}</p>
    <p>{{ $item->evidence['precision'] ?? $item->evidence['repere'] ?? '' }}</p>
    @if ($item->origin === 'relais')
        <p>Observation du {{ $item->evidence['prisLe'] }} · {{ $item->evidence['type'] }}</p>
        <p>{{ $item->evidence['remarque'] ?? '' }}</p>
        @if (isset($item->evidence['position']))
            <p>Position relevée · {{ $item->evidence['position']['latitude'] }}, {{ $item->evidence['position']['longitude'] }}</p>
        @endif
    @endif
    @foreach ($item->dialogue as $entree)
        <p><strong>{{ $entree['action']==='repondre' ? 'Déclarant' : 'NTanova' }}</strong> · {{ $entree['texte'] }}</p>
    @endforeach
    @if (in_array($item->status,['soumis','precision','examen'],true))
        <h2>Comparer les noms et les lieux</h2>
        <form method="get">
            <label for="recherche">Nom ou partie du nom</label>
            <input id="recherche" name="nom" maxlength="200" value="{{ $recherche }}">
            <button class="secondaire">Rechercher</button>
        </form>
        <form method="post" action="{{ route('admin.signalements.decider',$item) }}">
            @csrf
            <input type="hidden" name="revision" value="{{ $item->revision }}">
            @forelse ($ecoles as $ecole)
                <section class="dossier">
                    <h3>{{ $ecole->name }}</h3>
                    @foreach ($ecole->campuses as $site)
                        <label><input type="radio" name="site" value="{{ $site->id }}"> {{ $site->displayName() }} · {{ $site->city ?? 'Ville à vérifier' }} {{ $site->district }} @if($site->public_number) · nº {{ $site->public_number }} @endif</label>
                    @endforeach
                    <label><input type="radio" name="ecole" value="{{ $ecole->id }}"> Autre site de cet établissement</label>
                    <p>{{ $ecole->mandats_globaux }} mandat(s) et {{ $ecole->promoteurs_globaux }} titre(s) de promoteur couvrent toute l’école.</p>
                </section>
            @empty
                <p>Aucun nom trouvé. Essayez un autre mot avant de créer une école.</p>
            @endforelse
            {{ $ecoles->links() }}
            <h2>Décider</h2>
            <label for="message">Explication envoyée à la personne</label>
            <textarea id="message" name="message" maxlength="500" required>{{ old('message') }}</textarea>
            <button name="geste" value="preciser">Demander une précision</button>
            <button name="geste" value="examen">Signaler un transfert à examiner</button>
            <button name="geste" value="refuser">Refuser</button>
            <p class="indication">Le rattachement ne déplace ni site, ni compte, ni mandat. La création produit un brouillon.</p>
            <label><input type="checkbox" name="compare" value="1"> J’ai comparé les sites et les homonymes.</label>
            @if ($ecoles->count())
                <button name="geste" value="rattacher">Rattacher au site existant</button>
            @endif
            <h3>Créer un site</h3>
            <label>Ville ou localité <input name="ville" maxlength="120" value="{{ old('ville',$item->city) }}"></label>
            <label>Quartier <input name="quartier" maxlength="120" value="{{ old('quartier',$item->district) }}"></label>
            <label>Libellé du site <input name="libelle" maxlength="120" value="{{ old('libelle') }}"></label>
            @if ($ecoles->count())
                <label><input type="checkbox" name="portee" value="1"> J’ai vérifié que les mandats et titres portant sur toute l’école pourront couvrir ce site.</label>
                <button name="geste" value="ajouter">Ajouter à l’établissement choisi</button>
            @endif
            <h3>Créer aussi un établissement</h3>
            <label>Nom vérifié <input name="nom" maxlength="200" value="{{ old('nom',$item->school_name) }}"></label>
            <label>Type vérifié <select name="type">
                @foreach ($item::TYPES as $cle => $libelle)
                    <option value="{{ $cle }}" @selected(old('type',$item->kind) === $cle)>{{ $libelle }}</option>
                @endforeach
            </select></label>
            <button name="geste" value="creer">Créer l’établissement et son site</button>
        </form>
    @endif
</x-mise-en-page>
