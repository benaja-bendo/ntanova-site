@use('App\Models\SchoolReportPhoto')
@use('App\Models\SchoolReportContact')
@php($preuve=$item->evidence)
<section class="dossier">
    <h2>Observation de terrain</h2>
    @if ($original)
        <p>Cette correction concerne
            <a href="{{ route('admin.signalements.examiner', $original) }}">{{ $original->school_name }}</a>
            · {{ $original::ETATS[$original->status] }}.
        </p>
    @elseif ($enseigneReprise)
        <p>Relevé d’origine repris de l’ancien système · {{ $enseigneReprise }}</p>
    @endif
    <p>Relevé du {{ \Illuminate\Support\Carbon::parse($preuve['prisLe'])->timezone('Africa/Brazzaville')->translatedFormat('j F Y à H:i') }} · {{ ['releve'=>'Relevé initial','correction'=>'Correction','contre_visite'=>'Nouvelle visite'][$preuve['type']] ?? 'Relevé' }}</p>
    @if (isset($preuve['position']))
        <p>Position relevée · {{ $preuve['position']['latitude'] }}, {{ $preuve['position']['longitude'] }}
        @isset($preuve['precisionM']) · précision {{ $preuve['precisionM'] }} m @endisset</p>
    @else
        <p>Position non relevée.</p>
    @endif
    <p>{{ implode(' · ', $preuve['niveaux']??[]) ?: 'Niveaux non renseignés' }}</p>
    @foreach (['sigle'=>'Sigle','programme'=>'Programme','programmesVus'=>'Formations indiquées','direction'=>'Direction','repasser'=>'Nouveau passage','remarque'=>'Remarque'] as $champ=>$libelle)
        @if (filled($preuve[$champ]??null))<p><strong>{{ $libelle }}</strong> · {{ $preuve[$champ] }}</p>@endif
    @endforeach
    @foreach($preuve['formationsVues']??[] as $formation)
        <p>{{ $formation['titre']??$formation['intitule']??'' }}</p>
    @endforeach
    @foreach ($item->photos as $photo)
        <figure>
            <img class="w-full rounded-lg" width="{{ $photo->width }}" height="{{ $photo->height }}" src="{{ route('admin.signalements.photo',[$item,$photo]) }}" alt="{{ SchoolReportPhoto::ROLES[$photo->role] }}">
            <figcaption class="indication">Photo privée · {{ SchoolReportPhoto::ROLES[$photo->role] }}</figcaption>
        </figure>
    @endforeach
</section>
@if ($item->relationLoaded('contacts') && $item->contacts->isNotEmpty())
    <details class="dossier">
        <summary>Contacts privés de la direction</summary>
        @foreach ($item->contacts as $contact)
            @php($personne=$contact->details)
            <p><strong>{{ SchoolReportContact::FONCTIONS[$personne['fonction']??'']??'Direction' }}</strong> {{ $personne['precisionFonction']??'' }} · {{ $personne['nom']??'' }}</p>
            @if ($personne['accord'])
                @if (filled($personne['whatsapp']??null))<p>WhatsApp · +{{ $personne['whatsapp'] }}</p>@endif
                <p>Accord du {{ \Illuminate\Support\Carbon::parse($personne['accordLe'])->timezone('Africa/Brazzaville')->translatedFormat('j F Y') }}.</p>
            @else
                <p>Aucun accord pour utiliser un numéro.</p>
            @endif
            @if(filled($personne['note']??null))<p>{{ $personne['note'] }}</p>@endif
        @endforeach
    </details>
@endif
