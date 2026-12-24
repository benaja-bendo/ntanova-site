@props(['name' => 'confirmation', 'value' => '1'])
{{-- La case à cocher avant un geste qui compte. La phrase dit ce que la personne affirme. --}}
<label><input type="checkbox" name="{{ $name }}" value="{{ $value }}" required {{ $attributes }}> {{ $slot }}</label>
