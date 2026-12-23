@props(['item'])
<form method="post" action="{{ route('admin.publication.publier', $item) }}">
    @csrf
    <input type="hidden" name="revision" value="{{ $item->revision }}">
    @if (! $item->campus->public_number)
        <p>Cette première publication montrera aussi le nom et le site de l’école.</p>
    @endif
    <button>Publier les horaires</button>
</form>
