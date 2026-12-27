<x-mise-en-page titre="Corrections de mes archives">
    <x-essai-scolaire/>
    <p>La réponse reste visible après l’échéance. Elle ne prolonge ni l’inscription ni l’accès au document.</p>
    @forelse ($demandes as $demande)
        <article class="dossier">
            <h2>{{ $demande->autorisation->inscription->campus?->institution?->name ?? 'Ancien établissement' }}</h2>
            <p>Demande du {{ $demande->created_at->copy()->timezone('Africa/Brazzaville')->isoFormat('Do MMMM YYYY [à] HH:mm') }} · réf. {{ substr($demande->id,-8) }}</p>
            <p>{{ $demande->decision ? \App\Models\ArchiveCorrection::REPONSES[$demande->decision] : 'En attente de l’école.' }}</p>
        </article>
    @empty
        <x-ui.vide>Vous n’avez aucune demande de correction.</x-ui.vide>
    @endforelse
    {{ $demandes->links() }}
    <p><a class="lien-compte" href="{{ route('mon-compte') }}">Choisir un établissement</a></p>
</x-mise-en-page>
