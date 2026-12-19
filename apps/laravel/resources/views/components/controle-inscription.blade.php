<label>Comment avez-vous fait la vérification ?
    <select name="methode" required>
        <option value="">Choisir</option>
        @foreach (\App\Models\AcademicLink::METHODES as $cle=>$titre)
            <option value="{{ $cle }}">{{ $titre }}</option>
        @endforeach
    </select>
</label>
<label><input type="checkbox" name="verification" value="1" required> J’ai vérifié la personne et son lien avec ce dossier, ce site et cette année, au-delà du nom et de la référence.</label>
