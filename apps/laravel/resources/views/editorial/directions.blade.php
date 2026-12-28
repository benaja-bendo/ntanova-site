<x-public.page vitrine titre="Pour les écoles du Congo-Brazzaville | Présenter et corriger sa page"
    description="Présentez vos formations, vos horaires et vos frais sur une seule page, retrouvez votre établissement et accédez à votre espace de direction sur NTanova."
    rubrique="directions" :assets="['resources/css/recherche.css', 'resources/css/editorial.css', 'resources/css/orientation.css', 'resources/css/directions.css']">
    @php
        $espace = config('espaces.hotes') ? route('ecole.entree') : route('mon-compte');
        $contribuer = fn (string $type): string => route('contribuer').'/?type='.$type.'&depuis=pour-les-ecoles';
        $contact = fn (string $motif, string $sujet = 'ecole'): string => route('contact').'/?sujet='.$sujet.'&motif='.$motif.'&depuis=pour-les-ecoles';
    @endphp
    <div class="ed-page">
        @include('editorial.directions.entree')
        @include('editorial.directions.demarches')
        @include('editorial.directions.secretariat')
        @include('editorial.directions.questions')
    </div>
</x-public.page>
