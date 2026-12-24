<label>Comment la vérification a-t-elle été faite ?
    <select name="methode" required>
        <option value="">Choisir</option>
        @foreach (\App\Models\AcademicLink::METHODES as $cle=>$titre)
            <option value="{{ $cle }}">{{ $titre }}</option>
        @endforeach
    </select>
</label>
<x-ui.confirmation name="verification">J’ai vérifié la personne et son lien avec ce dossier, ce site et cette année, au-delà du nom et de la référence.</x-ui.confirmation>
