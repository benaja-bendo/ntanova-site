@use('App\Support\Demandes\Place')
@use('App\Models\SchoolReportPhoto')
@use('App\Support\Enseignement')
<x-mise-en-page titre="Relevés et signalements" :retour="Place::versATraiter()">
    @include('admin.signalement.suite')
    <div class="tete-liste"><h2>À examiner</h2></div>
    @if ($signalements->isEmpty())
        <x-ui.vide>Aucun relevé ni signalement en attente.</x-ui.vide>
    @endif
    <div class="lignes-ecoles lignes-releves">
        @foreach ($signalements as $item)
            @php
                $lu = $lus[$item->id];
                $photo = $item->photos->sortBy(fn (SchoolReportPhoto $photo): int => $photo->role === 'signboard' ? 0 : 1)->first();
            @endphp
            <x-ui.ligne href="{{ route('admin.signalements.examiner', $item) }}">
                @if ($photo)
                    <img src="{{ route('admin.signalements.photo', [$item, $photo]) }}" width="80" height="80" loading="lazy" alt="">
                @else
                    <span class="sans-vignette" aria-hidden="true"><x-public.icone nom="ecole"/></span>
                @endif
                <span class="texte-releve">
                    <strong>{{ $item->school_name }}</strong>
                    <span>{{ $lu['lieu'] ?? 'Lieu à préciser' }} · {{ $lu['visite'] ? 'visitée le '.Enseignement::date($lu['visite']) : $item::SOURCES[$item->origin] }}</span>
                    @if ($item->status !== 'soumis')<span>{{ $item->status === 'precision' ? 'Attend une réponse à ta question' : $item::ETATS[$item->status] }}</span>@endif
                    @if ($lu['alertes'])<span class="alertes-releve">{{ implode(' · ', $lu['alertes']) }}</span>@endif
                </span>
            </x-ui.ligne>
        @endforeach
    </div>
    {{ $signalements->links('admin.pages') }}
    <details @if ($errors->any()) open @endif>
        <summary>Ajouter une école</summary>
        <x-signaler :envoi="$envoi" :interne="true"/>
    </details>
</x-mise-en-page>
